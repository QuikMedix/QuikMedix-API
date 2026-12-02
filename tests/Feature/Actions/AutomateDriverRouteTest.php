<?php

namespace Tests\Feature\Actions;

use App\Actions\AutomateDriverRoute;
use App\Http\Controllers\RoutePlanningController;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Automate route on a driver's route page. The road distance service is asked for a table of
 * distances; whatever it answers, the button gives a route and never a server error.
 *
 * The driver is south of everything. Going north: the hub, the pharmacy, then patients 101,
 * 102 and 103. The route starts in a bad order: 103, the hub, 101, the pharmacy, 102.
 */
class AutomateDriverRouteTest extends TestCase
{
    use InsertsRows;

    private const int DRIVER = 20;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::shouldReceive('get')->andReturn('here-token');
        config(['services.openrouteservice.key' => 'road-key']);

        foreach (['statuses', 'delivery_methods', 'delivery_times'] as $table) {
            if (! DB::table($table)->where('id', 1)->exists()) {
                $this->row($table, ['id' => 1]);
            }
        }
        $this->row('users', ['id' => 1, 'name' => 'Root', 'email' => 'root@example.test', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => self::DRIVER, 'name' => 'Dee', 'email' => 'dee@example.test', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('locations', ['user_id' => self::DRIVER, 'location' => '40.6000,-73.9500']);
        $this->row('offices', ['id' => 1, 'name' => 'Hub', 'location' => '40.6400,-73.9500']);
        $this->row('pharmacys', ['id' => 1, 'name' => 'Corner Pharmacy', 'location' => '40.6500,-73.9500', 'isactive' => 1, 'isblocked' => 0]);
        foreach ([101 => '40.6520,-73.9500', 102 => '40.6600,-73.9500', 103 => '40.6700,-73.9500'] as $id => $location) {
            $this->row('users', ['id' => $id, 'name' => "Patient$id", 'email' => "p$id@example.test", 'role' => 'user', 'location' => $location, 'isactive' => 1, 'isblocked' => 0]);
            $this->row('orders', ['id' => $id - 100, 'pharmacy_id' => 1, 'user_id' => $id, 'driver_id' => self::DRIVER, 'statuse_id' => 1, 'delivery_time_id' => 1, 'delivery_method_id' => 1, 'type_driver' => 1, 'count_bags' => 1]);
        }
        foreach ([[3, 'patient', 103, 1], [1, 'office', 1, 2], [1, 'patient', 101, 3], [1, 'pharmacy', 1, 4], [2, 'pharmacy', 1, 5], [3, 'pharmacy', 1, 6], [2, 'patient', 102, 7]] as [$order, $type, $id, $priority]) {
            $this->row('routes_priority', ['driver_id' => self::DRIVER, 'order_id' => $order, 'type' => $type, 'type_id' => $id, 'priority' => $priority]);
        }
    }

    /** The driver took this route from the offers, and it ends at the hub. */
    private function routeFromTheOffers(): void
    {
        $this->row('dispatch_zones', ['id' => 1, 'name' => 'Brooklyn', 'code' => 'BK', 'state' => 'NY', 'active' => 1, 'boundary' => '[]']);
        $this->row('route_offers', ['id' => 1, 'code' => 'BK-1', 'dispatch_zone_id' => 1, 'status' => 'accepted', 'driver_id' => self::DRIVER, 'hub_office_id' => 1, 'stops' => 5, 'pay' => 10]);
        $this->row('route_offer_orders', ['route_offer_id' => 1, 'order_id' => 1, 'leg' => 'to_hub']);
    }

    /** What the two outside services answer: the road distances, and HERE for the arrival times. */
    private function services(mixed $roads, mixed $here = null): void
    {
        Http::fake([
            'api.openrouteservice.org/*' => $roads,
            'router.hereapi.com/*' => $here ?? Http::response(['routes' => []]),
        ]);
    }

    private function press(string $button = 'driver'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1])->from('/routes-list/driver/'.self::DRIVER)
            ->post('/routes-list/driver/'.self::DRIVER, ['auto_route' => 1, 'type' => $button]);
    }

    /**
     * @return list<string> the stops in route order
     */
    private function route(): array
    {
        return DB::table('routes_priority')->where('driver_id', self::DRIVER)->orderBy('priority')->orderBy('id')->get()
            ->map(fn (object $row): string => $row->type.' '.$row->type_id)->unique()->values()->all();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function answersThatAreNoTable(): array
    {
        return [
            'the key is refused' => [fn () => Http::response(['error' => 'Access to this API has been disallowed'], 403)],
            'the daily quota is used up' => [fn () => Http::response(['error' => 'Rate limit exceeded'], 429)],
            'a fault in the service' => [fn () => Http::response('<html>Bad Gateway</html>', 502)],
            'an error described with status 200' => [fn () => Http::response(['error' => ['code' => 6010, 'message' => 'Could not find routable point']], 200)],
            'a table of the wrong size' => [fn () => Http::response(['distances' => [[0, 1], [1, 0]]])],
            'nothing' => [fn () => Http::response('', 200)],
        ];
    }

    #[DataProvider('answersThatAreNoTable')]
    public function test_any_answer_that_is_no_table_gives_a_straight_line_route_and_no_server_error(callable $answer): void
    {
        $this->routeFromTheOffers();
        $this->services($answer());

        $this->press()->assertRedirect('/routes-list/driver/'.self::DRIVER)->assertSessionHas('success', AutomateDriverRoute::BUILT_STRAIGHT);

        // The hub is the nearest place to the driver and still comes last; the pharmacy comes before its deliveries.
        $this->assertSame(['pharmacy 1', 'patient 101', 'patient 102', 'patient 103', 'office 1'], $this->route());
        $this->assertSame([0, 0, 0], DB::table('routes_priority')->where('type', 'pharmacy')->orderBy('id')->pluck('priority')->all());
    }

    public function test_a_service_that_cannot_be_reached_gives_a_straight_line_route_and_is_reported(): void
    {
        Exceptions::fake();
        $this->routeFromTheOffers();
        $this->services(fn () => throw new ConnectionException('timeout'), Http::response(['routes' => []]));

        $this->press()->assertRedirect()->assertSessionHas('success', AutomateDriverRoute::BUILT_STRAIGHT);

        $this->assertSame(['pharmacy 1', 'patient 101', 'patient 102', 'patient 103', 'office 1'], $this->route());
        Exceptions::assertReported(ConnectionException::class);
    }

    public function test_road_distances_decide_the_order_when_the_service_gives_them(): void
    {
        $this->routeFromTheOffers();
        // Points: the driver, then the stops as they stand without the hub: 103, 101, the pharmacy, 102.
        // By road 103 is nearest to the pharmacy, then 102 from 103, then 101. One pair cannot be routed.
        $this->services(Http::response(['distances' => [
            [0, 900, 800, 500, 700],
            [900, 0, 400, 100, 50],
            [800, 400, 0, 300, 60],
            [500, 100, 300, 0, null],
            [700, 50, 60, 200, 0],
        ]]));

        $this->press()->assertRedirect()->assertSessionHas('success', AutomateDriverRoute::BUILT);

        $this->assertSame(['pharmacy 1', 'patient 103', 'patient 102', 'patient 101', 'office 1'], $this->route());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openrouteservice.org/v2/matrix/driving-car'
            && $request->header('Authorization') === ['road-key']
            && $request['metrics'] === ['distance']
            // Longitude first: the driver, 103, 101, the pharmacy, 102.
            && $request['locations'] === [[-73.95, 40.6], [-73.95, 40.67], [-73.95, 40.652], [-73.95, 40.65], [-73.95, 40.66]]);
    }

    public function test_a_bicycle_driver_is_asked_for_by_bicycle_and_first_point_keeps_the_first_stop(): void
    {
        DB::table('users')->where('id', self::DRIVER)->update(['transport' => '2']);
        $this->routeFromTheOffers();
        $this->services(Http::response(['error' => 'no'], 500));

        $this->press('first')->assertRedirect()->assertSessionHas('success');

        $this->assertSame(['patient 103', 'pharmacy 1', 'patient 101', 'patient 102', 'office 1'], $this->route());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openrouteservice.org/v2/matrix/cycling-regular');
    }

    public function test_an_office_stop_that_is_not_the_hub_of_a_route_from_the_offers_is_ordered_like_any_stop(): void
    {
        $this->services(Http::response(['error' => 'no'], 500));

        $this->press()->assertRedirect()->assertSessionHas('success');

        $this->assertSame(['office 1', 'pharmacy 1', 'patient 101', 'patient 102', 'patient 103'], $this->route());
    }

    public function test_stops_with_no_position_keep_their_order_after_the_placed_stops_and_before_the_hub(): void
    {
        $this->routeFromTheOffers();
        DB::table('users')->where('id', 103)->update(['location' => '']);
        DB::table('users')->where('id', 101)->update(['location' => 'somewhere']);
        $this->services(Http::response(['error' => 'no'], 500));

        $this->press()->assertRedirect()->assertSessionHas('success');

        $this->assertSame(['pharmacy 1', 'patient 102', 'patient 103', 'patient 101', 'office 1'], $this->route());
    }

    public function test_without_a_key_the_service_is_not_asked(): void
    {
        config(['services.openrouteservice.key' => '']);
        $this->services(fn () => throw new \LogicException('The road distance service must not be asked.'));

        $this->press()->assertRedirect()->assertSessionHas('success', AutomateDriverRoute::BUILT_STRAIGHT);
    }

    public function test_it_says_why_when_there_is_nothing_to_order(): void
    {
        $this->services(fn () => throw new \LogicException('The road distance service must not be asked.'));
        $before = $this->route();

        DB::table('users')->whereIn('id', [101, 102, 103])->update(['location' => '']);
        DB::table('pharmacys')->update(['location' => '']);
        DB::table('offices')->update(['location' => '']);
        $this->press()->assertRedirect()->assertSessionHas('error', AutomateDriverRoute::NOTHING_PLACED);
        $this->assertSame($before, $this->route());

        DB::table('locations')->update(['location' => 'unknown']);
        $this->press()->assertRedirect()->assertSessionHas('error', AutomateDriverRoute::NO_LOCATION);

        DB::table('locations')->update(['location' => '40.6000,-73.9500']);
        DB::table('routes_priority')->delete();
        $this->press()->assertRedirect()->assertSessionHas('error', AutomateDriverRoute::NO_STOPS);
    }

    public function test_the_route_is_kept_when_the_arrival_times_cannot_be_worked_out(): void
    {
        Exceptions::fake();
        $this->routeFromTheOffers();
        $this->services(Http::response(['error' => 'no'], 500), fn () => throw new ConnectionException('HERE cannot be reached'));

        $this->press()->assertRedirect()->assertSessionHas('success', AutomateDriverRoute::BUILT_STRAIGHT);

        $this->assertSame(['pharmacy 1', 'patient 101', 'patient 102', 'patient 103', 'office 1'], $this->route());
        Exceptions::assertReported(ConnectionException::class);
    }

    public function test_refresh_eta_says_so_when_the_map_service_fails_instead_of_a_server_error(): void
    {
        Exceptions::fake();
        $this->services(Http::response(['error' => 'no'], 500), fn () => throw new ConnectionException('HERE cannot be reached'));
        $this->app['auth']->forgetGuards();
        $dispatch = fn () => $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1])->from('/back');

        $dispatch()->post('/routes-list/driver/'.self::DRIVER, ['eta_calculate' => 1])->assertRedirect('/back')->assertSessionHas('error', RoutePlanningController::ETA_FAILED);
        $dispatch()->post('/dispatching/show/'.self::DRIVER, ['eta_calculate' => 1])->assertRedirect('/back')->assertSessionHas('error', RoutePlanningController::ETA_FAILED);
    }

    public function test_refresh_eta_still_says_updated_when_the_map_service_answers(): void
    {
        $this->services(Http::response(['error' => 'no'], 500));
        $this->app['auth']->forgetGuards();

        $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1])->from('/back')
            ->post('/routes-list/driver/'.self::DRIVER, ['eta_calculate' => 1])->assertRedirect('/back')->assertSessionHas('success');
    }

    public function test_adding_an_order_that_does_not_exist_to_the_route_says_not_found(): void
    {
        $this->app['auth']->forgetGuards();

        $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1])->post('/routes-list/driver/'.self::DRIVER, ['confirm_order_id' => 999])->assertNotFound();
    }
}
