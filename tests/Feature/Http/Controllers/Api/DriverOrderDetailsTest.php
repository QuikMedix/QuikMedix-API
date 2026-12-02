<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Passport\Passport;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * What the driver app loads when a stop is opened: GET /api/orders/show/{id} for each order of
 * the stop, for its prescriptions.
 */
class DriverOrderDetailsTest extends TestCase
{
    use InsertsRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        $this->row('pharmacys', ['id' => 1, 'name' => 'Corner Pharmacy', 'address' => '350 5th Ave', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('offices', ['id' => 1, 'name' => 'Brooklyn Hub', 'address' => '100 Hub St']);
        foreach ([1 => 'Ready for pickup', 6 => 'Picked up', 7 => 'Hub'] as $id => $name) {
            $this->row('statuses', ['id' => $id, 'name' => $name]);
        }
        $this->row('delivery_methods', ['id' => 1, 'name' => 'Standard']);
        $this->row('delivery_times', ['id' => 1, 'name' => 'Next day']);
        $person = fn (int $id, string $role, array $values = []) => $this->row('users', $values + ['id' => $id, 'name' => "Person$id", 'email' => "p$id@example.test", 'phone' => "55501000$id", 'role' => $role, 'isactive' => 1, 'isblocked' => 0]);
        $person(14, 'user', ['pharmacy_id' => 1]);
        $person(20, 'driver');
        $person(21, 'driver', ['address' => '9 Home St', 'driving_license' => 'D-123']);
    }

    private function order(int $id, array $values = []): void
    {
        $this->row('orders', $values + ['id' => $id, 'pharmacy_id' => 1, 'user_id' => 14, 'statuse_id' => 1, 'delivery_method_id' => 1, 'delivery_time_id' => 1, 'count_bags' => 1]);
        $this->row('rxs', ['order_id' => $id, 'rx_id' => "RX-$id"]);
    }

    private function stop(int $driverId, int $orderId, string $type = 'office'): void
    {
        $this->row('routes_priority', ['driver_id' => $driverId, 'order_id' => $orderId, 'type' => $type, 'type_id' => 1, 'priority' => 1]);
    }

    private function asDriver(int $id): static
    {
        $this->app['auth']->forgetGuards();
        Passport::actingAs(User::findOrFail($id));

        return $this;
    }

    public function test_a_driver_opens_an_order_given_to_them(): void
    {
        $this->order(30, ['driver_id' => 20, 'statuse_id' => 6]);
        $this->stop(20, 30);

        $this->asDriver(20)->getJson('/api/orders/show/30')->assertOk()
            ->assertJsonPath('order.id', 30)->assertJsonPath('order.statusename', 'Picked up')->assertJsonPath('rxs.0.rx_id', 'RX-30')->assertJsonPath('driver.id', 20);
    }

    public function test_a_stop_on_the_drivers_route_opens_when_the_order_is_under_nobodys_name(): void
    {
        // The order is under nobody's name while its stop is still on the driver's route.
        $this->order(31, ['driver_id' => null, 'statuse_id' => 7]);
        $this->stop(20, 31);

        $this->asDriver(20)->getJson('/api/orders/show/31')->assertOk()->assertJsonPath('order.id', 31)->assertJsonPath('rxs.0.rx_id', 'RX-31')->assertJsonPath('driver', '');
    }

    public function test_a_stop_on_the_drivers_route_opens_when_the_order_is_under_another_drivers_name(): void
    {
        $this->order(32, ['driver_id' => 21]);
        $this->stop(20, 32, 'pharmacy');

        $answer = $this->asDriver(20)->getJson('/api/orders/show/32')->assertOk()->assertJsonPath('rxs.0.rx_id', 'RX-32');

        // The other driver is named; their private details are emptied, as they are for a patient.
        $this->assertSame([21, 'Person21', '', ''], [$answer->json('driver.id'), $answer->json('driver.name'), $answer->json('driver.address'), $answer->json('driver.driving_license')]);
        $this->assertArrayNotHasKey('password', $answer->json('driver'));
    }

    public function test_an_order_that_is_neither_the_drivers_nor_on_their_route_stays_closed(): void
    {
        $this->order(33, ['driver_id' => 21]);
        $this->stop(21, 33);
        $this->order(34, ['driver_id' => null]);

        $this->asDriver(20)->getJson('/api/orders/show/33')->assertForbidden()->assertExactJson(['message' => 'You cannot open this page', 'errors' => 'Forbidden']);
        $this->asDriver(20)->getJson('/api/orders/show/34')->assertForbidden();
        $this->asDriver(20)->getJson('/api/orders/show/999')->assertForbidden();
    }

    public function test_a_stop_on_the_route_does_not_let_the_driver_change_an_order_that_is_not_theirs(): void
    {
        $this->order(35, ['driver_id' => 21]);
        $this->stop(20, 35);

        $this->asDriver(20)->postJson('/api/orders/show/35', ['special_instructions' => 'Changed'])->assertForbidden();
        $this->assertNull(DB::table('orders')->where('id', 35)->value('special_instructions'));
    }
}
