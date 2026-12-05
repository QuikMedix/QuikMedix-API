<?php

namespace Tests\Feature\RouteOffers;

use Illuminate\Support\Facades\DB;

/**
 * A patient with several orders on a driver's route is one stop. The stop names every order,
 * and each order comes with its own bags, co-pay and notes, so each is handed over on its own.
 */
class MultiOrderStopTest extends HubRouteTest
{
    // The driver's route is read with MySQL's own SQL.
    use \Tests\Support\SpeaksMySql;

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    public function test_a_stop_with_two_orders_for_one_patient_gives_both_orders_in_full(): void
    {
        $this->order(41, 101, ['delivery_time_id' => 3, 'count_bags' => 1, 'copay' => 0]);
        $this->order(42, 101, ['delivery_time_id' => 2, 'count_bags' => 2, 'copay' => 15.5, 'statuse_copay' => 2, 'fridge' => 1]);
        $this->order(43, 102, ['delivery_time_id' => 3]);
        $offer = $this->publish([41, 42, 43]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        $this->add('locations', ['user_id' => 20, 'location' => '40.65,-73.95']);
        // One bag of order 42 was already scanned at the patient's door.
        DB::table('packages_transitions')->insert(['order_id' => 42, 'user_id' => 101, 'driver_id' => 20, 'bag' => 1, 'target' => 'out', 'created' => now()]);

        $stops = collect($this->asDriver()->getJson('/api/routes')->assertOk()->json('routes') ?? $this->asDriver()->getJson('/api/routes')->json())->where('type', 'patient')->values();

        $shared = $stops->firstWhere('type_id', 101);
        $this->assertSame('41,42', $shared['order_id']);
        // "order" stays the first order, as the app has always been given.
        $this->assertSame([41, 0], [$shared['order']['id'], $shared['order']['count_scanned']]);
        $this->assertSame([[41, 1, 0, 0, 0], [42, 2, 1, 15.5, 1]], array_map(
            fn (array $order): array => [$order['id'], $order['count_bags'], $order['count_scanned'], $order['copay'], $order['fridge']], $shared['orders']));
        $this->assertSame(['ASAP', 'Same day'], array_column($shared['orders'], 'delivery_time'));
        // A patient with one order has the one.
        $single = $stops->firstWhere('type_id', 102);
        $this->assertSame(['43', [43]], [$single['order_id'], array_column($single['orders'], 'id')]);
    }
}
