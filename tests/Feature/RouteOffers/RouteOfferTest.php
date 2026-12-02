<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\AcceptRouteOffer;
use App\Actions\ImportDispatchZones;
use App\Models\User;
use App\Support\DispatchZones;
use App\Support\PickupSummary;
use App\Support\RouteOffers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Passport\Passport;
use Tests\Support\FakesSms;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Route offers: dispatch publishes a set of waiting orders in one zone as a route with what it
 * pays, drivers see it in the app, and the first driver to take it gets the orders on their route.
 */
class RouteOfferTest extends TestCase
{
    use FakesSms;
    use InsertsRows;

    private const BROOKLYN = 1;

    private const QUEENS = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        // No push is configured unless a test sets it up, and nothing else may call out.
        config(['services.fcm.credentials' => null, 'services.beams.instance_id' => null]);
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'access-123', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/quikmedix/messages/1']),
        ]);
        $this->fakeSms();
        $this->travelTo('2026-11-27 09:00:00');

        app(ImportDispatchZones::class)->handle(['type' => 'FeatureCollection', 'features' => [
            $this->square('Brooklyn', 40.65, -73.95, 0.10, '36047'),
            $this->square('Queens', 40.75, -73.75, 0.10, '36081'),
        ]]);
        $this->row('pharmacys', ['id' => 1, 'name' => 'Corner Pharmacy', 'address' => '1 Court St, Brooklyn', 'location' => '40.6500,-73.9500', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('pharmacys', ['id' => 2, 'name' => 'Second Pharmacy', 'address' => '9 Flatbush Ave, Brooklyn', 'location' => '40.6600,-73.9600', 'isactive' => 1, 'isblocked' => 0]);
        foreach ([1 => 'Ready for pickup', 2 => 'In process', 3 => 'On the way', 4 => 'Delivered', 5 => 'Cancelled'] as $id => $name) {
            $this->row('statuses', ['id' => $id, 'name' => $name]);
        }
        $this->row('delivery_methods', ['id' => 1, 'name' => 'Standard']);
        $this->row('delivery_times', ['id' => 1, 'name' => 'Next day']);
        $this->row('users', ['id' => 1, 'name' => 'Root', 'email' => 'root@example.test', 'phone' => '1', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 20, 'name' => 'Dee', 'last_name' => 'Driver', 'email' => 'dee@example.test', 'phone' => '20', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 21, 'name' => 'Sam', 'last_name' => 'Second', 'email' => 'sam@example.test', 'phone' => '21', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        // Three patients in Brooklyn, nearer and farther from the pharmacy, and one in Queens.
        $this->patient(101, 'Near', '40.6510,-73.9500');
        $this->patient(102, 'Far', '40.7000,-73.9000');
        $this->patient(103, 'Middle', '40.6700,-73.9300');
        $this->patient(104, 'Queens', '40.7500,-73.7500');
        $this->order(30, 102);
        $this->order(31, 101);
        $this->order(32, 103);
        $this->order(33, 101);
        $this->order(34, 104);
        $this->order(35, 103, ['pharmacy_id' => 2]);
    }

    private function square(string $name, float $lat, float $lng, float $half, string $fips): array
    {
        return ['type' => 'Feature', 'properties' => ['zone_name' => $name, 'state' => 'NY', 'county_fips' => $fips], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[
            [$lng - $half, $lat - $half], [$lng + $half, $lat - $half], [$lng + $half, $lat + $half], [$lng - $half, $lat + $half], [$lng - $half, $lat - $half],
        ]]]];
    }

    private function patient(int $id, string $name, string $location): void
    {
        $this->row('users', ['id' => $id, 'name' => $name, 'last_name' => 'Patient', 'email' => "p$id@example.test", 'phone' => (string) $id, 'role' => 'user', 'pharmacy_id' => 1,
            'address' => "$id Main St", 'zip' => '11201', 'location' => $location, 'isactive' => 1, 'isblocked' => 0]);
    }

    private function order(int $id, int $patientId, array $values = []): void
    {
        $this->row('orders', $values + ['id' => $id, 'pharmacy_id' => 1, 'user_id' => $patientId, 'statuse_id' => 1, 'type_driver' => 1, 'delivery_method_id' => 1, 'delivery_time_id' => 1]);
        DispatchZones::stampOrder($id);
    }

    private function asDispatch(): static
    {
        return $this->actingAs(User::findOrFail(1))->withSession(['user_2fa' => 1]);
    }

    /** Dispatch publishes the given Brooklyn orders; returns the offer. */
    private function publish(array $orderIds = [30, 31, 32, 33, 35], array $details = []): object
    {
        $this->asDispatch()->post('/route-offers', $details + ['zone_id' => self::BROOKLYN, 'order_ids' => $orderIds])->assertRedirect('/route-offers?zone='.self::BROOKLYN)->assertSessionHas('success');

        return DB::table('route_offers')->orderByDesc('id')->first();
    }

    private function asDriver(int $id): static
    {
        $this->app['auth']->forgetGuards();
        Passport::actingAs(User::findOrFail($id));

        return $this;
    }

    public function test_new_orders_carry_the_zone_of_the_patients_address(): void
    {
        $this->assertSame(
            [30 => self::BROOKLYN, 31 => self::BROOKLYN, 32 => self::BROOKLYN, 33 => self::BROOKLYN, 34 => self::QUEENS, 35 => self::BROOKLYN],
            DB::table('orders')->orderBy('id')->pluck('dispatch_zone_id', 'id')->map(fn ($zone) => (int) $zone)->all(),
        );
    }

    public function test_the_board_groups_waiting_orders_by_zone_and_follows_a_patient_who_moved(): void
    {
        // An order with a driver, a delivered one and a pharmacy's own delivery are not waiting.
        $this->order(40, 101, ['driver_id' => 20]);
        $this->order(41, 101, ['statuse_id' => 4]);
        $this->order(42, 101, ['type_driver' => 2]);
        // The Queens patient moved to an address outside every zone.
        DB::table('users')->where('id', 104)->update(['location' => '42.6526,-73.7562']);

        $page = $this->asDispatch()->get('/route-offers?zone='.self::BROOKLYN)->assertOk();

        $page->assertSeeInOrder(['Brooklyn, NY', '5', 'No zone', '1'], false)->assertDontSee('Queens, NY');
        $page->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [30, 31, 32, 33, 35]);
        $this->assertNull(DB::table('orders')->where('id', 34)->value('dispatch_zone_id'));
        $this->asDispatch()->get('/route-offers?zone=none')->assertOk()->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [34])->assertSee('tick them under All waiting orders')->assertDontSee('Publish route');
    }

    public function test_dispatch_publishes_a_route_named_after_the_zone_and_day_at_the_zone_rate(): void
    {
        $offer = $this->publish(details: ['pickup_time' => '9:00 AM', 'note' => 'Fridge bags']);

        // Five orders for three patients are three stops, at $3.75 a stop.
        // With no name typed the route is called after its borough.
        $this->assertSame(['Brooklyn', 'BK-1127-01', 'open', 3, 11.25, '9:00 AM', 'Fridge bags', '2026-11-27', 1], [
            $offer->name, $offer->code, $offer->status, (int) $offer->stops, (float) $offer->pay, $offer->pickup_time, $offer->note, substr($offer->delivery_date, 0, 10), (int) $offer->created_by,
        ]);
        $this->assertSame([30, 31, 32, 33, 35], DB::table('route_offer_orders')->where('route_offer_id', $offer->id)->orderBy('order_id')->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        // Corner Pharmacy, Second Pharmacy, then the nearest patient each time: about seven miles by road.
        $this->assertEqualsWithDelta(7.4, (float) $offer->miles, 0.5);
        // Orders in an offer no longer wait on the board, and nothing is on a driver's route yet.
        $this->asDispatch()->get('/route-offers')->assertOk()->assertDontSee('Brooklyn, NY')->assertSee('BK-1127-01')->assertSee('Offered to drivers');
        $this->assertSame(0, DB::table('routes_priority')->count());
    }

    public function test_publishing_notifies_the_app_of_every_active_driver_and_never_sends_a_text(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        config(['services.fcm.credentials' => json_encode([
            'project_id' => 'quikmedix', 'client_email' => 'push@quikmedix.iam.gserviceaccount.com',
            'private_key' => $privateKey, 'token_uri' => 'https://oauth2.googleapis.com/token',
        ])]);
        DB::table('users')->where('id', 20)->update(['device_token' => 'dee-phone']);
        // Without the app on a phone, a blocked driver, and a patient with the app: none is told.
        DB::table('users')->where('id', 21)->update(['device_token' => null]);
        $this->row('users', ['id' => 22, 'email' => 'blocked@example.test', 'phone' => '22', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 1, 'device_token' => 'blocked-phone']);
        DB::table('users')->where('id', 101)->update(['device_token' => 'patient-phone']);

        $this->publish();

        $pushes = Http::recorded(fn (HttpRequest $request): bool => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn (array $exchange): array => [$exchange[0]['message']['token'], $exchange[0]['message']['notification']['title'], $exchange[0]['message']['notification']['body']])->values()->all();
        $this->assertSame([['dee-phone', 'New route: Brooklyn', '3 stops, about 8 miles, pays $11.25. Open Available Routes to take it.']], $pushes);
        $this->assertSame([], $this->texts);
    }

    public function test_the_board_has_a_map_of_the_waiting_orders_to_draw_the_route_on(): void
    {
        // This patient's deliveries go to their second address, and this one has no map position.
        DB::table('users')->where('id', 101)->update(['primary_address' => 2, 'location2' => '40.6520,-73.9510']);
        DB::table('users')->where('id', 103)->update(['location' => null]);
        DispatchZones::refreshWaitingOrders();

        $page = $this->asDispatch()->get('/route-offers?zone=all')->assertOk();

        $page->assertSee('id="offer-map"', false)->assertSee('Select delivery area')->assertSeeInOrder(['route-offer-form.js', 'window.routeOfferPage', 'route-map-tools.js', 'route-offer-map.js'], false);
        // What the map is given: each order with its patient, where it is delivered and where it is picked up.
        $page->assertViewHas('orders', fn ($orders) => $orders->map(fn ($order) => [$order->id, $order->user_id, $order->delivery_location, $order->pharmacy_id, $order->pharmacy_location])->all() === [
            [32, 103, null, 1, '40.6500,-73.9500'],
            [35, 103, null, 2, '40.6600,-73.9600'],
            [30, 102, '40.7000,-73.9000', 1, '40.6500,-73.9500'],
            [31, 101, '40.6520,-73.9510', 1, '40.6500,-73.9500'],
            [33, 101, '40.6520,-73.9510', 1, '40.6500,-73.9500'],
            [34, 104, '40.7500,-73.7500', 1, '40.6500,-73.9500'],
        ]);
        $page->assertSee('40.6520,-73.9510', false)->assertSee('Near Patient', false)->assertDontSee('40.6510,-73.9500', false);

        // One zone's view has the map too; the view of orders that cannot be offered from there has none.
        $this->asDispatch()->get('/route-offers?zone='.self::BROOKLYN)->assertOk()->assertSee('id="offer-map"', false);
        $this->asDispatch()->get('/route-offers?zone=none')->assertOk()->assertDontSee('offer-map', false)->assertDontSee('routeOfferPage', false);
        $this->asDispatch()->get('/route-offers')->assertOk()->assertDontSee('offer-map', false);
    }

    public function test_dispatch_names_a_route_and_drivers_see_that_name(): void
    {
        $offer = $this->publish([30, 31], ['name' => '  Brooklyn morning  ', 'pay' => '90']);

        $this->assertSame(['Brooklyn morning', 'BK-1127-01'], [$offer->name, $offer->code]);
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSeeInOrder(['Brooklyn morning', 'BK-1127-01'], false);
        $listed = $this->asDriver(20)->getJson('/api/route-offers')->assertOk()->json('offers.0');
        $this->assertSame(['Brooklyn morning', 'Brooklyn', 90.0], [$listed['name'], $listed['zone'], (float) $listed['pay']]);
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        $this->assertSame('Brooklyn morning', $this->asDriver(20)->getJson('/api/route-offers')->json('mine.name'));
    }

    public function test_a_route_made_before_routes_had_names_goes_by_its_zone(): void
    {
        $offer = $this->publish([30]);
        DB::table('route_offers')->update(['name' => null]);

        $this->assertSame('Brooklyn', $this->asDriver(20)->getJson('/api/route-offers')->assertOk()->json('offers.0.name'));
        $this->app['auth']->forgetGuards();
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSeeInOrder(['<strong>Brooklyn</strong>', $offer->code], false);
    }

    public function test_a_route_put_together_by_hand_takes_orders_from_any_zone_and_from_none(): void
    {
        // The Brooklyn patient of order 30 has no map position any more, so the order is in no zone.
        DB::table('users')->where('id', 102)->update(['location' => null]);

        $page = $this->asDispatch()->get('/route-offers?zone=all')->assertOk();
        // Every waiting order is listed with its zone, none is ticked beforehand, and the route is named after a zone from a list.
        $page->assertViewHas('orders', fn ($orders) => $orders->pluck('zone_name', 'id')->all() === [30 => null, 31 => 'Brooklyn', 32 => 'Brooklyn', 33 => 'Brooklyn', 35 => 'Brooklyn', 34 => 'Queens']);
        $page->assertSeeInOrder(['All waiting orders', '6', 'Borough or county', 'Brooklyn, NY', 'Queens, NY', 'Route name', 'No zone'], false)->assertDontSee('checked', false);

        $this->asDispatch()->post('/route-offers', ['zone_id' => self::QUEENS, 'any_zone' => 1, 'name' => 'Queens and Brooklyn', 'pay' => '120', 'order_ids' => [30, 31, 34]])
            ->assertRedirect('/route-offers?zone=all')->assertSessionHas('success', 'Route Queens and Brooklyn (QN-1127-01) is now offered to drivers: 3 stops, pays $120.00.');

        $offer = DB::table('route_offers')->sole();
        $this->assertSame(['Queens and Brooklyn', 'QN-1127-01', self::QUEENS, 3, 120.0], [$offer->name, $offer->code, (int) $offer->dispatch_zone_id, (int) $offer->stops, (float) $offer->pay]);
        $this->assertSame([30, 31, 34], DB::table('route_offer_orders')->orderBy('order_id')->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        // The driver who takes it gets all three, the order without a map position included.
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk()->assertJson(['orders' => 3]);
        $this->assertSame([30, 31, 34], DB::table('orders')->where('driver_id', 20)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_route_by_hand_needs_a_borough_or_county_and_says_so_when_none_is_loaded(): void
    {
        $this->asDispatch()->post('/route-offers', ['any_zone' => 1, 'order_ids' => [30]])->assertSessionHasErrors(['zone_id' => 'Choose the borough or county the route is named after.']);
        $this->asDispatch()->post('/route-offers', ['zone_id' => self::BROOKLYN, 'any_zone' => 1, 'name' => str_repeat('x', 101), 'order_ids' => [30]])->assertSessionHasErrors('name');

        DB::table('dispatch_zones')->update(['active' => 0]);
        $this->asDispatch()->get('/route-offers?zone=all')->assertOk()->assertSee('No zone is in use yet')->assertDontSee('Publish route');
        $this->assertSame(0, DB::table('route_offers')->count());
    }

    public function test_the_next_route_that_day_gets_the_next_number_and_a_typed_pay_wins(): void
    {
        $this->publish([30]);
        $second = $this->publish([31, 33], ['pay' => '150', 'delivery_date' => '2026-11-27']);
        $tomorrow = $this->publish([32], ['delivery_date' => '2026-11-28']);

        $this->assertSame(['BK-1127-02', 150.0, 1], [$second->code, (float) $second->pay, (int) $second->stops]);
        $this->assertSame('BK-1128-01', $tomorrow->code);
    }

    public function test_orders_that_cannot_be_offered_are_left_out_and_an_empty_offer_is_refused(): void
    {
        $this->publish([30]);

        // Order 30 is already offered, 34 is in Queens, 999 does not exist: only 31 goes in.
        $offer = $this->publish([30, 31, 34, 999]);
        $this->assertSame([31], DB::table('route_offer_orders')->where('route_offer_id', $offer->id)->pluck('order_id')->map(fn ($id) => (int) $id)->all());

        $this->asDispatch()->post('/route-offers', ['zone_id' => self::BROOKLYN, 'order_ids' => [30, 34]])->assertSessionHas('error');
        $this->asDispatch()->post('/route-offers', ['zone_id' => self::BROOKLYN])->assertSessionHasErrors('order_ids');
        $this->assertSame(2, DB::table('route_offers')->count());
    }

    public function test_a_dispatcher_with_an_admin_zone_offers_only_that_zones_pharmacies(): void
    {
        $this->row('admin_areas', ['id' => 7, 'name' => 'North']);
        DB::table('pharmacys')->where('id', 2)->update(['zone_id' => 7]);
        DB::table('users')->where('id', 1)->update(['role' => 'dispadmin', 'zone_id' => 7]);

        $this->asDispatch()->get('/route-offers?zone='.self::BROOKLYN)->assertOk()->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [35]);
        $offer = $this->publish([30, 35]);

        $this->assertSame([35], DB::table('route_offer_orders')->where('route_offer_id', $offer->id)->pluck('order_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_driver_sees_open_offers_without_any_patient_details(): void
    {
        $this->publish(details: ['pickup_time' => '9:00 AM']);

        $answer = $this->asDriver(20)->getJson('/api/route-offers')->assertOk();

        $answer->assertJson(['mine' => null, 'can_accept' => true]);
        $offer = $answer->json('offers.0');
        $this->assertSame(
            ['BK-1127-01', 'Brooklyn', 'open', 'Brooklyn', 'NY', '2026-11-27', '9:00 AM', 3, 5, 11.25, '$11.25'],
            [$offer['code'], $offer['name'], $offer['status'], $offer['zone'], $offer['state'], $offer['delivery_date'], $offer['pickup_time'], $offer['stops'], $offer['orders'], $offer['pay'], $offer['pay_text']],
        );
        $this->assertSame([
            ['id' => 1, 'name' => 'Corner Pharmacy', 'address' => '1 Court St, Brooklyn', 'location' => '40.6500,-73.9500'],
            ['id' => 2, 'name' => 'Second Pharmacy', 'address' => '9 Flatbush Ave, Brooklyn', 'location' => '40.6600,-73.9600'],
        ], array_map(fn (array $pickup): array => array_intersect_key($pickup, array_flip(['id', 'name', 'address', 'location'])), $offer['pickups']));
        $this->assertStringNotContainsString('Patient', $answer->getContent());
        $this->assertStringNotContainsString('Main St', $answer->getContent());
    }

    public function test_a_driver_is_told_what_each_pickup_holds_and_how_much_of_it_is_for_today(): void
    {
        $this->row('delivery_times', ['id' => 2, 'name' => 'Same day']);
        $this->row('delivery_times', ['id' => 3, 'name' => 'ASAP']);
        DB::table('orders')->where('id', 31)->update(['delivery_time_id' => 3]);
        DB::table('orders')->whereIn('id', [32, 35])->update(['delivery_time_id' => 2]);
        // The route is delivered on Friday 2026-11-27. Corner Pharmacy closes at 7 that day; Second Pharmacy has no hours filled in.
        DB::table('pharmacys')->where('id', 1)->update(['schedule' => json_encode([0 => ['open' => '09:00', 'close' => '18:00'], 4 => ['open' => '09:00', 'close' => '19:00']])]);

        $offer = $this->publish();
        $listed = $this->asDriver(20)->getJson('/api/route-offers')->assertOk()->json('offers.0');

        // The whole route: the most pressing kind first.
        $this->assertSame(['5 orders: 1 ASAP, 2 Same day, 2 Next day', 3], [$listed['contents'], $listed['deliver_today']]);
        $this->assertSame([['id' => 3, 'name' => 'ASAP', 'orders' => 1], ['id' => 2, 'name' => 'Same day', 'orders' => 1 + 1], ['id' => 1, 'name' => 'Next day', 'orders' => 2]], $listed['by_time']);
        // Each pharmacy: what is collected there, and by when. Both hold orders for today, so the 2 PM cut-off applies.
        $this->assertSame([
            ['Corner Pharmacy', 4, 2, '4 orders: 1 ASAP, 1 Same day, 2 Next day', '7:00 PM', '2:00 PM'],
            ['Second Pharmacy', 1, 1, '1 order: 1 Same day', null, '2:00 PM'],
        ], array_map(fn (array $pickup): array => [$pickup['name'], $pickup['orders'], $pickup['deliver_today'], $pickup['contents'], $pickup['closes_at'], $pickup['pickup_by']], $listed['pickups']));
        // No pickup time was typed, so the route's is the earliest of them.
        $this->assertSame('2:00 PM', $offer->pickup_time);
        $this->assertSame('2:00 PM', $listed['pickup_time']);
        // Dispatch sees the same summary beside the route.
        $this->app['auth']->forgetGuards();
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSeeInOrder(['BK-1127-01', '5 orders: 1 ASAP, 2 Same day, 2 Next day', '2:00 PM'], false);
    }

    public function test_a_typed_pickup_time_is_kept_and_the_cut_off_gives_way_to_an_early_closing(): void
    {
        // Fridays the pharmacy closes at 4:30, Saturdays its hours are not filled in.
        DB::table('pharmacys')->where('id', 1)->update(['schedule' => json_encode([4 => ['open' => '09:00', 'close' => '16:30']])]);

        $this->assertSame('1:15 PM', $this->publish([30], ['pickup_time' => '1:15 PM'])->pickup_time);
        // Next-day orders are collected by 5 PM, but an hour before this pharmacy closes comes sooner.
        $this->assertSame('3:30 PM', $this->publish([31])->pickup_time);
        // With no hours for the day, the cut-off stands.
        $this->assertSame('5:00 PM', $this->publish([32], ['delivery_date' => '2026-11-28'])->pickup_time);
        // The cut-offs are settings.
        config(['dispatch.pickup_cutoff_next_day' => '15:00']);
        $this->assertSame('3:00 PM', $this->publish([33])->pickup_time);
    }

    public function test_a_pickup_is_summed_up_for_the_drivers_stop_at_the_pharmacy(): void
    {
        $this->row('delivery_times', ['id' => 4, 'name' => 'Urgent']);
        DB::table('orders')->where('id', 33)->update(['delivery_time_id' => 4]);
        $hours = json_encode(['4' => ['open' => '08:00', 'close' => '20:30'], '5' => ['open' => '10:00', 'close' => 'late']]);

        // Friday, the day the test runs on.
        $this->assertSame([
            'orders' => 3, 'deliver_today' => 1,
            'by_time' => [['id' => 4, 'name' => 'Urgent', 'orders' => 1], ['id' => 1, 'name' => 'Next day', 'orders' => 2]],
            'contents' => '3 orders: 1 Urgent, 2 Next day', 'closes_at' => '8:30 PM', 'pickup_by' => '2:00 PM',
        ], PickupSummary::forStop(['30', '31', '33'], $hours));
        $this->assertSame(['orders' => 1, 'deliver_today' => 0, 'by_time' => [['id' => 1, 'name' => 'Next day', 'orders' => 1]], 'contents' => '1 order: 1 Next day'], PickupSummary::of([30]));
        $this->assertSame(['orders' => 0, 'deliver_today' => 0, 'by_time' => [], 'contents' => ''], PickupSummary::of([]));
        // A day without hours, hours that are not a time, and no hours at all give no deadline.
        $none = ['closes_at' => null, 'pickup_by' => null];
        $this->assertSame([$none, $none, $none, $none], [
            PickupSummary::hours($hours, Carbon::parse('2026-11-30')), PickupSummary::hours($hours, Carbon::parse('2026-11-28')), PickupSummary::hours(null), PickupSummary::hours('not json'),
        ]);
        // The driver's route answer needs MySQL to run; this is the line that puts the summary on the pharmacy stop.
        $this->assertStringContainsString("\$routes[\$key]->pickup=\\App\\Support\\PickupSummary::forStop(explode(',', (string) \$value->order_id), \$pharmacy->schedule ?? null);", (string) file_get_contents(app_path('Http/Controllers/Api/RouteController.php')));
    }

    public function test_taking_an_offer_puts_its_orders_on_the_drivers_route_pharmacies_first_then_the_nearest_patient(): void
    {
        $offer = $this->publish();
        // The driver is already carrying one order; the offer's stops come after it.
        $this->row('routes_priority', ['driver_id' => 20, 'order_id' => 900, 'type' => 'patient', 'type_id' => 900, 'priority' => 4]);

        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk()->assertExactJson(['message' => 'Route BK-1127-01 is yours.', 'orders' => 5]);

        $this->assertSame([
            [5, 'pharmacy', 1, '30,31,32,33'],
            [6, 'pharmacy', 2, '35'],
            [7, 'patient', 101, '31,33'],
            [8, 'patient', 103, '32,35'],
            [9, 'patient', 102, '30'],
        ], DB::table('routes_priority')->where('driver_id', 20)->where('order_id', '!=', 900)->orderBy('priority')->orderBy('order_id')->get()
            ->groupBy('priority')->map(fn ($stop, $priority) => [$priority, $stop[0]->type, (int) $stop[0]->type_id, $stop->pluck('order_id')->implode(',')])->values()->all());
        // Flat rate with the amount still to come, so the stops count as waiting for the route to be closed.
        $this->assertSame([[1, -1.0]], DB::table('routes_priority')->where('order_id', '!=', 900)->distinct()->get(['type_pay', 'pay_value'])->map(fn ($row) => [(int) $row->type_pay, (float) $row->pay_value])->all());
        $this->assertSame([[20, '2']], DB::table('orders')->whereIn('id', [30, 31, 32, 33, 35])->distinct()->get(['driver_id', 'ready'])->map(fn ($row) => [(int) $row->driver_id, (string) $row->ready])->all());
        $this->assertNull(DB::table('orders')->where('id', 34)->value('driver_id'));
        $taken = DB::table('route_offers')->where('id', $offer->id)->first();
        $this->assertSame(['accepted', 20, '2026-11-27 09:00:00'], [$taken->status, (int) $taken->driver_id, $taken->accepted_at]);
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSee('Taken by Dee Driver');
    }

    public function test_only_the_first_driver_gets_an_offer(): void
    {
        $offer = $this->publish();
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();

        $this->asDriver(21)->postJson("/api/route-offers/{$offer->id}/accept")->assertStatus(409)->assertExactJson(['message' => AcceptRouteOffer::TAKEN, 'errors' => 'Conflict']);
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertStatus(409)->assertJson(['message' => 'This route is already yours.']);

        $this->assertSame([20], DB::table('routes_priority')->distinct()->pluck('driver_id')->map(fn ($id) => (int) $id)->all());
        // Each of the five orders has its pick-up and its delivery on the route, once.
        $this->assertSame(10, DB::table('routes_priority')->count());
        // The other driver no longer sees it; the one who took it sees it as theirs.
        $this->asDriver(21)->getJson('/api/route-offers')->assertOk()->assertExactJson(['offers' => [], 'mine' => null, 'can_accept' => true]);
        $this->asDriver(20)->getJson('/api/route-offers')->assertOk()->assertExactJson([
            'offers' => [], 'can_accept' => false,
            'mine' => ['id' => (int) $offer->id, 'code' => 'BK-1127-01', 'name' => 'Brooklyn', 'zone' => 'Brooklyn', 'stops' => 3, 'pay' => 11.25, 'pay_text' => '$11.25', 'status' => ['key' => 'accepted', 'label' => 'Accepted']],
        ]);
    }

    public function test_a_driver_takes_one_offer_at_a_time(): void
    {
        $first = $this->publish([30]);
        $second = $this->publish([31]);
        $this->asDriver(20)->postJson("/api/route-offers/{$first->id}/accept")->assertOk();

        $this->asDriver(20)->postJson("/api/route-offers/{$second->id}/accept")->assertStatus(409)->assertJson(['message' => AcceptRouteOffer::BUSY]);
        $this->assertSame('open', DB::table('route_offers')->where('id', $second->id)->value('status'));

        // Once the first route's stops are done, the next can be taken.
        DB::table('routes_priority')->delete();
        $this->asDriver(20)->postJson("/api/route-offers/{$second->id}/accept")->assertOk();
    }

    public function test_orders_that_left_an_open_offer_are_not_handed_over(): void
    {
        $offer = $this->publish([30, 31, 32]);
        // Since it was published one order was cancelled and dispatch gave another to a driver.
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 5]);
        DB::table('orders')->where('id', 31)->update(['driver_id' => 21]);

        // Dispatch is told on the board, and the driver is shown what is left.
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSee('2 orders have left this route since.');
        $listed = $this->asDriver(20)->getJson('/api/route-offers')->assertOk()->json('offers.0');
        $this->assertSame([1, 1], [$listed['orders'], $listed['stops']]);
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk()->assertJson(['orders' => 1]);
        $this->assertSame(1, (int) DB::table('route_offers')->where('id', $offer->id)->value('stops'));

        $this->assertSame([32], DB::table('routes_priority')->where('driver_id', 20)->distinct()->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(21, (int) DB::table('orders')->where('id', 31)->value('driver_id'));
    }

    public function test_an_offer_with_no_orders_left_is_not_listed_and_cannot_be_taken(): void
    {
        $offer = $this->publish([30]);
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 5]);

        $this->asDriver(20)->getJson('/api/route-offers')->assertOk()->assertJson(['offers' => []]);
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertStatus(409)->assertJson(['message' => AcceptRouteOffer::GONE]);

        $this->assertSame(['withdrawn', null], [DB::table('route_offers')->value('status'), DB::table('route_offers')->value('driver_id')]);
        $this->asDriver(20)->postJson('/api/route-offers/999/accept')->assertStatus(409)->assertJson(['message' => AcceptRouteOffer::GONE]);
    }

    public function test_dispatch_withdraws_an_open_offer_and_its_orders_wait_again(): void
    {
        $offer = $this->publish([30, 31]);

        $this->asDispatch()->post("/route-offers/{$offer->id}/withdraw")->assertRedirect('/route-offers')->assertSessionHas('success');

        $this->asDriver(20)->getJson('/api/route-offers')->assertOk()->assertJson(['offers' => []]);
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertStatus(409)->assertJson(['message' => AcceptRouteOffer::GONE]);
        $this->app['auth']->forgetGuards();
        $this->asDispatch()->get('/route-offers?zone='.self::BROOKLYN)->assertOk()->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [30, 31, 32, 33, 35]);
        // The orders can go into a new offer, which gets the next number.
        $this->assertSame('BK-1127-02', $this->publish([30, 31])->code);
    }

    public function test_an_offer_a_driver_took_cannot_be_withdrawn(): void
    {
        $offer = $this->publish([30]);
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->asDispatch()->post("/route-offers/{$offer->id}/withdraw")->assertSessionHas('error');

        $this->assertSame('accepted', DB::table('route_offers')->value('status'));
    }

    public function test_only_drivers_use_the_offers_in_the_app_and_only_dispatch_the_board(): void
    {
        $offer = $this->publish([30]);

        $this->asDriver(101)->getJson('/api/route-offers')->assertForbidden();
        $this->asDriver(101)->postJson("/api/route-offers/{$offer->id}/accept")->assertForbidden();
        $this->assertSame('open', DB::table('route_offers')->value('status'));

        $this->app['auth']->forgetGuards();
        DB::table('users')->where('id', 1)->update(['role' => 'medic', 'pharmacy_id' => 1]);
        $this->asDispatch()->get('/route-offers')->assertForbidden();
        $this->asDispatch()->post('/route-offers', ['zone_id' => self::BROOKLYN, 'order_ids' => [31]])->assertForbidden();
        $this->asDispatch()->post("/route-offers/{$offer->id}/withdraw")->assertForbidden();
    }

    public function test_the_drivers_route_page_offers_the_route_pay_as_the_flat_rate(): void
    {
        $offer = $this->publish([30, 31], ['pay' => '135']);
        $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();

        $waiting = RouteOffers::awaitingPay(20);
        $this->assertSame(['BK-1127-01', 135.0], [$waiting->code, (float) $waiting->pay]);

        // Delivered and waiting for the route to be closed: still to be paid.
        DB::table('routes_priority')->delete();
        $this->row('payouts_driver', ['driver_id' => 20, 'order_id' => 30, 'amount' => -1]);
        $this->assertSame('BK-1127-01', RouteOffers::awaitingPay(20)->code);

        // Once the route is closed the stops carry real amounts and nothing is waiting.
        DB::table('payouts_driver')->update(['amount' => 67.5]);
        $this->assertNull(RouteOffers::awaitingPay(20));
        $this->assertNull(RouteOffers::awaitingPay(21));
    }

    public function test_the_route_page_names_the_offer_and_uses_its_pay(): void
    {
        // The page itself needs MySQL to draw; these are the two places the offer reaches it.
        $controller = (string) file_get_contents(app_path('Http/Controllers/RoutePlanningController.php'));
        $this->assertStringContainsString('$route_offer = RouteOffers::awaitingPay($driver_id);', $controller);
        $this->assertStringContainsString('$pay_value = (float) $route_offer->pay;', $controller);
        $page = (string) file_get_contents(resource_path('views/routes/driver.blade.php'));
        $this->assertStringContainsString('The driver took route <strong>{{ $route_offer->code }}</strong>', $page);
    }
}
