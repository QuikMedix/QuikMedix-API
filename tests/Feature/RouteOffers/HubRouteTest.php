<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\ImportDispatchZones;
use App\Models\User;
use App\Support\DispatchZones;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Passport\Passport;
use Tests\Support\FakesSms;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Routes that work from the hub: orders checked in at the hub are delivered from it, next-day
 * orders collected at a pharmacy are brought to it, and orders for today go from the pharmacy
 * to the patient.
 */
class HubRouteTest extends TestCase
{
    use FakesSms;
    use InsertsRows;

    protected const ZONE = 1;

    protected const HUB = 1;

    protected function setUp(): void
    {
        parent::setUp();
        // A test that opens the pages written in MySQL's dialect asks for them to be translated.
        if (method_exists($this, 'speakMySql')) {
            $this->speakMySql();
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        // The distances these tests are written for, whatever the defaults are set to for a trial.
        config(['dispatch.arrive_radius_feet' => 120, 'dispatch.hub_radius_feet' => 500]);
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        config(['services.fcm.credentials' => null, 'services.beams.instance_id' => null, 'branding.download_url' => 'https://quikmedix.example/app']);
        Http::preventStrayRequests();
        $this->fakeSms();
        $this->travelTo('2026-11-27 09:00:00');

        app(ImportDispatchZones::class)->handle(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature',
            'properties' => ['zone_name' => 'Brooklyn', 'state' => 'NY', 'county_fips' => '36047'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-74.05, 40.55], [-73.85, 40.55], [-73.85, 40.75], [-74.05, 40.75], [-74.05, 40.55]]]],
        ]]]);
        $this->row('offices', ['id' => self::HUB, 'name' => 'Brooklyn Hub', 'address' => '100 Hub St, Brooklyn', 'location' => '40.6400,-73.9400', 'phone' => '7180000000']);
        $this->row('pharmacys', ['id' => 1, 'name' => 'Corner Pharmacy', 'address' => '1 Court St, Brooklyn', 'location' => '40.6500,-73.9500', 'phone' => '7181111111', 'isactive' => 1, 'isblocked' => 0]);
        foreach ([1 => 'Ready for pickup', 3 => 'On the way', 4 => 'Delivered', 5 => 'Cancelled', 6 => 'Picked up', 7 => 'Hub', 8 => 'Patient unavailable'] as $id => $name) {
            $this->row('statuses', ['id' => $id, 'name' => $name]);
        }
        $this->row('delivery_methods', ['id' => 1, 'name' => 'Standard']);
        foreach ([1 => 'Next day', 2 => 'Same day', 3 => 'ASAP', 4 => 'Urgent'] as $id => $name) {
            $this->row('delivery_times', ['id' => $id, 'name' => $name]);
        }
        $this->row('users', ['id' => 1, 'name' => 'Root', 'email' => 'root@example.test', 'phone' => '1', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0, 'office_id' => self::HUB]);
        $this->row('users', ['id' => 20, 'name' => 'Dee', 'last_name' => 'Driver', 'email' => 'dee@example.test', 'phone' => '20', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 21, 'name' => 'Sam', 'last_name' => 'Second', 'email' => 'sam@example.test', 'phone' => '21', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        // Patients going away from the hub and the pharmacy, in this order: 101 nearest, 104 farthest.
        foreach ([101 => '40.6520,-73.9500', 102 => '40.6600,-73.9500', 103 => '40.6700,-73.9500', 104 => '40.6800,-73.9500'] as $id => $location) {
            $this->row('users', ['id' => $id, 'name' => "Patient$id", 'last_name' => 'Test', 'email' => "p$id@example.test", 'phone' => "5550100$id", 'role' => 'user', 'pharmacy_id' => 1,
                'address' => "$id Main St", 'zip' => '11201', 'location' => $location, 'isactive' => 1, 'isblocked' => 0]);
        }
    }

    /** For the tests that build on this one: a row with the table's other columns filled in. */
    protected function add(string $table, array $values): void
    {
        $this->row($table, $values);
    }

    protected function order(int $id, int $patientId, array $values = []): void
    {
        $this->row('orders', $values + ['id' => $id, 'pharmacy_id' => 1, 'user_id' => $patientId, 'statuse_id' => 1, 'type_driver' => 1, 'delivery_method_id' => 1, 'delivery_time_id' => 1, 'count_bags' => 1]);
        DispatchZones::stampOrder($id);
    }

    protected function asDispatch(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1]);
    }

    protected function asDriver(int $id = 20): static
    {
        $this->app['auth']->forgetGuards();
        Passport::actingAs(User::findOrFail($id));

        return $this;
    }

    protected function publish(array $orderIds, array $details = []): object
    {
        $this->asDispatch()->post('/route-offers', $details + ['zone_id' => self::ZONE, 'hub_office_id' => self::HUB, 'order_ids' => $orderIds])->assertSessionHasNoErrors()->assertSessionHas('success');

        return DB::table('route_offers')->orderByDesc('id')->first();
    }

    /** The driver's stops, in order: [type, place, order ids]. */
    protected function stops(int $driverId = 20): array
    {
        return DB::table('routes_priority')->where('driver_id', $driverId)->orderBy('priority')->orderBy('order_id')->get()
            ->groupBy('priority')->map(fn ($stop) => [$stop[0]->type, (int) $stop[0]->type_id, $stop->pluck('order_id')->implode(',')])->values()->all();
    }

    public function test_orders_at_the_hub_wait_for_a_driver_beside_those_at_pharmacies(): void
    {
        $this->order(30, 101);
        $this->order(31, 102, ['statuse_id' => 7]);
        // At the hub but already given to a driver: not waiting.
        $this->order(32, 103, ['statuse_id' => 7, 'driver_id' => 21]);

        $page = $this->asDispatch()->get('/route-offers?zone='.self::ZONE)->assertOk();

        $page->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [30, 31]);
        $page->assertSeeInOrder(['Next-day orders collected', 'Bring to Brooklyn Hub', 'Deliver on this route', '#31'], false)->assertSee('At hub');
    }

    public function test_each_order_of_a_route_goes_where_its_state_and_delivery_time_say(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);                 // at the hub: delivered from it
        $this->order(31, 102);                                        // next day, at the pharmacy: to the hub
        $this->order(32, 103, ['delivery_time_id' => 2]);            // same day: to the patient
        $this->order(33, 104, ['delivery_time_id' => 3]);            // ASAP: to the patient

        $offer = $this->publish([30, 31, 32, 33]);

        $this->assertSame([30 => 'from_hub', 31 => 'to_hub', 32 => 'deliver', 33 => 'deliver'], DB::table('route_offer_orders')->orderBy('order_id')->pluck('leg', 'order_id')->all());
        // Three patients delivered to and one pharmacy collected from for the hub: four stops, at $3.75.
        $this->assertSame([self::HUB, 'A01', 4, 15.0], [(int) $offer->hub_office_id, $offer->bin, (int) $offer->stops, (float) $offer->pay]);
    }

    public function test_without_a_hub_every_order_collected_is_delivered_by_the_route(): void
    {
        $this->order(31, 102);
        $this->order(32, 103, ['delivery_time_id' => 2]);

        $offer = $this->publish([31, 32], ['hub_office_id' => '']);

        $this->assertSame([null, null, ['deliver']], [$offer->hub_office_id, $offer->bin, DB::table('route_offer_orders')->distinct()->pluck('leg')->all()]);
    }

    public function test_a_route_of_hub_orders_gets_the_hub_and_a_bin_even_when_none_was_chosen(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 7]);

        $first = $this->publish([30], ['hub_office_id' => '']);
        $second = $this->publish([31], ['hub_office_id' => '']);

        $this->assertSame([[self::HUB, 'A01'], [self::HUB, 'A02']], [[(int) $first->hub_office_id, $first->bin], [(int) $second->hub_office_id, $second->bin]]);
        // A route that only collects has nothing to sort, so it takes no bin.
        $this->order(32, 103);
        $this->assertNull($this->publish([32])->bin);
    }

    public function test_the_driver_is_told_what_is_loaded_at_the_hub_and_what_goes_back_to_it(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102);
        $this->order(32, 103, ['delivery_time_id' => 3]);
        $this->publish([30, 31, 32]);

        $offer = $this->asDriver()->getJson('/api/route-offers')->assertOk()->json('offers.0');

        $this->assertSame(
            [['id' => self::HUB, 'name' => 'Brooklyn Hub', 'address' => '100 Hub St, Brooklyn', 'location' => '40.6400,-73.9400'], 'A01', 1, 1, 3],
            [$offer['hub'], $offer['bin'], $offer['load_at_hub'], $offer['bring_to_hub'], $offer['stops']],
        );
        // The pharmacy pickup counts only what is collected there, not the package already at the hub.
        $this->assertSame([['Corner Pharmacy', '2 orders: 1 ASAP, 1 Next day', 1]], array_map(fn (array $pickup): array => [$pickup['name'], $pickup['contents'], $pickup['deliver_today']], $offer['pickups']));
    }

    public function test_taking_a_route_orders_the_stops_hub_deliveries_pickups_todays_deliveries_then_the_hub(): void
    {
        $this->order(30, 104, ['statuse_id' => 7]);                 // from the hub, far
        $this->order(31, 101, ['statuse_id' => 7]);                 // from the hub, near
        $this->order(32, 102);                                        // next day: to the hub
        $this->order(33, 103, ['delivery_time_id' => 2]);            // same day
        $this->order(34, 104, ['delivery_time_id' => 3]);            // ASAP, for a patient who also has a hub package
        $this->order(35, 102, ['delivery_time_id' => 4]);            // urgent
        $offer = $this->publish([30, 31, 32, 33, 34, 35]);

        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk()->assertJson(['orders' => 6]);

        $this->assertSame([
            ['patient', 101, '31'],        // loaded at the hub
            ['pharmacy', 1, '32,33,34,35'],
            ['patient', 102, '35'],        // urgent first
            ['patient', 104, '30,34'],     // ASAP, with the hub package for the same patient: one visit
            ['patient', 103, '33'],        // same day
            ['office', self::HUB, '32'],   // next day, back to the hub
        ], $this->stops());
        // Orders loaded at the hub stay "Hub" until scanned there; all six are the driver's.
        $this->assertSame([30 => 7, 31 => 7, 32 => 1, 33 => 1, 34 => 1, 35 => 1], DB::table('orders')->where('driver_id', 20)->orderBy('id')->pluck('statuse_id', 'id')->map(fn ($status) => (int) $status)->all());
    }
}
