<?php

namespace Tests\Feature\Billing;

use App\Billing\BillingCalendar;
use App\Billing\Income;
use App\Billing\IssueWeekInvoices;
use App\Billing\RecordPayment;
use App\Billing\Restrictions;
use App\Billing\Settings;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\BillingWeekRows;
use Tests\Support\FakesSquare;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * The Super Admin's billing page: the settings (which parts run by themselves, and the times of
 * the week), the preview of a week and making its invoices by hand, who owes what, and writing
 * down a payment that was made without Square. Super Admin only.
 */
class BillingAdminTest extends TestCase
{
    use BillingWeekRows;
    use FakesSquare;
    use InsertsRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::spy();
        $this->billingWeekRows();
        $this->row('offices', ['id' => 1]);
        foreach ([10 => ['superadmin', 0], 11 => ['medic', 1], 13 => ['admin', 0]] as $id => [$role, $pharmacy]) {
            $this->row('users', ['id' => $id, 'name' => ucfirst($role), 'email' => "$role$id@example.test", 'role' => $role, 'pharmacy_id' => $pharmacy, 'isactive' => 1, 'isblocked' => 0, 'location' => '40.7,-74.0']);
        }
        $this->fakeSquare();
    }

    private function as(int $user): static
    {
        // Past the second sign-in step, which admin accounts are otherwise sent to first.
        return $this->actingAs(User::findOrFail($user))->withSession(['user_2fa' => $user]);
    }

    private function page(string $path = '/billing-admin'): string
    {
        return (string) $this->as(10)->get($path.(str_contains($path, '?') ? '&' : '?').'ajax=1')->assertOk()->json('content');
    }

    /** The week of December 7 invoiced: Corner Pharmacy $44.21 (#1), Zeta Drugs $9.00 (#2). */
    private function invoiced(): void
    {
        $week = BillingCalendar::lastClosedWeek(now());
        IssueWeekInvoices::handle($week['from'], $week['to']);
        // The plan the billing pages name (added after the invoices, so that what has no price in the week stays without one).
        $this->row('plans', ['id' => 1, 'name' => 'Standard']);
    }

    /** @return list<string> when the week of December 7 is invoiced, due and restricted */
    private function schedule(): array
    {
        $schedule = Settings::schedule(Carbon::parse('2026-12-07', BillingCalendar::TIMEZONE));

        return [$schedule['invoice_at']->format('D m-d H:i'), $schedule['charge_at']->format('D m-d H:i'), $schedule['restrict_at']->format('D m-d H:i')];
    }

    public function test_nothing_runs_by_itself_until_a_super_admin_switches_it_on_and_only_a_super_admin_can(): void
    {
        $this->assertSame(['weekly_invoices' => false, 'autopay' => false, 'restrictions' => false, 'emails' => false, 'invoice_time' => '08:00', 'charge_time' => '10:00', 'grace_days' => 1, 'holidays' => true], Settings::all());
        $this->assertSame(['Mon 12-14 08:00', 'Tue 12-15 10:00', 'Thu 12-17 10:00'], $this->schedule());

        $good = ['weekly_invoices' => '1', 'restrictions' => '1', 'invoice_time' => '07:30', 'charge_time' => '09:00', 'grace_days' => '2', 'holidays' => '1'];
        foreach ([11, 13] as $other) {
            $this->as($other)->get('/billing-admin')->assertForbidden();
            $this->as($other)->post('/billing-admin/settings', $good)->assertForbidden();
            $this->as($other)->post('/billing-admin/issue', ['week' => '2026-12-09', 'confirm' => '1'])->assertForbidden();
        }
        // Refused whole when something in it is wrong.
        $this->as(10)->post('/billing-admin/settings', ['invoice_time' => '25:00'] + $good)->assertRedirect('/billing-admin')->assertSessionHas('error', 'The time invoices are made has to be a time of day like 08:00.');
        $this->as(10)->post('/billing-admin/settings', ['charge_time' => 'noon'] + $good)->assertSessionHas('error', 'The time invoices are due has to be a time of day like 08:00.');
        $this->as(10)->post('/billing-admin/settings', ['grace_days' => '6'] + $good)->assertSessionHas('error', 'The days of grace have to be a number from 0 to 5.');
        $this->assertSame([0, 0, false], [DB::table('billing_settings')->count(), DB::table('billing_invoices')->count(), IssueWeekInvoices::automatic()]);

        $this->as(10)->post('/billing-admin/settings', $good)->assertRedirect('/billing-admin')->assertSessionHas('billing_notice', 'The billing settings are saved.');

        $this->assertSame(['weekly_invoices' => true, 'autopay' => false, 'restrictions' => true, 'emails' => false, 'invoice_time' => '07:30', 'charge_time' => '09:00', 'grace_days' => 2, 'holidays' => true], Settings::all());
        $this->assertSame([true, true, 10], [IssueWeekInvoices::automatic(), Restrictions::running(), (int) DB::table('billing_settings')->where('key', 'grace_days')->value('updated_by')]);
        // Two days of grace: due Tuesday nine, restricted from Friday nine.
        $this->assertSame(['Mon 12-14 07:30', 'Tue 12-15 09:00', 'Fri 12-18 09:00'], $this->schedule());
        $page = $this->page();
        foreach (['/id="switch-weekly_invoices"\s+checked/', '/id="switch-restrictions"\s+checked/', '/id="switch-holidays"\s+checked/', '/id="invoice_time" value="07:30"/', '/id="grace_days" value="2"/'] as $shown) {
            $this->assertMatchesRegularExpression($shown, $page);
        }
        $this->assertDoesNotMatchRegularExpression('/id="switch-autopay"\s+checked/', $page);

        // What was saved stands whatever the server's configuration says; saved again, a box left empty is off.
        config(['billing.autopay' => true, 'billing.weekly_invoices' => false]);
        $this->assertSame([false, true], [Settings::on('autopay'), Settings::on('weekly_invoices')]);
        $this->as(10)->post('/billing-admin/settings', ['autopay' => '1', 'invoice_time' => '08:00', 'charge_time' => '10:00', 'grace_days' => '0'])->assertSessionHas('billing_notice');
        $this->assertSame(['weekly_invoices' => false, 'autopay' => true, 'restrictions' => false, 'emails' => false, 'invoice_time' => '08:00', 'charge_time' => '10:00', 'grace_days' => 0, 'holidays' => false], Settings::all());
        $this->assertSame(8, DB::table('billing_settings')->count());
        // No grace: restricted the day after it is due.
        $this->assertSame(['Mon 12-14 08:00', 'Tue 12-15 10:00', 'Wed 12-16 10:00'], $this->schedule());
    }

    public function test_the_page_previews_a_week_and_makes_its_invoices_by_hand(): void
    {
        $before = $this->billingRowsAsTheyAre();

        // The preview of the week of December 7, asked for by any of its days. It writes nothing.
        $page = $this->page('/billing-admin?week=2026-12-09');
        foreach (['id="billing-preview"', 'Preview: Monday, December 7 to Sunday, December 13, 2026', 'Invoices: Monday, December 14, 8:00 AM. Due and AutoPay: Tuesday, December 15, 10:00 AM. Restricted if unpaid: Thursday, December 17, 10:00 AM.',
            'Corner Pharmacy', '$56.50', '-$12.29', '$44.21', '-$10.00', '$34.21', '2 without a price yet.', 'Zeta Drugs', '$53.21', '$43.21', 'action="/billing-admin/issue"', 'name="week" value="2026-12-09"', 'Generate the invoices',
            'id="owing-none"', 'No weekly invoice has been made yet.', 'id="admin-outstanding">$0.00<'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        $this->assertSame([$before, 0], [$this->billingRowsAsTheyAre(), DB::table('billing_invoices')->count()]);
        // A week that is still running is shown and cannot be invoiced; what is not a day is said to be none.
        $running = $this->page('/billing-admin?week=2026-12-16');
        $this->assertStringContainsString('This week is not over yet: more deliveries may still be added to it.', $running);
        $this->assertStringNotContainsString('Generate the invoices', $running);
        $this->assertStringContainsString('Choose a day of the week to preview.', $this->page('/billing-admin?week=next'));
        $this->assertStringNotContainsString('id="billing-preview"', $this->page());

        // Making them needs the box ticked and a week that has ended.
        $this->as(10)->post('/billing-admin/issue', ['week' => '2026-12-09'])->assertRedirect('/billing-admin?week=2026-12-09')->assertSessionHas('error', 'Tick the box to confirm that the invoices of this week are to be made.');
        $this->as(10)->post('/billing-admin/issue', ['week' => '2026-12-16', 'confirm' => '1'])->assertSessionHas('error', 'This week is not over yet. A week is invoiced after its Sunday.');
        $this->as(10)->post('/billing-admin/issue', ['week' => 'soon', 'confirm' => '1'])->assertRedirect('/billing-admin')->assertSessionHas('error', 'Choose the week to invoice.');
        $this->assertSame(0, DB::table('billing_invoices')->count());

        $this->as(10)->post('/billing-admin/issue', ['week' => '2026-12-09', 'confirm' => '1'])->assertRedirect('/billing-admin?week=2026-12-09')
            ->assertSessionHas('billing_notice', '2 invoices made for Dec 7 – Dec 13, 2026; 2 deliveries without a price were left unbilled. Nothing was charged.');
        $this->assertSame([[1, 44.21, 'open', 10], [2, 9.0, 'open', 10]], DB::table('billing_invoices')->orderBy('id')->get()->map(fn (object $invoice): array => [(int) $invoice->pharmacy_id, (float) $invoice->total, $invoice->status, (int) $invoice->created_by])->all());
        // Again: nothing twice.
        $this->as(10)->post('/billing-admin/issue', ['week' => '2026-12-07', 'confirm' => '1'])
            ->assertSessionHas('billing_notice', '0 invoices made for Dec 7 – Dec 13, 2026; 2 pharmacies were invoiced for it already; 2 deliveries without a price were left unbilled. Nothing was charged.');
        $this->assertSame([2, 0, 10.0], [DB::table('billing_invoices')->count(), count($this->square['createPayment']), (float) DB::table('pharmacys')->where('id', 1)->value('balance')]);

        // The page now lists who owes, the invoices, and counts down to Thursday ten.
        $page = $this->page();
        foreach (['id="admin-outstanding">$53.21<', '2 pharmacies owe', 'id="owing-table"', 'Corner Pharmacy', 'Zeta Drugs', '1 day 22 hours left', 'href="/billing/2"', 'id="admin-invoices"', 'href="/billing/1/weekly/1"', 'Waiting for payment',
            'restrictions are off', 'not charged by themselves yet', 'Week of Dec 7'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        // Only the Super Admin has it in the menu.
        $this->as(10)->get('/billing-admin')->assertOk()->assertSee('id="topnav-billing-admin"', false);
        $this->as(13)->get('/')->assertDontSee('id="topnav-billing-admin"', false)->assertDontSee('id="topnav-service-areas"', false);
    }

    public function test_a_super_admin_writes_down_a_payment_made_without_square(): void
    {
        config(['billing.restrictions' => true]);
        $this->invoiced();
        $this->travelTo(Carbon::parse('2026-12-17 12:00:00', BillingCalendar::TIMEZONE));
        $this->assertTrue(Restrictions::active(2));
        $check = ['method' => 'check', 'reference' => ' #1042 '];

        // Only a Super Admin, for an invoice of that pharmacy, with how it was paid and what identifies it.
        $this->as(11)->post('/billing/1/weekly/1/record-payment', $check)->assertForbidden();
        $this->as(13)->post('/billing/2/weekly/2/record-payment', $check)->assertForbidden();
        $this->as(10)->post('/billing/1/weekly/2/record-payment', $check)->assertNotFound();
        $this->as(10)->post('/billing/2/weekly/999/record-payment', $check)->assertNotFound();
        $this->as(10)->post('/billing/2/weekly/2/record-payment', ['method' => 'barter', 'reference' => '1042'])->assertRedirect('/billing/2')->assertSessionHas('error', 'Choose how the invoice was paid.');
        $this->as(10)->post('/billing/2/weekly/2/record-payment', ['method' => 'check', 'reference' => ' '])->assertSessionHas('error', 'Give what identifies the payment: the check number, the transfer reference or a note.');
        $this->assertSame(['open', 0], [DB::table('billing_invoices')->where('id', 2)->value('status'), DB::table('billing_payments')->count()]);
        // The form is on the unpaid invoice for the Super Admin, and not for the pharmacy.
        $this->as(10)->get('/billing/2/weekly/2')->assertOk()->assertSee('id="record-payment"', false)->assertSee('<option value="bank">Bank transfer</option>', false);
        $this->as(11)->get('/billing/1/weekly/1')->assertOk()->assertDontSee('record-payment', false);

        $this->as(10)->post('/billing/2/weekly/2/record-payment', $check)->assertRedirect('/billing/2')->assertSessionHas('billing_notice', 'Invoice #2 is written down as paid.');

        $invoice = DB::table('billing_invoices')->where('id', 2)->first();
        $this->assertSame(['paid', 0.0, 0.0, '2026-12-17 12:00:00'], [$invoice->status, (float) $invoice->balance_applied, (float) $invoice->charged, (string) $invoice->paid_at]);
        $payment = DB::table('billing_payments')->first();
        $this->assertSame([2, 2, 'offline', 9.0, 0.0, 'completed', 'check', '#1042', 10, null], [(int) $payment->billing_invoice_id, (int) $payment->pharmacy_id, $payment->kind, (float) $payment->amount, (float) $payment->balance_applied,
            $payment->status, $payment->method, $payment->reference, (int) $payment->created_by, $payment->square_payment_id]);
        $event = DB::table('billing_events')->where('kind', 'recorded_payment')->first();
        $this->assertSame([2, 2, 'Check: #1042', 10], [(int) $event->pharmacy_id, (int) $event->billing_invoice_id, $event->note, (int) $event->created_by]);
        // Nothing was charged, and the pharmacy is no longer restricted.
        $this->assertSame([0, false, true], [count($this->square['createPayment']), Restrictions::active(2), Restrictions::active(1)]);

        // Not twice; and the invoice reads as paid by check.
        $this->as(10)->post('/billing/2/weekly/2/record-payment', ['method' => 'cash', 'reference' => 'again'])->assertSessionHas('error', 'This invoice is paid already.');
        $this->assertSame(1, DB::table('billing_payments')->count());
        $page = (string) $this->as(10)->get('/billing/2/weekly/2?ajax=1')->assertOk()->json('content');
        foreach (['id="invoice-recorded">Paid by check (#1042)<', 'Check, recorded by QuikMedix: $9.00', 'Paid Dec 17, 2026'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        foreach (['record-payment', 'invoice-charged', '/pay"'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }
        $this->assertStringContainsString('paid by check, transfer or cash', (string) $this->as(10)->get('/billing/2?ajax=1')->assertOk()->json('content'));
        $admin = $this->page();
        foreach (['Check, recorded by QuikMedix', 'Payment written down', 'Check: #1042', 'id="admin-restricted">1<', 'Restricted'] as $shown) {
            $this->assertStringContainsString($shown, $admin);
        }

        // Not beside a card payment that Square has not finished, nor while the invoice is being paid.
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_1', 'payment_profile_id' => 'card_1', 'card' => '4242']);
        $this->fakeSquare(['createPayment' => 'PENDING']);
        \App\Billing\PayInvoice::handle(1, 'manual', 11);
        $this->assertSame('A card payment of this invoice has not finished yet. Wait for it to end before writing down another payment.', RecordPayment::handle(1, 'check', '1043', 10));
        $held = Cache::lock('billing-pay:1', 120);
        $held->get();
        $this->assertSame('This invoice is being paid at this moment. Look again in a minute.', RecordPayment::handle(1, 'check', '1043', 10));
        $held->release();
        $this->assertSame('processing', DB::table('billing_invoices')->where('id', 1)->value('status'));
    }

    public function test_income_counts_what_came_in_for_weekly_invoices_and_the_invoices_report_charts_them(): void
    {
        $this->invoiced();
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_1', 'payment_profile_id' => 'card_1', 'card' => '4242']);
        // Corner Pharmacy pays $44.21: $10.00 from its prepaid balance, $34.21 by card. Zeta Drugs pays $9.00 by check.
        \App\Billing\PayInvoice::handle(1, 'manual', 11);
        RecordPayment::handle(2, 'check', '1042', 10);
        $today = fn ($query, string $column) => $query->whereDate($column, now()->toDateString());

        // The card charge and the check; the part the balance covered came in when the balance was refilled.
        $this->assertSame(43.21, round(Income::fromWeeklyInvoices($today), 2));
        $this->assertSame(0.0, Income::fromWeeklyInvoices(fn ($query, string $column) => $query->whereDate($column, now()->subDay()->toDateString())));
        // By zone: Corner Pharmacy is in zone 4.
        DB::table('pharmacys')->where('id', 1)->update(['zone_id' => 4]);
        $this->assertSame([34.21, 0.0], [round(Income::fromWeeklyInvoices($today, 4), 2), Income::fromWeeklyInvoices($today, 5)]);
        // A failed charge is no income.
        DB::table('billing_payments')->where('kind', 'manual')->update(['status' => 'failed']);
        $this->assertSame(9.0, Income::fromWeeklyInvoices($today));

        $chart = $this->as(10)->get('/reports/invoices')->assertOk()->viewData('chartData');
        $this->assertSame([['2026-12-07 2026-12-13', 53.21, 2, 6.0]], $chart->map(fn (object $week): array => [substr((string) $week->y, 0, 10).' '.substr((string) $week->y, -10), round((float) $week->a, 2), (int) $week->b, (float) $week->c])->all());
    }
}
