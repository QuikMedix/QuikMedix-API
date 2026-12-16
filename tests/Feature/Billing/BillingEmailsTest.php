<?php

namespace Tests\Feature\Billing;

use App\Billing\AutoPay;
use App\Billing\BillingCalendar;
use App\Billing\BillingMailer;
use App\Billing\IssueWeekInvoices;
use App\Billing\PayInvoice;
use App\Billing\RecordPayment;
use App\Billing\Settings;
use App\Console\Tasks\ChargeWeeklyInvoices;
use App\Console\Tasks\IssueWeeklyBillingInvoices;
use App\Console\Tasks\WatchUnpaidInvoices;
use App\Mail\BillingMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BillingWeekRows;
use Tests\Support\FakesSquare;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * The billing e-mails, from billing@quikmedix.com: the invoice when it is made, the notices about
 * an unpaid one, the receipt, a failed AutoPay charge, and the alert to the Super Admins. Nothing
 * is sent until they are switched on, each is sent once, and a mail server that is down stops
 * nothing.
 */
class BillingEmailsTest extends TestCase
{
    use BillingWeekRows;
    use FakesSquare;
    use InsertsRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->billingWeekRows();
        // Corner Pharmacy has a billing address of its own. Zeta Drugs has none that can be used: its active staff accounts are written to.
        DB::table('pharmacys')->where('id', 1)->update(['email' => 'billing@corner.test']);
        DB::table('pharmacys')->where('id', 2)->update(['email' => 'none']);
        foreach ([10 => ['superadmin', 0, 0, 'owner@quikmedix.test'], 11 => ['medic', 1, 0, 'mia@corner.test'], 12 => ['medic', 2, 0, 'zed@zeta.test'], 13 => ['medic', 2, 0, 'zoe@zeta.test'],
            14 => ['medic', 2, 1, 'gone@zeta.test'], 16 => ['user', 2, 0, 'patient@zeta.test'], 17 => ['admin', 0, 0, 'admin@quikmedix.test']] as $id => [$role, $pharmacy, $blocked, $email]) {
            $this->row('users', ['id' => $id, 'name' => ucfirst($role), 'email' => $email, 'role' => $role, 'pharmacy_id' => $pharmacy, 'isactive' => 1, 'isblocked' => $blocked]);
        }
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_1', 'payment_profile_id' => 'card_1', 'card' => '4242']);
        $this->fakeSquare();
        Mail::fake();
    }

    /** The week of December 7: Corner Pharmacy $44.21 (#1), Zeta Drugs $9.00 (#2). */
    private function issue(): void
    {
        $week = BillingCalendar::lastClosedWeek(now());
        IssueWeekInvoices::handle($week['from'], $week['to']);
    }

    /** @return list<array{0: list<string>, 1: string}> every billing e-mail sent so far: to whom, and its subject */
    private function sent(): array
    {
        return Mail::sent(BillingMail::class)->map(fn (BillingMail $mail): array => [array_column($mail->to, 'address'), $mail->heading])->values()->all();
    }

    private function last(): BillingMail
    {
        return Mail::sent(BillingMail::class)->last();
    }

    public function test_nothing_is_sent_to_anyone_until_the_e_mails_are_switched_on(): void
    {
        config(['billing.restrictions' => true, 'billing.autopay' => true]);
        $this->assertFalse(BillingMailer::running());

        $this->issue();
        PayInvoice::handle(1, 'manual', 11);
        RecordPayment::handle(2, 'check', '1042', 10);
        BillingMailer::alert('Something failed', 'details');
        BillingMailer::invoice(1);
        BillingMailer::receipt(1);
        BillingMailer::autopayFailed(1, 'declined');
        $this->travelTo(Carbon::parse('2026-12-17 10:20:00', BillingCalendar::TIMEZONE));
        (new WatchUnpaidInvoices)();

        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('billing_events')->where('kind', 'like', 'email%')->count());

        // A Super Admin switches them on from the Billing page's settings.
        $this->assertNull(Settings::save(['emails' => '1', 'invoice_time' => '08:00', 'charge_time' => '10:00', 'grace_days' => '1', 'holidays' => '1'], 10));
        $this->assertTrue(BillingMailer::running());
    }

    public function test_the_invoice_is_e_mailed_once_when_it_is_made_from_the_billing_address(): void
    {
        config(['billing.emails' => true]);
        $this->assertSame([['billing@corner.test'], ['zed@zeta.test', 'zoe@zeta.test'], [], ['owner@quikmedix.test']], [BillingMailer::pharmacy(1), BillingMailer::pharmacy(2), BillingMailer::pharmacy(3), BillingMailer::superAdmins()]);

        $this->issue();

        $this->assertSame([[['billing@corner.test'], 'Invoice #1: $44.21 for Dec 7 – Dec 13, 2026'], [['zed@zeta.test', 'zoe@zeta.test'], 'Invoice #2: $9.00 for Dec 7 – Dec 13, 2026']], $this->sent());
        $mail = Mail::sent(BillingMail::class)->first();
        $this->assertSame(['Your invoice for deliveries from Monday, December 7 to Sunday, December 13, 2026 is ready.', 'Delivery charges: $56.50.', 'Co-pays collected for you: -$12.29.', 'Invoice total: $44.21.',
            'Please pay it by Tuesday, December 15, 10:00 AM. Your prepaid balance is used first, and the card on file for the rest.'], $mail->lines);
        $this->assertSame([url('/billing/1/weekly/1'), 'View and pay the invoice'], [$mail->actionUrl, $mail->actionText]);
        $mail->assertFrom('billing@quikmedix.com');
        $mail->assertHasSubject('Invoice #1: $44.21 for Dec 7 – Dec 13, 2026');
        $mail->assertSeeInHtml('Invoice total: $44.21.');
        $mail->assertSeeInHtml(url('/billing/1/weekly/1'), false);
        $this->assertSame(['Your invoice for deliveries from Monday, December 7 to Sunday, December 13, 2026 is ready.', 'Delivery charges: $9.00.', 'Invoice total: $9.00.',
            'Please pay it by Tuesday, December 15, 10:00 AM. Your prepaid balance is used first, and the card on file for the rest.'], $this->last()->lines);

        // Once: the week made again, or the e-mail asked for again, sends nothing more.
        $this->issue();
        BillingMailer::invoice(1);
        $this->assertCount(2, $this->sent());

        // With AutoPay and restrictions running, an invoice says so.
        config(['billing.restrictions' => true, 'billing.autopay' => true]);
        AutoPay::turnOn(1, 11);
        DB::table('billing_events')->where('billing_invoice_id', 1)->delete();
        BillingMailer::invoice(1);
        $this->assertSame(['AutoPay is on: it is paid by itself on Tuesday, December 15, 10:00 AM, your prepaid balance first and the card on file for the rest.',
            'If it is still unpaid on Thursday, December 17, 10:00 AM, new orders, bulk uploads and pickup requests are paused until it is paid.'], array_slice($this->last()->lines, -2));

        // The pharmacy chose AutoPay, but AutoPay does not run on this server yet: the invoice asks to be paid.
        config(['billing.autopay' => false]);
        DB::table('billing_events')->where('billing_invoice_id', 1)->delete();
        BillingMailer::invoice(1);
        $this->assertSame('Please pay it by Tuesday, December 15, 10:00 AM. Your prepaid balance is used first, and the card on file for the rest.', $this->last()->lines[4]);

        // A pharmacy nobody can be written to: nothing is sent and nothing fails.
        $invoice = (int) DB::table('billing_invoices')->insertGetId(['pharmacy_id' => 3, 'week_from' => '2026-11-30', 'week_to' => '2026-12-06', 'line_count' => 1, 'charges' => 12, 'copay_credit' => 0, 'total' => 12, 'status' => 'open', 'created_at' => now()]);
        BillingMailer::invoice($invoice);
        $this->assertCount(4, $this->sent());
    }

    public function test_the_receipt_goes_once_when_an_invoice_is_paid_and_says_how(): void
    {
        config(['billing.emails' => true]);
        $this->issue();

        // By card, with the prepaid balance first. Paying again, or asking again, sends no second receipt.
        PayInvoice::handle(1, 'manual', 11);
        PayInvoice::handle(1, 'manual', 11);
        BillingMailer::receipt(1);
        $this->assertSame([[['billing@corner.test'], 'Receipt: invoice #1 is paid']], array_slice($this->sent(), 2));
        $this->assertSame(['Invoice #1 ($44.21) for Dec 7 – Dec 13, 2026 is paid. Thank you.', '$34.21 charged to the card on file.', '$10.00 from your prepaid balance.'], $this->last()->lines);

        // Written down by a Super Admin.
        RecordPayment::handle(2, 'check', '#1042', 10);
        $this->assertSame([[['zed@zeta.test', 'zoe@zeta.test'], 'Receipt: invoice #2 is paid']], array_slice($this->sent(), 3));
        $this->assertSame(['Invoice #2 ($9.00) for Dec 7 – Dec 13, 2026 is paid. Thank you.', 'Paid by check (#1042).'], $this->last()->lines);

        // A payment Square has not finished gets its receipt when the hourly task finds it finished.
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 2, 'type' => 'card', 'profile_id' => 'cust_2', 'payment_profile_id' => 'card_2', 'card' => '2222']);
        $later = (int) DB::table('billing_invoices')->insertGetId(['pharmacy_id' => 2, 'week_from' => '2026-11-30', 'week_to' => '2026-12-06', 'line_count' => 1, 'charges' => 30, 'copay_credit' => 0, 'total' => 30, 'status' => 'open', 'created_at' => now()]);
        $this->fakeSquare(['createPayment' => 'PENDING']);
        PayInvoice::handle($later, 'manual', 12);
        BillingMailer::receipt($later);
        $this->assertCount(4, $this->sent());
        $this->fakeSquare(['getPayment' => 'COMPLETED']);
        (new ChargeWeeklyInvoices)();
        $this->assertSame([['zed@zeta.test', 'zoe@zeta.test'], 'Receipt: invoice #'.$later.' is paid'], $this->sent()[4]);
    }

    public function test_a_failed_autopay_charge_is_e_mailed_to_the_pharmacy_and_the_super_admins_and_the_notices_go_by_e_mail_too(): void
    {
        config(['billing.emails' => true, 'billing.autopay' => true, 'billing.restrictions' => true]);
        $this->issue();
        AutoPay::turnOn(1, 11);
        $before = count($this->sent());

        // A charge by hand that fails is said on the screen, not by e-mail.
        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        $this->assertSame('failed', PayInvoice::handle(1, 'manual', 11)['outcome']);
        $this->assertCount($before, $this->sent());

        // Tuesday after ten: AutoPay's charge is refused. The pharmacy and the Super Admins are told, once.
        $this->travelTo(Carbon::parse('2026-12-15 10:05:00', BillingCalendar::TIMEZONE));
        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        (new ChargeWeeklyInvoices)();
        (new ChargeWeeklyInvoices)();
        $this->assertSame([[['billing@corner.test'], 'AutoPay could not pay invoice #1'], [['owner@quikmedix.test'], 'Billing needs attention: AutoPay could not pay invoice #1 of pharmacy #1']], array_slice($this->sent(), $before));
        $failed = Mail::sent(BillingMail::class)->get($before);
        $this->assertSame('We tried to pay invoice #1 ($44.21) for Dec 7 – Dec 13, 2026 automatically, and the payment did not go through.', $failed->lines[0]);
        $this->assertStringContainsString('CARD_DECLINED', $failed->lines[1]);
        $this->assertSame(['Please pay it with Pay Now, or update the card on file first. AutoPay does not try this invoice again.',
            'If it is still unpaid on Thursday, December 17, 10:00 AM, new orders, bulk uploads and pickup requests are paused until it is paid.'], array_slice($failed->lines, 2));
        $this->assertSame(url('/billing-admin'), $this->last()->actionUrl);

        // The notices about what is still unpaid, in the portal's words, once.
        $this->travelTo(Carbon::parse('2026-12-15 10:20:00', BillingCalendar::TIMEZONE));
        (new WatchUnpaidInvoices)();
        (new WatchUnpaidInvoices)();
        $this->assertSame([[['billing@corner.test'], 'Invoice #1 is unpaid'], [['zed@zeta.test', 'zoe@zeta.test'], 'Invoice #2 is unpaid']], array_slice($this->sent(), $before + 2));
        $this->assertSame([['Invoice #2 ($9.00) is due. Pay it by Thursday, December 17, 10:00 AM New York time to keep placing orders.'], url('/billing/2'), 'Pay the invoice'], [$this->last()->lines, $this->last()->actionUrl, $this->last()->actionText]);
    }

    public function test_alerts_go_to_the_named_addresses_and_a_mail_server_that_is_down_stops_nothing(): void
    {
        config(['billing.emails' => true, 'billing.weekly_invoices' => true, 'billing.alert_address' => ' ops@quikmedix.test , nonsense, mavlon@quikmedix.test']);
        $this->assertSame(['ops@quikmedix.test', 'mavlon@quikmedix.test'], BillingMailer::superAdmins());

        // Making the week's invoices fails (a table it reads is gone): the Super Admins are alerted.
        Schema::rename('delivery_times', 'delivery_times_away');
        (new IssueWeeklyBillingInvoices)();
        Schema::rename('delivery_times_away', 'delivery_times');
        $this->assertSame([[['ops@quikmedix.test', 'mavlon@quikmedix.test'], 'Billing needs attention: Making the weekly invoices failed']], $this->sent());
        $this->assertSame('Making the weekly invoices failed.', $this->last()->lines[0]);

        // The mail server refuses everything: the invoices are made and paid all the same.
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Connection refused'));
        $this->issue();
        $this->assertSame(['paid', 2], [PayInvoice::handle(1, 'manual', 11)['outcome'], DB::table('billing_invoices')->count()]);
        $this->assertSame('paid', DB::table('billing_invoices')->where('id', 1)->value('status'));
    }
}
