<?php

namespace Tests\Feature\RouteOffers;

use Illuminate\Support\Facades\DB;

/**
 * The driver scans every package: at the pharmacy when collecting, and at the hub when loading.
 * Each scan says what kind of order it is and what to do with it.
 */
class DriverScanTest extends HubRouteTest
{
    private function scan(string $code, int $driverId = 20): \Illuminate\Testing\TestResponse
    {
        return $this->asDriver($driverId)->postJson('/api/orders/qr_scaned', ['order_id' => $code]);
    }

    private function takeRoute(array $orderIds, int $driverId = 20): object
    {
        $offer = $this->publish($orderIds);
        $this->asDriver($driverId)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();

        return $offer;
    }

    private function statusOf(int $orderId): int
    {
        return (int) DB::table('orders')->where('id', $orderId)->value('statuse_id');
    }

    public function test_a_scan_at_the_pharmacy_says_what_kind_of_order_it_is_and_what_to_do_with_it(): void
    {
        $this->order(31, 101);                                              // next day
        $this->order(32, 102, ['delivery_time_id' => 2]);                  // same day
        $this->order(33, 103, ['delivery_time_id' => 3, 'fridge' => 1]);   // ASAP, refrigerated
        $this->order(34, 104, ['delivery_time_id' => 4]);                  // urgent
        $this->takeRoute([31, 32, 33, 34]);

        $answers = collect(['31_1', '32_1', '33_1', '34_1'])->map(fn (string $code) => $this->scan($code)->assertOk()->json());

        $this->assertSame([
            ['Order was changed', 31, 'Next day', false, 'hub', 'Bring to hub', 'blue', false],
            ['Order was changed', 32, 'Same day', true, 'patient', 'Deliver today', 'orange', false],
            ['Order was changed', 33, 'ASAP', true, 'patient', 'Priority delivery', 'red', true],
            ['Order was changed', 34, 'Urgent', true, 'patient', 'Priority delivery', 'red', false],
        ], $answers->map(fn (array $a) => [$a['message'], $a['order_id'], $a['delivery_time'], $a['deliver_today'], $a['destination'], $a['instruction'], $a['color'], $a['fridge']])->all());
        // The tally after each scan: bags scanned of bags expected at this pharmacy.
        $this->assertSame([[1, 4], [2, 4], [3, 4], [4, 4]], $answers->map(fn (array $a) => [$a['progress']['scanned_bags'], $a['progress']['expected_bags']])->all());
        $this->assertSame([], $answers->last()['progress']['waiting']);
    }

    public function test_a_next_day_order_becomes_picked_up_and_only_todays_patients_are_told(): void
    {
        $this->order(31, 101);
        $this->order(32, 102, ['delivery_time_id' => 2]);
        $this->takeRoute([31, 32]);

        $this->scan('31_1')->assertOk();
        $this->scan('32_1')->assertOk();

        // Next day: picked up, on its way to the hub. Same day: on its way to the patient.
        $this->assertSame([6, 3], [$this->statusOf(31), $this->statusOf(32)]);
        // Both pickups are done, so the pharmacy stop is gone; the delivery and the hub drop remain.
        $this->assertSame([['patient', 102, '32'], ['office', self::HUB, '31']], $this->stops());
        // The route has not started, so nobody was texted yet: patients hear when it starts.
        $this->assertSame([], $this->texts);
        // The collected stops are logged and counted for pay, still waiting for the route's rate.
        $this->assertSame([31, 32], DB::table('routes_priority_logs')->where('type', 'pharmacy')->orderBy('order_id')->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([-1.0, -1.0], DB::table('payouts_driver')->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
    }

    public function test_an_order_of_several_bags_is_collected_when_every_bag_is_scanned_and_a_bag_counts_once(): void
    {
        $this->order(31, 101, ['count_bags' => 2, 'delivery_time_id' => 2]);
        $this->takeRoute([31]);

        $first = $this->scan('31_1')->assertOk()->json();
        $again = $this->scan('31_1')->assertOk()->json();

        $this->assertSame([false, 1, true, 1, 1], [$first['duplicate'], $first['count_scanned'], $again['duplicate'], $again['count_scanned'], DB::table('packages_transitions')->count()]);
        $this->assertSame([['order_id' => 31, 'bags' => 2, 'scanned_bags' => 1, 'delivery_time' => 'Same day']], $again['progress']['waiting']);
        $this->assertSame('pharmacy', $this->stops()[0][0]);

        $second = $this->scan('31_2')->assertOk()->json();

        $this->assertSame([2, 2, []], [$second['progress']['scanned_bags'], $second['progress']['expected_bags'], $second['progress']['waiting']]);
        $this->assertSame([['patient', 101, '31']], $this->stops());
        $custody = DB::table('packages_transitions')->orderBy('bag')->get()->map(fn ($row) => [(int) $row->order_id, (int) $row->driver_id, (int) $row->pharmacy_id, (int) $row->bag, $row->target])->all();
        $this->assertSame([[31, 20, 1, 1, 'pickup'], [31, 20, 1, 2, 'pickup']], $custody);
    }

    public function test_loading_at_the_hub_scans_each_package_out_and_counts_the_load(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 7, 'delivery_time_id' => 2]);
        $this->order(32, 103);
        $this->takeRoute([30, 31, 32]);

        $first = $this->scan('30_1')->assertOk()->json();

        $this->assertSame(['patient', 'Deliver', 'blue', 1, 2], [$first['destination'], $first['instruction'], $first['color'], $first['progress']['scanned_bags'], $first['progress']['expected_bags']]);
        $this->assertSame([['order_id' => 31, 'bags' => 1, 'scanned_bags' => 0, 'delivery_time' => 'Same day']], $first['progress']['waiting']);
        $this->scan('31_1')->assertOk()->assertJsonPath('progress.scanned_bags', 2)->assertJsonPath('progress.waiting', []);
        // Loaded packages are on their way; the order still at the pharmacy is untouched; loading removes no stop.
        $this->assertSame([3, 3, 1], [$this->statusOf(30), $this->statusOf(31), $this->statusOf(32)]);
        $this->assertCount(4, DB::table('routes_priority')->get());
        $this->assertSame([[self::HUB, 'load'], [self::HUB, 'load']], DB::table('packages_transitions')->get()->map(fn ($row) => [(int) $row->office_id, $row->target])->all());
    }

    public function test_a_package_handed_over_that_was_not_on_the_list_joins_the_route(): void
    {
        $this->order(31, 101);
        $this->order(32, 102);
        $this->takeRoute([31, 32]);
        // Entered by the pharmacy after the route was made: one for today, one for tomorrow.
        $this->order(40, 103, ['delivery_time_id' => 3]);
        $this->order(41, 104);

        $asap = $this->scan('40_1')->assertOk()->json();
        $nextDay = $this->scan('41_1')->assertOk()->json();

        $this->assertSame([['patient', 'Priority delivery'], ['hub', 'Bring to hub']], [[$asap['destination'], $asap['instruction']], [$nextDay['destination'], $nextDay['instruction']]]);
        $this->assertSame([[20, 3], [20, 6]], [[(int) DB::table('orders')->where('id', 40)->value('driver_id'), $this->statusOf(40)], [(int) DB::table('orders')->where('id', 41)->value('driver_id'), $this->statusOf(41)]]);
        // The ASAP delivery is the next stop after the pickup; the next-day order rides to the hub with the others.
        $this->assertSame([['pharmacy', 1, '31,32'], ['patient', 103, '40'], ['office', self::HUB, '31,32,41']], $this->stops());
        // Both now belong to the route the driver took.
        $this->assertSame([40 => 'deliver', 41 => 'to_hub'], DB::table('route_offer_orders')->whereIn('order_id', [40, 41])->orderBy('order_id')->pluck('leg', 'order_id')->all());
    }

    public function test_a_package_that_is_not_the_drivers_to_take_is_refused(): void
    {
        $this->order(31, 101);
        $this->takeRoute([31]);
        // Another pharmacy's order, an order another driver has, and a code that is no order.
        $this->add('pharmacys', ['id' => 2, 'name' => 'Other Pharmacy', 'address' => '2 Elm St', 'location' => '40.6600,-73.9600']);
        $this->order(50, 102, ['pharmacy_id' => 2]);
        $this->order(51, 103, ['driver_id' => 21]);

        foreach (['50_1', '51_1', '999_1'] as $code) {
            $this->scan($code)->assertStatus(400)->assertExactJson(['message' => 'You cannot changed this order', 'errors' => 'Forbidden']);
        }
        $this->scan('nonsense')->assertStatus(400)->assertJson(['errors' => 'Bad Request']);
        $this->assertSame([null, 21], [DB::table('orders')->where('id', 50)->value('driver_id'), (int) DB::table('orders')->where('id', 51)->value('driver_id')]);
        $this->assertSame(0, DB::table('packages_transitions')->count());
    }

    public function test_a_scan_after_delivery_changes_nothing(): void
    {
        $this->order(31, 101, ['delivery_time_id' => 2]);
        $this->takeRoute([31]);
        $this->scan('31_1')->assertOk();
        DB::table('orders')->where('id', 31)->update(['statuse_id' => 4]);

        $this->scan('31_1')->assertOk()->assertJson(['message' => 'Order was changed', 'duplicate' => true]);

        $this->assertSame(4, $this->statusOf(31));
        $this->assertSame(1, DB::table('packages_transitions')->count());
    }

    public function test_starting_the_route_orders_the_stops_from_where_the_driver_is_and_tells_patients_once(): void
    {
        // This is about the order of the stops; the steps at the hub before a start have a test of their own.
        config(['dispatch.hub_check_in' => false]);
        $this->order(30, 101, ['statuse_id' => 7]);                 // near the hub
        $this->order(31, 104, ['statuse_id' => 7]);                 // far
        $this->order(32, 102, ['delivery_time_id' => 2]);            // still at the pharmacy
        $this->order(33, 103);                                        // next day, to the hub
        $this->takeRoute([30, 31, 32, 33]);
        $this->scan('30_1');
        $this->scan('31_1');
        $this->assertSame([], $this->texts);
        // The driver is standing next to the far patient when they press Start.
        $this->add('locations', ['user_id' => 20, 'location' => '40.6810,-73.9500']);

        $this->asDriver()->getJson('/api/routes/start')->assertOk()->assertExactJson(['message' => 'OK']);

        $this->assertSame([
            ['patient', 104, '31'],          // on board, nearest to the driver now
            ['patient', 101, '30'],          // on board
            ['pharmacy', 1, '32,33'],
            ['patient', 102, '32'],          // to collect first
            ['office', self::HUB, '33'],
        ], $this->stops());
        $this->assertSame('started', DB::table('users')->where('id', 20)->value('route_status'));
        // The two patients whose packages are on board are told, with where to get the app; the others are not yet.
        $this->assertSame(['+15550100104', '+15550100101'], array_column($this->texts, 'to'));
        $this->assertStringContainsString('Your order #31 is out for delivery today.', $this->texts[0]['body']);
        $this->assertStringContainsString('Download QuikMedix: https://quikmedix.example/app', $this->texts[0]['body']);

        // Pressing Start again tells nobody twice.
        $this->asDriver()->getJson('/api/routes/start')->assertOk();
        $this->assertCount(2, $this->texts);

        // An order for today collected once the route is running is announced at the scan.
        DB::table('users')->where('id', 20)->update(['route_status' => 'started']);
        $this->scan('32_1')->assertOk();
        $this->scan('33_1')->assertOk();
        $this->assertSame(['+15550100104', '+15550100101', '+15550100102'], array_column($this->texts, 'to'));
    }

    public function test_a_route_dispatch_built_by_hand_keeps_its_order_when_started(): void
    {
        $this->order(31, 104, ['driver_id' => 20, 'statuse_id' => 3]);
        $this->order(32, 101, ['driver_id' => 20, 'statuse_id' => 3]);
        $this->add('routes_priority', ['driver_id' => 20, 'order_id' => 31, 'type' => 'patient', 'type_id' => 104, 'priority' => 1]);
        $this->add('routes_priority', ['driver_id' => 20, 'order_id' => 32, 'type' => 'patient', 'type_id' => 101, 'priority' => 2]);
        $this->add('locations', ['user_id' => 20, 'location' => '40.6520,-73.9500']);

        $this->asDriver()->getJson('/api/routes/start')->assertOk();

        $this->assertSame([['patient', 104, '31'], ['patient', 101, '32']], $this->stops());
        $this->assertSame([], $this->texts);
    }

    public function test_my_packages_shows_the_load_each_pickup_and_what_is_in_the_vehicle(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102);
        $this->order(32, 103, ['delivery_time_id' => 3]);
        $this->takeRoute([30, 31, 32]);
        $this->scan('30_1');
        $this->scan('31_1');

        $packages = $this->asDriver()->getJson('/api/driver/packages')->assertOk()->json();

        $this->assertSame([1, 1, 1, []], [$packages['load']['orders'], $packages['load']['expected_bags'], $packages['load']['scanned_bags'], $packages['load']['waiting']]);
        $this->assertSame([[1, 'Corner Pharmacy', 2, 2, 1, 1, [32]]], array_map(fn (array $p) => [$p['pharmacy_id'], $p['name'], $p['orders'], $p['expected_bags'], $p['scanned_bags'], $p['deliver_today'], array_column($p['waiting'], 'order_id')], $packages['pickups']));
        $this->assertSame(['deliveries' => 1, 'deliver_today' => 0, 'for_hub' => 1, 'unsuccessful' => 0], $packages['in_vehicle']);
        $this->asDriver(101)->getJson('/api/driver/packages')->assertForbidden();
    }
}
