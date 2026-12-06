<?php

namespace Tests\Feature\RouteOffers;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The hub pages: sorting packages into the bins of the routes, and checking a driver out with
 * what is missing and the co-pays owed.
 */
class HubPagesTest extends HubRouteTest
{
    private function sort(string $code, ?string $bin = null): \Illuminate\Testing\TestResponse
    {
        return $this->asDispatch()->postJson('/hub/sort', ['code' => $code, 'bin' => $bin]);
    }

    private function takeRoute(array $orderIds): object
    {
        $offer = $this->publish($orderIds);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();

        return $offer;
    }

    public function test_a_scanned_package_is_sent_to_its_routes_bin_and_confirmed_by_scanning_the_bin(): void
    {
        $this->order(30, 101, ['statuse_id' => 7, 'count_bags' => 2]);
        $this->order(31, 102, ['statuse_id' => 7]);
        $this->publish([30], ['name' => 'Brooklyn north']);
        $this->publish([31], ['name' => 'Brooklyn south']);

        $this->sort('30_1')->assertOk()->assertJson(['bin' => 'A01', 'route' => 'Brooklyn north', 'sorted' => false, 'sorted_bags' => 0, 'bags' => 2,
            'message' => 'Put order #30 in bin A01 (route Brooklyn north), then scan the bin.']);
        $this->sort('30_1', 'BIN-A01')->assertOk()->assertJson(['sorted' => true, 'sorted_bags' => 1, 'message' => 'Order #30, bag 1, is in bin A01.']);
        // The same bag again counts once; the second bag, with the bin typed without its prefix, completes the order.
        $this->sort('30_1', 'bin-a01')->assertOk()->assertJson(['sorted_bags' => 1]);
        $this->sort('30_2', 'a01')->assertOk()->assertJson(['sorted_bags' => 2]);

        $this->assertSame([30 => 2, 31 => 0], DB::table('route_offer_orders')->orderBy('order_id')->pluck('sorted_bags', 'order_id')->map(fn ($bags) => (int) $bags)->all());
        $this->assertSame([[30, 1, self::HUB, 'bin', 'A01'], [30, 2, self::HUB, 'bin', 'A01']], DB::table('packages_transitions')->orderBy('bag')->get()->map(fn ($row) => [(int) $row->order_id, (int) $row->bag, (int) $row->office_id, $row->target, $row->location])->all());
        // The page lists the bins with how far each is sorted, and marks the finished one.
        $this->asDispatch()->get('/hub/packages?tab=sort')->assertOk()->assertSeeInOrder(['2</span> of <span id="hub-progress-total">3</span> bags in their bins', 'A01', 'BIN-A01', 'Brooklyn north', 'Ready', '2</span> of 2', 'A02', 'Brooklyn south', '0</span> of 1'], false);
    }

    public function test_the_wrong_bin_and_a_package_without_a_route_are_refused(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 7]);
        $this->order(32, 103);
        $this->publish([30]);
        $this->publish([32]);

        $this->sort('30_1', 'BIN-B07')->assertStatus(422)->assertJson(['message' => 'Wrong bin. Order #30 belongs in bin A01 (route Brooklyn), not in B07.']);
        // At the hub but in no route yet, collected by a route but never at the hub, and not a code at all.
        $this->sort('31_1')->assertNotFound()->assertJson(['message' => 'Order #31 is not in a route that loads at the hub yet. Put it in a route on Route Offers first.']);
        $this->sort('32_1')->assertNotFound();
        $this->sort('hello')->assertNotFound()->assertJson(['message' => 'That is not a package code.']);
        $this->asDispatch()->postJson('/hub/sort', [])->assertStatus(422);

        $this->assertSame(0, DB::table('packages_transitions')->count());
    }

    /** A route taken by driver 20 with the given orders collected or loaded by scanning. */
    private function routeWithPackages(array $orderIds, array $scanned): object
    {
        $offer = $this->takeRoute($orderIds);
        foreach ($scanned as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }

        return $offer;
    }

    private function checkIn(array $form): \Illuminate\Testing\TestResponse
    {
        return $this->asDispatch()->post('/hub/checkout/20', $form);
    }

    private function receive(string $code): \Illuminate\Testing\TestResponse
    {
        return $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => $code]);
    }

    public function test_the_check_in_lists_the_packages_expected_back_by_number_and_the_cash_and_checks(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);                 // delivered below
        $this->order(31, 102);                                        // next day: collected, for the hub
        $this->order(32, 103, ['delivery_time_id' => 2, 'fridge' => 1]); // same day: collected, not delivered yet
        $this->order(33, 104);                                        // next day: never collected
        $this->routeWithPackages([30, 31, 32, 33], ['30_1', '31_1', '32_1']);
        // Order 30 was delivered with a cash co-pay and a check for another one.
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 4, 'finish' => now()]);
        DB::table('routes_priority')->where('order_id', 30)->delete();
        $this->add('cash_log', ['order_id' => 30, 'driver_id' => 20, 'copay' => 25.50, 'method' => 'cash', 'return' => '0']);
        $this->add('cash_log', ['order_id' => 30, 'driver_id' => 20, 'copay' => 40, 'method' => 'check', 'return' => '0']);
        $this->add('cash_log', ['order_id' => 30, 'driver_id' => 20, 'copay' => 99, 'method' => 'cash', 'return' => '1']);

        $page = $this->asDispatch()->get('/hub/checkout/20')->assertOk();

        // Expected back: what the driver carries. Not the delivered order, and not the one never collected.
        $page->assertViewHas('checkout', fn (array $checkout) => [
            array_column($checkout['expected'], 'order_id'), array_column($checkout['expected'], 'reason'), array_column($checkout['expected'], 'service'),
            $checkout['to_collect'], $checkout['cash_expected'], $checkout['check_expected'], $checkout['nothing_expected'],
        ] === [[31, 32], ['Next-day pickup, for sorting', 'Not delivered yet'], ['Next day', 'Same day'], [33], 25.5, 40.0, false]);
        $page->assertSeeInOrder(['Check out Dee Driver', 'In progress', 'Packages expected back: 2', '#31', 'Next-day pickup, for sorting', '#32', 'Refrigerated', 'Not delivered yet', '0 of 1', '$25.50', '$40.00'], false);
        $page->assertDontSee('confirm_zero');
        // Opening the page records nothing.
        $this->assertSame(0, DB::table('driver_settlements')->count());
        // The hub page lists the driver with the same packages and figures.
        $this->asDispatch()->get('/hub/drivers?tab=check-out')->assertOk()->assertSeeInOrder(['Evening: drivers to check out', 'Dee Driver', '#31', '#32', '$25.50', '$40.00', '/hub/checkout/20'], false);
    }

    public function test_each_package_is_scanned_in_and_the_route_closes_when_everything_matches(): void
    {
        $this->order(31, 102, ['count_bags' => 2]);
        $this->order(32, 103);
        $offer = $this->routeWithPackages([31, 32], ['31_1', '31_2', '32_1']);
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 10, 'method' => 'cash', 'return' => '0']);
        $this->assertSame([[2, 0], [2, 0]], DB::table('routes_priority')->where('type', 'office')->get()->map(fn ($row) => [(int) $row->type_pay, (int) $row->pay_value])->all());
        $payouts = DB::table('payouts_driver')->count();

        // A package of two bags is received when both are scanned; the first bag scanned again counts once.
        $this->receive('31_1')->assertSessionHas('success', 'Bag 1 of package #31 received: 1 of 2.');
        $this->receive('31_1')->assertSessionHas('error', 'Bag 1 of package #31 was already scanned. It counts once.');
        $this->assertSame([6, 20], [(int) DB::table('orders')->where('id', 31)->value('statuse_id'), (int) DB::table('orders')->where('id', 31)->value('driver_id')]);
        $this->receive('QM-31_2')->assertSessionHas('success', 'Package #31 received at the hub.');
        // At the hub, under nobody's name, off the route, and waiting for tomorrow's route.
        $this->assertSame([7, null], [(int) DB::table('orders')->where('id', 31)->value('statuse_id'), DB::table('orders')->where('id', 31)->value('driver_id')]);
        $this->assertSame(0, DB::table('routes_priority')->where('order_id', 31)->count());
        $this->assertSame(2, DB::table('packages_transitions')->where(['order_id' => 31, 'target' => 'in', 'driver_id' => 20, 'office_id' => self::HUB])->count());
        // The trip back to the hub is not paid: the hub stop adds a payout of nothing.
        $this->assertSame([[31, 0.0]], DB::table('payouts_driver')->orderBy('id')->skip($payouts)->take(10)->get()->map(fn ($row) => [(int) $row->order_id, (float) $row->amount])->all());
        // Scanned again after it was received: still one handoff.
        $this->receive('31_2')->assertSessionHas('error', 'Package #31 was already scanned in. It counts once.');
        $this->assertSame(2, DB::table('packages_transitions')->where(['order_id' => 31, 'target' => 'in'])->count());

        // One package is still out: the route stays open and says which.
        $this->checkIn(['cash_received' => '10', 'check_received' => '0'])->assertSessionHas('error', 'The route stays open: Package #32 (Next day, Next-day pickup, for sorting) was expected and not scanned in.');
        $this->assertSame(['review', 'accepted', '0'], [DB::table('driver_settlements')->value('status'), DB::table('route_offers')->where('id', $offer->id)->value('status'), (string) DB::table('cash_log')->value('return')]);
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(['Hub check-out: discrepancy', 'The route stays open until this is settled', 'Package #32', 'Received in this check-out', '#31'], false);

        $this->receive('32_1')->assertSessionHas('success', 'Package #32 received at the hub.');
        $this->travel(5)->minutes();
        $this->checkIn(['cash_received' => '10.00', 'check_received' => '0', 'note' => 'All good'])
            ->assertRedirect('/hub/checkout/20')->assertSessionHas('success', 'Dee Driver is checked out and the route is closed. Everything is accounted for.');

        $settlement = DB::table('driver_settlements')->sole();
        $this->assertSame([20, (int) $offer->id, self::HUB, 10.0, 0.0, 10.0, 0.0, 0, 'All good', 'settled', 1, 1, '2026-11-27 09:05:00', '{"31":2,"32":1}', '{"31":[1,2],"32":[1]}', '[]'], [
            (int) $settlement->driver_id, (int) $settlement->route_offer_id, (int) $settlement->office_id, (float) $settlement->cash_expected, (float) $settlement->check_expected,
            (float) $settlement->cash_received, (float) $settlement->check_received, (int) $settlement->packages_missing, $settlement->note, $settlement->status,
            (int) $settlement->created_by, (int) $settlement->closed_by, $settlement->closed_at, $settlement->expected, $settlement->received, $settlement->discrepancies,
        ]);
        // The co-pay is handed in, credited to the person who took it; the route is closed by them, at that time.
        $this->assertSame(['1', 1], [(string) DB::table('cash_log')->value('return'), (int) DB::table('cash_log')->value('admin_id')]);
        $closed = DB::table('route_offers')->where('id', $offer->id)->first();
        $this->assertSame(['closed', 1, '2026-11-27 09:05:00'], [$closed->status, (int) $closed->closed_by, $closed->closed_at]);
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(['Earlier check-outs', 'Root', '$10.00 of $10.00', 'Matched', 'All good'], false);
        // Both orders wait for a route again, and the driver can take another route.
        $this->assertSame([31, 32], \App\Support\RouteOffers::waitingOrders()->orderBy('orders.id')->pluck('orders.id')->all());
        $this->assertFalse(\App\Actions\AcceptRouteOffer::holdsUnfinishedOffer(20));
    }

    public function test_a_wrong_package_and_a_wrong_amount_keep_the_route_open(): void
    {
        $this->order(31, 102);
        $this->order(40, 104, ['statuse_id' => 3, 'driver_id' => 21]);   // another driver's package
        $offer = $this->routeWithPackages([31], ['31_1']);
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 10, 'method' => 'cash', 'return' => '0']);
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 30, 'method' => 'check', 'return' => '0']);
        $payouts = DB::table('payouts_driver')->get()->toArray();

        // Another driver's package, and a number that is no order: flagged, nothing received.
        $this->receive('40_1')->assertSessionHas('error', "Package #40 is not one of this driver's packages. Nothing was received. Set it aside.");
        $this->receive('40_1');
        $this->receive('999')->assertSessionHas('error');
        $this->receive('nonsense')->assertSessionHas('error', 'That is not a package code.');
        $this->assertSame([3, 21], [(int) DB::table('orders')->where('id', 40)->value('statuse_id'), (int) DB::table('orders')->where('id', 40)->value('driver_id')]);
        $this->assertSame(0, DB::table('packages_transitions')->where('target', 'in')->count());
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(["Scanned but not this driver's: 2", 'Package #40', 'Set aside', 'Package #999'], false);

        $this->receive('31_1')->assertSessionHas('success');
        // Everything right but the wrong packages are still flagged.
        $this->checkIn(['cash_received' => '10', 'check_received' => '30'])->assertSessionHas('error');
        $this->assertSame(["Package #40 was scanned but is not one of this driver's packages.", "Package #999 was scanned but is not one of this driver's packages."], json_decode(DB::table('driver_settlements')->value('discrepancies'), true));
        $this->asDispatch()->post('/hub/checkout/20/set-aside', ['order_id' => 40])->assertSessionHas('success');
        $this->asDispatch()->post('/hub/checkout/20/set-aside', ['order_id' => 999]);

        // Five dollars of cash short, and five dollars of checks over: checks do not make up for cash.
        $this->checkIn(['cash_received' => '5', 'check_received' => '35'])->assertSessionHas('error', 'The route stays open: Cash: $10.00 expected, $5.00 handed in. Checks: $30.00 expected, $35.00 handed in.');
        $this->assertSame(['review', 'accepted'], [DB::table('driver_settlements')->value('status'), DB::table('route_offers')->where('id', $offer->id)->value('status')]);
        $this->assertSame(['0', '0'], DB::table('cash_log')->pluck('return')->map(fn ($value) => (string) $value)->all());
        // No difference is taken from the driver's pay.
        $this->assertEquals($payouts, DB::table('payouts_driver')->where('amount', '!=', 0)->get()->toArray());
        $this->asDispatch()->get('/hub/drivers?tab=review')->assertOk()->assertSeeInOrder(['Check-outs with a difference, for a manager', 'Dee Driver', '$5.00 of $10.00', '$35.00 of $30.00', '/hub/checkout/20'], false);
        $this->asDispatch()->get('/hub/routes?tab=transit')->assertOk()->assertSee('Hub check-out: discrepancy');
        // The overview counts the difference in the co-pays; every expected package came back, so none is missing.
        $this->assertSame([0, 1], [\App\Support\HubBoard::counts()['missing_packages'], \App\Support\HubBoard::counts()['copay_discrepancies']]);
        // The driver cannot take another route while this one is open.
        $this->assertTrue(\App\Actions\AcceptRouteOffer::holdsUnfinishedOffer(20));

        // The right amounts close it; one check-out was recorded throughout.
        $this->checkIn(['cash_received' => '10', 'check_received' => '30'])->assertSessionHas('success');
        $this->assertSame(['settled', 'closed', 1], [DB::table('driver_settlements')->value('status'), DB::table('route_offers')->where('id', $offer->id)->value('status'), DB::table('driver_settlements')->count()]);

        $this->checkIn(['cash_received' => '-1', 'check_received' => ''])->assertSessionHasErrors(['cash_received', 'check_received']);
        $this->asDispatch()->get('/hub/checkout/101')->assertNotFound();
    }

    public function test_a_manager_can_close_a_check_in_that_does_not_match_and_the_difference_stays_on_record(): void
    {
        $this->order(31, 102);
        $offer = $this->routeWithPackages([31], ['31_1']);
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 10, 'method' => 'cash', 'return' => '0']);

        // Nothing to reconcile before a difference is recorded.
        $this->asDispatch()->post('/hub/checkout/20/reconcile', ['reconcile_note' => 'Counted twice'])->assertSessionHas('error');
        $this->checkIn(['cash_received' => '5', 'check_received' => '0'])->assertSessionHas('error');
        $this->asDispatch()->post('/hub/checkout/20/reconcile', ['reconcile_note' => ''])->assertSessionHasErrors('reconcile_note');
        // A logist checks drivers in but does not close a difference.
        DB::table('users')->where('id', 1)->update(['role' => 'logist']);
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertDontSee('Reconcile and close');
        $this->asDispatch()->post('/hub/checkout/20/reconcile', ['reconcile_note' => 'Counted twice'])->assertForbidden();
        DB::table('users')->where('id', 1)->update(['role' => 'dispadmin']);

        $this->asDispatch()->post('/hub/checkout/20/reconcile', ['reconcile_note' => 'Driver brings the rest tomorrow'])->assertSessionHas('success');

        $settlement = DB::table('driver_settlements')->sole();
        $this->assertSame(['reconciled', 1, 5.0, 10.0, 1, 'Reconciled: Driver brings the rest tomorrow'], [$settlement->status, (int) $settlement->closed_by, (float) $settlement->cash_received, (float) $settlement->cash_expected, (int) $settlement->packages_missing, $settlement->note]);
        $this->assertStringContainsString('Package #31', $settlement->discrepancies);
        $this->assertSame('closed', DB::table('route_offers')->where('id', $offer->id)->value('status'));
        // The package that was not handed in is still under the driver's name.
        $this->assertSame([6, 20], [(int) DB::table('orders')->where('id', 31)->value('statuse_id'), (int) DB::table('orders')->where('id', 31)->value('driver_id')]);
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(['Earlier check-outs', 'Reconciled', 'Driver brings the rest tomorrow'], false);
    }

    public function test_a_driver_with_nothing_to_hand_in_is_closed_only_with_an_explicit_confirmation(): void
    {
        // At this hub the bins stay in the building, so no bin is expected back either.
        config(['dispatch.hub_bin_return' => false]);
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(33, 104);
        $offer = $this->routeWithPackages([30, 33], ['30_1']);
        // The package from the hub was delivered with no co-pay; the pickup was never made.
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 4, 'finish' => now()]);
        DB::table('routes_priority')->where('order_id', 30)->delete();

        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(['No package is expected from this driver.', 'Never collected', '#33', 'I confirm Dee Driver has no packages, no cash and no checks to hand in.'], false);
        $this->checkIn(['cash_received' => '0', 'check_received' => '0'])->assertSessionHas('error', 'The route stays open: Confirm that the driver has no packages, no cash and no checks to hand in.');
        $this->assertSame('accepted', DB::table('route_offers')->where('id', $offer->id)->value('status'));

        $this->checkIn(['cash_received' => '0', 'check_received' => '0', 'confirm_zero' => '1'])->assertSessionHas('success');

        $settlement = DB::table('driver_settlements')->sole();
        $this->assertSame(['settled', 1, '{}', 0], [$settlement->status, (int) $settlement->zero_confirmed, $settlement->expected, (int) $settlement->packages_missing]);
        $this->assertSame('closed', DB::table('route_offers')->where('id', $offer->id)->value('status'));
        // The pickup that was never made waits for a driver again.
        $this->assertSame([null, 0], [DB::table('orders')->where('id', 33)->value('driver_id'), DB::table('routes_priority')->where('driver_id', 20)->count()]);
        $this->assertSame([33], \App\Support\RouteOffers::waitingOrders()->pluck('orders.id')->all());
    }

    public function test_only_dispatch_uses_the_hub_pages(): void
    {
        DB::table('users')->where('id', 1)->update(['role' => 'medic', 'pharmacy_id' => 1]);

        $this->asDispatch()->get('/hub')->assertForbidden();
        $this->asDispatch()->postJson('/hub/sort', ['code' => '30_1'])->assertForbidden();
        $this->asDispatch()->get('/hub/checkout/20')->assertForbidden();
        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => 0, 'check_received' => 0])->assertForbidden();
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => '30_1'])->assertForbidden();
        $this->asDispatch()->post('/hub/checkout/20/set-aside', ['order_id' => 30])->assertForbidden();
        $this->asDispatch()->post('/hub/checkout/20/reconcile', ['reconcile_note' => 'No reason'])->assertForbidden();
        $this->assertSame(0, DB::table('driver_settlements')->count());
    }

    public function test_the_menu_has_drivers_as_a_link_and_everything_of_the_hub_under_hub(): void
    {
        $page = $this->asDispatch()->get('/hub')->assertOk();

        // Drivers goes straight to the drivers and their routes: a link, with no menu under it.
        $page->assertSee('<a class="nav-link" href="/routes-drivers" id="topnav-drivers">', false);
        $page->assertDontSee('Driver accounts')->assertDontSee('Drivers and their routes')->assertDontSee('aria-labelledby="topnav-drivers"', false);
        // Driver accounts stay where the other accounts are, under Settings.
        $page->assertSee('<a href="/settings/drivers" class="dropdown-item">Drivers</a>', false);
        // Hub has a tab of its own with five entries and no more; the last is for managers.
        $page->assertSeeInOrder(['id="topnav-hub"', 'href="/hub" class="dropdown-item">Overview', 'href="/hub/packages" class="dropdown-item">Packages &amp; Sorting',
            'href="/hub/routes" class="dropdown-item">Routes &amp; Bins', 'href="/hub/drivers" class="dropdown-item">Driver Check-In / Out',
            'href="/hub/settings" class="dropdown-item">Hub Settings', 'href="/dispatching"'], false);
        $this->assertSame(5, substr_count(\Illuminate\Support\Str::between($page->getContent(), 'aria-labelledby="topnav-hub"', 'href="/dispatching"'), 'dropdown-item'));
        // Hub is no longer an entry of the Routes menu.
        $page->assertDontSee('<a href="/hub" class="dropdown-item">Hub</a>', false);

        // Hub Settings are for managers; a dispatcher has the other four; pharmacy staff have no Hub tab.
        $this->add('users', ['id' => 2, 'name' => 'Lee', 'email' => 'lee@example.test', 'phone' => '2', 'role' => 'logist', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 3, 'name' => 'Pat', 'email' => 'pat@example.test', 'phone' => '3', 'role' => 'medic', 'pharmacy_id' => 1, 'isactive' => 1, 'isblocked' => 0]);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(2))->withSession(['user_2fa' => 2])->get('/hub')->assertOk()->assertSee('id="topnav-hub"', false)->assertDontSee('href="/hub/settings"', false);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(3))->withSession(['user_2fa' => 3])->get('/orders/1')->assertOk()->assertDontSee('id="topnav-hub"', false)->assertDontSee('id="topnav-drivers"', false);
    }
}
