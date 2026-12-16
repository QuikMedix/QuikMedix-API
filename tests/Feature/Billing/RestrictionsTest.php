<?php

namespace Tests\Feature\Billing;

use App\Billing\BillingCalendar;
use App\Billing\BillingNotices;
use App\Billing\IssueWeekInvoices;
use App\Billing\Restrictions;
use App\Console\Tasks\WatchUnpaidInvoices;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\BillingWeekRows;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Restrictions for unpaid weekly invoices: told on Tuesday, reminded on Wednesday, restricted from
 * Thursday 10:00 AM New York time, restored the moment the invoice is paid, lifted for a time by a
 * Super Admin with a reason. Restricted, a pharmacy cannot make orders, upload them in bulk or
 * repeat one; it can still open its pages and pay. Off unless switched on.
 */
class RestrictionsTest extends TestCase
{
    use BillingWeekRows;
    use InsertsRows;

    private int $corner;

    private int $zeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::spy();
        $this->billingWeekRows();
        $this->row('offices', ['id' => 1]);
        // The pharmacies' own accounts: two active ones and a blocked one at Corner Pharmacy, one at Zeta Drugs; and the managers.
        foreach ([10 => ['superadmin', 0, 0], 11 => ['medic', 1, 0], 12 => ['medic', 2, 0], 13 => ['admin', 0, 0], 14 => ['medic', 1, 1], 15 => ['medic', 1, 0]] as $id => [$role, $pharmacy, $blocked]) {
            $this->row('users', ['id' => $id, 'name' => ucfirst($role), 'email' => "$role$id@example.test", 'role' => $role, 'pharmacy_id' => $pharmacy, 'isactive' => 1, 'isblocked' => $blocked, 'location' => '40.7,-74.0']);
        }
        // Tuesday, December 15, 2026, noon. Corner Pharmacy: invoice of $44.21. Zeta Drugs: $9.00. Both to pay by Thursday the 17th, 10:00 AM.
        $week = BillingCalendar::lastClosedWeek(now());
        IssueWeekInvoices::handle($week['from'], $week['to']);
        // The plan the billing page names (added after the invoices, so that what has no price in the week stays without one).
        $this->row('plans', ['id' => 1, 'name' => 'Standard']);
        $this->corner = (int) DB::table('billing_invoices')->where('pharmacy_id', 1)->value('id');
        $this->zeta = (int) DB::table('billing_invoices')->where('pharmacy_id', 2)->value('id');
    }

    private function at(string $moment): void
    {
        $this->travelTo(Carbon::parse($moment, BillingCalendar::TIMEZONE));
    }

    private function as(int $user): static
    {
        // Past the second sign-in step, which admin accounts are otherwise sent to first.
        return $this->actingAs(User::findOrFail($user))->withSession(['user_2fa' => $user]);
    }

    /** @return list<array{0: int, 1: ?int, 2: string}> pharmacy, invoice, what was said or done */
    private function events(): array
    {
        return DB::table('billing_events')->orderBy('id')->get()->map(fn (object $event): array => [(int) $event->pharmacy_id, $event->billing_invoice_id === null ? null : (int) $event->billing_invoice_id, $event->kind])->all();
    }

    /** @return list<array{0: int, 1: string}> who was notified in the portal, and the first line of it */
    private function notified(): array
    {
        return DB::table('notifications')->orderBy('id')->get()->map(fn (object $notice): array => [(int) $notice->user_id, strtok((string) $notice->text, ':')])->all();
    }

    private function pay(int $invoice): void
    {
        DB::table('billing_invoices')->where('id', $invoice)->update(['status' => 'paid', 'paid_at' => now()]);
    }

    public function test_nobody_is_restricted_or_told_while_it_is_switched_off(): void
    {
        $this->at('2026-12-20 12:00:00');

        $this->assertSame([false, false, false, null], [Restrictions::running(), Restrictions::active(1), User::findOrFail(11)->orders_blocked(), Restrictions::state(1)['invoice']]);
        (new WatchUnpaidInvoices)();
        $this->assertSame([[], []], [$this->events(), $this->notified()]);
        $page = (string) $this->as(10)->get('/billing/1?ajax=1')->assertOk()->json('content');
        foreach (['billing-restricted', 'billing-countdown', 'billing-override', 'Account restricted'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }
    }

    public function test_unpaid_on_tuesday_a_reminder_on_wednesday_restricted_from_thursday_ten_and_each_is_said_once(): void
    {
        config(['billing.restrictions' => true]);
        $task = new WatchUnpaidInvoices;

        // Tuesday before ten o'clock: nothing yet. The invoice restricts from Thursday the 17th, 10:00 AM.
        $this->at('2026-12-15 09:59:59');
        $task();
        $this->assertSame([[], []], [$this->events(), $this->notified()]);
        $state = Restrictions::state(1);
        $this->assertSame([true, false, false, $this->corner, '2026-12-17 10:00', null], [$state['running'], $state['restricted'], $state['overdue'], (int) $state['invoice']->id, $state['restrict_at']->format('Y-m-d H:i'), $state['override']]);

        // Tuesday after ten: told that it is unpaid, the pharmacy's active staff accounts only, once.
        $this->at('2026-12-15 10:20:00');
        $task();
        $this->at('2026-12-15 11:20:00');
        $task();
        $this->assertSame([[1, $this->corner, 'unpaid'], [2, $this->zeta, 'unpaid']], $this->events());
        $this->assertSame([[11, 'Invoice #'.$this->corner.' is unpaid'], [15, 'Invoice #'.$this->corner.' is unpaid'], [12, 'Invoice #'.$this->zeta.' is unpaid']], $this->notified());
        $notice = DB::table('notifications')->where('user_id', 11)->first();
        $this->assertSame(['/billing/1', 'billing'], [$notice->link, $notice->type_text]);
        $this->assertStringContainsString('Invoice #'.$this->corner.' ($44.21) is due. Pay it by Thursday, December 17, 10:00 AM New York time to keep placing orders.', (string) $notice->text);

        // Wednesday, the day of grace: reminded from ten.
        $this->at('2026-12-16 09:20:00');
        $task();
        $this->assertCount(2, $this->events());
        $this->at('2026-12-16 10:20:00');
        $task();
        $this->assertSame([[1, $this->corner, 'reminder'], [2, $this->zeta, 'reminder']], array_slice($this->events(), 2));

        // Thursday: free to the last second, restricted from ten o'clock whether the hourly task has run or not.
        $this->at('2026-12-17 09:59:59');
        $this->assertSame([false, false], [Restrictions::active(1), User::findOrFail(11)->orders_blocked()]);
        $this->at('2026-12-17 10:00:00');
        $this->assertSame([true, true, false, true, true, false], [Restrictions::active(1), Restrictions::active(2), Restrictions::active(3), User::findOrFail(11)->orders_blocked(), User::findOrFail(12)->orders_blocked(), User::findOrFail(13)->orders_blocked()]);
        $this->at('2026-12-17 10:20:00');
        $task();
        $task();
        $this->assertSame([[1, $this->corner, 'restricted'], [2, $this->zeta, 'restricted']], array_slice($this->events(), 4));
        $this->assertSame([11, 'Account restricted'], $this->notified()[6]);

        // Paid: restored in that moment. The task says so afterwards, once.
        $this->pay($this->corner);
        $this->assertSame([false, false, true], [Restrictions::active(1), User::findOrFail(11)->orders_blocked(), Restrictions::active(2)]);
        $this->at('2026-12-17 11:20:00');
        $task();
        $task();
        $this->assertSame([[1, $this->corner, 'restored']], array_slice($this->events(), 6));
        $this->assertSame([[11, 'Account restored'], [15, 'Account restored']], array_slice($this->notified(), -2));
    }

    public function test_an_invoice_being_paid_or_of_nothing_restricts_nobody_and_one_found_late_is_told_one_thing(): void
    {
        config(['billing.restrictions' => true]);
        $this->at('2026-12-17 12:00:00');

        DB::table('billing_invoices')->where('id', $this->zeta)->update(['status' => 'processing']);
        $this->assertFalse(Restrictions::active(2));
        DB::table('billing_invoices')->where('id', $this->zeta)->update(['status' => 'open', 'total' => 0]);
        $this->assertFalse(Restrictions::active(2));
        DB::table('billing_invoices')->where('id', $this->zeta)->update(['total' => 9]);
        $this->assertTrue(Restrictions::active(2));

        // Two more unpaid invoices of Corner Pharmacy: an older one and a newer one. The oldest restricts first.
        $older = (int) DB::table('billing_invoices')->insertGetId(['pharmacy_id' => 1, 'week_from' => '2026-11-30', 'week_to' => '2026-12-06', 'line_count' => 1, 'charges' => 30, 'copay_credit' => 0, 'total' => 30, 'status' => 'open', 'created_at' => now()]);
        $this->pay($this->corner);
        $state = Restrictions::state(1);
        $this->assertSame([true, $older, '2026-12-10 10:00'], [$state['restricted'], (int) $state['invoice']->id, $state['restrict_at']->format('Y-m-d H:i')]);

        // Found a week after its dates: told that the account is restricted, and not the notice and the reminder as well.
        (new WatchUnpaidInvoices)();
        $this->assertSame([[2, $this->zeta, 'restricted'], [1, $older, 'restricted']], $this->events());
        $this->assertSame(['Account restricted', 'Account restricted', 'Account restricted'], array_column($this->notified(), 1));
    }

    public function test_a_super_admin_lifts_the_restriction_for_a_time_with_a_reason(): void
    {
        config(['billing.restrictions' => true]);
        $this->at('2026-12-17 10:20:00');
        $this->assertTrue(Restrictions::active(2));

        // Only a Super Admin, with a reason and an end that is still ahead.
        $this->as(12)->post('/billing/2/override', ['reason' => 'Please', 'until' => '2026-12-18T17:00'])->assertForbidden();
        $this->as(13)->post('/billing/2/override', ['reason' => 'Please', 'until' => '2026-12-18T17:00'])->assertForbidden();
        $this->as(10)->post('/billing/2/override', ['reason' => ' ', 'until' => '2026-12-18T17:00'])->assertRedirect('/billing/2')->assertSessionHas('error', 'Give the reason for lifting the restriction.');
        $this->as(10)->post('/billing/2/override', ['reason' => 'Check in the mail', 'until' => '2026-12-17T10:00'])->assertSessionHas('error', 'The end of the override has to be in the future.');
        $this->as(10)->post('/billing/2/override', ['reason' => 'Check in the mail', 'until' => 'soon'])->assertSessionHas('error', 'Choose the day and time the override ends.');
        $this->as(10)->post('/billing/999/override', ['reason' => 'Check in the mail', 'until' => '2026-12-18T17:00'])->assertNotFound();
        $this->assertSame([0, true], [DB::table('billing_overrides')->count(), Restrictions::active(2)]);

        $this->as(10)->post('/billing/2/override', ['reason' => 'Check in the mail', 'until' => '2026-12-18T17:00'])->assertRedirect('/billing/2')
            ->assertSessionHas('billing_notice', 'The restriction is lifted until Friday, December 18, 5:00 PM New York time.');
        $override = DB::table('billing_overrides')->first();
        $this->assertSame([2, 'Check in the mail', '2026-12-18 17:00:00', 10, null], [(int) $override->pharmacy_id, $override->reason, (string) $override->expires_at, (int) $override->created_by, $override->ended_at]);
        $state = Restrictions::state(2);
        $this->assertSame([false, true, false, true], [$state['restricted'], $state['overdue'], User::findOrFail(12)->orders_blocked(), Restrictions::active(1)]);
        $this->assertSame([2, null, 'override'], $this->events()[0]);

        // The pharmacy reads that it was lifted and until when; the Super Admin reads the reason and can end it.
        $own = (string) $this->as(12)->get('/billing/2?ajax=1')->assertOk()->json('content');
        $this->assertStringContainsString('QuikMedix has lifted the restriction until Friday, December 18, 5:00 PM New York time', $own);
        foreach (['billing-override-panel', 'Check in the mail', 'billing-restricted'] as $absent) {
            $this->assertStringNotContainsString($absent, $own);
        }
        $admin = (string) $this->as(10)->get('/billing/2?ajax=1')->assertOk()->json('content');
        foreach (['id="billing-override-panel"', 'Reason: Check in the mail', 'action="/billing/2/override/end"'] as $shown) {
            $this->assertStringContainsString($shown, $admin);
        }

        // It runs out by itself.
        $this->at('2026-12-18 16:59:59');
        $this->assertFalse(Restrictions::active(2));
        $this->at('2026-12-18 17:00:00');
        $this->assertTrue(Restrictions::active(2));

        // A new one, ended by hand; a second one takes the place of the first.
        $this->as(10)->post('/billing/2/override', ['reason' => 'Paying Monday', 'until' => '2026-12-21T12:00'])->assertSessionHas('billing_notice');
        $this->as(10)->post('/billing/2/override', ['reason' => 'Paying Tuesday', 'until' => '2026-12-22T12:00'])->assertSessionHas('billing_notice');
        $this->assertSame(['Paying Tuesday', 1], [Restrictions::state(2)['override']->reason, DB::table('billing_overrides')->where('pharmacy_id', 2)->whereNull('ended_at')->where('expires_at', '>', now())->count()]);
        $this->assertSame(['override', 'override', 'override'], array_column($this->events(), 2));
        $this->as(12)->post('/billing/2/override/end')->assertForbidden();
        $this->as(10)->post('/billing/2/override/end')->assertRedirect('/billing/2')->assertSessionHas('billing_notice', 'The override is ended: unpaid invoices restrict this pharmacy again.');
        $this->assertTrue(Restrictions::active(2));
        $this->as(10)->post('/billing/2/override/end')->assertSessionHas('billing_notice', 'There was no override to end.');
        $this->assertSame('override_ended', $this->events()[count($this->events()) - 1][2]);
    }

    public function test_a_pharmacy_under_an_override_is_not_told_that_it_is_restricted_until_the_override_is_over(): void
    {
        config(['billing.restrictions' => true]);
        $this->pay($this->corner);
        $this->at('2026-12-16 12:00:00');
        $this->assertNull(Restrictions::override(2, 'Agreed with the owner', Carbon::parse('2026-12-17 15:00', BillingCalendar::TIMEZONE), 10));

        $this->at('2026-12-17 10:20:00');
        (new WatchUnpaidInvoices)();
        $this->assertSame([['override'], false], [array_column($this->events(), 2), Restrictions::active(2)]);

        $this->at('2026-12-17 15:20:00');
        (new WatchUnpaidInvoices)();
        $this->assertSame([['override', 'restricted'], true], [array_column($this->events(), 2), Restrictions::active(2)]);
    }

    public function test_restricted_the_pharmacy_is_sent_to_billing_from_everything_that_makes_orders_and_can_still_pay(): void
    {
        config(['billing.restrictions' => true]);
        $toBilling = fn ($response): bool => $response->headers->get('Location') === url('billing/1');
        $makers = [['get', '/orders/1/add'], ['post', '/orders/1/add'], ['get', '/orders/1/facilitys_add'], ['post', '/orders/1/facilitys_add'], ['get', '/orders/1/import'], ['post', '/orders/1/import'],
            ['post', '/orders/1/import/abc'], ['get', '/import/1/order'], ['post', '/import/1/order']];

        // Wednesday: not restricted yet, nothing sends the pharmacy away.
        $this->at('2026-12-16 12:00:00');
        $this->assertFalse(User::findOrFail(11)->orders_blocked());
        foreach (['/orders/1/add', '/orders/1/facilitys_add', '/orders/1/import', '/import/1/order'] as $path) {
            $this->assertFalse($toBilling($this->as(11)->get($path)), "$path on Wednesday");
        }

        // Thursday after ten: each of them leads to the billing page, and nothing is made.
        $this->at('2026-12-17 10:00:00');
        $orders = DB::table('orders')->count();
        foreach ($makers as [$method, $path]) {
            $this->as(11)->{$method}($path)->assertRedirect('billing/1');
        }
        // Repeating an order makes a new one.
        $this->as(11)->post('/orders/1', ['repeat' => 1, 'order_id' => 5])->assertRedirect('billing/1');
        $this->assertSame($orders, DB::table('orders')->count());

        // The billing page says why, and is where the invoice is paid.
        $page = (string) $this->as(11)->get('/billing/1?ajax=1')->assertOk()->json('content');
        foreach (['id="billing-restricted"', 'Account restricted.', 'Invoice #'.$this->corner.' ($44.21) was not paid by Thursday, December 17, 10:00 AM New York time.',
            'New orders, bulk uploads and pickup requests are paused until it is paid.', 'action="/billing/1/weekly/'.$this->corner.'/pay"'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        $this->assertStringNotContainsString('billing-override-panel', $page);

        // The managers are not the pharmacy: they are not sent away. Another pharmacy that owes nothing is not either.
        $this->pay($this->zeta);
        $this->assertFalse($toBilling($this->as(10)->get('/orders/1/add')));
        $this->assertFalse($this->as(12)->get('/orders/2/add')->headers->get('Location') === url('billing/2'));

        // Paid: in again at once.
        $this->pay($this->corner);
        $this->assertFalse(User::findOrFail(11)->orders_blocked());
        foreach (['/orders/1/add', '/orders/1/facilitys_add', '/orders/1/import', '/import/1/order'] as $path) {
            $this->assertFalse($toBilling($this->as(11)->get($path)), "$path once paid");
        }
    }

    public function test_the_billing_page_counts_down_to_the_last_moment_to_pay(): void
    {
        config(['billing.restrictions' => true]);

        // Tuesday noon: one day and twenty-two hours to Thursday ten.
        $page = (string) $this->as(12)->get('/billing/2?ajax=1')->assertOk()->json('content');
        foreach (['id="billing-countdown"', 'Pay invoice #'.$this->zeta.' ($9.00) by Thursday, December 17, 10:00 AM New York time to keep placing orders:', 'id="billing-countdown-left">1 day 22 hours</strong> left.'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        foreach (['billing-restricted', 'billing-override-panel'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }
        // The Super Admin has the override form there; a pharmacy that owes nothing has no countdown.
        $admin = (string) $this->as(10)->get('/billing/2?ajax=1')->assertOk()->json('content');
        foreach (['id="billing-override-panel"', 'This pharmacy is not restricted now.', 'action="/billing/2/override"', 'name="reason"', 'name="until"'] as $shown) {
            $this->assertStringContainsString($shown, $admin);
        }
        $this->assertStringNotContainsString('billing-countdown', (string) $this->as(10)->get('/billing/3?ajax=1')->assertOk()->json('content'));

        $this->assertSame(['1 day 22 hours', '1 day', '3 hours 5 minutes', '1 hour', '1 minute', '0 minutes'], array_map(
            fn (string $from): string => Restrictions::timeLeft(Carbon::parse('2026-12-17 10:00'), Carbon::parse($from)),
            ['2026-12-15 12:00', '2026-12-16 10:00', '2026-12-17 06:55', '2026-12-17 09:00', '2026-12-17 09:59', '2026-12-18 09:59'],
        ));
        $this->assertSame(['Invoice #7 is paid', 'Invoice #7 is paid. Another invoice is still unpaid, so ordering stays paused until it is paid too.'],
            BillingNotices::words(BillingNotices::RESTORED, (object) ['id' => 7, 'total' => 12], ['still_restricted' => true]));
    }
}
