<?php

namespace Tests\Feature\RouteOffers;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Two hubs, and the hub pages showing one of them or both.
 *
 * Order 30 is at Brooklyn Hub (1) in a route from its bin A01; order 31 is at Queens Hub (2) in
 * a route from that hub's bin A01. Order 32 was scanned in at Queens and has no route; order 33
 * is in a building, nobody knows which.
 */
class HubFilterTest extends HubRouteTest
{
    private const QUEENS = 2;

    /**
     * Not in setUp: the inherited tests make orders of their own.
     *
     * @return array{0: object, 1: object} the Brooklyn route and the Queens route
     */
    private function twoHubs(): array
    {
        config(['dispatch.hub_check_in' => false]);
        $this->add('offices', ['id' => self::QUEENS, 'name' => 'Queens Hub', 'address' => '1 Queens Blvd', 'location' => '40.7300,-73.8200', 'phone' => '7182222222']);
        foreach ([30 => 101, 31 => 102, 32 => 103, 33 => 104] as $order => $patient) {
            $this->order($order, $patient, ['statuse_id' => 7]);
        }
        $this->add('packages_transitions', ['order_id' => 32, 'office_id' => self::QUEENS, 'target' => 'in', 'bag' => 1, 'created' => now()]);
        $brooklyn = $this->publish([30]);
        $queens = $this->publish([31], ['hub_office_id' => self::QUEENS]);
        $this->assertSame([1, 'A01', self::QUEENS, 'A01'], [(int) $brooklyn->hub_office_id, $brooklyn->bin, (int) $queens->hub_office_id, $queens->bin]);

        return [$brooklyn, $queens];
    }

    private function page(string $url): TestResponse
    {
        return $this->asDispatch()->get($url)->assertOk();
    }

    /**
     * @return list<int> the orders listed
     */
    private function inventory(string $url = '/hub/packages?tab=inventory'): array
    {
        return $this->page($url)->viewData('inventory')->pluck('id')->map(intval(...))->all();
    }

    public function test_with_one_hub_there_is_nothing_to_choose(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $route = $this->publish([30]);

        $this->page('/hub')->assertDontSee('id="hub-filter"', false);
        // Asking for a hub changes nothing.
        $this->page('/hub/routes?hub=1')->assertDontSee('id="hub-filter"', false)->assertSee($route->code);
    }

    public function test_choosing_a_hub_narrows_every_section_and_stays_chosen(): void
    {
        [$brooklyn, $queens] = $this->twoHubs();

        // Every hub to begin with, and the choice on every section but Hub Settings.
        $this->page('/hub/routes')->assertSeeInOrder(['id="hub-filter"', 'href="/hub/routes?hub=all&amp;tab=preparing" class="active" data-hub="all"', 'Brooklyn Hub', 'Queens Hub', $queens->code, $brooklyn->code], false);
        foreach (['/hub', '/hub/packages', '/hub/drivers'] as $url) {
            $this->page($url)->assertSee('id="hub-filter"', false);
        }
        $this->page('/hub')->assertSee('href="/hub?hub=2"', false);
        $this->page('/hub/settings')->assertDontSee('id="hub-filter"', false);
        $this->assertSame([2, 4], [$this->asDispatch()->getJson('/hub/counts')->json('bins_occupied'), $this->asDispatch()->getJson('/hub/counts')->json('awaiting')]);
        $this->assertSame([30, 31, 32, 33], $this->inventory());

        // Queens: its route, its bin, its packages, and the package nobody can place.
        $this->page('/hub/routes?hub=2&tab=preparing')->assertSee($queens->code)->assertDontSee($brooklyn->code)->assertSee('href="/hub/routes?hub=2&amp;tab=preparing" class="active" data-hub="2"', false);
        // No hub in the address any more: the choice was kept.
        $bins = $this->page('/hub/routes?tab=bins')->viewData('bins');
        $this->assertSame([[self::QUEENS, 'A01', $queens->code]], $bins->map(fn (object $bin): array => [(int) $bin->hub_office_id, $bin->code, $bin->route->code])->all());
        $this->assertSame([$queens->id], $this->page('/hub/packages?tab=sort')->viewData('routes')->pluck('id')->all());
        $this->assertSame([$queens->id], collect($this->asDispatch()->getJson('/hub/progress')->json('routes'))->pluck('id')->all());
        $this->assertSame([31, 32, 33], $this->inventory());
        $this->assertSame([32, 33], $this->page('/hub/packages?tab=exceptions')->viewData('exceptions')->pluck('id')->map(intval(...))->all());
        $counts = $this->asDispatch()->getJson('/hub/counts')->json();
        $this->assertSame([1, 3, 0], [$counts['bins_occupied'], $counts['awaiting'], $counts['sorted']]);
        // A scan at Queens counts at Queens.
        $this->asDispatch()->postJson('/hub/sort', ['code' => '31_1', 'bin' => 'BIN-A01'])->assertOk();
        $this->assertSame([1, 1, 2], [$this->asDispatch()->getJson('/hub/counts')->json('sorted'), $this->asDispatch()->getJson('/hub/counts')->json('routes_ready'), $this->asDispatch()->getJson('/hub/counts')->json('awaiting')]);

        // Brooklyn: the other half. The scan at Queens is not Brooklyn's.
        $this->assertSame([30, 33], $this->inventory('/hub/packages?tab=inventory&hub=1'));
        $this->page('/hub/routes')->assertSee($brooklyn->code)->assertDontSee($queens->code);
        $counts = $this->asDispatch()->getJson('/hub/counts')->json();
        $this->assertSame([0, 0, 2], [$counts['sorted'], $counts['routes_ready'], $counts['awaiting']]);
        // A hub that does not exist is not a choice; "All hubs" is.
        $this->page('/hub/routes?hub=99')->assertSee($brooklyn->code)->assertDontSee($queens->code);
        $this->assertSame(['preparing' => 1, 'ready' => 0], array_slice($this->page('/hub/routes?hub=99')->viewData('counts'), 0, 2));
        // The Queens route is sorted by now, so it is under Ready for Pickup.
        $this->assertSame(['preparing' => 1, 'ready' => 1], array_slice($this->page('/hub/routes?hub=all')->viewData('counts'), 0, 2));
        $this->page('/hub/routes?tab=ready')->assertSee($queens->code);
        $this->assertSame(1, $this->asDispatch()->getJson('/hub/counts')->json('sorted'));
    }

    public function test_a_package_of_another_hubs_route_is_not_sorted_at_the_hub_chosen(): void
    {
        [, $queens] = $this->twoHubs();
        $sort = fn (string $code, ?string $bin = null) => $this->asDispatch()->postJson('/hub/sort', ['code' => $code, 'bin' => $bin]);
        $this->page('/hub?hub=1');

        // Both hubs have a bin A01: the bin's code alone would let this through.
        $sort('31_1')->assertStatus(409)->assertJsonPath('message', "Order #31 is in route {$queens->name} at Queens Hub, not at this hub. It is not sorted here.");
        $sort('31_1', 'BIN-A01')->assertStatus(409);
        $this->assertSame(0, DB::table('packages_transitions')->where('order_id', 31)->where('target', 'bin')->count());
        $sort('30_1', 'BIN-A01')->assertOk();
        // The refused scans are Brooklyn's, and are listed there and not at Queens.
        $this->assertSame([[1, 'refused'], [1, 'refused'], [1, 'ok']], DB::table('hub_scans')->orderBy('id')->get()->map(fn (object $scan): array => [(int) $scan->hub_office_id, $scan->result])->all());
        $this->page('/hub/packages?tab=exceptions')->assertSee('Scans refused today: 2');
        $this->page('/hub/packages?tab=exceptions&hub=2')->assertDontSee('Scans refused today');

        // With every hub shown the person is not standing at one hub, and the route's own bin decides. A scan refused then names no hub and is listed at each.
        $this->page('/hub?hub=all');
        $sort('31_1', 'BIN-A01')->assertOk()->assertJsonPath('sorted', true);
        $sort('31_1', 'BIN-Z09')->assertStatus(422);
        $this->assertNull(DB::table('hub_scans')->orderByDesc('id')->value('hub_office_id'));
        $this->page('/hub/packages?tab=exceptions')->assertSee('Scans refused today: 3');
        $this->page('/hub/packages?tab=exceptions&hub=2')->assertSee('Scans refused today: 1');
    }

    public function test_before_the_migration_a_refused_scan_names_no_hub_and_is_listed_at_each(): void
    {
        $this->twoHubs();
        \Illuminate\Support\Facades\Schema::table('hub_scans', fn ($table) => $table->dropColumn('hub_office_id'));
        $this->app->forgetInstance(\App\Support\HubSetup::class.'.scan hub');
        $this->page('/hub?hub=1');

        $this->asDispatch()->postJson('/hub/sort', ['code' => '31_1'])->assertStatus(409);
        $this->assertSame(1, DB::table('hub_scans')->count());
        $this->page('/hub/packages?tab=exceptions')->assertSee('Scans refused today: 1');
        $this->page('/hub/packages?tab=exceptions&hub=2')->assertSee('Scans refused today: 1');
    }

    public function test_drivers_are_listed_at_the_hub_of_their_route(): void
    {
        [$brooklyn, $queens] = $this->twoHubs();
        $this->travelTo('2026-12-09 08:00:00');
        $this->asDriver(20)->postJson("/api/route-offers/{$brooklyn->id}/accept")->assertOk();
        $this->asDriver(21)->postJson("/api/route-offers/{$queens->id}/accept")->assertOk();
        // A third driver holds a co-pay and is on no route.
        $this->add('users', ['id' => 22, 'name' => 'Cal', 'last_name' => 'Cash', 'email' => 'cal@example.test', 'phone' => '22', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('cash_log', ['order_id' => 33, 'driver_id' => 22, 'copay' => 5, 'method' => 'cash', 'return' => '0']);
        foreach ([20, 21] as $driver) {
            $this->asDispatch()->post('/hub/attendance/check-in', ['driver_id' => $driver, 'note' => 'Phone is off today'])->assertSessionHas('success');
        }
        $this->assertSame([1, self::QUEENS], DB::table('driver_sessions')->orderBy('driver_id')->pluck('hub_office_id')->map(intval(...))->all());
        $names = fn (string $url, string $what) => $this->page($url)->viewData($what)->map(fn (object $row): string => trim(($row->driver ?? $row->name).' '.($row->last_name ?? '')))->all();

        $this->assertSame(['Cal Cash', 'Dee Driver', 'Sam Second'], $names('/hub/drivers?tab=check-out', 'checkouts'));
        $this->assertSame(['Dee Driver', 'Sam Second'], $names('/hub/drivers?tab=check-in', 'sessions'));
        // Queens: its driver, and the driver who belongs to no hub.
        $this->assertSame(['Cal Cash', 'Sam Second'], $names('/hub/drivers?tab=check-out&hub=2', 'checkouts'));
        $this->assertSame(['Sam Second'], $names('/hub/drivers?tab=check-in', 'sessions'));
        $this->assertSame(['Sam Second'], $names('/hub/drivers?tab=history&date=2026-12-09', 'sessions'));
        $this->assertSame(1, $this->asDispatch()->getJson('/hub/counts')->json('drivers_checked_in'));
        $file = array_map('str_getcsv', explode("\n", trim($this->asDispatch()->get('/hub/attendance/export?date=2026-12-09')->assertOk()->getContent())));
        $this->assertSame([2, 'Sam Second'], [count($file), $file[1][1]]);
        // A check-out with a difference is reviewed at the hub it was made at.
        $this->asDispatch()->post('/hub/checkout/21', ['cash_received' => '9', 'check_received' => '0'])->assertSessionHas('error');
        $this->assertSame([self::QUEENS], DB::table('driver_settlements')->pluck('office_id')->map(intval(...))->all());
        $this->assertCount(1, $this->page('/hub/drivers?tab=review')->viewData('reviews'));
        $this->assertSame(1, $this->asDispatch()->getJson('/hub/counts')->json('copay_discrepancies'));

        // Brooklyn.
        $this->assertSame(['Cal Cash', 'Dee Driver'], $names('/hub/drivers?tab=check-out&hub=1', 'checkouts'));
        $this->assertSame(['Dee Driver'], $names('/hub/drivers?tab=check-in', 'sessions'));
        $this->assertCount(0, $this->page('/hub/drivers?tab=review')->viewData('reviews'));
        $this->assertSame(0, $this->asDispatch()->getJson('/hub/counts')->json('copay_discrepancies'));
    }

    public function test_a_hub_employee_starts_at_the_hub_they_work_at(): void
    {
        [$brooklyn, $queens] = $this->twoHubs();
        $this->add('users', ['id' => 3, 'name' => 'Hana', 'last_name' => 'Hub', 'email' => 'hana@example.test', 'phone' => '3', 'role' => 'hub', 'isactive' => 1, 'isblocked' => 0, 'office_id' => self::QUEENS]);
        $hana = function (string $url): TestResponse {
            $this->app['auth']->forgetGuards();

            return $this->actingAs(User::findOrFail(3))->withSession(['user_2fa' => 3])->get($url)->assertOk();
        };

        $hana('/hub/routes')->assertSee($queens->code)->assertDontSee($brooklyn->code)->assertSee('class="active" data-hub="2"', false);
        $this->assertSame(1, $hana('/hub')->viewData('counts')['bins_occupied']);
        // They can look at the other hub, or at both, and that stays.
        $hana('/hub/routes?hub=all')->assertSee($queens->code)->assertSee($brooklyn->code);
        $hana('/hub/routes')->assertSee($brooklyn->code)->assertSee('class="active" data-hub="all"', false);
        $hana('/hub/routes?hub=1')->assertSee($brooklyn->code)->assertDontSee($queens->code);
    }
}
