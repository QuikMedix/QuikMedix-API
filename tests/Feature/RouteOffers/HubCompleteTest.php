<?php

namespace Tests\Feature\RouteOffers;

use App\Models\User;
use App\Support\HubBoard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * What the owner's brief asked of the hub beyond its five sections: the route bin scanned back
 * in at check-out, hub employees who see the hub and nothing else, refused scans kept with who
 * made them, sorting progress that follows every scanner, bin labels to print, and the whole
 * day walked from receiving to check-out with test records.
 */
class HubCompleteTest extends HubRouteTest
{
    private const string LICENSE = "@\n\x1e\rANSI 636001080002DL00410278ZN03190008DLDAQ123456789\nDCSDRIVER\nDACDEE\nDADQ\nDBA05122028\nDBB01011990\n";

    /** A route from bin A01 with orders 30 and 31, taken by driver 20 and loaded: the bin is out. */
    private function routeOut(): object
    {
        config(['dispatch.hub_check_in' => false]);
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 7]);
        $offer = $this->publish([30, 31]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        foreach (['30_1', '31_1'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }

        return DB::table('route_offers')->where('id', $offer->id)->first();
    }

    private function delivered(int ...$orderIds): void
    {
        DB::table('orders')->whereIn('id', $orderIds)->update(['statuse_id' => 4, 'finish' => now()]);
        DB::table('routes_priority')->whereIn('order_id', $orderIds)->delete();
    }

    private function scanIn(string $code): TestResponse
    {
        return $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => $code]);
    }

    private function settle(array $form = ['cash_received' => '0', 'check_received' => '0']): TestResponse
    {
        return $this->asDispatch()->post('/hub/checkout/20', $form);
    }

    private function binState(string $code): string
    {
        $bin = HubBoard::bins()->firstWhere('code', $code);

        return $bin === null ? 'free' : ($bin->route->bin_state ?? 'free');
    }

    private function hubEmployee(): static
    {
        if (! DB::table('users')->where('id', 3)->exists()) {
            $this->add('users', ['id' => 3, 'name' => 'Hana', 'last_name' => 'Hub', 'email' => 'hana@example.test', 'phone' => '3', 'role' => 'hub', 'isactive' => 1, 'isblocked' => 0, 'office_id' => self::HUB]);
        }
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail(3))->withSession(['user_2fa' => 3]);
    }

    public function test_the_route_bin_is_scanned_back_in_at_check_out_and_the_route_does_not_close_without_it(): void
    {
        $route = $this->routeOut();
        $this->assertSame('A01', $route->bin);
        // Out with the driver: not free for another route.
        $this->assertSame('out', $this->binState('A01'));
        $this->order(32, 103, ['statuse_id' => 7]);
        $this->assertSame('A02', $this->publish([32])->bin);
        $this->delivered(30, 31);

        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(['Route bin to bring back', 'data-bin-due="A01"', 'Not back yet', 'The route does not close without it.'], false)
            ->assertDontSee('I confirm Dee Driver has no packages');
        $this->settle()->assertSessionHas('error', 'The route stays open: Bin A01 went out with the driver and was not scanned back in.');
        $this->assertSame('accepted', DB::table('route_offers')->where('id', $route->id)->value('status'));

        // Another bin is not taken for it; the right one is, once.
        $this->scanIn('BIN-A02')->assertSessionHas('error', "That is bin A02. This driver's route went out with bin A01.");
        $this->assertNull(DB::table('route_offers')->where('id', $route->id)->value('bin_returned_at'));
        $this->scanIn('bin-a01')->assertSessionHas('success', 'Bin A01 is back at the hub.');
        $this->scanIn('BIN-A01')->assertSessionHas('error', 'Bin A01 was already scanned back in. It counts once.');
        $back = DB::table('route_offers')->where('id', $route->id)->first();
        $this->assertSame([now()->toDateTimeString(), 1], [$back->bin_returned_at, (int) $back->bin_returned_by]);
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSee('data-bin-returned', false);
        $this->assertSame('free', $this->binState('A01'));

        $this->settle()->assertSessionHas('success');
        $this->assertSame('closed', DB::table('route_offers')->where('id', $route->id)->value('status'));
        $this->assertNull(DB::table('route_offers')->where('id', $route->id)->value('bin_missing_at'));
        // The bin goes to the next route.
        $this->order(33, 104, ['statuse_id' => 7]);
        $this->assertSame('A01', $this->publish([33])->bin);
    }

    public function test_a_bin_that_did_not_come_back_is_kept_from_other_routes_until_it_is_in_hand_again(): void
    {
        $route = $this->routeOut();
        $this->delivered(30, 31);
        $this->settle()->assertSessionHas('error');
        $this->asDispatch()->post('/hub/checkout/20/reconcile', ['reconcile_note' => 'Bin left in the van, back tomorrow'])->assertSessionHas('success');

        $closed = DB::table('route_offers')->where('id', $route->id)->first();
        $this->assertSame(['closed', true, null], [$closed->status, $closed->bin_missing_at !== null, $closed->bin_returned_at]);
        $this->assertSame('missing', $this->binState('A01'));
        $this->order(32, 103, ['statuse_id' => 7]);
        $this->assertSame('A02', $this->publish([32])->bin);
        $this->asDispatch()->get('/hub/routes?tab=bins')->assertOk()->assertSeeInOrder(['data-bin="A01"', 'Not brought back', 'Dee Driver', 'The bin is back', 'data-bin="A02"', 'Occupied'], false);
        $this->assertSame(2, $this->asDispatch()->getJson('/hub/counts')->json('bins_occupied'));

        // Found the next morning.
        $this->asDispatch()->post('/hub/bins/return', ['route_offer_id' => $route->id])->assertRedirect('/hub/routes?tab=bins')->assertSessionHas('success', 'Bin A01 is back at the hub and free for the next route.');
        $this->assertSame('free', $this->binState('A01'));
        $this->asDispatch()->post('/hub/bins/return', ['route_offer_id' => $route->id])->assertSessionHas('error');
        $this->asDispatch()->post('/hub/bins/return', ['route_offer_id' => 999])->assertNotFound();
    }

    public function test_no_bin_is_asked_for_where_bins_stay_at_the_hub_or_before_the_route_has_left(): void
    {
        // Taken but not loaded: the bin is still in the building.
        config(['dispatch.hub_check_in' => false]);
        $this->order(30, 101, ['statuse_id' => 7]);
        $offer = $this->publish([30]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertDontSee('Route bin to bring back');
        $this->scanIn('BIN-A01')->assertSessionHas('error', 'No bin is expected back from this driver. Bin A01 was not taken in here.');
        $this->assertSame('occupied', $this->binState('A01'));

        // Loaded and gone, at a hub that keeps its bins: free at once, and nothing to scan back.
        $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => '30_1'])->assertOk();
        $this->assertSame('out', $this->binState('A01'));
        config(['dispatch.hub_bin_return' => false]);
        $this->assertSame('free', $this->binState('A01'));
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertDontSee('Route bin to bring back');
    }

    public function test_before_the_migration_no_bin_is_asked_for_and_scans_are_not_written_down(): void
    {
        $route = $this->routeOut();
        Schema::dropIfExists('hub_scans');
        Schema::table('route_offers', fn ($table) => $table->dropColumn(['bin_returned_at', 'bin_returned_by', 'bin_missing_at']));
        // A request looks these up once; the next request looks again.
        $this->app->forgetInstance(\App\Support\HubSetup::class.'.bins');
        $this->app->forgetInstance(\App\Support\HubSetup::class.'.scans');
        $this->delivered(30, 31);

        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertDontSee('Route bin to bring back');
        $this->asDispatch()->postJson('/hub/sort', ['code' => '999_1'])->assertNotFound();
        $this->asDispatch()->get('/hub/packages?tab=exceptions')->assertOk()->assertDontSee('Scans refused today');
        $this->asDispatch()->get('/hub/routes?tab=bins')->assertOk();
        $this->settle(['cash_received' => '0', 'check_received' => '0', 'confirm_zero' => '1'])->assertSessionHas('success');
        $this->assertSame('closed', DB::table('route_offers')->where('id', $route->id)->value('status'));
    }

    public function test_a_hub_employee_opens_the_hub_and_nothing_else(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $route = $this->publish([30]);

        foreach (['/hub', '/hub/packages', '/hub/packages?tab=exceptions', '/hub/routes', '/hub/routes?tab=bins', '/hub/drivers', '/hub/drivers?tab=history', '/hub/checkout/20', '/hub/progress', '/hub/counts', '/profile'] as $page) {
            $this->hubEmployee()->get($page)->assertOk();
        }
        // The work of the hub is theirs.
        $this->hubEmployee()->postJson('/hub/sort', ['code' => '30_1', 'bin' => 'BIN-'.$route->bin])->assertOk()->assertJsonPath('sorted', true);
        $this->hubEmployee()->postJson('/hub/receive-scan', ['code' => '999_1'])->assertNotFound();
        $this->hubEmployee()->post('/hub/attendance/check-in', ['driver_id' => 20, 'note' => 'Phone is off'])->assertSessionHas('success');
        // The dashboard is the hub for them.
        $this->hubEmployee()->get('/')->assertRedirect('/hub');
        $this->hubEmployee()->get('/home')->assertRedirect('/hub');

        // Everything else is closed, whether or not the page names roles of its own.
        foreach (['/hub/settings', '/hub/settings?tab=employees', '/hub/settings/bin-labels', '/orders', '/orders/1/show/30', '/route-offers', '/routes-list', '/routes-drivers', '/routes-list/driver/20', '/dispatching',
            '/settings/users', '/notifications', '/search/json?q=a', '/chat', '/billing/1', '/delivery-calendar', '/offices'] as $page) {
            $this->assertSame(403, $this->hubEmployee()->get($page)->getStatusCode(), $page);
        }
        $this->hubEmployee()->post('/hub/settings/operations', ['hub_check_in' => 0])->assertForbidden();
        $this->hubEmployee()->post('/route-offers', ['order_ids' => [30]])->assertForbidden();
        // Closing a check-out that does not match stays a manager's decision.
        $this->hubEmployee()->post('/hub/checkout/20/reconcile', ['reconcile_note' => 'close it anyway'])->assertForbidden();

        // Their menu is the hub's four sections.
        $menu = $this->hubEmployee()->get('/hub')->assertOk();
        $menu->assertSeeInOrder(['Hello, Hub', 'id="topnav-hub-overview"', 'href="/hub/packages"', 'href="/hub/routes"', 'href="/hub/drivers"'], false);
        foreach (['href="/orders"', 'href="/hub/settings"', 'href="/route-offers"', 'href="/routes-drivers"', 'href="/chat"', 'href="/settings/users"', 'href="/notifications"', 'Dashboard'] as $absent) {
            $menu->assertDontSee($absent, false);
        }
        // Everyone else keeps the search and the notices in the header.
        $this->asDispatch()->get('/hub')->assertOk()->assertSee('href="/notifications"', false)->assertSee('id="topnav-hub"', false);
        // Signing out works.
        $this->hubEmployee()->post('/logout')->assertRedirect();
    }

    public function test_a_manager_makes_an_account_a_hub_employee_and_takes_it_back(): void
    {
        $this->add('users', ['id' => 5, 'name' => 'New', 'last_name' => 'Hire', 'email' => 'new@example.test', 'phone' => '5', 'role' => 'user', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('offices', ['id' => 2, 'name' => 'Queens Hub', 'address' => '1 Queens Blvd', 'location' => '40.7300,-73.8200', 'phone' => '7182222222']);
        $this->order(30, 101);
        $add = fn (string $email, int $hub = 2) => $this->asDispatch()->post('/hub/settings/employees', ['email' => $email, 'hub_office_id' => $hub]);

        $add('new@example.test')->assertRedirect('/hub/settings?tab=employees')->assertSessionHas('success', 'New Hire is now a hub employee: the account opens the hub and nothing else.');
        $this->assertSame(['hub', 2], [DB::table('users')->where('id', 5)->value('role'), (int) DB::table('users')->where('id', 5)->value('office_id')]);
        $this->asDispatch()->get('/hub/settings?tab=employees')->assertOk()->assertSeeInOrder(['Make hub employee', 'data-hub-employee="5"', 'New Hire', 'new@example.test', 'Queens Hub', 'Remove from the hub', 'Others who can use the hub', 'Root'], false);

        // A patient, a driver and an unknown address are not turned into hub employees.
        $add('p101@example.test')->assertSessionHas('error', "Patient101 Test is a patient with orders. A patient's account is not turned into a staff account.");
        $add('dee@example.test')->assertSessionHas('error', 'Dee Driver is a driver. Change that account under Settings first if it should work at the hub.');
        $add('nobody@example.test')->assertSessionHas('error', 'No account has that email. Create the account under Settings, Users first, then add it here.');
        $add('new@example.test', 99)->assertSessionHasErrors('hub_office_id');
        $this->assertSame(['user', 'driver'], [DB::table('users')->where('id', 101)->value('role'), DB::table('users')->where('id', 20)->value('role')]);
        // Asked again, only the hub changes.
        $add('new@example.test', self::HUB)->assertSessionHas('success', 'New Hire is already a hub employee. The hub was saved.');
        $this->assertSame(self::HUB, (int) DB::table('users')->where('id', 5)->value('office_id'));

        $this->asDispatch()->post('/hub/settings/employees/5/remove')->assertRedirect('/hub/settings?tab=employees')->assertSessionHas('success', 'New Hire is no longer a hub employee.');
        $this->assertSame('user', DB::table('users')->where('id', 5)->value('role'));
        $this->asDispatch()->post('/hub/settings/employees/20/remove')->assertNotFound();

        // A dispatcher does not hand out the role.
        $this->add('users', ['id' => 2, 'name' => 'Lee', 'email' => 'lee@example.test', 'phone' => '2', 'role' => 'logist', 'isactive' => 1, 'isblocked' => 0]);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(2))->withSession(['user_2fa' => 2])->post('/hub/settings/employees', ['email' => 'new@example.test', 'hub_office_id' => 2])->assertForbidden();
        $this->assertSame('user', DB::table('users')->where('id', 5)->value('role'));
    }

    public function test_a_refused_scan_is_kept_with_who_made_it_and_listed_under_exceptions(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 1]);
        $route = $this->publish([30]);
        $this->travelTo('2026-11-27 10:15:00');

        // Asking where a package goes moves nothing and is not written down.
        $this->hubEmployee()->postJson('/hub/sort', ['code' => '30_1'])->assertOk();
        $this->assertSame(0, DB::table('hub_scans')->count());
        $this->hubEmployee()->postJson('/hub/sort', ['code' => '30_1', 'bin' => 'BIN-Z09'])->assertStatus(422);
        $this->hubEmployee()->postJson('/hub/receive-scan', ['code' => '31_1'])->assertStatus(409);
        $this->hubEmployee()->postJson('/hub/sort', ['code' => '30_1', 'bin' => 'BIN-'.$route->bin])->assertOk();
        $this->hubEmployee()->postJson('/hub/sort', ['code' => '30_1', 'bin' => 'BIN-'.$route->bin])->assertOk();
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => '31_1'])->assertSessionHas('error');

        $this->assertSame([
            ['sort', '30_1 BIN-Z09', 30, 'refused', 3], ['receive', '31_1', 31, 'refused', 3], ['sort', '30_1 BIN-A01', 30, 'ok', 3], ['sort', '30_1 BIN-A01', 30, 'duplicate', 3], ['checkout', '31_1', 31, 'refused', 1],
        ], DB::table('hub_scans')->orderBy('id')->get()->map(fn (object $scan): array => [$scan->action, $scan->code, (int) $scan->order_id, $scan->result, (int) $scan->staff_id])->all());

        $page = $this->asDispatch()->get('/hub/packages?tab=exceptions')->assertOk();
        $page->assertSeeInOrder(['Scans refused today: 3', 'Check-out', '31_1', 'Root', "is not one of this driver's packages", 'Receiving', '31_1', 'Hana Hub', 'is not with a driver', 'Sorting', '30_1 BIN-Z09', 'Hana Hub', 'Wrong bin.'], false);
        // Yesterday's are not today's.
        $this->travelTo('2026-11-28 08:00:00');
        $this->asDispatch()->get('/hub/packages?tab=exceptions')->assertOk()->assertDontSee('Scans refused today');
    }

    public function test_the_sorting_page_can_follow_what_everyone_scans_and_bin_labels_can_be_printed(): void
    {
        $this->order(30, 101, ['statuse_id' => 7, 'count_bags' => 2]);
        $route = $this->publish([30]);
        $this->asDispatch()->postJson('/hub/sort', ['code' => '30_1', 'bin' => 'BIN-'.$route->bin])->assertOk();

        $this->hubEmployee()->getJson('/hub/progress')->assertOk()->assertExactJson(['sorted' => 1, 'bags' => 2, 'routes' => [['id' => $route->id, 'bin' => 'A01', 'bins' => ['A01'], 'sorted' => 1, 'bags' => 2]]]);
        $this->asDispatch()->get('/hub/packages?tab=sort')->assertOk()->assertSeeInOrder(['data-progress-url="/hub/progress"', 'id="hub-progress-stale" hidden', 'data-bin="A01" data-route="'.$route->id.'" data-bags="2"'], false);

        // Labels are for the bins a manager set up.
        $this->asDispatch()->get('/hub/settings/bin-labels')->assertOk()->assertSee('No bins are set up.');
        $this->asDispatch()->post('/hub/settings/shelves', ['hub_office_id' => self::HUB, 'name' => 'Shelf A', 'kind' => 'regular'])->assertSessionHas('success');
        $this->asDispatch()->post('/hub/settings/bins', ['hub_office_id' => self::HUB, 'codes' => 'B01-B03', 'shelf_id' => DB::table('hub_shelves')->value('id')])->assertSessionHas('success');
        $this->asDispatch()->get('/hub/settings/bin-labels')->assertOk()->assertSeeInOrder(['data-label="B01"', 'alt="BIN-B01"', 'Brooklyn Hub · Shelf A', 'data-label="B02"', 'data-label="B03"'], false)->assertDontSee('data-label="A01"', false);
        $this->asDispatch()->get('/hub/settings?tab=bins')->assertOk()->assertSee('href="/hub/settings/bin-labels"', false);
        $this->asDispatch()->get('/hub/settings?tab=locations')->assertOk()->assertSeeInOrder(['id="hub-location-add"', 'Brooklyn Hub', 'href="/offices/edit/1"'], false);
    }

    /**
     * The brief's last line, with test records: receive packages, sort them into bins, prepare
     * the route, hand the bin to the driver, and reconcile what comes back with the co-pays.
     */
    public function test_one_day_at_the_hub_from_receiving_to_check_out(): void
    {
        $this->travelTo('2026-12-07 06:30:00');
        // A manager sets the hub up: a shelf, a place for the cold packages and for problems, three bins.
        foreach ([['Shelf A', 'regular'], ['Fridge 1', 'fridge'], ['Problem table', 'exception']] as [$name, $kind]) {
            $this->asDispatch()->post('/hub/settings/shelves', ['hub_office_id' => self::HUB, 'name' => $name, 'kind' => $kind])->assertSessionHas('success');
        }
        $this->asDispatch()->post('/hub/settings/bins', ['hub_office_id' => self::HUB, 'codes' => 'B01-B03', 'shelf_id' => DB::table('hub_shelves')->where('kind', 'regular')->value('id')])->assertSessionHas('success');

        // Yesterday's driver (21) brings two next-day pickups; order 30 is refrigerated, order 31 carries a co-pay.
        $this->order(30, 101, ['statuse_id' => 6, 'driver_id' => 21, 'fridge' => 1]);
        $this->order(31, 102, ['statuse_id' => 6, 'driver_id' => 21, 'count_bags' => 2, 'copay' => 20, 'statuse_copay' => 2]);
        foreach (['30_1' => 'received', '31_1' => 'bag', '31_2' => 'received'] as $code => $result) {
            $this->hubEmployee()->postJson('/hub/receive-scan', ['code' => $code])->assertOk()->assertJsonPath('result', $result)->assertJsonPath('driver', 'Sam Second');
        }
        $this->assertSame([7, 7], DB::table('orders')->whereIn('id', [30, 31])->orderBy('id')->pluck('statuse_id')->map(intval(...))->all());

        // Dispatch makes the route; it takes the first bin by itself.
        $route = $this->publish([30, 31]);
        $this->assertSame('B01', $route->bin);
        $this->assertSame(['preparing'], HubBoard::routes()->pluck('stage')->all());

        // Sorting: package, then bin. The refrigerated one is sent to the fridge.
        $this->hubEmployee()->postJson('/hub/sort', ['code' => '30_1'])->assertOk()->assertJsonPath('bin', 'B01')->assertJsonPath('shelf', 'Shelf A')->assertJsonPath('storage', 'Fridge 1');
        $this->hubEmployee()->postJson('/hub/sort', ['code' => '30_1', 'bin' => 'BIN-B02'])->assertStatus(422);
        foreach (['30_1', '31_1', '31_2'] as $code) {
            $this->hubEmployee()->postJson('/hub/sort', ['code' => $code, 'bin' => 'BIN-B01'])->assertOk()->assertJsonPath('sorted', true);
        }
        $this->hubEmployee()->get('/hub/routes?tab=ready')->assertOk()->assertSeeInOrder([$route->code, 'B01', 'Shelf A', '3 of 3'], false);

        // Morning: the driver takes the route, checks in at the hub, shows the license, scans the bin and each package, and starts.
        $this->travelTo('2026-12-07 08:00:00');
        $this->asDriver()->postJson("/api/route-offers/{$route->id}/accept")->assertOk();
        $this->asDriver()->getJson('/api/routes/start')->assertStatus(409);
        $this->asDriver()->postJson('/api/driver/session/check-in', ['latitude' => '40.6401', 'longitude' => '-73.9400'])->assertCreated();
        $this->asDriver()->postJson('/api/driver/session/license', ['barcode' => self::LICENSE])->assertOk();
        $this->asDriver()->postJson('/api/driver/session/bin', ['code' => 'BIN-B02'])->assertStatus(422);
        $this->asDriver()->postJson('/api/driver/session/bin', ['code' => 'BIN-B01'])->assertOk();
        foreach (['30_1', '31_1', '31_2'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }
        $this->asDriver()->getJson('/api/routes/start')->assertOk();
        // The packages are in the driver's hands and the bin is out with them.
        $this->assertSame([20, 20], DB::table('orders')->whereIn('id', [30, 31])->orderBy('id')->pluck('driver_id')->map(intval(...))->all());
        $this->assertSame(3, DB::table('packages_transitions')->where('target', 'load')->where('driver_id', 20)->count());
        $this->assertSame('out', $this->binState('B01'));
        $this->hubEmployee()->get('/hub/routes?tab=transit')->assertOk()->assertSee($route->code);
        $this->hubEmployee()->get('/hub/drivers?tab=check-in')->assertOk()->assertSeeInOrder(['Dee Driver', 'On route'], false);

        // The day: order 31 is delivered and its co-pay taken in cash; the patient of order 30 was not home.
        $this->delivered(31);
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 20, 'method' => 'cash', 'return' => '0']);
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 8]);

        // Evening: back at the hub. The package, the bin and the cash are counted by the hub employee.
        $this->travelTo('2026-12-07 17:00:00');
        $this->hubEmployee()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(['Packages expected back: 1', '#30', 'Undelivered: Patient unavailable', 'Route bin to bring back', 'B01', 'Not back yet', 'Cash expected', '$20.00'], false);
        $this->hubEmployee()->post('/hub/checkout/20', ['cash_received' => '20', 'check_received' => '0'])->assertSessionHas('error');
        $this->assertSame(1, HubBoard::counts()['missing_packages']);
        $this->hubEmployee()->post('/hub/checkout/20/scan', ['code' => '30_1'])->assertSessionHas('success', 'Package #30 received at the hub.');
        $this->hubEmployee()->post('/hub/checkout/20/scan', ['code' => 'BIN-B01'])->assertSessionHas('success', 'Bin B01 is back at the hub: put it on Shelf A.');
        $this->hubEmployee()->post('/hub/checkout/20', ['cash_received' => '20', 'check_received' => '0'])->assertSessionHas('success');

        $settlement = DB::table('driver_settlements')->where('driver_id', 20)->orderByDesc('id')->first();
        $this->assertSame(['settled', 3, 20.0], [$settlement->status, (int) $settlement->closed_by, (float) $settlement->cash_received]);
        $this->assertSame('closed', DB::table('route_offers')->where('id', $route->id)->value('status'));
        $this->assertSame('1', (string) DB::table('cash_log')->where('order_id', 31)->value('return'));
        // The undelivered package is in the building again and waits for a route; the bin is free.
        $this->assertSame([7, null], [(int) DB::table('orders')->where('id', 30)->value('statuse_id'), DB::table('orders')->where('id', 30)->value('driver_id')]);
        $this->assertSame('free', $this->binState('B01'));
        $session = DB::table('driver_sessions')->where('driver_id', 20)->first();
        $this->assertSame(['2026-12-07 08:00:00', '2026-12-07 17:00:00', 3], [$session->checked_in_at, $session->checked_out_at, (int) $session->checked_out_by]);
        $this->hubEmployee()->get('/hub/drivers?tab=history')->assertOk()->assertSeeInOrder(['Dee Driver', 'Brooklyn Hub', 'Checked out'], false);
        $counts = HubBoard::counts();
        $this->assertSame([0, 0, 0, 3, 0], [$counts['pending_checkouts'], $counts['missing_packages'], $counts['copay_discrepancies'], $counts['bins_available'], $counts['bins_occupied']]);
        $this->hubEmployee()->get('/hub/routes?tab=completed')->assertOk()->assertSee($route->code);
    }
}
