<?php

namespace App\Billing;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * What a pharmacy's billing page shows of its weekly invoices. It only reads.
 */
final class WeeklyBilling
{
    /** How an invoice's status reads on the page. */
    public const array STATUS = ['open' => 'Waiting for payment', 'processing' => 'Payment processing', 'paid' => 'Paid'];

    /**
     * @return array{
     *     invoices: list<object>, outstanding: float, unbilled: float, next_invoice_at: DateTimeImmutable,
     *     due_at: ?DateTimeImmutable, restrict_at: ?DateTimeImmutable, autopay: bool, autopay_since: ?string,
     *     card: ?string, payments: list<object>, automatic: bool, autopay_running: bool,
     *     restriction: array<string, mixed>, now: DateTimeImmutable
     * }
     *     invoices: the last year's, newest first, each with due_at (when it is to be paid by);
     *     outstanding: what is not paid yet; unbilled: what was delivered and is not on an invoice yet;
     *     due_at and restrict_at: of the oldest unpaid invoice, null when nothing is owed;
     *     card: the last four digits of the saved card, null without one; payments: the last twenty attempts;
     *     automatic: whether invoices are made by the schedule on this server (next_invoice_at holds only then);
     *     autopay_running: whether the schedule pays the invoices of pharmacies on AutoPay on this server;
     *     restriction: Restrictions::state() for the pharmacy; now: the moment the page was worked out for
     */
    public static function page(int $pharmacyId): array
    {
        $now = DateTimeImmutable::createFromInterface(now())->setTimezone(new DateTimeZone(BillingCalendar::TIMEZONE));
        $invoices = DB::table('billing_invoices')->where('pharmacy_id', $pharmacyId)->orderByDesc('week_from')->limit(52)->get()->all();
        foreach ($invoices as $invoice) {
            $invoice->due_at = BillingCalendar::schedule(self::day($invoice->week_from))['charge_at'];
        }
        $unpaid = DB::table('billing_invoices')->where('pharmacy_id', $pharmacyId)->whereIn('status', ['open', 'processing'])->orderBy('week_from')->get()->all();

        // Delivered and not on an invoice yet: the week that is running, and the one before it until its invoice is made.
        $running = BillingCalendar::weekOf($now);
        $closed = BillingCalendar::lastClosedWeek($now);
        $closedInvoiced = DB::table('billing_invoices')->where('pharmacy_id', $pharmacyId)->where('week_from', $closed['from']->format('Y-m-d'))->exists();
        // (A line of an invoiced week that got its price too late for the invoice also counts: it is not on any invoice.)
        $waiting = self::draftTotal($closed, $pharmacyId);
        $unbilled = self::draftTotal($running, $pharmacyId) + $waiting;
        $closedWaits = ! $closedInvoiced && $waiting > 0;

        $card = AutoPay::card($pharmacyId);
        $account = DB::table('billing_accounts')->where('pharmacy_id', $pharmacyId)->first();
        $oldest = $unpaid[0] ?? null;
        $schedule = $oldest === null ? null : BillingCalendar::schedule(self::day($oldest->week_from));

        return [
            'invoices' => $invoices,
            'outstanding' => round((float) array_sum(array_map(fn (object $invoice): float => (float) $invoice->total, $unpaid)), 2),
            'unbilled' => round($unbilled, 2),
            'next_invoice_at' => BillingCalendar::schedule($closedWaits ? $closed['from'] : $running['from'])['invoice_at'],
            'due_at' => $schedule['charge_at'] ?? null,
            'restrict_at' => $schedule['restrict_at'] ?? null,
            'autopay' => $account !== null && (bool) $account->autopay,
            'autopay_since' => $account !== null && (bool) $account->autopay && $account->autopay_since !== null ? (string) $account->autopay_since : null,
            'card' => $card === null ? null : substr((string) $card->card, -4),
            'payments' => DB::table('billing_payments')->where('pharmacy_id', $pharmacyId)->orderByDesc('id')->limit(20)->get()->all(),
            'automatic' => IssueWeekInvoices::automatic(),
            'restriction' => Restrictions::state($pharmacyId, $now),
            'now' => $now,
            'autopay_running' => (bool) config('billing.autopay'),
        ];
    }

    /**
     * One invoice of the pharmacy with what is on it and how it was paid, or null when it is not this pharmacy's.
     *
     * @return array{invoice: object, lines: list<object>, credits: list<object>, payments: list<object>, due_at: DateTimeImmutable, restrict_at: DateTimeImmutable}|null
     */
    public static function invoice(int $pharmacyId, int $invoiceId): ?array
    {
        $invoice = DB::table('billing_invoices')->where('id', $invoiceId)->where('pharmacy_id', $pharmacyId)->first();
        if ($invoice === null) {
            return null;
        }
        $lines = DB::table('billing_invoice_lines')->where('billing_invoice_id', $invoiceId)->orderBy('happened_at')->orderBy('id')->get()->all();
        $schedule = BillingCalendar::schedule(self::day($invoice->week_from));

        return [
            'invoice' => $invoice,
            'lines' => array_values(array_filter($lines, fn (object $line): bool => $line->kind !== 'copay')),
            'credits' => array_values(array_filter($lines, fn (object $line): bool => $line->kind === 'copay')),
            'payments' => DB::table('billing_payments')->where('billing_invoice_id', $invoiceId)->orderBy('id')->get()->all(),
            'due_at' => $schedule['charge_at'],
            'restrict_at' => $schedule['restrict_at'],
        ];
    }

    /** @param  array{from: DateTimeImmutable, to: DateTimeImmutable}  $week */
    private static function draftTotal(array $week, int $pharmacyId): float
    {
        return (float) (BillingPreview::forWeek($week['from'], $week['to'], $pharmacyId)[0]['total'] ?? 0);
    }

    private static function day(mixed $date): DateTimeImmutable
    {
        return new DateTimeImmutable(substr((string) $date, 0, 10).' 00:00:00', new DateTimeZone(BillingCalendar::TIMEZONE));
    }
}
