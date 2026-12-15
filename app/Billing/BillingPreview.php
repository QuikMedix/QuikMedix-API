<?php

namespace App\Billing;

use App\Support\CopayStatus;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The invoices a billing week would make under the weekly billing rules, for looking at before
 * anything is turned on. It only reads: no invoice is made, no balance is touched, nothing is charged.
 *
 * What is billed is what happened inside the week: each attempt at the door on the day it ended,
 * whenever its order was created. What an invoice made the old way already holds (an order that
 * finished inside that invoice's dates and was not taken off it, or an order marked as paid) is
 * shown apart as already billed.
 */
final class BillingPreview
{
    /** The statuses an order is billed in: delivered, customer unavailable, refused, returned. */
    public const array BILLED_STATUSES = [4, 8, 9, 10];

    /**
     * @param  int|null  $pharmacyId  only this pharmacy, or every pharmacy with something in the week
     * @return list<array<string, mixed>> one InvoiceDraft::build() result for each pharmacy, by name
     */
    public static function forWeek(DateTimeInterface $from, DateTimeInterface $to, ?int $pharmacyId = null): array
    {
        $between = [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')];
        $rows = fn ($query): array => $query->get()->map(fn (object $row): array => (array) $row)->all();

        $attempts = Schema::hasTable('order_attempts') ? $rows(DB::table('order_attempts')
            ->join('orders', 'orders.id', '=', 'order_attempts.order_id')
            ->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')
            ->whereBetween('order_attempts.created_at', $between)
            ->when($pharmacyId !== null, fn ($query) => $query->where('orders.pharmacy_id', $pharmacyId))
            ->orderBy('order_attempts.created_at')->orderBy('order_attempts.id')
            ->select(['order_attempts.id as attempt_id', 'order_attempts.order_id', 'order_attempts.number', 'order_attempts.outcome', 'order_attempts.created_at as attempted_at', 'order_attempts.charge',
                'orders.pharmacy_id', 'orders.statuse_id', 'orders.finish', 'orders.invoice_payed', 'delivery_times.name as service'])) : [];

        // Orders from before attempts were written down have none: they are billed whole, on the day they finished.
        $orders = $rows(DB::table('orders')
            ->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')
            ->whereIn('orders.statuse_id', self::BILLED_STATUSES)
            ->whereBetween('orders.finish', $between)
            ->when(Schema::hasTable('order_attempts'), fn ($query) => $query->whereNotExists(fn ($none) => $none->select(DB::raw(1))->from('order_attempts')->whereColumn('order_attempts.order_id', 'orders.id')))
            ->when($pharmacyId !== null, fn ($query) => $query->where('orders.pharmacy_id', $pharmacyId))
            ->orderBy('orders.finish')->orderBy('orders.id')
            ->select(['orders.id as order_id', 'orders.pharmacy_id', 'orders.statuse_id', 'orders.finish', 'orders.tariff', 'orders.invoice_payed', 'delivery_times.name as service']));

        $copays = $rows(DB::table('orders')
            ->whereIn('statuse_id', self::BILLED_STATUSES)
            ->whereBetween('finish', $between)
            ->whereIn('statuse_copay', CopayStatus::COLLECTED)
            ->where('copay', '>', 0)
            ->where('tariff', '>', 0)
            ->when($pharmacyId !== null, fn ($query) => $query->where('pharmacy_id', $pharmacyId))
            ->orderBy('finish')->orderBy('id')
            ->select(['id as order_id', 'pharmacy_id', 'statuse_id', 'finish', 'copay', 'invoice_payed']));

        $pharmacyIds = array_values(array_unique(array_map('intval', array_merge(array_column($attempts, 'pharmacy_id'), array_column($orders, 'pharmacy_id'), array_column($copays, 'pharmacy_id')))));
        if ($pharmacyIds === []) {
            return [];
        }
        $invoices = $rows(DB::table('invoices')->whereIn('pharmacy_id', $pharmacyIds)->orderBy('id')->select(['id', 'pharmacy_id', 'date_from', 'date_to', 'payed']));
        $exclusions = $invoices === [] ? [] : $rows(DB::table('invoice_exclusion')->whereIn('invoice_id', array_column($invoices, 'id'))->select(['invoice_id', 'order_id']));
        $pharmacies = $rows(DB::table('pharmacys')->whereIn('id', $pharmacyIds)->select(['id', 'name', 'copay_bill', 'balance']));

        return self::assemble($pharmacies, $attempts, $orders, $copays, $invoices, $exclusions, self::issued($attempts, $orders, $copays));
    }

    /**
     * Which of these rows are on a weekly invoice already (billing_invoice_lines), by what the line bills.
     *
     * @param  list<array<string, mixed>>  $attempts
     * @param  list<array<string, mixed>>  $orders
     * @param  list<array<string, mixed>>  $copays
     * @return array<string, int> billed key => weekly invoice id
     */
    private static function issued(array $attempts, array $orders, array $copays): array
    {
        if (! Schema::hasTable('billing_invoice_lines')) {
            return [];
        }
        $keys = array_merge(
            array_map(fn (array $row): string => 'attempt:'.$row['attempt_id'], $attempts),
            array_map(fn (array $row): string => 'order:'.$row['order_id'], $orders),
            array_map(fn (array $row): string => 'copay:'.$row['order_id'], $copays),
        );
        $issued = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            foreach (DB::table('billing_invoice_lines')->whereIn('billed_key', $chunk)->select(['billed_key', 'billing_invoice_id'])->get() as $line) {
                $issued[(string) $line->billed_key] = (int) $line->billing_invoice_id;
            }
        }

        return $issued;
    }

    /**
     * Puts the rows read for a week together into one draft for each pharmacy.
     *
     * @param  list<array<string, mixed>>  $pharmacies  id, name, copay_bill, balance
     * @param  list<array<string, mixed>>  $attempts  attempt_id, order_id, number, outcome, attempted_at, charge, pharmacy_id, statuse_id, finish, invoice_payed, service
     * @param  list<array<string, mixed>>  $orders  order_id, pharmacy_id, statuse_id, finish, tariff, invoice_payed, service: orders that have no attempts
     * @param  list<array<string, mixed>>  $copays  order_id, pharmacy_id, statuse_id, finish, copay, invoice_payed
     * @param  list<array<string, mixed>>  $invoices  id, pharmacy_id, date_from, date_to, payed: the invoices made the old way
     * @param  list<array<string, mixed>>  $exclusions  invoice_id, order_id: orders taken off an invoice
     * @param  array<string, int>  $issued  what is on a weekly invoice already: billed key ("attempt:12", "order:7", "copay:7") => its invoice
     * @return list<array<string, mixed>>
     */
    public static function assemble(array $pharmacies, array $attempts, array $orders, array $copays, array $invoices, array $exclusions, array $issued = []): array
    {
        $excluded = [];
        foreach ($exclusions as $exclusion) {
            $excluded[(int) $exclusion['invoice_id']][(int) $exclusion['order_id']] = true;
        }
        $covered = function (array $order, string $key) use ($invoices, $excluded, $issued): ?string {
            if (isset($issued[$key])) {
                return 'on weekly invoice #'.$issued[$key];
            }
            if ((string) ($order['invoice_payed'] ?? '0') === '1') {
                return 'paid on an earlier invoice';
            }
            $day = substr((string) ($order['finish'] ?? ''), 0, 10);
            if ($day === '' || ! in_array((int) $order['statuse_id'], self::BILLED_STATUSES, true)) {
                return null;
            }
            foreach ($invoices as $invoice) {
                if ((int) $invoice['pharmacy_id'] === (int) $order['pharmacy_id'] && substr((string) $invoice['date_from'], 0, 10) <= $day && $day <= substr((string) $invoice['date_to'], 0, 10)
                    && ! isset($excluded[(int) $invoice['id']][(int) $order['order_id']])) {
                    return 'on invoice #'.$invoice['id'].((string) $invoice['payed'] === '1' ? ' (paid)' : ' (not paid yet)');
                }
            }

            return null;
        };

        $charges = $credits = [];
        foreach ($attempts as $attempt) {
            $key = 'attempt:'.($attempt['attempt_id'] ?? '');
            $charges[(int) $attempt['pharmacy_id']][] = ['order_id' => (int) $attempt['order_id'], 'kind' => 'attempt', 'number' => (int) $attempt['number'], 'outcome' => (string) $attempt['outcome'],
                'at' => (string) $attempt['attempted_at'], 'service' => (string) ($attempt['service'] ?? ''), 'charge' => $attempt['charge'] === null ? null : (float) $attempt['charge'], 'covered' => $covered($attempt, $key),
                'attempt_id' => isset($attempt['attempt_id']) ? (int) $attempt['attempt_id'] : null, 'key' => $key];
        }
        foreach ($orders as $order) {
            $charges[(int) $order['pharmacy_id']][] = ['order_id' => (int) $order['order_id'], 'kind' => 'order', 'number' => null, 'outcome' => null,
                'at' => (string) $order['finish'], 'service' => (string) ($order['service'] ?? ''), 'charge' => empty($order['tariff']) ? null : (float) $order['tariff'], 'covered' => $covered($order, 'order:'.$order['order_id']),
                'attempt_id' => null, 'key' => 'order:'.$order['order_id']];
        }
        foreach ($copays as $copay) {
            $credits[(int) $copay['pharmacy_id']][] = ['order_id' => (int) $copay['order_id'], 'amount' => (float) $copay['copay'], 'at' => (string) $copay['finish'], 'covered' => $covered($copay, 'copay:'.$copay['order_id']),
                'key' => 'copay:'.$copay['order_id']];
        }

        $drafts = [];
        foreach ($pharmacies as $pharmacy) {
            $id = (int) $pharmacy['id'];
            $lines = $charges[$id] ?? [];
            usort($lines, fn (array $a, array $b): int => [$a['at'], $a['order_id'], (int) $a['number']] <=> [$b['at'], $b['order_id'], (int) $b['number']]);
            $drafts[] = InvoiceDraft::build(['id' => $id, 'name' => (string) $pharmacy['name'], 'copay_bill' => (string) $pharmacy['copay_bill'] === '1', 'balance' => (float) $pharmacy['balance']], $lines, $credits[$id] ?? []);
        }
        usort($drafts, fn (array $a, array $b): int => [strtolower($a['pharmacy']['name']), $a['pharmacy']['id']] <=> [strtolower($b['pharmacy']['name']), $b['pharmacy']['id']]);

        return $drafts;
    }
}
