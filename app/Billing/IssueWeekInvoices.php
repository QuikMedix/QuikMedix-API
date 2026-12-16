<?php

namespace App\Billing;

use App\Actions\CalculateOrderTariff;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the weekly invoices of one billing week: for each pharmacy, what BillingPreview shows
 * for it, written down as a fixed record with its lines (billing_invoices, billing_invoice_lines).
 *
 * - An invoice is made once for a pharmacy and a week, and a line can be on one invoice only.
 *   Both are held by the database, so running this twice, or twice at once, bills nothing twice.
 * - Once made, an invoice's amounts are not worked out again.
 * - What has no price yet is priced first, when it can be now (see priceWhatHasNoPrice). An
 *   attempt that still has none is not put on the invoice: it stays unbilled and is reported,
 *   rather than being billed at nothing for good.
 * - What an earlier weekly invoice already holds is left out, as in the preview.
 *
 * Making an invoice charges nothing and does not touch the pharmacy's balance. The invoice is
 * e-mailed to the pharmacy when the billing e-mails are switched on, and not otherwise.
 * Apart from the prices filled in as above, it changes no order.
 */
final class IssueWeekInvoices
{
    public const string MADE = 'made';

    public const string EXISTS = 'exists';

    public const string NOTHING = 'nothing';

    /** Something of the invoice is on another invoice already, so it was not made. */
    public const string CONFLICT = 'conflict';

    /**
     * Whether the schedule makes the weekly invoices by itself on this server (Monday 8:00 AM New
     * York time). Off unless switched on; "php artisan quikmedix:billing-issue" makes them by hand
     * either way.
     */
    public static function automatic(): bool
    {
        return Settings::on('weekly_invoices') && Schema::hasTable('billing_invoices');
    }

    /**
     * @param  DateTimeInterface  $from  the Monday of the week, 00:00:00
     * @param  DateTimeInterface  $to  its Sunday, 23:59:59
     * @param  int|null  $pharmacyId  only this pharmacy
     * @param  int|null  $by  the user who asked for it; null when the schedule did
     * @return list<array{outcome: string, invoice_id: ?int, pharmacy: array{id: int, name: string, copay_bill: bool, balance: float}, lines: int, total: float, unpriced: int}> see write()
     *
     * @throws \LogicException when the week has not ended yet
     */
    public static function handle(DateTimeInterface $from, DateTimeInterface $to, ?int $pharmacyId = null, ?int $by = null): array
    {
        if ($to >= now()) {
            throw new \LogicException('A billing week is invoiced after it has ended.');
        }

        self::priceWhatHasNoPrice($from, $to, $pharmacyId);

        $results = array_map(fn (array $draft): array => self::write($draft, $from, $to, $by), BillingPreview::forWeek($from, $to, $pharmacyId));
        // Each invoice made now is e-mailed to its pharmacy, when the billing e-mails are switched on.
        foreach ($results as $result) {
            if ($result['outcome'] === self::MADE) {
                BillingMailer::invoice((int) $result['invoice_id']);
            }
        }

        return $results;
    }

    /**
     * Before a week is invoiced, what happened in it without a price is priced, when it can be now.
     * An order whose address or driving distance could not be verified at the door is left without
     * a price then, to be priced at the latest with its invoice: this is that moment. What still
     * cannot be priced stays as it is, unbilled and reported, never billed at a guess.
     *
     * Only for pharmacies that have no invoice for the week yet: once made, an invoice is fixed.
     */
    private static function priceWhatHasNoPrice(DateTimeInterface $from, DateTimeInterface $to, ?int $pharmacyId): void
    {
        $between = [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')];
        $invoiced = DB::table('billing_invoices')->where('week_from', $from->format('Y-m-d'))->pluck('pharmacy_id')->all();
        $waiting = fn ($query) => $query
            ->when($pharmacyId !== null, fn ($query) => $query->where('orders.pharmacy_id', $pharmacyId))
            ->when($invoiced !== [], fn ($query) => $query->whereNotIn('orders.pharmacy_id', $invoiced));

        $ids = $waiting(DB::table('orders')->whereIn('orders.statuse_id', BillingPreview::BILLED_STATUSES)->whereBetween('orders.finish', $between)
            ->where(fn ($query) => $query->whereNull('orders.tariff')->orWhere('orders.tariff', 0)))->pluck('orders.id')->all();
        if (Schema::hasTable('order_attempts')) {
            $ids = array_merge($ids, $waiting(DB::table('order_attempts')->join('orders', 'orders.id', '=', 'order_attempts.order_id')
                ->whereBetween('order_attempts.created_at', $between)->whereNull('order_attempts.charge'))->pluck('orders.id')->all());
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }

        $pricing = app(CalculateOrderTariff::class);
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (DB::table('orders')->whereIn('id', $chunk)->orderBy('id')->get() as $order) {
                try {
                    // Writes the charge of each attempt that has none; null when the order cannot be priced yet.
                    $price = $pricing->orNull($order);
                    if ($price !== null && empty($order->tariff) && in_array((int) $order->statuse_id, BillingPreview::BILLED_STATUSES, true)) {
                        DB::table('orders')->where('id', $order->id)->update(['tariff' => $price]);
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        }
    }

    /**
     * Writes one pharmacy's invoice for the week from what the preview worked out for it.
     *
     * The draft may be a moment old: whether the invoice is there already is looked up again, and
     * the database refuses a second invoice for the week and a line that is on an invoice already.
     * When it refuses, nothing of this invoice is kept.
     *
     * @param  array<string, mixed>  $draft  one result of BillingPreview::forWeek()
     * @return array{outcome: string, invoice_id: ?int, pharmacy: array{id: int, name: string, copay_bill: bool, balance: float}, lines: int, total: float, unpriced: int} lines and total are what was billed; for an invoice that was there already, lines counts what of the week is not on it
     */
    public static function write(array $draft, DateTimeInterface $from, DateTimeInterface $to, ?int $by = null): array
    {
        $pharmacy = $draft['pharmacy'];
        $lines = array_values(array_filter($draft['lines'], fn (array $line): bool => $line['charge'] !== null));
        $result = ['outcome' => self::NOTHING, 'invoice_id' => null, 'pharmacy' => $pharmacy, 'lines' => count($lines), 'total' => $draft['total'], 'unpriced' => count($draft['unpriced'])];
        $made = fn (): ?int => ($id = DB::table('billing_invoices')->where('pharmacy_id', $pharmacy['id'])->where('week_from', $from->format('Y-m-d'))->value('id')) === null ? null : (int) $id;

        $existing = $made();
        if ($existing !== null) {
            return ['outcome' => self::EXISTS, 'invoice_id' => $existing] + $result;
        }
        if ($lines === []) {
            return $result;
        }

        try {
            $id = DB::transaction(function () use ($draft, $pharmacy, $lines, $from, $to, $by): int {
                $id = (int) DB::table('billing_invoices')->insertGetId([
                    'pharmacy_id' => $pharmacy['id'], 'week_from' => $from->format('Y-m-d'), 'week_to' => $to->format('Y-m-d'), 'line_count' => count($lines),
                    'charges' => $draft['charges'], 'copay_credit' => $draft['copay_credit'], 'total' => $draft['total'], 'status' => 'open', 'created_by' => $by, 'created_at' => now(),
                ]);
                $rows = [];
                foreach ($lines as $line) {
                    $rows[] = ['billing_invoice_id' => $id, 'pharmacy_id' => $pharmacy['id'], 'order_id' => $line['order_id'], 'attempt_id' => $line['attempt_id'], 'kind' => $line['kind'], 'number' => $line['number'],
                        'outcome' => $line['outcome'], 'service' => $line['service'] === '' ? null : mb_substr($line['service'], 0, 50), 'happened_at' => $line['at'], 'amount' => $line['charge'], 'billed_key' => $line['key']];
                }
                foreach ($draft['credits'] as $credit) {
                    $rows[] = ['billing_invoice_id' => $id, 'pharmacy_id' => $pharmacy['id'], 'order_id' => $credit['order_id'], 'attempt_id' => null, 'kind' => 'copay', 'number' => null,
                        'outcome' => null, 'service' => null, 'happened_at' => $credit['at'], 'amount' => -1 * $credit['amount'], 'billed_key' => $credit['key']];
                }
                DB::table('billing_invoice_lines')->insert($rows);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            // Another run made this invoice in this very moment, or something of it is on another invoice. Nothing of this one was kept.
            $existing = $made();

            return ['outcome' => $existing === null ? self::CONFLICT : self::EXISTS, 'invoice_id' => $existing] + $result;
        }

        return ['outcome' => self::MADE, 'invoice_id' => $id] + $result;
    }
}
