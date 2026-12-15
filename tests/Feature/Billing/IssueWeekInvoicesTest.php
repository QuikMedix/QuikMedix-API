<?php

namespace Tests\Feature\Billing;

use App\Billing\BillingCalendar;
use App\Billing\BillingPreview;
use App\Billing\IssueWeekInvoices;
use App\Console\Tasks\CreateWeeklyInvoices;
use App\Console\Tasks\IssueWeeklyBillingInvoices;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWeekRows;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Weekly invoices as fixed records: made once for a pharmacy and a week from what the preview
 * shows, with their lines; nothing billed twice whatever runs twice; off unless switched on,
 * and then in the place of the older weekly job. Making one charges nothing and changes no balance.
 */
class IssueWeekInvoicesTest extends TestCase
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
    private function issue(array $options = []): array
    {
        $code = Artisan::call('quikmedix:billing-issue', $options);

        return [$code, Artisan::output()];
    }

    /** @return array{0: int, 1: int} invoices and lines */
    private function made(): array
    {
        return [DB::table('billing_invoices')->count(), DB::table('billing_invoice_lines')->count()];
    }

    private function attemptId(int $order, int $number): int
    {
        return (int) DB::table('order_attempts')->where('order_id', $order)->where('number', $number)->value('id');
    }

    public function test_nothing_is_made_while_weekly_invoices_are_switched_off(): void
    {
        $this->assertFalse(IssueWeekInvoices::enabled());

        [$code, $printed] = $this->issue(['--confirm' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Weekly invoices are switched off on this server (BILLING_WEEKLY_INVOICES)', $printed);
        $this->assertStringContainsString('Nothing was made.', $printed);
        (new IssueWeeklyBillingInvoices)();
        $this->assertSame([0, 0], $this->made());
    }

    public function test_without_confirm_it_says_what_it_would_make_and_writes_nothing(): void
    {
        config(['billing.weekly_invoices' => true]);

        [$code, $printed] = $this->issue();

        $this->assertSame(0, $code, $printed);
        foreach ([
            'Weekly invoices for Monday, December 7 to Sunday, December 13, 2026 (New York time).',
            '  Corner Pharmacy (#1): would be invoiced 5 lines, $44.21; 2 lines without a price are left unbilled.',
            '  Zeta Drugs (#2): would be invoiced 1 line, $9.00.',
            'Nothing was written. Run it again with --confirm to make these invoices; one that is there already is not made again.',
        ] as $line) {
            $this->assertStringContainsString($line."\n", $printed);
        }
        $this->assertSame([0, 0], $this->made());

        // A week that is still running, and what cannot be read, are refused whatever is confirmed.
        [$code, $printed] = $this->issue(['--week' => '2026-12-16', '--confirm' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('This week is not over yet. A week is invoiced after its Sunday.', $printed);
        foreach ([['--week' => 'nonsense'], ['--week' => ''], ['--pharmacy' => 'corner']] as $unreadable) {
            $this->assertSame(1, $this->issue($unreadable + ['--confirm' => true])[0]);
        }
        $this->assertSame([0, 0], $this->made());
    }

    public function test_a_week_that_has_not_ended_is_never_invoiced(): void
    {
        config(['billing.weekly_invoices' => true]);
        $running = BillingCalendar::weekOf(now());

        try {
            IssueWeekInvoices::handle($running['from'], $running['to']);
            $this->fail('The running week was invoiced.');
        } catch (\LogicException $exception) {
            $this->assertSame('A billing week is invoiced after it has ended.', $exception->getMessage());
        }
        $this->assertSame([0, 0], $this->made());
    }

    public function test_the_weeks_invoices_are_written_with_their_lines_and_nothing_else_is_changed(): void
    {
        config(['billing.weekly_invoices' => true]);
        $before = $this->billingRowsAsTheyAre();

        [$code, $printed] = $this->issue(['--confirm' => true]);

        $this->assertSame(0, $code, $printed);
        foreach ([
            '  Corner Pharmacy (#1): invoice #1 made, 5 lines, $44.21; 2 lines without a price are left unbilled.',
            '  Zeta Drugs (#2): invoice #2 made, 1 line, $9.00.',
            '2 invoices made. Nothing was charged or sent, and no balance was changed.',
        ] as $line) {
            $this->assertStringContainsString($line."\n", $printed);
        }

        $invoices = DB::table('billing_invoices')->orderBy('id')->get()->map(fn (object $invoice): array => [(int) $invoice->id, (int) $invoice->pharmacy_id, substr((string) $invoice->week_from, 0, 10), substr((string) $invoice->week_to, 0, 10),
            (int) $invoice->line_count, (float) $invoice->charges, (float) $invoice->copay_credit, (float) $invoice->total, $invoice->status, $invoice->created_by, (string) $invoice->created_at])->all();
        $this->assertSame([
            [1, 1, '2026-12-07', '2026-12-13', 5, 56.5, 12.29, 44.21, 'open', null, '2026-12-15 12:00:00'],
            [2, 2, '2026-12-07', '2026-12-13', 1, 9.0, 0.0, 9.0, 'open', null, '2026-12-15 12:00:00'],
        ], $invoices);

        // Each attempt inside the week with its own charge, the order from before attempts whole, and the collected co-pay as a credit.
        $lines = DB::table('billing_invoice_lines')->orderBy('id')->get()->map(fn (object $line): array => [(int) $line->billing_invoice_id, $line->kind, (int) $line->order_id, $line->number === null ? null : (int) $line->number,
            $line->outcome, $line->service, substr((string) $line->happened_at, 0, 10), (float) $line->amount, (int) $line->pharmacy_id, $line->billed_key, $line->attempt_id === null ? null : (int) $line->attempt_id])->all();
        $this->assertSame([
            [1, 'attempt', 5, 1, 'unavailable', 'ASAP', '2026-12-07', 25.0, 1, 'attempt:'.$this->attemptId(5, 1), $this->attemptId(5, 1)],
            [1, 'attempt', 5, 2, 'delivered', 'ASAP', '2026-12-09', 6.0, 1, 'attempt:'.$this->attemptId(5, 2), $this->attemptId(5, 2)],
            [1, 'order', 9, null, null, 'Next day', '2026-12-10', 9.5, 1, 'order:9', null],
            [1, 'attempt', 12, 1, 'unavailable', 'Next day', '2026-12-10', 8.0, 1, 'attempt:'.$this->attemptId(12, 1), $this->attemptId(12, 1)],
            [1, 'attempt', 6, 1, 'delivered', 'Next day', '2026-12-13', 8.0, 1, 'attempt:'.$this->attemptId(6, 1), $this->attemptId(6, 1)],
            [1, 'copay', 5, null, null, null, '2026-12-09', -12.29, 1, 'copay:5', null],
            [2, 'attempt', 20, 1, 'delivered', 'Next day', '2026-12-08', 9.0, 2, 'attempt:'.$this->attemptId(20, 1), $this->attemptId(20, 1)],
        ], $lines);

        // No balance, order, older invoice or payment was touched.
        $this->assertSame($before, $this->billingRowsAsTheyAre());

        // Asked by a member of staff, the invoice says who.
        DB::table('billing_invoice_lines')->delete();
        DB::table('billing_invoices')->delete();
        $week = BillingCalendar::lastClosedWeek(now());
        $results = IssueWeekInvoices::handle($week['from'], $week['to'], 2, 1);
        $this->assertSame([['made', 2, 1, 9.0, 0]], array_map(fn (array $result): array => [$result['outcome'], $result['pharmacy']['id'], $result['lines'], $result['total'], $result['unpriced']], $results));
        $this->assertSame([[2, 1]], DB::table('billing_invoices')->get()->map(fn (object $invoice): array => [(int) $invoice->pharmacy_id, (int) $invoice->created_by])->all());
    }

    public function test_a_pharmacy_with_nothing_priced_in_the_week_gets_no_invoice(): void
    {
        config(['billing.weekly_invoices' => true]);
        $this->billedOrder(70, 3, '2026-12-09 12:00:00');
        $this->attemptAt(70, 1, 'delivered', '2026-12-09 12:00:00', null);

        $this->assertStringContainsString("  Quiet Pharmacy (#3): nothing to bill; 1 line without a price is left unbilled.\n", $this->issue(['--pharmacy' => '3'])[1]);
        [$code, $printed] = $this->issue(['--confirm' => true, '--pharmacy' => '3']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString("  Quiet Pharmacy (#3): nothing to bill; 1 line without a price is left unbilled.\n", $printed);
        $this->assertStringContainsString("0 invoices made.", $printed);
        $this->assertSame([0, 0], $this->made());
    }

    public function test_running_it_again_makes_nothing_twice_and_a_made_invoice_is_not_changed(): void
    {
        config(['billing.weekly_invoices' => true]);
        $week = BillingCalendar::lastClosedWeek(now());
        // What a run worked out a moment before another run made the invoices.
        $stale = BillingPreview::forWeek($week['from'], $week['to'], 1)[0];
        $this->issue(['--confirm' => true]);
        $this->assertSame([2, 7], $this->made());
        $asMade = (string) json_encode([DB::table('billing_invoices')->orderBy('id')->get()->all(), DB::table('billing_invoice_lines')->orderBy('id')->get()->all()]);

        [$code, $printed] = $this->issue(['--confirm' => true]);
        $this->assertSame(0, $code);
        foreach ([
            '  Corner Pharmacy (#1): already invoiced for this week (invoice #1); 2 lines without a price are left unbilled.',
            '  Zeta Drugs (#2): already invoiced for this week (invoice #2).',
            '0 invoices made. Nothing was charged or sent, and no balance was changed.',
        ] as $line) {
            $this->assertStringContainsString($line."\n", $printed);
        }
        (new IssueWeeklyBillingInvoices)();

        // A price written after the invoice was made is reported; the invoice stays as it was made.
        DB::table('order_attempts')->where('id', $this->attemptId(8, 2))->update(['charge' => 6]);
        $this->assertStringContainsString("  Corner Pharmacy (#1): already invoiced for this week (invoice #1); 1 line of the week is not on it; 1 line without a price is left unbilled.\n", $this->issue(['--confirm' => true, '--pharmacy' => '1'])[1]);
        DB::table('order_attempts')->where('id', $this->attemptId(8, 2))->update(['charge' => null]);

        // The older run's draft, written now: the invoice is there.
        $this->assertSame(['exists', 1], array_values(array_slice(IssueWeekInvoices::write($stale, $week['from'], $week['to']), 0, 2)));
        // The same lines offered for another week: the database refuses them, and nothing of that invoice is kept.
        $other = BillingCalendar::weekOf(Carbon::parse('2026-11-30', 'America/New_York'));
        $this->assertSame(['conflict', null], array_values(array_slice(IssueWeekInvoices::write($stale, $other['from'], $other['to']), 0, 2)));

        $this->assertSame([2, 7], $this->made());
        $this->assertSame($asMade, (string) json_encode([DB::table('billing_invoices')->orderBy('id')->get()->all(), DB::table('billing_invoice_lines')->orderBy('id')->get()->all()]));

        // The preview leaves out what the weekly invoice holds, and credits its co-pay once.
        Artisan::call('quikmedix:billing-preview', ['--details' => true, '--pharmacy' => '1']);
        $printed = Artisan::output();
        foreach ([
            '  2 lines on 2 orders: $0.00',
            '  Left out, already billed: 7 lines, $72.50.',
            '    left out: 2026-12-07  order #5 1st attempt (customer unavailable)  ASAP  $25.00  on weekly invoice #1',
            '    left out: 2026-12-10  order #9  Next day  $9.50  on weekly invoice #1',
            '    left out: 2026-12-12  order #11 1st attempt (delivered)  Next day  $8.00  on invoice #3 (not paid yet)',
        ] as $line) {
            $this->assertStringContainsString($line."\n", $printed);
        }
        $this->assertStringNotContainsString('Co-pays collected', $printed);
    }

    public function test_the_database_itself_refuses_a_second_invoice_for_a_week_and_a_line_on_two_invoices(): void
    {
        $invoice = ['pharmacy_id' => 1, 'week_from' => '2026-12-07', 'week_to' => '2026-12-13', 'line_count' => 1, 'charges' => 8, 'copay_credit' => 0, 'total' => 8];
        $line = ['billing_invoice_id' => 1, 'pharmacy_id' => 1, 'order_id' => 6, 'attempt_id' => 3, 'kind' => 'attempt', 'happened_at' => '2026-12-13 10:00:00', 'amount' => 8, 'billed_key' => 'attempt:3'];
        DB::table('billing_invoices')->insert($invoice);
        DB::table('billing_invoice_lines')->insert($line);
        // Another pharmacy the same week, and the same pharmacy another week, are fine.
        DB::table('billing_invoices')->insert(['pharmacy_id' => 2] + $invoice);
        DB::table('billing_invoices')->insert(['week_from' => '2026-12-14', 'week_to' => '2026-12-20'] + $invoice);

        foreach ([['billing_invoices', $invoice], ['billing_invoice_lines', ['billing_invoice_id' => 2] + $line]] as [$table, $again]) {
            try {
                DB::table($table)->insert($again);
                $this->fail("$table took the same row twice.");
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([3, 1], $this->made());
    }

    public function test_the_schedule_makes_them_once_the_invoice_time_has_come_and_waits_out_a_bank_holiday(): void
    {
        config(['billing.weekly_invoices' => true]);
        $at = fn (string $moment) => $this->travelTo(Carbon::parse($moment, 'America/New_York'));

        // Monday, before and at eight in the morning.
        $at('2026-12-14 07:59:59');
        (new IssueWeeklyBillingInvoices)();
        $this->assertSame([0, 0], $this->made());
        $at('2026-12-14 08:00:00');
        (new IssueWeeklyBillingInvoices)();
        $this->assertSame([2, 7], $this->made());
        // Every hour after that finds them made.
        $at('2026-12-14 09:00:00');
        (new IssueWeeklyBillingInvoices)();
        $at('2026-12-16 13:00:00');
        (new IssueWeeklyBillingInvoices)();
        $this->assertSame([2, 7], $this->made());
        $this->assertSame([null, null], DB::table('billing_invoices')->orderBy('id')->pluck('created_by')->all());

        // The Monday after the week of January 11, 2027 is Martin Luther King Jr. Day: the invoices wait for Tuesday morning.
        $this->billedOrder(50, 2, '2027-01-12 10:00:00', ['tariff' => 9]);
        $this->attemptAt(50, 1, 'delivered', '2027-01-12 10:00:00', 9);
        $at('2027-01-18 09:00:00');
        (new IssueWeeklyBillingInvoices)();
        $at('2027-01-19 07:59:00');
        (new IssueWeeklyBillingInvoices)();
        $this->assertSame(0, DB::table('billing_invoices')->where('week_from', '2027-01-11')->count());
        $at('2027-01-19 08:00:00');
        (new IssueWeeklyBillingInvoices)();
        $this->assertSame([[2, 9.0]], DB::table('billing_invoices')->where('week_from', '2027-01-11')->get()->map(fn (object $invoice): array => [(int) $invoice->pharmacy_id, (float) $invoice->total])->all());
    }

    public function test_the_older_weekly_job_makes_no_invoices_while_this_is_switched_on_and_does_as_before_when_it_is_off(): void
    {
        // The older job reads the server's own clock: an order that finished yesterday by that clock.
        $this->billedOrder(60, 3, date('Y-m-d 10:00:00', strtotime('-1 day')), ['tariff' => 8]);
        $older = fn (): int => DB::table('invoices')->where('pharmacy_id', 3)->count();

        config(['billing.weekly_invoices' => true]);
        (new CreateWeeklyInvoices)();
        $this->assertSame(0, $older());

        config(['billing.weekly_invoices' => false]);
        (new CreateWeeklyInvoices)();
        $this->assertSame(1, $older());
        $this->assertSame([0, 0], $this->made());
    }
}
