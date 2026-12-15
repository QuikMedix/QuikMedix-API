<?php

namespace Tests\Feature\Billing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * `quikmedix:billing-preview`: the invoices a billing week would make under the weekly billing
 * rules, read from the database and printed. It makes, charges and changes nothing.
 */
class BillingPreviewTest extends TestCase
{
    use InsertsRows;

    private const TABLES = ['orders', 'order_attempts', 'invoices', 'invoice_exclusion', 'pharmacys', 'pharmacy_payments'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        // A Tuesday: the week that just ended is Monday, December 7 to Sunday, December 13.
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
        $this->order(5, 1, '2026-12-09 10:00:00', ['delivery_time_id' => 3, 'tariff' => 31, 'copay' => 12.29, 'statuse_copay' => 3]);
        $this->attempt(5, 1, 'unavailable', '2026-12-07 14:00:00', 25);
        $this->attempt(5, 2, 'delivered', '2026-12-09 10:00:00', 6);
        // The last second of the week is inside it; the first second of the next one is not.
        // (Its co-pay was paid at the pharmacy: QuikMedix did not collect it, so it is not credited.)
        $this->order(6, 1, '2026-12-13 23:59:59', ['tariff' => 8, 'copay' => 3, 'statuse_copay' => 6]);
        $this->attempt(6, 1, 'delivered', '2026-12-13 23:59:59', 8);
        $this->order(7, 1, '2026-12-14 00:00:00', ['tariff' => 8]);
        $this->attempt(7, 1, 'delivered', '2026-12-14 00:00:00', 8);
        // First tried the week before; the attempt of this week has no price written on it yet.
        $this->order(8, 1, '2026-12-08 16:00:00', ['tariff' => 8]);
        $this->attempt(8, 1, 'unavailable', '2026-12-05 16:00:00', 8);
        $this->attempt(8, 2, 'delivered', '2026-12-08 16:00:00', null);
        // From before attempts were written down: billed whole, on the day it finished.
        $this->order(9, 1, '2026-12-10 09:00:00', ['tariff' => 9.5]);
        // The same without a price: on the invoice at nothing, pointed out, and its collected co-pay is not credited.
        $this->order(13, 1, '2026-12-10 09:30:00', ['copay' => 2, 'statuse_copay' => 4]);
        // Cancelled: never billed.
        $this->order(14, 1, '2026-12-10 10:00:00', ['statuse_id' => 5, 'tariff' => 7]);
        // Marked as paid.
        $this->order(10, 1, '2026-12-11 09:00:00', ['tariff' => 8, 'invoice_payed' => '1']);
        $this->attempt(10, 1, 'delivered', '2026-12-11 09:00:00', 8);
        // On an invoice made the old way, with its co-pay.
        $this->order(11, 1, '2026-12-12 09:00:00', ['tariff' => 8, 'copay' => 4, 'statuse_copay' => 4]);
        $this->attempt(11, 1, 'delivered', '2026-12-12 09:00:00', 8);
        $this->row('invoices', ['id' => 3, 'pharmacy_id' => 1, 'amount' => 8, 'corrections' => 0, 'copay' => 4, 'payed' => '0', 'date_from' => '2026-12-12', 'date_to' => '2026-12-12']);
        // Still at the hub after a first try: nothing finished, and it is billed for the try.
        $this->order(12, 1, null, ['statuse_id' => 7]);
        $this->attempt(12, 1, 'unavailable', '2026-12-10 18:00:00', 8);

        // A pharmacy that keeps its co-pays apart.
        $this->order(20, 2, '2026-12-08 12:00:00', ['tariff' => 9, 'copay' => 5, 'statuse_copay' => 4]);
        $this->attempt(20, 1, 'delivered', '2026-12-08 12:00:00', 9);
    }

    /** @param  array<string, mixed>  $more */
    private function order(int $id, int $pharmacy, ?string $finish, array $more = []): void
    {
        $this->row('orders', $more + ['id' => $id, 'pharmacy_id' => $pharmacy, 'user_id' => 2, 'driver_id' => 1, 'statuse_id' => 4, 'delivery_method_id' => 1, 'delivery_time_id' => 1,
            'finish' => $finish, 'tariff' => null, 'copay' => 0, 'statuse_copay' => 1, 'invoice_payed' => '0']);
    }

    private function attempt(int $order, int $number, string $outcome, string $at, ?float $charge): void
    {
        DB::table('order_attempts')->insert(['order_id' => $order, 'number' => $number, 'outcome' => $outcome, 'driver_id' => 1, 'charge' => $charge, 'created_at' => $at]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string}
     */
    private function preview(array $options = []): array
    {
        $code = Artisan::call('quikmedix:billing-preview', $options);

        return [$code, Artisan::output()];
    }

    private function everything(): string
    {
        return (string) json_encode(array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), self::TABLES));
    }

    public function test_the_week_that_just_ended_is_previewed_by_attempt_date_and_nothing_is_changed(): void
    {
        $before = $this->everything();

        [$code, $printed] = $this->preview();

        $this->assertSame(0, $code, $printed);
        foreach ([
            'Billing preview for Monday, December 7 to Sunday, December 13, 2026 (New York time). Nothing is written, charged or sent.',
            '  Invoices would be made: Monday, December 14, 2026 at 8:00 AM.',
            '  Cards on AutoPay would be charged: Tuesday, December 15, 2026 at 10:00 AM.',
            '  Accounts still unpaid would be restricted: Thursday, December 17, 2026 at 10:00 AM.',
            'Corner Pharmacy (#1)',
            '  7 lines on 6 orders: $56.50',
            '  Co-pays collected for the pharmacy (1): -$12.29',
            '  Invoice total: $44.21',
            '  Prepaid balance used first: -$10.00',
            '  To pay: $34.21',
            '  Left out, already billed: 2 lines, $16.00.',
            '  Not priced yet (counted as $0.00): order #8 2nd attempt (delivered), order #13.',
            'Zeta Drugs (#2)',
            '  1 line on 1 order: $9.00',
            '  Invoice total: $9.00',
            '  To pay: $9.00',
            '2 pharmacies: invoices $53.21, to pay after prepaid balances $43.21.',
        ] as $line) {
            $this->assertStringContainsString($line."\n", $printed);
        }
        // Nothing of the next week, of a pharmacy with nothing in the week, and no line by line without --details.
        foreach (['Quiet Pharmacy', 'order #7', 'order #5', 'is not over yet', 'banks are closed'] as $absent) {
            $this->assertStringNotContainsString($absent, $printed);
        }
        // Zeta Drugs keeps its co-pays apart and has no prepaid balance.
        $zeta = substr($printed, (int) strpos($printed, 'Zeta Drugs'));
        $this->assertStringNotContainsString('Co-pays collected', $zeta);
        $this->assertStringNotContainsString('Prepaid balance', $zeta);

        $this->assertSame($before, $this->everything());
    }

    public function test_details_list_every_line_with_its_date_and_what_was_left_out_and_why(): void
    {
        [$code, $printed] = $this->preview(['--details' => true, '--pharmacy' => '1']);

        $this->assertSame(0, $code, $printed);
        $lines = [
            '    2026-12-07  order #5 1st attempt (customer unavailable)  ASAP  $25.00',
            '    2026-12-08  order #8 2nd attempt (delivered)  Next day  not priced yet',
            '    2026-12-09  order #5 2nd attempt (delivered)  ASAP  $6.00',
            '    2026-12-10  order #9  Next day  $9.50',
            '    2026-12-10  order #13  Next day  not priced yet',
            '    2026-12-10  order #12 1st attempt (customer unavailable)  Next day  $8.00',
            '    2026-12-13  order #6 1st attempt (delivered)  Next day  $8.00',
            '    2026-12-09  order #5  co-pay collected  -$12.29',
            '    left out: 2026-12-11  order #10 1st attempt (delivered)  Next day  $8.00  paid on an earlier invoice',
            '    left out: 2026-12-12  order #11 1st attempt (delivered)  Next day  $8.00  on invoice #3 (not paid yet)',
        ];
        $at = -1;
        foreach ($lines as $line) {
            $found = strpos($printed, $line."\n");
            $this->assertNotFalse($found, $line."\n\n".$printed);
            // In the order things happened, then the co-pays, then what was left out.
            $this->assertGreaterThan($at, $found, $line);
            $at = $found;
        }
        $this->assertStringNotContainsString('Zeta Drugs', $printed);
        foreach (['order #11  co-pay', 'order #13  co-pay', 'order #6  co-pay', 'order #14'] as $absent) {
            $this->assertStringNotContainsString($absent, $printed);
        }
        $this->assertStringContainsString("1 pharmacy: invoices $44.21, to pay after prepaid balances $34.21.\n", $printed);
    }

    public function test_one_pharmacy_another_week_and_a_week_with_a_bank_holiday(): void
    {
        [$code, $printed] = $this->preview(['--pharmacy' => '2']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString("1 pharmacy: invoices $9.00, to pay after prepaid balances $9.00.\n", $printed);
        $this->assertStringNotContainsString('Corner Pharmacy', $printed);

        $this->assertStringContainsString("Nothing to bill in this week for pharmacy #3.\n", $this->preview(['--pharmacy' => '3'])[1]);

        // Any day inside a week names it. The week of December 14 is still running on the 15th.
        [$code, $printed] = $this->preview(['--week' => '2026-12-16']);
        $this->assertSame(0, $code);
        foreach (['Billing preview for Monday, December 14 to Sunday, December 20, 2026', 'This week is not over yet: more attempts may still be added to it.', '  Invoices would be made: Monday, December 21, 2026 at 8:00 AM.', '  1 line on 1 order: $8.00', "1 pharmacy: invoices $8.00, to pay after prepaid balances $0.00.\n"] as $line) {
            $this->assertStringContainsString($line, $printed);
        }

        // The Monday after the week is Martin Luther King Jr. Day.
        [$code, $printed] = $this->preview(['--week' => '2027-01-13']);
        $this->assertSame(0, $code);
        foreach (['Billing preview for Monday, January 11 to Sunday, January 17, 2027', '  Invoices would be made: Tuesday, January 19, 2027 at 8:00 AM.', '  Cards on AutoPay would be charged: Wednesday, January 20, 2027 at 10:00 AM.',
            '  Accounts still unpaid would be restricted: Friday, January 22, 2027 at 10:00 AM.', '  Monday, January 18, 2027 is Martin Luther King Jr. Day: the banks are closed', "Nothing to bill in this week.\n"] as $line) {
            $this->assertStringContainsString($line, $printed);
        }
    }

    public function test_a_week_or_a_pharmacy_that_cannot_be_read_is_refused(): void
    {
        foreach (['nonsense', '2026-13-45', '12/07/2026', ''] as $week) {
            [$code, $printed] = $this->preview(['--week' => $week]);
            $this->assertSame(1, $code, $week);
            $this->assertStringContainsString('--week takes a date like 2026-12-07.', $printed);
            $this->assertStringNotContainsString('Billing preview for', $printed);
        }
        [$code, $printed] = $this->preview(['--pharmacy' => 'corner']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--pharmacy takes the number of a pharmacy.', $printed);
    }
}
