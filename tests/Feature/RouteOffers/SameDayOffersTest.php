<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\OfferSameDayOrder;
use App\Models\User;
use App\Support\SameDayOffers;
use Illuminate\Support\Facades\DB;

/**
 * The Same Day network without hubs: once switched on, the system offers a Same Day order the
 * moment it is made, straight from its pharmacy to the patient, paid by distance and shown to
 * the drivers near the pharmacy, wider as it waits.
 */
class SameDayOffersTest extends HubRouteTest
{
    /** The pharmacy is at 40.6500,-73.9500; a degree of latitude is 69.09 miles. */
    private function milesNorth(float $miles): string
    {
        return sprintf('%.4f,-73.9500', 40.65 + $miles / 69.0941);
    }

    private function switchOn(array $settings = []): void
    {
        $this->assertNull(SameDayOffers::save($settings + ['on' => '1'], 1));
    }

    private function sameDay(int $id, int $patientId, array $values = []): void
    {
        $this->order($id, $patientId, $values + ['delivery_time_id' => 2]);
    }

    private function offer(int $orderId): ?object
    {
        $made = app(OfferSameDayOrder::class)->handle($orderId);

        return $made === null ? null : DB::table('route_offers')->where('id', $made->id)->first();
    }

    /** @return list<int> the ids of the offers the driver's app lists */
    private function listed(int $driverId): array
    {
        return array_column($this->asDriver($driverId)->getJson('/api/route-offers')->assertOk()->json('offers'), 'id');
    }

    public function test_as_installed_the_system_offers_nothing_itself(): void
    {
        $this->sameDay(30, 101);

        $this->assertFalse(SameDayOffers::on());
        OfferSameDayOrder::quietly(30);
        $this->assertNull($this->offer(30));
        $this->assertSame(0, DB::table('route_offers')->count());
        $this->assertSame(SameDayOffers::DEFAULTS, SameDayOffers::settings());
    }

    public function test_a_same_day_order_is_offered_straight_from_its_pharmacy_and_paid_by_distance(): void
    {
        $this->switchOn();
        // Patient 104 is 0.03 degrees north of the pharmacy: 2.07 miles in a straight line, 2.7 by the road factor.
        $this->sameDay(30, 104);

        OfferSameDayOrder::quietly(30);

        $offer = DB::table('route_offers')->first();
        $this->assertSame([1, 1, '40.6500,-73.9500', 'Same Day: Corner Pharmacy', 'Now', 'open', 1, self::ZONE],
            [(int) $offer->same_day, (int) $offer->pharmacy_id, $offer->origin, $offer->name, $offer->pickup_time, $offer->status, (int) $offer->stops, (int) $offer->dispatch_zone_id]);
        // No hub, no bin, nobody of dispatch behind it, for today.
        $this->assertSame([null, null, null, null, '2026-11-27'], [$offer->hub_office_id, $offer->bin, $offer->created_by, $offer->driver_id, substr((string) $offer->delivery_date, 0, 10)]);
        $this->assertStringStartsWith('BK-1127-', $offer->code);
        // $5.00 for the route and $1.00 a mile.
        $this->assertEqualsWithDelta(7.70, (float) $offer->pay, 0.001);
        $this->assertEqualsWithDelta(2.7, (float) $offer->miles, 0.001);
        $this->assertSame([[30, 'deliver']], DB::table('route_offer_orders')->where('route_offer_id', $offer->id)->get()->map(fn (object $row): array => [(int) $row->order_id, $row->leg])->all());
        // Asked again for the same order: it is in an offer already.
        OfferSameDayOrder::quietly(30);
        $this->assertSame([1, 1], [DB::table('route_offers')->count(), DB::table('route_offer_orders')->count()]);
    }

    public function test_a_short_trip_pays_the_minimum(): void
    {
        $this->switchOn();
        $this->sameDay(30, 101);

        $this->assertEqualsWithDelta(7.00, (float) $this->offer(30)->pay, 0.001);
    }

    public function test_asap_and_after_hours_are_offered_too_and_everything_else_is_left_to_dispatch(): void
    {
        $this->switchOn(['max_stops' => 1]);
        $this->sameDay(30, 101, ['delivery_time_id' => 3]);
        $this->sameDay(31, 102, ['delivery_time_id' => 4]);
        $this->assertNotNull($this->offer(30));
        $this->assertNotNull($this->offer(31));

        // Next day; the pharmacy's own driver; given to a driver already; waiting at the hub; cancelled; asked for tomorrow; no such order.
        $this->sameDay(32, 103, ['delivery_time_id' => 1]);
        $this->sameDay(33, 103, ['type_driver' => 2]);
        $this->sameDay(34, 103, ['driver_id' => 20]);
        $this->sameDay(35, 103, ['statuse_id' => 7]);
        $this->sameDay(36, 103, ['statuse_id' => 5]);
        $this->sameDay(37, 103, ['delivery_date' => '2026-11-28']);
        foreach ([32, 33, 34, 35, 36, 37, 999] as $order) {
            $this->assertNull($this->offer($order), "Order $order");
        }
        // Asked for today by its date: offered.
        $this->sameDay(38, 104, ['delivery_date' => '2026-11-27']);
        $this->assertNotNull($this->offer(38));

        $this->assertSame([30, 31, 38], DB::table('route_offer_orders')->orderBy('order_id')->pluck('order_id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_orders_of_one_pharmacy_share_its_open_offer_until_it_is_full_or_taken(): void
    {
        $this->switchOn(['max_stops' => 2]);
        $this->sameDay(30, 101);
        $this->sameDay(31, 102);
        $this->sameDay(32, 103);

        $first = $this->offer(30);
        $joined = $this->offer(31);

        // One offer, two stops: the pharmacy, 101 and on to 102 is 0.01 degrees, 0.9 miles by the road factor. $5.00 + $0.90 + $3.00 for the second stop.
        $this->assertSame($first->id, $joined->id);
        $this->assertSame([2, 1], [(int) $joined->stops, DB::table('route_offers')->count()]);
        $this->assertEqualsWithDelta(8.90, (float) $joined->pay, 0.001);
        $this->assertEqualsWithDelta(0.9, (float) $joined->miles, 0.001);

        // Full: the third order opens another offer.
        $second = $this->offer(32);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame([1, 2], [(int) $second->stops, DB::table('route_offers')->count()]);

        // Taken: an order made after that does not join it.
        $this->add('locations', ['user_id' => 20, 'location' => '40.6501,-73.9500']);
        $this->asDriver()->postJson("/api/route-offers/{$second->id}/accept")->assertOk();
        $this->sameDay(33, 104);
        $third = $this->offer(33);
        $this->assertSame([3, 1, 'open'], [DB::table('route_offers')->count(), (int) $third->stops, $third->status]);
        $this->assertSame([1, 'accepted'], [DB::table('route_offer_orders')->where('route_offer_id', $second->id)->count(), DB::table('route_offers')->where('id', $second->id)->value('status')]);
    }

    public function test_two_orders_for_one_patient_are_one_stop(): void
    {
        $this->switchOn();
        $this->sameDay(30, 104);
        $this->sameDay(31, 104);

        $this->offer(30);
        $offer = $this->offer(31);

        $this->assertSame([1, 2], [(int) $offer->stops, DB::table('route_offer_orders')->where('route_offer_id', $offer->id)->count()]);
        $this->assertEqualsWithDelta(7.70, (float) $offer->pay, 0.001);
    }

    public function test_the_driver_who_takes_it_collects_at_the_pharmacy_and_delivers(): void
    {
        $this->switchOn();
        $this->sameDay(30, 101);
        $this->sameDay(31, 102);
        $this->offer(30);
        $offer = $this->offer(31);
        $this->add('locations', ['user_id' => 20, 'location' => '40.6501,-73.9500']);

        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk()->assertJsonPath('orders', 2);

        $this->assertSame([['pharmacy', 1, '30,31'], ['patient', 101, '30'], ['patient', 102, '31']], $this->stops());
        $this->assertSame([20, 20], DB::table('orders')->whereIn('id', [30, 31])->orderBy('id')->pluck('driver_id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_no_offer_is_made_where_same_day_is_closed_or_an_end_is_not_on_the_map(): void
    {
        $this->switchOn();
        $this->sameDay(30, 101);
        $this->sameDay(31, 102);
        $this->sameDay(32, 103);

        // Same Day closed in the state of the delivery address.
        DB::table('service_states')->where('code', 'NY')->update(['same_day' => false]);
        $this->assertNull($this->offer(30));
        DB::table('service_states')->where('code', 'NY')->update(['same_day' => true]);
        // The patient is not on the map.
        DB::table('users')->where('id', 102)->update(['location' => '']);
        $this->assertNull($this->offer(31));
        // The pharmacy is not on the map.
        DB::table('pharmacys')->where('id', 1)->update(['location' => '']);
        $this->assertNull($this->offer(32));
        $this->assertSame(0, DB::table('route_offers')->count());

        DB::table('pharmacys')->where('id', 1)->update(['location' => '40.6500,-73.9500']);
        $this->assertNotNull($this->offer(30));
    }

    public function test_outside_every_zone_the_offer_is_made_in_a_zone_for_the_rest_of_the_state(): void
    {
        $this->switchOn();
        DB::table('service_states')->where('code', 'OH')->update(['same_day' => true, 'compliance_approved' => true, 'operational_ready' => true]);
        $this->add('pharmacys', ['id' => 2, 'name' => 'Columbus Drugs', 'address' => '1 High St, Columbus, OH 43215', 'location' => '39.9600,-83.0000', 'phone' => '6140000000', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('pharmacys', ['id' => 3, 'name' => 'Buckeye Pharmacy', 'address' => '9 Broad St, Columbus, OH 43215', 'location' => '39.9700,-83.0000', 'phone' => '6140000001', 'isactive' => 1, 'isblocked' => 0]);
        foreach ([201 => '39.9900,-83.0000', 202 => '39.9800,-83.0000'] as $id => $location) {
            $this->add('users', ['id' => $id, 'name' => "Patient$id", 'last_name' => 'Ohio', 'email' => "p$id@example.test", 'phone' => "6145550$id", 'role' => 'user', 'pharmacy_id' => 2,
                'address' => "$id Elm Ave, Columbus, OH 43215", 'zip' => '43215', 'location' => $location, 'isactive' => 1, 'isblocked' => 0]);
        }
        $this->sameDay(40, 201, ['pharmacy_id' => 2]);
        $this->sameDay(41, 202, ['pharmacy_id' => 3]);

        $offer = $this->offer(40);

        $zone = DB::table('dispatch_zones')->where('id', $offer->dispatch_zone_id)->first();
        $this->assertSame(['OHSD', 'Ohio', 'OH', null], [$zone->code, $zone->name, $zone->state, $zone->county]);
        $this->assertStringStartsWith('OHSD-1127-', $offer->code);
        $this->assertSame([2, 'Same Day: Columbus Drugs', '39.9600,-83.0000'], [(int) $offer->pharmacy_id, $offer->name, $offer->origin]);
        // The order itself lies in no zone, as before; the zone has no outline and takes no address by the map.
        $this->assertNull(DB::table('orders')->where('id', 40)->value('dispatch_zone_id'));
        $this->assertNull(\App\Support\DispatchZones::zoneIdFor('39.9900,-83.0000'));

        // The next Ohio order, of another pharmacy: its own offer, in the same zone.
        $other = $this->offer(41);
        $this->assertSame([$zone->id, 2, 2], [$other->dispatch_zone_id, DB::table('route_offers')->count(), DB::table('dispatch_zones')->count()]);
        $this->assertNotSame($offer->id, $other->id);
    }

    public function test_the_app_shows_the_offer_to_drivers_near_the_pharmacy_and_wider_as_it_waits(): void
    {
        $this->switchOn();
        $this->add('users', ['id' => 22, 'name' => 'Far', 'last_name' => 'Away', 'email' => 'far@example.test', 'phone' => '22', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 23, 'name' => 'No', 'last_name' => 'Position', 'email' => 'none@example.test', 'phone' => '23', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        // 20 was far and is now beside the pharmacy; 21 is 12 miles off; 22 is 60 miles off; 23 was never seen.
        $this->add('locations', ['user_id' => 20, 'location' => $this->milesNorth(80)]);
        $this->add('locations', ['user_id' => 20, 'location' => $this->milesNorth(0.5)]);
        $this->add('locations', ['user_id' => 21, 'location' => $this->milesNorth(12)]);
        $this->add('locations', ['user_id' => 22, 'location' => $this->milesNorth(60)]);
        $this->sameDay(30, 101);
        $offer = $this->offer(30);

        // New: within 10 miles.
        $this->assertSame([[$offer->id], [], [], []], [$this->listed(20), $this->listed(21), $this->listed(22), $this->listed(23)]);
        $this->assertSame('Same Day: Corner Pharmacy', $this->asDriver(20)->getJson('/api/route-offers')->json('offers.0.name'));
        // After four minutes still 10 miles; after five, 15.
        $this->travel(4)->minutes();
        $this->assertSame([], $this->listed(21));
        $this->travel(1)->minutes();
        $this->assertSame([[$offer->id], [$offer->id], []], [$this->listed(20), $this->listed(21), $this->listed(22)]);
        // Never beyond 50 miles, and never to a driver whose position is not known.
        $this->travel(10)->hours();
        $this->assertSame([[$offer->id], [], []], [$this->listed(21), $this->listed(22), $this->listed(23)]);
    }

    public function test_an_offer_dispatch_made_is_shown_to_every_driver_as_before(): void
    {
        $this->switchOn();
        $this->add('locations', ['user_id' => 21, 'location' => $this->milesNorth(60)]);
        $this->order(30, 101);
        $own = $this->publish([30]);

        $this->assertSame([0, null], [(int) $own->same_day, $own->origin]);
        // 20 was never seen and 21 is 60 miles off.
        $this->assertSame([[$own->id], [$own->id]], [$this->listed(20), $this->listed(21)]);
    }

    public function test_only_drivers_on_shift_near_the_pharmacy_are_told_about_a_new_offer(): void
    {
        foreach ([22, 23, 24] as $id) {
            $this->add('users', ['id' => $id, 'name' => "Driver$id", 'last_name' => 'Test', 'email' => "d$id@example.test", 'phone' => (string) $id, 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        }
        DB::table('users')->whereIn('id', [20, 21, 22, 24])->update(['work_now' => '1', 'device_token' => 'token']);
        // 23 is off shift; 24 is blocked.
        DB::table('users')->where('id', 23)->update(['work_now' => '0', 'device_token' => 'token']);
        DB::table('users')->where('id', 24)->update(['isblocked' => 1]);
        // 20: near. 21: was near, is far now. 22: 12 miles. 23 and 24: near.
        $this->add('locations', ['user_id' => 20, 'location' => $this->milesNorth(1)]);
        $this->add('locations', ['user_id' => 21, 'location' => $this->milesNorth(1)]);
        $this->add('locations', ['user_id' => 21, 'location' => $this->milesNorth(70)]);
        $this->add('locations', ['user_id' => 22, 'location' => $this->milesNorth(12)]);
        $this->add('locations', ['user_id' => 23, 'location' => $this->milesNorth(1)]);
        $this->add('locations', ['user_id' => 24, 'location' => $this->milesNorth(1)]);

        $this->assertSame([20], SameDayOffers::driversNear('40.6500,-73.9500', SameDayOffers::radius(0)));
        $this->assertSame([20, 22], SameDayOffers::driversNear('40.6500,-73.9500', 15.0));
        $this->assertSame([20, 21, 22], SameDayOffers::driversNear('40.6500,-73.9500', 100.0));
        $this->assertSame([$this->milesNorth(70), null], [SameDayOffers::driverPosition(21), SameDayOffers::driverPosition(999)]);
    }

    public function test_the_super_admin_keeps_the_switch_the_pay_and_the_radius_on_the_service_areas_page(): void
    {
        $this->add('users', ['id' => 13, 'name' => 'Ada', 'email' => 'ada@example.test', 'phone' => '13', 'role' => 'admin', 'isactive' => 1, 'isblocked' => 0]);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(13))->withSession(['user_2fa' => 13])->post('/service-areas/same-day-offers', ['on' => 1])->assertForbidden();
        $this->assertFalse(SameDayOffers::on());

        $page = (string) $this->asDispatch()->get('/service-areas?ajax=1')->assertOk()->json('content');
        $this->assertStringContainsString('id="same-day-offers-state">Off<', $page);
        $this->assertStringContainsString('name="pay_base" value="5.00"', $page);
        $this->assertStringContainsString('name="radius_miles" value="10"', $page);
        $this->assertStringContainsString('a single delivery 4 miles from its pharmacy pays $9.00, and three deliveries over 9 miles pay $20.00.', $page);

        $form = ['on' => 1, 'pay_base' => '6.50', 'pay_per_mile' => '2', 'pay_extra_stop' => '4', 'pay_minimum' => '10', 'radius_miles' => '8', 'radius_step_miles' => '4', 'radius_step_minutes' => '10', 'radius_max_miles' => '40', 'max_stops' => '3'];
        $this->asDispatch()->post('/service-areas/same-day-offers', $form)->assertRedirect('/service-areas')
            ->assertSessionHas('service_notice', 'Saved. Same Day orders are now offered to the drivers near their pharmacy the moment they are made.');
        $this->assertTrue(SameDayOffers::on());
        $this->assertSame(['pay_base' => 6.5, 'pay_per_mile' => 2.0, 'pay_extra_stop' => 4.0, 'pay_minimum' => 10.0, 'radius_miles' => 8, 'radius_step_miles' => 4, 'radius_step_minutes' => 10, 'radius_max_miles' => 40, 'max_stops' => 3], SameDayOffers::settings());
        $this->assertSame([14.5, 10.0, 8.0, 12.0, 40.0], [SameDayOffers::pay(4, 1), SameDayOffers::pay(1, 1), SameDayOffers::radius(9), SameDayOffers::radius(10), SameDayOffers::radius(500)]);
        $page = (string) $this->asDispatch()->get('/service-areas?ajax=1')->assertOk()->json('content');
        $this->assertStringContainsString('id="same-day-offers-state">On<', $page);
        $this->assertStringContainsString('name="pay_base" value="6.50"', $page);
        $this->assertStringContainsString('name="max_stops" value="3"', $page);

        // Refused whole, with what is wrong; the switch and the numbers stay.
        $this->asDispatch()->post('/service-areas/same-day-offers', ['pay_base' => '99', 'radius_max_miles' => '2'] + $form)->assertSessionHas('error', 'The widest radius cannot be smaller than the first radius.');
        $this->asDispatch()->post('/service-areas/same-day-offers', ['pay_per_mile' => 'a lot'] + $form)->assertSessionHas('error', 'The pay for a mile is an amount from 0 to 1000.');
        $this->assertSame([6.5, 40, true], [SameDayOffers::settings()['pay_base'], SameDayOffers::settings()['radius_max_miles'], SameDayOffers::on()]);

        // Switched off: the numbers are kept.
        $this->asDispatch()->post('/service-areas/same-day-offers', array_diff_key($form, ['on' => 1]))
            ->assertSessionHas('service_notice', 'Saved. Same Day orders are not offered by the system: dispatch offers them from Route Offers, as before.');
        $this->assertSame([false, 6.5], [SameDayOffers::on(), SameDayOffers::settings()['pay_base']]);
        // A saved choice wins over the server's setting; with nothing saved the server's setting decides.
        config(['service.same_day_offers' => true]);
        $this->assertFalse(SameDayOffers::on());
    }
}
