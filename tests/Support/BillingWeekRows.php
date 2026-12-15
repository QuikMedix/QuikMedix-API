<?php

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The rows of one billing week, Monday, December 7 to Sunday, December 13, 2026, seen from the
 * Tuesday after it: two pharmacies with attempts, an order from before attempts were written
 * down, co-pays, and what older invoices already hold. Needs InsertsRows.
 */
trait BillingWeekRows
{
    private function billingWeekRows(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'America/New_York'));

        $this->row('users', ['id' => 1, 'email' => 'dee@example.test', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 2, 'email' => 'pat@example.test', 'role' => 'user', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('pharmacys', ['id' => 1, 'name' => 'Corner Pharmacy', 'isactive' => 1, 'isblocked' => 0, 'copay_bill' => '1', 'balance' => 10]);
        $this->row('pharmacys', ['id' => 2, 'name' => 'Zeta Drugs', 'isactive' => 1, 'isblocked' => 0, 'copay_bill' => '0', 'balance' => 0]);
        $this->row('pharmacys', ['id' => 3, 'name' => 'Quiet Pharmacy', 'isactive' => 1, 'isblocked' => 0, 'copay_bill' => '1', 'balance' => 0]);
        foreach ([4, 5, 7] as $status) {
            $this->row('statuses', ['id' => $status]);
        }
        $this->row('delivery_methods', ['id' => 1]);
        $this->row('delivery_times', ['id' => 1, 'name' => 'Next day']);
        $this->row('delivery_times', ['id' => 3, 'name' => 'ASAP']);

        // Tried on Monday, delivered on Wednesday; its co-pay was collected by card.
        $this->billedOrder(5, 1, '2026-12-09 10:00:00', ['delivery_time_id' => 3, 'tariff' => 31, 'copay' => 12.29, 'statuse_copay' => 3]);
        $this->attemptAt(5, 1, 'unavailable', '2026-12-07 14:00:00', 25);
        $this->attemptAt(5, 2, 'delivered', '2026-12-09 10:00:00', 6);
        // The last second of the week is inside it; the first second of the next one is not.
        // (Its co-pay was paid at the pharmacy: QuikMedix did not collect it, so it is not credited.)
        $this->billedOrder(6, 1, '2026-12-13 23:59:59', ['tariff' => 8, 'copay' => 3, 'statuse_copay' => 6]);
        $this->attemptAt(6, 1, 'delivered', '2026-12-13 23:59:59', 8);
        $this->billedOrder(7, 1, '2026-12-14 00:00:00', ['tariff' => 8]);
        $this->attemptAt(7, 1, 'delivered', '2026-12-14 00:00:00', 8);
        // First tried the week before; the attempt of this week has no price written on it yet.
        $this->billedOrder(8, 1, '2026-12-08 16:00:00', ['tariff' => 8]);
        $this->attemptAt(8, 1, 'unavailable', '2026-12-05 16:00:00', 8);
        $this->attemptAt(8, 2, 'delivered', '2026-12-08 16:00:00', null);
        // From before attempts were written down: billed whole, on the day it finished.
        $this->billedOrder(9, 1, '2026-12-10 09:00:00', ['tariff' => 9.5]);
        // The same without a price: pointed out, and its collected co-pay is not credited.
        $this->billedOrder(13, 1, '2026-12-10 09:30:00', ['copay' => 2, 'statuse_copay' => 4]);
        // Cancelled: never billed.
        $this->billedOrder(14, 1, '2026-12-10 10:00:00', ['statuse_id' => 5, 'tariff' => 7]);
        // Marked as paid.
        $this->billedOrder(10, 1, '2026-12-11 09:00:00', ['tariff' => 8, 'invoice_payed' => '1']);
        $this->attemptAt(10, 1, 'delivered', '2026-12-11 09:00:00', 8);
        // On an invoice made the old way, with its co-pay.
        $this->billedOrder(11, 1, '2026-12-12 09:00:00', ['tariff' => 8, 'copay' => 4, 'statuse_copay' => 4]);
        $this->attemptAt(11, 1, 'delivered', '2026-12-12 09:00:00', 8);
        $this->row('invoices', ['id' => 3, 'pharmacy_id' => 1, 'amount' => 8, 'corrections' => 0, 'copay' => 4, 'payed' => '0', 'date_from' => '2026-12-12', 'date_to' => '2026-12-12']);
        // Still at the hub after a first try: nothing finished, and it is billed for the try.
        $this->billedOrder(12, 1, null, ['statuse_id' => 7]);
        $this->attemptAt(12, 1, 'unavailable', '2026-12-10 18:00:00', 8);

        // A pharmacy that keeps its co-pays apart.
        $this->billedOrder(20, 2, '2026-12-08 12:00:00', ['tariff' => 9, 'copay' => 5, 'statuse_copay' => 4]);
        $this->attemptAt(20, 1, 'delivered', '2026-12-08 12:00:00', 9);
    }

    /** @param  array<string, mixed>  $more */
    private function billedOrder(int $id, int $pharmacy, ?string $finish, array $more = []): void
    {
        $this->row('orders', $more + ['id' => $id, 'pharmacy_id' => $pharmacy, 'user_id' => 2, 'driver_id' => 1, 'statuse_id' => 4, 'delivery_method_id' => 1, 'delivery_time_id' => 1,
            'finish' => $finish, 'tariff' => null, 'copay' => 0, 'statuse_copay' => 1, 'invoice_payed' => '0']);
    }

    private function attemptAt(int $order, int $number, string $outcome, string $at, ?float $charge): int
    {
        return (int) DB::table('order_attempts')->insertGetId(['order_id' => $order, 'number' => $number, 'outcome' => $outcome, 'driver_id' => 1, 'charge' => $charge, 'created_at' => $at]);
    }

    /** Every row of the tables billing reads, to see that nothing was changed. */
    private function billingRowsAsTheyAre(): string
    {
        return (string) json_encode(array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), ['orders', 'order_attempts', 'invoices', 'invoice_exclusion', 'pharmacys', 'pharmacy_payments']));
    }
}
