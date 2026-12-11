<?php

namespace Tests\Feature\RouteOffers;

use App\Http\Controllers\Api\StopOrdersController;
use Illuminate\Support\Facades\DB;

/**
 * A stop with many orders is read in one request. Reported from the driver app on 2026-12-11:
 * a hub stop with 91 orders asked for each order on its own and most answers were
 * "Too many requests in a minute".
 */
class StopOrdersBatchTest extends HubRouteTest
{
    /** Not in setUp: the inherited tests make orders of their own. Ninety-one orders on driver 20's route, each with a prescription. */
    private function bigStop(): array
    {
        config(['dispatch.hub_check_in' => false]);
        $this->add('users', ['id' => 500, 'name' => 'Many', 'last_name' => 'Orders', 'email' => 'many@example.test', 'phone' => '500', 'role' => 'user', 'pharmacy_id' => 1, 'location' => '40.66,-73.95']);
        $ids = range(1001, 1091);
        foreach (array_chunk($ids, 50) as $chunk) {
            DB::table('orders')->insert(array_map(fn (int $id): array => ['id' => $id, 'pharmacy_id' => 1, 'user_id' => 500, 'statuse_id' => 7, 'delivery_time_id' => 1, 'delivery_method_id' => 1,
                'count_bags' => $id === 1001 ? 3 : 1, 'fridge' => $id === 1002 ? 1 : 0, 'id_check' => $id === 1003 ? 1 : 0, 'created' => now()], $chunk));
            DB::table('rxs')->insert(array_map(fn (int $id): array => ['order_id' => $id, 'rx_id' => 'RX'.$id, 'rx_date' => '2026-12-10'], $chunk));
            DB::table('routes_priority')->insert(array_map(fn (int $id): array => ['driver_id' => 20, 'order_id' => $id, 'type' => 'office', 'type_id' => self::HUB, 'priority' => 1], $chunk));
        }
        DB::table('rxs')->insert(['order_id' => 1001, 'rx_id' => 'RX1001-B', 'rx_date' => '2026-12-11']);

        return $ids;
    }

    public function test_a_stop_of_ninety_one_orders_is_read_in_one_request_within_the_rate_limit(): void
    {
        $ids = $this->bigStop();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $answer = $this->asDriver()->getJson('/api/orders/batch?ids='.implode(',', $ids))->assertOk();

        $this->assertCount(91, $answer->json('orders'));
        $this->assertSame([], $answer->json('not_found'));
        $this->assertSame(['id' => 1001, 'statuse_id' => 7, 'count_bags' => 3, 'fridge' => 0, 'id_check' => 0, 'delivery_time' => 'Next day',
            'rxs' => [['id' => $answer->json('orders.0.rxs.0.id'), 'order_id' => '1001', 'rx_id' => 'RX1001', 'rx_date' => '2026-12-10'], ['id' => $answer->json('orders.0.rxs.1.id'), 'order_id' => '1001', 'rx_id' => 'RX1001-B', 'rx_date' => '2026-12-11']]],
            $answer->json('orders.0'));
        $this->assertSame([1, 1], [$answer->json('orders.1.fridge'), $answer->json('orders.2.id_check')]);
        // The work does not grow with the orders: a handful of queries for ninety-one of them.
        $this->assertLessThan(15, count(DB::getQueryLog()));

        // One by one, as the app did it, the sixty-first request of the minute is refused; in one request nothing is.
        $refused = 0;
        foreach ($ids as $id) {
            $refused += $this->asDriver()->getJson("/api/orders/show/$id")->getStatusCode() === 429 ? 1 : 0;
        }
        $this->assertGreaterThanOrEqual(30, $refused);
    }

    public function test_only_the_drivers_own_orders_are_answered(): void
    {
        $this->bigStop();
        // Order 1200 is another driver's and on nobody's route; order 1201 is given to this driver without a stop.
        DB::table('orders')->insert([
            ['id' => 1200, 'pharmacy_id' => 1, 'user_id' => 500, 'statuse_id' => 3, 'driver_id' => 21, 'delivery_time_id' => 1, 'delivery_method_id' => 1, 'count_bags' => 1, 'fridge' => 0, 'id_check' => 0, 'created' => now()],
            ['id' => 1201, 'pharmacy_id' => 1, 'user_id' => 500, 'statuse_id' => 3, 'driver_id' => 20, 'delivery_time_id' => 2, 'delivery_method_id' => 1, 'count_bags' => 1, 'fridge' => 0, 'id_check' => 0, 'created' => now()],
        ]);
        DB::table('rxs')->insert(['order_id' => 1200, 'rx_id' => 'SECRET', 'rx_date' => '2026-12-10']);

        $answer = $this->asDriver()->getJson('/api/orders/batch?ids=1001, 1200,1201,999999,1001')->assertOk();

        $this->assertSame([1001, 1201], array_column($answer->json('orders'), 'id'));
        $this->assertSame([1200, 999999], $answer->json('not_found'));
        $this->assertStringNotContainsString('SECRET', $answer->getContent());
        $this->assertSame('Same day', $answer->json('orders.1.delivery_time'));
        // The other driver sees their own and none of the ninety-one.
        $this->assertSame([1200], array_column($this->asDriver(21)->getJson('/api/orders/batch?ids=1001,1200')->assertOk()->json('orders'), 'id'));
        // Not a driver, nothing asked, something that is not a list of numbers, and too many at once.
        $this->asDispatch()->getJson('/api/orders/batch?ids=1001')->assertForbidden();
        $this->asDriver()->getJson('/api/orders/batch')->assertStatus(422);
        $this->asDriver()->getJson('/api/orders/batch?ids=1001;drop')->assertStatus(422);
        $this->asDriver()->getJson('/api/orders/batch?ids='.implode(',', range(1, StopOrdersController::MOST + 1)))->assertStatus(422)->assertJsonPath('message', 'Ask for at most 300 orders at a time.');
        $this->asDriver()->getJson('/api/orders/batch?ids='.implode(',', range(1, StopOrdersController::MOST)))->assertOk()->assertJsonPath('orders', []);
    }
}
