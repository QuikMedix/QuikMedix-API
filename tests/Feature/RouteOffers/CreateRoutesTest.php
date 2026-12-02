<?php

namespace Tests\Feature\RouteOffers;

use Illuminate\Support\Facades\DB;
use Tests\Support\FakeMapServices;

/**
 * Create Routes: the day's orders for the map, and the preview of a route before it is published.
 */
class CreateRoutesTest extends HubRouteTest
{
    /** Orders are made at eight on the morning of the test's day unless a test says otherwise. */
    protected function order(int $id, int $patientId, array $values = []): void
    {
        parent::order($id, $patientId, $values + ['created' => '2026-11-27 08:00:00']);
    }

    private function day(string $query = ''): array
    {
        return $this->asDispatch()->get('/routes/create'.$query)->assertOk()->viewData('data');
    }

    private function preview(array $orderIds, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->asDispatch()->postJson('/routes/preview', $more + ['order_ids' => $orderIds, 'hub_office_id' => self::HUB, 'date' => '2026-11-27']);
    }

    public function test_the_map_gets_the_days_orders_the_pharmacies_and_the_hub(): void
    {
        $this->order(30, 101, ['statuse_id' => 7, 'delivery_date' => '2026-11-27']);          // ready at the hub, for today
        $this->order(31, 102, ['delivery_date' => '2026-11-28']);                             // next day: collected today
        $this->order(32, 103, ['delivery_time_id' => 2, 'delivery_date' => '2026-11-27', 'count_bags' => 2, 'fridge' => 1]);
        $this->order(33, 104, ['delivery_time_id' => 3, 'delivery_date' => '2026-11-27']);
        $this->order(34, 101, ['statuse_id' => 7, 'delivery_date' => '2026-11-26']);          // late at the hub: work for today
        $this->order(35, 102, ['statuse_id' => 7, 'delivery_date' => '2026-11-29']);          // at the hub for a later day
        $this->order(36, 103, ['statuse_id' => 4, 'delivery_date' => '2026-11-27']);          // delivered
        $this->order(37, 104, ['delivery_date' => '2026-11-27', 'type_driver' => 2]);         // the pharmacy's own driver

        $page = $this->asDispatch()->get('/routes/create')->assertOk();
        $data = $page->viewData('data');

        $this->assertSame([30, 31, 32, 33, 34], array_column($data['orders'], 'id'));
        $this->assertSame(['hub', 'pharmacy', 'pharmacy', 'pharmacy', 'hub'], array_column($data['orders'], 'at'));
        $this->assertSame(['Next day', 'Next day', 'Same day', 'ASAP', 'Next day'], array_column($data['orders'], 'service'));
        $this->assertSame([false, false, true, true, false], array_column($data['orders'], 'today'));
        $this->assertSame([false, false, false, false, true], array_column($data['orders'], 'overdue'));
        $this->assertSame(['id' => 32, 'service_id' => 2, 'service' => 'Same day', 'today' => true, 'at' => 'pharmacy', 'pharmacy' => 1, 'patient' => 103, 'name' => 'Patient103 Test',
            'address' => '103 Main St 11201', 'location' => '40.6700,-73.9500', 'bags' => 2, 'fridge' => true, 'zone_id' => self::ZONE, 'zone' => 'Brooklyn', 'assignment' => 'unassigned', 'held_by' => null, 'overdue' => false], $data['orders'][2]);
        // One pharmacy with its three packages, each on its own; and the hub.
        $this->assertSame([['id' => 1, 'name' => 'Corner Pharmacy', 'address' => '1 Court St, Brooklyn', 'location' => '40.6500,-73.9500', 'packages' => [31, 32, 33]]], $data['pharmacies']);
        $this->assertSame([['id' => self::HUB, 'name' => 'Brooklyn Hub', 'address' => '100 Hub St, Brooklyn', 'location' => '40.6400,-73.9400']], $data['hubs']);
        $this->assertSame([], $data['missing']);
        $page->assertSeeInOrder(['Create Routes', 'Borough or county', 'Brooklyn, NY', 'Draw freehand', 'Click corners', 'Undo', 'Clear', 'Preview route', 'Publish route'], false);
        $page->assertSee('window.routeBuilderPage', false)->assertSee('/js/route-builder.js', false)->assertDontSee('builder-missing');

        // The day after: the hub order for the 29th is still not due; nothing new was made yet.
        $this->assertSame([30, 31, 32, 33, 34], array_column($this->day('?date=2026-11-28')['orders'], 'id'));
        $this->assertSame([30, 31, 32, 33, 34, 35], array_column($this->day('?date=2026-11-29')['orders'], 'id'));
        // The day before: nothing had been made yet but the order that was already late.
        $this->assertSame([34], array_column($this->day('?date=2026-11-26')['orders'], 'id'));
    }

    public function test_orders_are_filtered_by_area_service_and_who_holds_them(): void
    {
        // Patient 104 lives north of the Brooklyn boundary: their order is in no zone.
        DB::table('users')->where('id', 104)->update(['location' => '40.8000,-73.9500']);
        $this->order(31, 102);
        $this->order(32, 103, ['delivery_time_id' => 2]);
        $this->order(33, 104, ['delivery_time_id' => 3]);
        $this->order(34, 101, ['delivery_time_id' => 2]);
        $this->order(35, 102, ['delivery_time_id' => 2]);
        // 34 is in a published route; 35 was taken by a driver.
        $this->publish([34], ['name' => 'Morning']);
        $taken = $this->publish([35]);
        $this->asDriver()->postJson("/api/route-offers/{$taken->id}/accept")->assertOk();

        $this->assertSame([31, 32, 33], array_column($this->day()['orders'], 'id'));
        $this->assertSame([31, 32], array_column($this->day('?zone='.self::ZONE)['orders'], 'id'));
        $this->assertSame([self::ZONE, self::ZONE, null], array_column($this->day()['orders'], 'zone_id'));
        $this->assertSame([32], array_column($this->day('?service=2')['orders'], 'id'));
        $this->assertSame([[34, 'offered', 'Route BK-1127-01']], array_map(fn (array $order) => [$order['id'], $order['assignment'], $order['held_by']], $this->day('?assignment=offered')['orders']));
        $this->assertSame([[35, 'assigned', 'Dee Driver']], array_map(fn (array $order) => [$order['id'], $order['assignment'], $order['held_by']], $this->day('?assignment=assigned')['orders']));
        $this->assertSame([31, 32, 33, 34, 35], array_column($this->day('?assignment=all')['orders'], 'id'));
        $this->asDispatch()->get('/routes/create?assignment=nonsense')->assertSessionHasErrors('assignment');

        // An order in another route or with a driver cannot be put in a second one: the preview leaves it out and publishing ignores it.
        $this->preview([31, 34, 35])->assertOk()->assertJsonPath('orders', 1)->assertJsonPath('left_out', [34, 35]);
        $this->asDispatch()->post('/route-offers', ['zone_id' => self::ZONE, 'any_zone' => 1, 'hub_office_id' => self::HUB, 'order_ids' => [34, 35]])->assertSessionHas('error');
        $this->assertSame(1, DB::table('route_offer_orders')->where('order_id', 34)->count());
        $this->assertSame(1, DB::table('route_offer_orders')->where('order_id', 35)->count());
    }

    public function test_orders_and_pharmacies_without_coordinates_are_listed_to_be_fixed(): void
    {
        DB::table('users')->where('id', 102)->update(['location' => '']);
        $this->add('pharmacys', ['id' => 2, 'name' => 'Unmapped Pharmacy', 'address' => '9 Lost St', 'location' => '', 'isactive' => 1, 'isblocked' => 0]);
        $this->order(31, 102, ['delivery_time_id' => 2]);
        $this->order(32, 103, ['pharmacy_id' => 2]);

        $page = $this->asDispatch()->get('/routes/create')->assertOk();

        $this->assertSame([
            ['kind' => 'patient', 'id' => 102, 'order_id' => 31, 'name' => 'Patient102 Test', 'address' => '102 Main St 11201', 'fix' => '/patients/1/edit/102'],
            ['kind' => 'pharmacy', 'id' => 2, 'order_id' => null, 'name' => 'Unmapped Pharmacy', 'address' => '9 Lost St', 'fix' => '/pharmacys/edit/2'],
        ], $page->viewData('data')['missing']);
        $page->assertSeeInOrder(['Not on the map: no coordinates', 'Order #31', 'Patient102 Test', '/patients/1/edit/102', 'Pharmacy', 'Unmapped Pharmacy', '/pharmacys/edit/2'], false);
    }

    public function test_the_preview_orders_the_stops_with_the_pickup_before_its_deliveries_and_the_hub_last(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);                 // loaded at the hub
        $this->order(31, 102);                                        // next day: to the hub
        $this->order(32, 103, ['delivery_time_id' => 2, 'count_bags' => 2]);
        $this->order(33, 104, ['delivery_time_id' => 3, 'fridge' => 1]);

        $route = $this->preview([30, 31, 32, 33])->assertOk()->json();

        $this->assertSame([
            [1, 'patient', 'Deliver', 'Patient101 Test', [30], false],
            [2, 'pharmacy', 'Pick up', 'Corner Pharmacy', [31, 32, 33], false],
            [3, 'patient', 'Deliver', 'Patient104 Test', [33], false],     // ASAP before same day
            [4, 'patient', 'Deliver', 'Patient103 Test', [32], false],
            [5, 'office', 'Return to hub', 'Brooklyn Hub', [31], true],
        ], array_map(fn (array $stop) => [$stop['position'], $stop['type'], $stop['action'], $stop['name'], array_column($stop['packages'], 'order_id'), $stop['final']], $route['stops']));
        // One pharmacy visit, three packages; four packages and five bags in all.
        $this->assertSame([1, 3, 4, 5, 4], [$route['pickup_stops'], $route['delivery_stops'], $route['orders'], $route['bags'], $route['paid_stops']]);
        $this->assertSame(['order_id' => 33, 'service' => 'ASAP', 'service_id' => 3, 'bags' => 1, 'fridge' => true], $route['stops'][1]['packages'][2]);
        $this->assertSame(['2:00 PM', 'by 2:00 PM', self::ZONE], [$route['stops'][1]['pickup_by'], $route['pickup_window'], $route['zone_id']]);
        $this->assertSame(['id' => self::HUB, 'name' => 'Brooklyn Hub', 'address' => '100 Hub St, Brooklyn', 'location' => '40.6400,-73.9400'], $route['hub']);
        // Without HERE the miles come from straight lines and the minutes from an assumed speed, the leg to the hub included.
        $this->assertFalse($route['by_road']);
        $this->assertGreaterThan(5, $route['miles']);
        $this->assertGreaterThan(5 * 4, $route['minutes']);

        // A route with nothing for the hub still ends there.
        $ends = $this->preview([33])->json('stops');
        $this->assertSame([['pharmacy', [33]], ['patient', [33]], ['office', []]], array_map(fn (array $stop) => [$stop['type'], array_column($stop['packages'], 'order_id')], $ends));

        $this->asDispatch()->postJson('/routes/preview', ['order_ids' => []])->assertStatus(422);
        DB::table('users')->where('id', 1)->update(['role' => 'medic', 'pharmacy_id' => 1]);
        $this->asDispatch()->postJson('/routes/preview', ['order_ids' => [33]])->assertForbidden();
        $this->asDispatch()->get('/routes/create')->assertForbidden();
    }

    public function test_miles_and_minutes_come_from_the_roads_when_here_is_set_up(): void
    {
        config(['app.hereAccessId' => 'test-id', 'app.hereAccessSecret' => 'test-secret']);
        \Illuminate\Support\Facades\Redis::swap(\Mockery::mock(['get' => 'cached-token', 'setex' => true]));
        FakeMapServices::install();
        FakeMapServices::$legLength = 3219;      // two miles a leg
        FakeMapServices::$legDuration = 600;     // ten minutes a leg
        $this->order(31, 102);
        $this->order(32, 103, ['delivery_time_id' => 2]);

        $route = $this->preview([31, 32])->assertOk()->json();

        // Pharmacy, patient, hub: two legs by road, the one to the hub included; four minutes at each of the three stops.
        $this->assertSame([true, 4.0, 20 + 12], [$route['by_road'], (float) $route['miles'], $route['minutes']]);
        $request = collect(FakeMapServices::$requests)->pluck('url')->first(fn (string $url) => str_contains($url, 'router.hereapi.com'));
        $this->assertStringContainsString('origin=40.65,-73.95', $request);
        $this->assertStringContainsString('via=40.67,-73.95', $request);
        $this->assertStringContainsString('destination=40.64,-73.94', $request);

        // Publishing stores the same figures on the route.
        $offer = $this->publish([31, 32]);
        $this->assertSame([4.0, 32], [(float) $offer->miles, (int) $offer->minutes]);
        // When HERE cannot be reached the route is still previewed, from straight lines.
        FakeMapServices::$unreachableOrigin = '40.65,-73.95';
        $this->order(33, 104, ['delivery_time_id' => 3]);
        $this->assertFalse($this->preview([33])->assertOk()->json('by_road'));
    }

    public function test_a_drivers_offers_still_open_before_the_migration_has_run(): void
    {
        $this->order(31, 102);
        $offer = $this->publish([31]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        // The server as it is when the code is deployed and the migration is not: check-ins have no route yet.
        \Illuminate\Support\Facades\Schema::table('driver_settlements', function ($table): void {
            $table->dropIndex('driver_settlements_route_offer_id_index');
            $table->dropColumn('route_offer_id');
        });
        \Illuminate\Support\Facades\Exceptions::fake();

        $this->asDriver()->getJson('/api/route-offers')->assertOk()->assertJsonPath('mine.status.label', 'Accepted');
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSee('Accepted');
    }
}
