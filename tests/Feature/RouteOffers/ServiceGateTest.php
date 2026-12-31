<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\ImportDispatchZones;
use App\Models\User;
use App\Support\SameDayOffers;
use App\Support\ServiceGate;
use App\Support\ServiceMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesSms;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * New orders checked against the Service Areas: once a Super Admin switches the check on, an
 * order for a QuikMedix driver is taken only when its network is open in the state of the
 * delivery address, however the order is made. Until then nothing is refused.
 */
class ServiceGateTest extends TestCase
{
    use FakesSms;
    use InsertsRows;

    private const string NY_NEXT = 'Next Day delivery is not open in New York yet.';

    private const string OH_SAME = 'Same Day delivery is not open in Ohio yet.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        config(['services.fcm.credentials' => null, 'services.beams.instance_id' => null, 'app.googlemaps_apikey' => 'test-key']);
        // Every address looked up is 1 Wall St, in the Downtown zone below.
        Http::fake(['maps.googleapis.com/*' => fn () => Http::response(['status' => 'OK', 'results' => [[
            'formatted_address' => '1 Wall St, New York, NY 10005, USA',
            'geometry' => ['location' => ['lat' => 40.7069, 'lng' => -74.0113]],
        ]]])]);
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        $this->fakeSms();
        app(ImportDispatchZones::class)->handle(['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['zone_name' => 'Downtown', 'state' => 'NY'], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[
                [-74.02, 40.70], [-74.00, 40.70], [-74.00, 40.72], [-74.02, 40.72], [-74.02, 40.70],
            ]]]],
        ]]);
        $this->row('offices', ['id' => 1, 'name' => 'Main Office', 'address' => '12 Court St, Brooklyn, NY 11201']);
        $this->row('pharmacys', ['id' => 2, 'name' => 'Corner Pharmacy', 'isactive' => 1, 'isblocked' => 0, 'bestrx_pharmacy_id' => 'BRX1', 'bestrxKey' => 'key', 'bestrxSecret' => 'secret']);
        foreach ([1 => 'Ready for pickup', 5 => 'Cancelled'] as $id => $name) {
            $this->row('statuses', ['id' => $id, 'name' => $name]);
        }
        foreach ([1, 4] as $method) {
            $this->row('delivery_methods', ['id' => $method]);
        }
        foreach ([1, 2, 3, 4] as $time) {
            $this->row('delivery_times', ['id' => $time]);
        }
        $this->row('users', ['id' => 9, 'email' => 'medic@example.test', 'phone' => '9', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 10, 'email' => 'root@example.test', 'phone' => '10', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 13, 'email' => 'admin@example.test', 'phone' => '13', 'role' => 'admin', 'isactive' => 1, 'isblocked' => 0]);
        // No ZIP code and no state written, in the Downtown zone: New York by its zone.
        $this->row('users', ['id' => 40, 'email' => 'in@example.test', 'phone' => '40', 'role' => 'user', 'pharmacy_id' => 2, 'address' => '1 Wall St', 'location' => '40.7069,-74.0113']);
        // Outside every zone and nothing written that tells the state.
        $this->row('users', ['id' => 41, 'email' => 'out@example.test', 'phone' => '41', 'role' => 'user', 'pharmacy_id' => 2, 'address' => '1 State St, Albany', 'location' => '42.6526,-73.7562']);
        $this->row('users', ['id' => 42, 'email' => 'ohio@example.test', 'phone' => '42', 'role' => 'user', 'pharmacy_id' => 2, 'address' => '500 Elm Ave, Columbus, OH 43215', 'zip' => '43215', 'location' => '39.9612,-82.9988']);
    }

    private function as(int $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($user))->withSession(['user_2fa' => $user]);
    }

    /** The order form sent by the pharmacy. */
    private function order(int $patientId, int $time = 2, array $more = []): TestResponse
    {
        return $this->as(9)->post('/orders/2/add', $more + [
            'save' => 1, 'user' => $patientId, 'count_bags' => 1, 'delivery_method' => 1, 'delivery_time' => $time,
            'type_driver' => 1, 'rx_id' => ['RX100001'], 'rf_id' => ['0'], 'rx_count' => [1], 'rx_date' => ['2026-09-22'],
        ]);
    }

    /** An order from the pharmacy's software; it asks for the next day. */
    private function bestRxOrder(string $id): TestResponse
    {
        return $this->withHeader('Authorization', 'Basic '.base64_encode('key:secret'))->postJson('/api/bestrx/Order/CreateOrder', [
            'bestrx_order_id' => $id, 'bestrx_unique_order_id' => 'U-'.$id, 'amount_to_collect' => 0,
            'refrigeration_needed' => false, 'signature_required' => false,
            'store' => ['bestrx_pharmacy_id' => 'BRX1'],
            'recipient' => [
                'first_name' => 'Regina', 'last_name' => 'Stone', 'mobile_phone' => '5550103002', 'home_phone' => '', 'email' => '',
                'address' => ['address_line_1' => '1 Wall St', 'address_line_2' => '', 'city' => 'New York', 'state' => 'NY', 'zip_code' => '10005'],
            ],
            'prescriptions' => [['rx_number' => '700 1', 'partial_fill_seqno' => 0, 'fill_date' => '2026-11-20']],
        ]);
    }

    private function orders(): int
    {
        return DB::table('orders')->count();
    }

    public function test_nothing_is_refused_until_the_check_is_switched_on(): void
    {
        $this->assertFalse(ServiceGate::on());
        // Ohio, where nothing is open; an address whose state cannot be told; Next Day, which is open nowhere yet.
        $this->order(42)->assertSessionHasNoErrors();
        $this->order(41)->assertSessionHasNoErrors();
        $this->order(40, 1)->assertSessionHasNoErrors();
        $this->bestRxOrder('B-1')->assertOk();

        $this->assertSame(4, $this->orders());
        $this->assertNull(ServiceGate::refusalFor(42, 2));
        // What the map says is the same either way; only the refusing waits for the switch.
        $this->assertSame([self::OH_SAME, self::NY_NEXT, null, ServiceGate::UNKNOWN], [ServiceGate::verdict('OH', 2), ServiceGate::verdict('NY', 1), ServiceGate::verdict('ny', 3), ServiceGate::verdict(null, 2)]);
    }

    public function test_only_a_super_admin_switches_the_check_and_a_saved_choice_wins_over_the_servers(): void
    {
        $this->as(13)->post('/service-areas/check', ['enforce' => 1])->assertForbidden();
        $this->assertFalse(ServiceGate::on());

        $this->as(10)->post('/service-areas/check', ['enforce' => 1])->assertRedirect('/service-areas')->assertSessionHas('service_notice', 'New orders are now checked against the service areas.');
        $this->assertTrue(ServiceGate::on());
        $this->assertSame(['1', 10], [DB::table('service_settings')->where('key', 'enforce')->value('value'), (int) DB::table('service_settings')->where('key', 'enforce')->value('updated_by')]);

        $this->as(10)->post('/service-areas/check', [])->assertSessionHas('service_notice', 'New orders are not checked against the service areas: they are taken as before.');
        $this->assertFalse(ServiceGate::on());
        $this->assertSame(1, DB::table('service_settings')->count());
        // Switched off on the page, it stays off whatever the server is set to.
        config(['service.enforce' => true]);
        $this->assertFalse(ServiceGate::on());
        // With nothing saved, the server's setting decides.
        DB::table('service_settings')->delete();
        $this->assertTrue(ServiceGate::on());
        config(['service.enforce' => false]);
        $this->assertFalse(ServiceGate::on());
    }

    public function test_with_the_check_on_the_order_form_takes_an_order_only_where_its_delivery_is_open(): void
    {
        ServiceGate::turn(true, 10);

        // New York, told by the zone the address lies in: Same Day is open, and so are ASAP and After Hours.
        $this->order(40)->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [ServiceGate::refusalFor(40, 2), ServiceGate::refusalFor(40, 3), ServiceGate::refusalFor(40, 4)]);
        $this->assertSame(1, $this->orders());

        // Next Day is open nowhere until a hub is set up.
        $this->order(40, 1)->assertSessionHasErrors(['delivery_time' => self::NY_NEXT]);
        $this->order(42)->assertSessionHasErrors(['delivery_time' => self::OH_SAME]);
        $this->order(42, 1)->assertSessionHasErrors(['delivery_time' => 'Next Day delivery is not open in Ohio yet.']);
        $this->order(41)->assertSessionHasErrors(['delivery_time' => ServiceGate::UNKNOWN]);
        $this->assertSame(1, $this->orders());
        $this->assertSame(0, DB::table('rxs')->whereNotIn('order_id', DB::table('orders')->pluck('id'))->count());

        // The first hub set up: Next Day in New York goes through it. Ohio is as it was.
        ServiceMap::launch(1, 10);
        $this->order(40, 1)->assertSessionHasNoErrors();
        $this->order(42, 1)->assertSessionHasErrors('delivery_time');
        $this->assertSame(2, $this->orders());

        // The hub out of use: Next Day stops, Same Day goes on.
        ServiceMap::setHubActive(1, false, 10);
        $this->order(40, 1)->assertSessionHasErrors(['delivery_time' => 'Next Day delivery in New York has no hub in use.']);
        $this->order(40)->assertSessionHasNoErrors();
        $this->assertSame(3, $this->orders());
    }

    public function test_an_order_the_pharmacys_own_driver_delivers_is_never_refused(): void
    {
        ServiceGate::turn(true, 10);

        $this->assertSame([null, null, self::OH_SAME, self::OH_SAME, self::OH_SAME], [ServiceGate::refusalFor(42, 2, 2), ServiceGate::refusalFor(42, 1, '2'), ServiceGate::refusalFor(42, 2, 1), ServiceGate::refusalFor(42, 2, null), ServiceGate::refusalFor(42, 2, '')]);
        $this->order(42, 2, ['type_driver' => 2])->assertSessionHasNoErrors();
        $this->assertSame([1, 2], [$this->orders(), (int) DB::table('orders')->value('type_driver')]);
    }

    public function test_the_state_is_that_of_the_address_deliveries_go_to(): void
    {
        ServiceGate::turn(true, 10);
        $patient = fn (int $id): object => DB::table('users')->where('id', $id)->first();

        $this->assertSame(['NY', null, 'OH'], [ServiceGate::stateOfPatient($patient(40)), ServiceGate::stateOfPatient($patient(41)), ServiceGate::stateOfPatient($patient(42))]);
        // The second address is where deliveries go: New Jersey, though the first is in Ohio.
        DB::table('users')->where('id', 42)->update(['primary_address' => 2, 'address2' => '9 Broad St, Newark, NJ', 'zip2' => '07102']);
        $this->assertSame(['NJ', null], [ServiceGate::stateOfPatient($patient(42)), ServiceGate::refusalFor(42, 2)]);
        // A ZIP code alone tells it.
        DB::table('users')->where('id', 41)->update(['zip' => '06510']);
        $this->assertSame(['CT', null], [ServiceGate::stateOfPatient($patient(41)), ServiceGate::refusal($patient(41), 2)]);

        $this->assertSame([ServiceGate::UNKNOWN, ServiceGate::UNKNOWN, ServiceGate::UNKNOWN], [ServiceGate::refusal(null, 2), ServiceGate::refusalFor(999, 2), ServiceGate::refusalFor(null, 2)]);
        // An address as it is written, before there is a patient.
        $this->assertSame([null, self::OH_SAME, ServiceGate::UNKNOWN, null],
            [ServiceGate::refusalAt('12 Court St, Brooklyn, NY 11201', null, 2), ServiceGate::refusalAt('somewhere', '43215', 2), ServiceGate::refusalAt('somewhere', '', 2), ServiceGate::refusalAt('somewhere', '43215', 2, 2)]);
    }

    public function test_an_order_is_not_repeated_where_its_delivery_is_closed(): void
    {
        $this->order(42)->assertSessionHasNoErrors();
        $this->order(40)->assertSessionHasNoErrors();
        [$ohio, $newYork] = DB::table('orders')->orderBy('id')->pluck('id')->all();
        ServiceGate::turn(true, 10);

        $this->as(9)->post('/orders/2', ['repeat' => 1, 'order_id' => $ohio])->assertRedirect('orders/2')->assertSessionHas('service_error', 'The order was not repeated. '.self::OH_SAME);
        $this->assertSame(2, $this->orders());

        $this->as(9)->post('/orders/2', ['repeat' => 1, 'order_id' => $newYork])->assertSessionMissing('service_error');
        $this->assertSame(3, $this->orders());
    }

    public function test_an_order_is_not_moved_to_a_network_that_is_closed(): void
    {
        ServiceGate::turn(true, 10);
        $this->order(40)->assertSessionHasNoErrors();
        $order = (int) DB::table('orders')->max('id');

        $this->as(9)->post("/orders/2/edit/$order", ['save' => 1, 'delivery_time' => 1, 'delivery_method' => 1, 'count_bags' => 1, 'rx_id' => ['RX100001'], 'rf_id' => ['0'], 'rx_count' => [1], 'rx_date' => ['2026-09-22']])
            ->assertRedirect('orders/2')->assertSessionHas('service_error', "Order #$order was not changed. ".self::NY_NEXT);

        $this->assertSame([2, 1], [(int) DB::table('orders')->where('id', $order)->value('delivery_time_id'), DB::table('rxs')->where('order_id', $order)->count()]);
    }

    public function test_an_order_from_the_pharmacys_software_is_answered_as_invalid_where_its_delivery_is_closed(): void
    {
        ServiceGate::turn(true, 10);

        $this->bestRxOrder('B-1')->assertStatus(400)->assertJsonPath('request_is_valid', false)->assertJsonPath('messages.message_code', 'DIS0001')
            ->assertJsonPath('messages.message', 'Your request is invalid ('.self::NY_NEXT.')');
        $this->assertSame(0, $this->orders());

        ServiceMap::launch(1, 10);
        $this->bestRxOrder('B-2')->assertOk();
        $this->assertSame(['B-2'], DB::table('orders')->pluck('bestrx_order_id')->all());
    }

    public function test_the_page_says_what_the_check_would_have_refused_of_the_last_weeks_orders(): void
    {
        $this->order(40)->assertSessionHasNoErrors();
        $this->order(42)->assertSessionHasNoErrors();
        $this->order(42)->assertSessionHasNoErrors();
        $this->order(41)->assertSessionHasNoErrors();
        // Not counted: the pharmacy's own driver, a cancelled order, an order of a month ago.
        $this->order(42, 2, ['type_driver' => 2])->assertSessionHasNoErrors();
        $this->order(42)->assertSessionHasNoErrors();
        $this->order(42)->assertSessionHasNoErrors();
        [$cancelled, $old] = DB::table('orders')->orderByDesc('id')->limit(2)->pluck('id')->all();
        DB::table('orders')->where('id', $cancelled)->update(['statuse_id' => 5]);
        DB::table('orders')->where('id', $old)->update(['created' => now()->subDays(30)]);

        $look = ServiceGate::lookBack();

        $this->assertSame([7, 4, 3], [$look['days'], $look['orders'], $look['refused']]);
        $this->assertSame([self::OH_SAME => 2, ServiceGate::UNKNOWN => 1], $look['reasons']);

        $page = (string) $this->as(10)->get('/service-areas?ajax=1')->assertOk()->json('content');
        $this->assertStringContainsString('id="service-gate-state">Off<', $page);
        $this->assertStringContainsString('The last 7 days: 4 orders for QuikMedix drivers. With the check on, <strong>3</strong> would not have been taken:', $page);
        $this->assertStringContainsString('<li>2: '.self::OH_SAME.'</li>', $page);
        $this->assertStringContainsString('action="/service-areas/check"', $page);
        $this->assertDoesNotMatchRegularExpression('/id="gate-enforce"[^>]*\schecked/', $page);

        ServiceGate::turn(true, 10);
        $page = (string) $this->as(10)->get('/service-areas?ajax=1')->assertOk()->json('content');
        $this->assertStringContainsString('id="service-gate-state">On<', $page);
        $this->assertMatchesRegularExpression('/id="gate-enforce"[^>]*\schecked/', $page);
        // The same count with the check on: it looks at what was made, not at what it refused.
        $this->assertStringContainsString('<strong>3</strong> would not have been taken:', $page);
    }

    public function test_the_check_never_stops_an_order_by_failing_itself(): void
    {
        ServiceGate::turn(true, 10);
        $this->assertSame(self::OH_SAME, ServiceGate::refusalFor(42, 2));
        // The map cannot be read.
        Schema::drop('service_states');

        $this->assertNull(ServiceGate::refusalFor(42, 2));
        $this->order(42)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->orders());
    }

    public function test_a_same_day_order_is_offered_to_drivers_as_it_is_made_once_that_is_switched_on(): void
    {
        config(['app.hereAccessId' => null]);
        DB::table('pharmacys')->where('id', 2)->update(['location' => '40.7060,-74.0100']);
        // Off as installed: the order waits for dispatch.
        $this->order(40)->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('route_offers')->count());

        $this->assertNull(SameDayOffers::save(['on' => '1'], 10));
        $this->order(40)->assertSessionHasNoErrors();

        $offer = DB::table('route_offers')->first();
        $this->assertSame([1, 1, 2, 'Same Day: Corner Pharmacy', 'open'], [DB::table('route_offers')->count(), (int) $offer->same_day, (int) $offer->pharmacy_id, $offer->name, $offer->status]);
        // The order just made is in it; the one made before the switch is still dispatch's to offer.
        $this->assertSame([(int) DB::table('orders')->max('id')], DB::table('route_offer_orders')->pluck('order_id')->map(fn ($id): int => (int) $id)->all());
        // A Next Day order, from the pharmacy's software: left to dispatch.
        $this->bestRxOrder('B-1')->assertOk();
        $this->assertSame([3, 1], [$this->orders(), DB::table('route_offers')->count()]);
    }
}
