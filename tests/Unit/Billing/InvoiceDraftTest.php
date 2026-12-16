<?php

namespace Tests\Unit\Billing;

use App\Billing\BillingPreview;
use App\Billing\InvoiceDraft;
use PHPUnit\Framework\TestCase;

/**
 * What a week's invoice comes to: the attempts inside the week, less what is already billed,
 * less the co-pays collected for the pharmacy, with the prepaid balance used first.
 */
class InvoiceDraftTest extends TestCase
{
    private const PHARMACY = ['id' => 1, 'name' => 'Corner Pharmacy', 'copay_bill' => true, 'balance' => 0.0];

    /** @return array<string, mixed> */
    private function attempt(int $order, int $number, ?float $charge, ?string $covered = null, string $at = '2026-12-08 11:00:00'): array
    {
        return ['order_id' => $order, 'kind' => 'attempt', 'number' => $number, 'outcome' => $number === 1 ? 'unavailable' : 'delivered', 'at' => $at, 'service' => 'Next day', 'charge' => $charge, 'covered' => $covered];
    }

    /** @param  array<string, mixed>  $draft */
    private function sums(array $draft): array
    {
        return [$draft['charges'], $draft['copay_credit'], $draft['total'], $draft['balance_applied'], $draft['due']];
    }

    public function test_an_invoice_is_the_sum_of_the_attempts_inside_the_week(): void
    {
        // A Manhattan ASAP order tried three times, and a Brooklyn next-day order delivered at once.
        $draft = InvoiceDraft::build(self::PHARMACY, [$this->attempt(5, 1, 25.00), $this->attempt(5, 2, 6.00), $this->attempt(5, 3, 6.00), $this->attempt(6, 1, 8.00)], []);

        $this->assertSame([45.0, 0.0, 45.0, 0.0, 45.0], $this->sums($draft));
        $this->assertSame([4, 2], [$draft['attempts'], $draft['orders']]);
        $this->assertSame([], $draft['already_billed']);
        $this->assertSame([], $draft['unpriced']);

        // Cents are counted, not fractions of them.
        $draft = InvoiceDraft::build(self::PHARMACY, [$this->attempt(1, 1, 0.10), $this->attempt(2, 1, 0.20), $this->attempt(3, 1, 8.50), $this->attempt(4, 1, 8.50), $this->attempt(5, 1, 8.50)], []);
        $this->assertSame(25.80, $draft['charges']);
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 0.0], $this->sums(InvoiceDraft::build(self::PHARMACY, [], [])));
    }

    public function test_what_is_already_billed_is_left_out_and_listed_with_the_reason(): void
    {
        $draft = InvoiceDraft::build(self::PHARMACY, [$this->attempt(5, 1, 25.00, 'on invoice #3 (not paid yet)'), $this->attempt(5, 2, 6.00), $this->attempt(6, 1, 8.00, 'paid on an earlier invoice')],
            [['order_id' => 6, 'amount' => 5.00, 'at' => '2026-12-08 11:00:00', 'covered' => 'paid on an earlier invoice'], ['order_id' => 5, 'amount' => 2.50, 'at' => '2026-12-09 11:00:00', 'covered' => null]]);

        $this->assertSame([6.0, 2.5, 3.5, 0.0, 3.5], $this->sums($draft));
        $this->assertSame([1, 1], [$draft['attempts'], $draft['orders']]);
        $this->assertSame([[5, 'on invoice #3 (not paid yet)'], [6, 'paid on an earlier invoice']], array_map(fn (array $line): array => [$line['order_id'], $line['covered']], $draft['already_billed']));
        $this->assertSame(33.0, $draft['already_billed_charges']);
        // The co-pay of an order that is already billed was credited with it.
        $this->assertSame([5], array_column($draft['credits'], 'order_id'));
    }

    public function test_collected_copays_come_off_the_invoice_which_never_goes_below_zero(): void
    {
        $copays = [['order_id' => 5, 'amount' => 12.29, 'at' => '2026-12-08 11:00:00', 'covered' => null], ['order_id' => 6, 'amount' => 0.0, 'at' => '2026-12-08 12:00:00', 'covered' => null]];

        $this->assertSame([33.0, 12.29, 20.71, 0.0, 20.71], $this->sums($draft = InvoiceDraft::build(self::PHARMACY, [$this->attempt(5, 1, 25.00), $this->attempt(6, 1, 8.00)], $copays)));
        $this->assertCount(1, $draft['credits']);
        // More collected than charged: nothing to pay, and nothing owed to the pharmacy by this invoice.
        $this->assertSame([8.0, 12.29, 0.0, 0.0, 0.0], $this->sums(InvoiceDraft::build(self::PHARMACY, [$this->attempt(6, 1, 8.00)], $copays)));
        // A pharmacy that keeps its co-pays apart is not credited.
        $draft = InvoiceDraft::build(['copay_bill' => false] + self::PHARMACY, [$this->attempt(5, 1, 25.00)], $copays);
        $this->assertSame([25.0, 0.0, 25.0, 0.0, 25.0], $this->sums($draft));
        $this->assertSame([], $draft['credits']);
    }

    public function test_the_prepaid_balance_is_used_first_and_only_what_is_left_is_to_pay(): void
    {
        $lines = [$this->attempt(5, 1, 25.00), $this->attempt(6, 1, 8.00)];

        $this->assertSame([33.0, 0.0, 33.0, 10.0, 23.0], $this->sums(InvoiceDraft::build(['balance' => 10.0] + self::PHARMACY, $lines, [])));
        // It covers the whole invoice: nothing to charge, and the rest of the balance is not touched.
        $this->assertSame([33.0, 0.0, 33.0, 33.0, 0.0], $this->sums(InvoiceDraft::build(['balance' => 33.0] + self::PHARMACY, $lines, [])));
        $this->assertSame([33.0, 0.0, 33.0, 33.0, 0.0], $this->sums(InvoiceDraft::build(['balance' => 500.0] + self::PHARMACY, $lines, [])));
        // A balance below zero is a debt, not money to use.
        $this->assertSame([33.0, 0.0, 33.0, 0.0, 33.0], $this->sums(InvoiceDraft::build(['balance' => -40.0] + self::PHARMACY, $lines, [])));
        // After the co-pays.
        $this->assertSame([33.0, 12.29, 20.71, 20.0, 0.71], $this->sums(InvoiceDraft::build(['balance' => 20.0] + self::PHARMACY, $lines, [['order_id' => 5, 'amount' => 12.29, 'at' => '2026-12-08 11:00:00', 'covered' => null]])));
    }

    public function test_an_attempt_without_a_price_yet_is_on_the_invoice_at_nothing_and_pointed_out(): void
    {
        $draft = InvoiceDraft::build(self::PHARMACY, [$this->attempt(5, 1, 25.00), $this->attempt(5, 2, null), $this->attempt(7, 1, null, 'paid on an earlier invoice')], []);

        $this->assertSame([25.0, 0.0, 25.0, 0.0, 25.0], $this->sums($draft));
        $this->assertSame(2, $draft['attempts']);
        $this->assertSame([[5, 2]], array_map(fn (array $line): array => [$line['order_id'], $line['number']], $draft['unpriced']));
    }

    public function test_rows_of_a_week_become_one_draft_for_each_pharmacy_and_only_a_weekly_invoice_leaves_something_out(): void
    {
        $pharmacies = [['id' => 2, 'name' => 'Zeta Drugs', 'copay_bill' => '0', 'balance' => 0], ['id' => 1, 'name' => 'corner Pharmacy', 'copay_bill' => '1', 'balance' => '5.5']];
        $attempt = fn (int $order, int $number, string $at, ?string $finish, ?float $charge = 8.0, int $pharmacy = 1, int $status = 4): array => ['order_id' => $order, 'number' => $number, 'outcome' => 'delivered',
            'attempted_at' => $at, 'charge' => $charge, 'pharmacy_id' => $pharmacy, 'statuse_id' => $status, 'finish' => $finish, 'service' => 'Next day'];
        $attempts = [
            $attempt(12, 1, '2026-12-09 10:00:00', '2026-12-09 10:00:00'),
            $attempt(11, 2, '2026-12-08 15:00:00', '2026-12-08 15:00:00', 6.0),
            $attempt(13, 1, '2026-12-07 09:00:00', '2026-12-07 09:00:00'),
            // A mark from the invoices there used to be (orders.invoice_payed) leaves nothing out: weekly invoices are the only ones.
            $attempt(15, 1, '2026-12-10 10:00:00', '2026-12-10 10:00:00') + ['invoice_payed' => '1'],
            // Tried and not finished.
            $attempt(16, 1, '2026-12-07 11:00:00', null, 25.0, 1, 7),
            // Another pharmacy's order on the same day.
            $attempt(21, 1, '2026-12-07 12:00:00', '2026-12-07 12:00:00', 9.0, 2),
            // Cancelled after an attempt: the attempt was made, so it is billed.
            $attempt(17, 1, '2026-12-07 13:00:00', '2026-12-07 13:00:00', 8.0, 1, 5),
        ];
        $orders = [
            ['order_id' => 31, 'pharmacy_id' => 1, 'statuse_id' => 4, 'finish' => '2026-12-11 09:00:00', 'tariff' => 12.0, 'service' => 'Same day'],
            ['order_id' => 32, 'pharmacy_id' => 1, 'statuse_id' => 4, 'finish' => '2026-12-11 10:00:00', 'tariff' => null, 'service' => null],
        ];
        $copays = [
            ['order_id' => 12, 'pharmacy_id' => 1, 'statuse_id' => 4, 'finish' => '2026-12-09 10:00:00', 'copay' => 3.0],
            ['order_id' => 13, 'pharmacy_id' => 1, 'statuse_id' => 4, 'finish' => '2026-12-07 09:00:00', 'copay' => 4.0],
            ['order_id' => 21, 'pharmacy_id' => 2, 'statuse_id' => 4, 'finish' => '2026-12-07 12:00:00', 'copay' => 7.0],
        ];

        $drafts = BillingPreview::assemble($pharmacies, $attempts, $orders, $copays);

        // By name, whatever the case.
        $this->assertSame(['corner Pharmacy', 'Zeta Drugs'], array_map(fn (array $draft): string => $draft['pharmacy']['name'], $drafts));
        [$corner, $zeta] = $drafts;

        // In the order things happened, and nothing left out.
        $this->assertSame([[13, 'attempt', 8.0], [16, 'attempt', 25.0], [17, 'attempt', 8.0], [11, 'attempt', 6.0], [12, 'attempt', 8.0], [15, 'attempt', 8.0], [31, 'order', 12.0], [32, 'order', null]],
            array_map(fn (array $line): array => [$line['order_id'], $line['kind'], $line['charge']], $corner['lines']));
        $this->assertSame([], $corner['already_billed']);
        $this->assertSame([32], array_column($corner['unpriced'], 'order_id'));
        $credited = array_column($corner['credits'], 'order_id');
        sort($credited);
        $this->assertSame([12, 13], $credited);
        $this->assertSame([75.0, 7.0, 68.0, 5.5, 62.5], $this->sums($corner));
        $this->assertSame('Same day', $corner['lines'][6]['service']);
        $this->assertSame('', $corner['lines'][7]['service']);

        $this->assertSame([[21, 9.0]], array_map(fn (array $line): array => [$line['order_id'], $line['charge']], $zeta['lines']));
        $this->assertSame([9.0, 0.0, 9.0, 0.0, 9.0], $this->sums($zeta));
        $this->assertSame([], $zeta['already_billed']);

        // What a weekly invoice holds already is left out by what the line bills: an attempt, a whole order, a co-pay.
        $issued = BillingPreview::assemble($pharmacies, [['attempt_id' => 77] + $attempt(12, 1, '2026-12-09 10:00:00', '2026-12-09 10:00:00'), ['attempt_id' => 78] + $attempt(11, 2, '2026-12-08 15:00:00', '2026-12-08 15:00:00', 6.0)],
            $orders, $copays, ['attempt:77' => 9, 'order:31' => 9, 'copay:12' => 9, 'attempt:11' => 9, 'order:12' => 9]);
        $this->assertSame([[12, 'on weekly invoice #9'], [31, 'on weekly invoice #9']], array_map(fn (array $line): array => [$line['order_id'], $line['covered']], $issued[0]['already_billed']));
        $this->assertSame([[11, 'attempt:78', 78], [32, 'order:32', null]], array_map(fn (array $line): array => [$line['order_id'], $line['key'], $line['attempt_id']], $issued[0]['lines']));
        $this->assertSame([[13, 'copay:13']], array_map(fn (array $credit): array => [$credit['order_id'], $credit['key']], $issued[0]['credits']));
    }
}
