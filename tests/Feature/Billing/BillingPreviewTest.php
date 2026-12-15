<?php

namespace Tests\Feature\Billing;

use Illuminate\Support\Facades\Artisan;
use Tests\Support\BillingWeekRows;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * `quikmedix:billing-preview`: the invoices a billing week would make under the weekly billing
 * rules, read from the database and printed. It makes, charges and changes nothing.
 */
class BillingPreviewTest extends TestCase
{
    use BillingWeekRows;
    use InsertsRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->billingWeekRows();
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

    public function test_the_week_that_just_ended_is_previewed_by_attempt_date_and_nothing_is_changed(): void
    {
        $before = $this->billingRowsAsTheyAre();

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

        $this->assertSame($before, $this->billingRowsAsTheyAre());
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
