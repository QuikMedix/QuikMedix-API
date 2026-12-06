<?php

namespace Tests\Feature\RouteOffers;

use App\Models\User;
use App\Support\HubBoard;
use App\Support\HubSetup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The hub's five sections: Overview, Packages & Sorting, Routes & Bins, Driver Check-In / Out
 * and Hub Settings.
 *
 * Orders 30 (two bags) and 31 are at the hub and go out on a route from bin A01; order 32 is
 * refrigerated, at the hub, and in no route; order 33 is with the driver.
 */
class HubSectionsTest extends HubRouteTest
{
    /** Not in setUp: the inherited tests make orders of their own. */
    private function stock(): object
    {
        $this->travelTo('2026-12-06 07:00:00');
        $this->order(30, 101, ['statuse_id' => 7, 'count_bags' => 2]);
        $this->order(31, 102, ['statuse_id' => 7, 'delivery_time_id' => 2]);
        $this->order(32, 103, ['statuse_id' => 7, 'fridge' => 1]);
        $offer = $this->publish([30, 31]);

        return DB::table('route_offers')->where('id', $offer->id)->first();
    }

    private function sort(string $code, ?string $bin = null)
    {
        return $this->asDispatch()->postJson('/hub/sort', ['code' => $code, 'bin' => $bin]);
    }

    private function manager(): static
    {
        return $this->asDispatch();
    }

    private function dispatcher(): static
    {
        if (! DB::table('users')->where('id', 2)->exists()) {
            $this->add('users', ['id' => 2, 'name' => 'Lee', 'email' => 'lee@example.test', 'phone' => '2', 'role' => 'logist', 'isactive' => 1, 'isblocked' => 0]);
        }
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail(2))->withSession(['user_2fa' => 2]);
    }

    public function test_the_overview_counts_the_day_and_has_the_four_quick_actions(): void
    {
        $route = $this->stock();
        $this->sort('30_1', 'BIN-'.$route->bin)->assertOk();

        $page = $this->asDispatch()->get('/hub')->assertOk();

        $page->assertSeeInOrder(['Quick actions', 'href="/hub/packages?tab=receive">Receive Packages', 'href="/hub/packages?tab=sort">Start Sorting',
            'href="/hub/drivers?tab=check-in">Driver Check-In', 'href="/hub/drivers?tab=check-out">Driver Check-Out', 'Today at the hub'], false);
        $this->assertSame([
            'received' => 0, 'sorted' => 1,
            // Two bags of the route are still to sort, and the refrigerated package has no bin to go to.
            'awaiting' => 3, 'routes_ready' => 0, 'bins_available' => null, 'bins_occupied' => 1,
            'drivers_checked_in' => 0, 'drivers_on_route' => 0, 'pending_checkouts' => 0, 'missing_packages' => 0, 'copay_discrepancies' => 0,
        ], $page->viewData('counts'));
        $page->assertSee('data-count="sorted">1<', false)->assertSee('data-counts-url="/hub/counts"', false);

        // The page asks for the same numbers again to refresh itself.
        $this->sort('30_2', 'BIN-'.$route->bin)->assertOk();
        $this->sort('31_1', 'BIN-'.$route->bin)->assertOk();
        $this->asDispatch()->getJson('/hub/counts')->assertOk()->assertJsonPath('sorted', 3)->assertJsonPath('awaiting', 1)->assertJsonPath('routes_ready', 1);
    }

    public function test_sorting_names_the_bin_and_its_shelf_and_refuses_what_does_not_belong(): void
    {
        $route = $this->stock();
        DB::table('hub_shelves')->insert([['id' => 1, 'hub_office_id' => self::HUB, 'name' => 'Shelf A', 'kind' => 'regular'], ['id' => 2, 'hub_office_id' => self::HUB, 'name' => 'Fridge 1', 'kind' => 'fridge'], ['id' => 3, 'hub_office_id' => self::HUB, 'name' => 'Problem shelf', 'kind' => 'exception']]);
        DB::table('hub_bins')->insert(['hub_office_id' => self::HUB, 'code' => $route->bin, 'shelf_id' => 1, 'active' => 1]);

        // The package says where it goes; the bin's scan confirms it; a second scan counts once.
        $this->sort('30_1')->assertOk()->assertJsonPath('bin', $route->bin)->assertJsonPath('shelf', 'Shelf A')->assertJsonPath('sorted', false)
            ->assertJsonPath('message', "Put order #30 in bin {$route->bin}, Shelf A (route Brooklyn), then scan the bin.");
        $this->sort('30_1', 'BIN-Z99')->assertStatus(422)->assertJsonPath('bin', $route->bin);
        $this->sort('30_1', 'BIN-'.$route->bin)->assertOk()->assertJsonPath('sorted', true)->assertJsonPath('duplicate', false);
        $this->sort('30_1', 'BIN-'.$route->bin)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('message', "Order #30, bag 1, was already in bin {$route->bin}, Shelf A. It counts once.");
        $this->assertSame(1, DB::table('packages_transitions')->where('target', 'bin')->count());

        // A package in no route goes to the exceptions place; one that is not at the hub cannot be sorted.
        $this->sort('32_1')->assertStatus(404)->assertJsonPath('storage', 'Problem shelf')->assertJsonPath('message', 'Order #32 is not in a route that loads at the hub yet. Put it on Problem shelf and tell dispatch.');
        DB::table('orders')->where('id', 31)->update(['statuse_id' => 3]);
        $this->sort('31_1', 'BIN-'.$route->bin)->assertStatus(409)->assertJsonPath('message', 'Order #31 has not been received at the hub, so it cannot be sorted. Receive it first.');
        $this->assertSame(0, (int) DB::table('route_offer_orders')->where('order_id', 31)->value('sorted_bags'));

        $page = $this->asDispatch()->get('/hub/packages?tab=sort')->assertOk();
        $page->assertSeeInOrder(['id="hub-scan" action="/hub/sort" data-mode="sort"', 'Sorting progress', $route->bin, 'Shelf A', 'BIN-'.$route->bin], false);
    }

    public function test_receiving_takes_a_package_from_the_driver_who_carries_it_and_says_where_it_goes(): void
    {
        $route = $this->stock();
        $this->order(33, 104, ['statuse_id' => 6, 'driver_id' => 20]);
        $receive = fn (string $code) => $this->asDispatch()->postJson('/hub/receive-scan', ['code' => $code]);

        $got = $receive('33_1')->assertOk()->assertJsonPath('result', 'received')->assertJsonPath('driver', 'Dee Driver')->assertJsonPath('next', 'It waits for a route.');
        // It is one record with the driver's check-out: the same scan, counted there.
        $this->assertSame(['33' => [1]], json_decode(DB::table('driver_settlements')->where('driver_id', 20)->value('received'), true));
        $this->assertSame(1, DB::table('packages_transitions')->where('order_id', 33)->where('target', 'in')->count());
        $receive('33_1')->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame(1, DB::table('packages_transitions')->where('order_id', 33)->where('target', 'in')->count());

        // Already in the building: said so, with its bin. Carried by nobody: refused.
        $receive('30_1')->assertOk()->assertJsonPath('result', 'duplicate')->assertJsonPath('bin', $route->bin)->assertJsonPath('next', "Sort it into bin {$route->bin}.");
        $this->order(34, 104, ['statuse_id' => 1]);
        $receive('34_1')->assertStatus(409)->assertJsonPath('result', 'not_carried')->assertJsonPath('message', 'Order #34 is not with a driver, so it cannot be received here. Put it aside and tell dispatch.');
        $receive('999_1')->assertNotFound();
        $receive('hello')->assertNotFound();
        $this->assertSame(7, HubBoard::counts()['received'] + 6);

        $this->asDispatch()->get('/hub/packages')->assertOk()->assertSeeInOrder(['Receive Packages', 'id="hub-scan" action="/hub/receive-scan" data-mode="receive"', 'Ready to scan.'], false);
    }

    public function test_the_inventory_lists_what_is_in_the_building_and_the_exceptions_what_needs_attention(): void
    {
        $route = $this->stock();
        $this->sort('31_1', 'BIN-'.$route->bin)->assertOk();

        $page = $this->asDispatch()->get('/hub/packages?tab=inventory')->assertOk();
        $this->assertSame([[30, 'Awaiting sorting', $route->bin], [31, 'In its bin', $route->bin], [32, 'No route yet', null]],
            $page->viewData('inventory')->map(fn (object $package): array => [(int) $package->id, $package->state, $package->bin])->all());
        // Searching narrows it.
        $this->assertSame([32], $this->asDispatch()->get('/hub/packages?tab=inventory&q=no+route')->viewData('inventory')->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $exceptions = $this->asDispatch()->get('/hub/packages?tab=exceptions')->assertOk()->assertSee('No route yet. Refrigerated: keep cold.');
        $this->assertSame([32], $exceptions->viewData('exceptions')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_routes_move_from_preparing_to_ready_once_every_package_is_in_the_bin(): void
    {
        $route = $this->stock();
        $stage = fn (): string => HubBoard::routes()->firstWhere('id', $route->id)->stage;

        $this->assertSame('preparing', $stage());
        $this->asDispatch()->get('/hub/routes')->assertOk()->assertSeeInOrder(['Preparing', $route->code, 'Brooklyn', $route->bin, '0 of 3', 'Not taken yet', 'Published'], false);
        foreach (['30_1', '30_2', '31_1'] as $code) {
            $this->sort($code, 'BIN-'.$route->bin)->assertOk();
        }
        $this->assertSame('ready', $stage());
        $this->asDispatch()->get('/hub/routes?tab=ready')->assertOk()->assertSeeInOrder([$route->code, $route->bin, '3 of 3'], false);
        $this->asDispatch()->get('/hub/routes')->assertOk()->assertSee('No route here.');
        // Searching by something the route does not have shows nothing.
        $this->asDispatch()->get('/hub/routes?tab=ready&q=queens')->assertOk()->assertSee('No route here.');

        // All Bins: the bin belongs to the route, and is occupied while the route is at the hub.
        $this->asDispatch()->get('/hub/routes?tab=bins')->assertOk()->assertSeeInOrder([$route->bin, 'BIN-'.$route->bin, 'Occupied', $route->code, '3 of 3 sorted'], false);
    }

    public function test_a_manager_sets_up_shelves_and_bins_and_new_routes_take_the_bins_in_order(): void
    {
        $this->travelTo('2026-12-06 07:00:00');
        $this->manager()->post('/hub/settings/shelves', ['hub_office_id' => self::HUB, 'name' => 'Shelf B', 'kind' => 'regular'])->assertRedirect('/hub/settings?tab=shelves');
        $shelf = (int) DB::table('hub_shelves')->value('id');
        $this->manager()->post('/hub/settings/bins', ['hub_office_id' => self::HUB, 'codes' => 'b07-b09', 'shelf_id' => $shelf])->assertSessionHas('success', '3 bins were added.');
        $this->manager()->post('/hub/settings/bins', ['hub_office_id' => self::HUB, 'codes' => 'B08'])->assertSessionHas('success', '0 bins were added.');
        $this->manager()->from('/hub/settings?tab=bins')->post('/hub/settings/bins', ['hub_office_id' => self::HUB, 'codes' => 'B1-C9'])->assertSessionHas('error');
        $this->manager()->from('/hub/settings?tab=bins')->post('/hub/settings/bins', ['hub_office_id' => self::HUB, 'codes' => 'bin seven'])->assertSessionHasErrors('codes');
        $this->assertSame(['B07', 'B08', 'B09'], HubSetup::bins(self::HUB));

        // A new route takes the first bin that is free, and the bin's shelf is known.
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 7]);
        $first = DB::table('route_offers')->where('id', $this->publish([30])->id)->first();
        $second = DB::table('route_offers')->where('id', $this->publish([31])->id)->first();
        $this->assertSame(['B07', 'B08'], [$first->bin, $second->bin]);
        $this->sort('30_1')->assertOk()->assertJsonPath('shelf', 'Shelf B');
        $this->assertSame(['bins_available' => 1, 'bins_occupied' => 2], array_intersect_key(HubBoard::counts(), ['bins_available' => 1, 'bins_occupied' => 1]));

        // A bin with a route in it stays in use; a free one can be taken out and is then skipped.
        $bin = fn (string $code): int => (int) DB::table('hub_bins')->where('code', $code)->value('id');
        $this->manager()->post('/hub/settings/bins/'.$bin('B07'), ['shelf_id' => $shelf, 'active' => 0])->assertSessionHas('error', 'Bin B07 has a route in it. It can be taken out of use when the route has left.');
        $this->manager()->post('/hub/settings/bins/'.$bin('B09'), ['shelf_id' => '', 'active' => 0])->assertSessionHas('success', 'Bin B09 was saved.');
        $this->assertSame(['B07', 'B08'], HubSetup::bins(self::HUB));
        // A shelf with bins on it stays.
        $this->manager()->post("/hub/settings/shelves/$shelf/remove")->assertSessionHas('error');
        $this->assertDatabaseCount('hub_shelves', 1);

        $page = $this->manager()->get('/hub/settings?tab=bins')->assertOk();
        $page->assertSeeInOrder(['Bin configuration', 'B07', 'Occupied by '.$first->code, 'B09', 'Out of use'], false);
        foreach (['locations' => 'Brooklyn Hub', 'shelves' => 'Shelf B', 'employees' => 'Hub employees', 'operations' => 'Operational settings'] as $tab => $shows) {
            $this->manager()->get("/hub/settings?tab=$tab")->assertOk()->assertSee($shows);
        }
    }

    public function test_a_manager_changes_the_operating_settings_and_they_apply_at_once(): void
    {
        $this->assertSame([500, true], [config('dispatch.hub_radius_feet'), config('dispatch.hub_check_in')]);

        $this->manager()->post('/hub/settings/operations', ['hub_check_in' => 0, 'hub_bin_return' => 1, 'hub_radius_feet' => 900, 'arrive_radius_feet' => 200, 'license_warning_days' => 45])
            ->assertRedirect('/hub/settings?tab=operations')->assertSessionHas('success');

        $this->assertSame(['arrive_radius_feet' => '200', 'hub_bin_return' => '1', 'hub_check_in' => '0', 'hub_radius_feet' => '900', 'license_warning_days' => '45'], DB::table('hub_settings')->orderBy('key')->pluck('value', 'key')->all());
        $this->assertSame([900, false, 200, 45], [config('dispatch.hub_radius_feet'), config('dispatch.hub_check_in'), config('dispatch.arrive_radius_feet'), config('dispatch.license_warning_days')]);
        // The next request starts from the configuration files and puts the saved values over them.
        config(['dispatch.hub_radius_feet' => 500, 'dispatch.hub_check_in' => true]);
        HubSetup::apply();
        $this->assertSame([900, false], [config('dispatch.hub_radius_feet'), config('dispatch.hub_check_in')]);
        $this->manager()->get('/hub/settings?tab=operations')->assertOk()->assertSee('value="900"', false)->assertSee('Saved here.');

        // Out of range is refused and changes nothing.
        $this->manager()->from('/hub/settings?tab=operations')->post('/hub/settings/operations', ['hub_check_in' => 1, 'hub_bin_return' => 1, 'hub_radius_feet' => 5, 'arrive_radius_feet' => 200, 'license_warning_days' => 45])->assertSessionHasErrors('hub_radius_feet');
        $this->assertSame('900', DB::table('hub_settings')->where('key', 'hub_radius_feet')->value('value'));
    }

    public function test_hub_settings_are_for_managers_and_the_other_sections_for_everyone_at_the_hub(): void
    {
        foreach (['/hub', '/hub/packages', '/hub/routes', '/hub/drivers'] as $page) {
            $this->dispatcher()->get($page)->assertOk();
        }
        $this->dispatcher()->get('/hub/settings')->assertForbidden();
        $this->dispatcher()->post('/hub/settings/operations', ['hub_check_in' => 0, 'hub_bin_return' => 1, 'hub_radius_feet' => 900, 'arrive_radius_feet' => 200, 'license_warning_days' => 45])->assertForbidden();
        $this->dispatcher()->post('/hub/settings/bins', ['hub_office_id' => self::HUB, 'codes' => 'A01'])->assertForbidden();
        $this->assertDatabaseCount('hub_settings', 0);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(20))->withSession(['user_2fa' => 20])->get('/hub/packages')->assertForbidden();
    }

    public function test_before_the_migration_the_hub_works_as_it_did(): void
    {
        $route = $this->stock();
        foreach (['hub_settings', 'hub_bins', 'hub_shelves'] as $table) {
            Schema::drop($table);
        }
        $this->app->forgetInstance(HubSetup::class.'.ready');
        \Illuminate\Support\Facades\Cache::flush();

        $this->assertSame('A01', $route->bin);
        $this->sort('30_1', 'BIN-A01')->assertOk()->assertJsonPath('shelf', null)->assertJsonPath('sorted', true);
        foreach (['/hub', '/hub/packages?tab=sort', '/hub/packages?tab=exceptions', '/hub/routes?tab=bins', '/hub/drivers', '/hub/settings', '/hub/settings?tab=bins', '/hub/settings?tab=operations'] as $page) {
            $this->manager()->get($page)->assertOk();
        }
        $this->manager()->get('/hub/settings?tab=bins')->assertSee('cannot be saved yet');
        $this->manager()->post('/hub/settings/operations', ['hub_check_in' => 0, 'hub_bin_return' => 1, 'hub_radius_feet' => 900, 'arrive_radius_feet' => 200, 'license_warning_days' => 45])->assertStatus(503);
        HubSetup::apply();
        $this->assertSame(500, config('dispatch.hub_radius_feet'));
    }
}
