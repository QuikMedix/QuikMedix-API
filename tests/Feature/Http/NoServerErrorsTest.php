<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InsertsRows;
use Tests\Support\SpeaksMySql;
use Tests\TestCase;

/**
 * No page answers with a server error. Every GET page of the web app is opened as a superadmin
 * and as pharmacy staff, once for records that exist and once for a number that is no record:
 * a page for something that is not there says Not found, it does not break.
 *
 * The pages written in MySQL's dialect run through a translation here, so this finds faults in
 * the PHP and the views, not in MySQL itself.
 */
class NoServerErrorsTest extends TestCase
{
    use InsertsRows;
    use SpeaksMySql;

    /** Pages that answer with a server error on purpose, or that need an outside service set up: with the reason. */
    private const array EXPECTED = [
        '/pusher/beams-auth' => 'answers 503 when web notifications are not configured',
        '/quickbook' => 'needs the QuickBooks table and credentials, which this database does not have',
        '/quickbook_callback' => 'needs QuickBooks credentials',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->speakMySql();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::spy();
        foreach (['statuses' => 10, 'delivery_methods' => 2, 'delivery_times' => 4, 'plans' => 1, 'offices' => 1, 'pharmacys' => 2] as $table => $count) {
            for ($id = 1; $id <= $count; $id++) {
                if (! DB::table($table)->where('id', $id)->exists()) {
                    $this->row($table, ['id' => $id] + ($table === 'pharmacys' ? ['isactive' => 1, 'isblocked' => 0, 'plan_id' => 1, 'location' => '40.65,-73.95', 'saas' => 1] : []));
                }
            }
        }
        foreach ([1 => 'superadmin', 2 => 'medic', 3 => 'driver', 4 => 'user'] as $id => $role) {
            $this->row('users', ['id' => $id, 'name' => ucfirst($role), 'email' => "$role@example.test", 'role' => $role, 'isactive' => 1, 'isblocked' => 0,
                'pharmacy_id' => in_array($role, ['medic', 'user'], true) ? 1 : 0, 'location' => '40.7,-74.0']);
        }
        // An order on its way with a driver, one waiting, and the driver's stop: the pages have something to show.
        $this->row('orders', ['id' => 1, 'pharmacy_id' => 1, 'user_id' => 4, 'driver_id' => 3, 'statuse_id' => 3, 'delivery_time_id' => 1, 'delivery_method_id' => 1, 'type_driver' => 1, 'count_bags' => 1]);
        $this->row('orders', ['id' => 2, 'pharmacy_id' => 1, 'user_id' => 4, 'driver_id' => null, 'statuse_id' => 1, 'delivery_time_id' => 2, 'delivery_method_id' => 1, 'type_driver' => 1, 'count_bags' => 1]);
        $this->row('routes_priority', ['driver_id' => 3, 'order_id' => 1, 'type' => 'patient', 'type_id' => 4, 'priority' => 1]);
        $this->row('routes_priority', ['driver_id' => 3, 'order_id' => 1, 'type' => 'office', 'type_id' => 1, 'priority' => 2, 'type_pay' => 2, 'pay_value' => 0]);
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function visitors(): array
    {
        return [
            'superadmin, records that exist' => [1, '1'], 'superadmin, a number that is no record' => [1, '999999'],
            'pharmacy staff, records that exist' => [2, '1'], 'pharmacy staff, a number that is no record' => [2, '999999'],
            // The driver whose route the fixture holds, as a page address.
            'superadmin, the driver with a route' => [1, '3'],
        ];
    }

    #[DataProvider('visitors')]
    public function test_no_page_answers_with_a_server_error(int $userId, string $id): void
    {
        $broken = [];
        $opened = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->getActionName(), 'App\\Http\\Controllers\\') || ! in_array('web', $route->gatherMiddleware(), true) || ! in_array('GET', $route->methods(), true) || str_contains($route->uri(), 'logout')) {
                continue;
            }
            $uri = '/'.ltrim(preg_replace('/\{[^}]+\}/', $id, $route->uri()), '/');
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $response = $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId])->get($uri);
            $opened++;
            if ($response->getStatusCode() >= 500 && ! isset(self::EXPECTED[$uri])) {
                $broken[$uri] = $response->getStatusCode().' '.($response->exception ? class_basename($response->exception).': '.substr(preg_replace('/\s+/', ' ', $response->exception->getMessage()), 0, 200) : '');
            }
        }

        $this->assertSame([], $broken);
        $this->assertGreaterThan(100, $opened);
    }

    public function test_a_page_for_a_record_that_is_not_there_says_not_found(): void
    {
        $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1]);
        foreach ([
            '/routes-list/driver/999999', '/routes-list/show/999999', '/dispatching/show/999999', '/drivers/999999/packages', '/process/1/show/999999',
            '/orders/1/edit/999999', '/orders/1/facilitys_edit/999999', '/pharmacys/edit/999999', '/pharmacys/tariff_map/999999',
            '/settings/admin_areas/edit/999999', '/settings/area/999999/edit', '/settings/plans/999999/edit',
        ] as $page) {
            $this->assertSame(404, $this->get($page)->getStatusCode(), $page);
        }
        // The same pages open for records that exist.
        foreach (['/routes-list/driver/3', '/dispatching/show/3', '/drivers/3/packages', '/orders/1/edit/1', '/pharmacys/edit/1', '/settings/plans/1/edit', '/payment-method/1/refill'] as $page) {
            $this->assertSame(200, $this->get($page)->getStatusCode(), $page);
        }
        // An import or a facility order sent with nothing in it goes back to the orders list.
        $this->post('/import/1/order')->assertRedirect('orders/1');
        $this->post('/orders/1/facilitys_add')->assertRedirect('orders/1');
        $this->post('/routes-list/show/999999')->assertNotFound();
    }

    /**
     * The pages about a driver and their route open whatever the route's data looks like: a stop
     * whose order, pharmacy or patient is gone, an order now under someone else, a place with no
     * location or a broken one, any pay type, a route offer in any state. Forty mixes, the same
     * ones every run, read by dispatch and by the driver's app.
     */
    public function test_a_drivers_pages_open_whatever_the_route_data_looks_like(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');
        $this->withoutMiddleware(ThrottleRequests::class);
        Http::fake();
        mt_srand(7);
        $pick = fn (array $from) => $from[mt_rand(0, count($from) - 1)];
        $places = ['40.7,-74.0', '', '40.7', 'POINT(40.7 -74.0)', '0,0', ' 40.7 , -74.0 ', 'abc,def'];
        foreach (range(1, 6) as $copay) {
            DB::table('statuses_copay')->updateOrInsert(['id' => $copay], ['name' => 'Copay '.$copay, 'color' => 'info']);
        }
        $this->row('dispatch_zones', ['id' => 1, 'name' => 'Brooklyn', 'code' => 'BK', 'state' => 'NY', 'active' => 1, 'boundary' => '[]']);
        $broken = [];
        for ($mix = 0; $mix < 40; $mix++) {
            foreach (['routes_priority', 'drivers_eta', 'locations', 'route_offers', 'route_offer_orders', 'payouts_driver'] as $table) {
                DB::table($table)->delete();
            }
            DB::table('users')->where('id', 3)->update(['pharmacy_id' => $pick([0, null, 1, 2, 999]), 'location' => $pick($places)]);
            DB::table('users')->where('id', 4)->update(['location' => $pick($places)]);
            DB::table('pharmacys')->where('id', 1)->update(['location' => $pick($places), 'isactive' => $pick([0, 1, 1])]);
            DB::table('offices')->update(['location' => $pick($places)]);
            foreach ([1, 2] as $order) {
                DB::table('orders')->where('id', $order)->update(['driver_id' => $pick([3, 3, null, 999]), 'statuse_id' => mt_rand(1, 10), 'pharmacy_id' => $pick([1, 1, 2, 999]),
                    'user_id' => $pick([4, 4, 999]), 'delivery_time_id' => mt_rand(1, 4), 'delivery_date' => $pick([null, '2026-12-01']), 'statuse_copay' => $pick([null, 1, 2, 5])]);
            }
            for ($stop = mt_rand(0, 6); $stop > 0; $stop--) {
                $type = $pick(['pharmacy', 'patient', 'office', 'office']);
                DB::table('routes_priority')->insert(['driver_id' => 3, 'order_id' => $pick([1, 2, 2, 999]), 'type' => $type, 'type_id' => $pick([$type === 'patient' ? 4 : 1, 999, 0]),
                    'priority' => mt_rand(0, 4), 'type_pay' => mt_rand(0, 4), 'pay_value' => $pick([-1, 0, 5, 0.5]), 'eta' => $pick([null, 0, 95, 1764600000])]);
            }
            if (mt_rand(0, 1) === 1) {
                DB::table('drivers_eta')->insert(['driver_id' => 3, 'distance' => $pick([0, 12.5]), 'eta' => $pick([0, 95])]);
            }
            if (mt_rand(0, 1) === 1) {
                DB::table('locations')->insert(['user_id' => 3, 'location' => $pick($places)]);
            }
            if (mt_rand(0, 2) > 0) {
                $offer = DB::table('route_offers')->insertGetId(['code' => 'BK-'.$mix, 'dispatch_zone_id' => $pick([1, 999]), 'status' => $pick(['open', 'accepted', 'accepted', 'completed', 'closed', 'withdrawn']),
                    'driver_id' => $pick([3, 3, null]), 'hub_office_id' => $pick([1, null, 999]), 'stops' => 1, 'pay' => $pick([0, 5]), 'created_at' => now(), 'updated_at' => now(), 'accepted_at' => $pick([null, now()])]);
                DB::table('route_offer_orders')->insert(['route_offer_id' => $offer, 'order_id' => $pick([1, 2, 999]), 'leg' => $pick(['to_hub', 'from_hub', 'direct'])]);
            }
            if (mt_rand(0, 1) === 1) {
                DB::table('payouts_driver')->insert(['driver_id' => 3, 'order_id' => $pick([1, 2, 999]), 'amount' => $pick([-1, 0, 7])]);
            }

            foreach (['/routes-list/driver/3', '/routes-list/driver/3?show_route=1', '/dispatching/show/3', '/drivers/3/packages', '/routes-drivers', '/dispatching', '/hub', '/hub/checkout/3', '/route-offers'] as $page) {
                $this->flushSession();
                $this->app['auth']->forgetGuards();
                $response = $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1])->get($page);
                if ($response->getStatusCode() >= 500) {
                    $broken["$page, mix $mix"] = $response->exception?->getMessage();
                }
            }
            foreach (['/api/routes', '/api/driver/manifest', '/api/driver/packages', '/api/route-offers', '/api/hub/return', '/api/orders/1'] as $address) {
                $this->app['auth']->forgetGuards();
                Passport::actingAs(User::findOrFail(3));
                $response = $this->getJson($address);
                if ($response->getStatusCode() >= 500) {
                    $broken["$address, mix $mix"] = $response->exception?->getMessage();
                }
            }
        }

        $this->assertSame([], $broken);
    }
}
