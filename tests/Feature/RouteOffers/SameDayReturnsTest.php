<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\AcceptRouteOffer;
use App\Actions\DriverManifest;
use App\Actions\FinalizeFailedDelivery;
use App\Actions\OfferSameDayOrder;
use App\Actions\ReturnOrderToOffice;
use App\Models\User;
use App\Support\SameDayOffers;
use App\Support\SameDayReturns;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;

/**
 * Returns in the Same Day network, which has no hub: a package that was not delivered goes back
 * to the pharmacy it came from, and the pharmacy confirms it has it again.
 */
class SameDayReturnsTest extends HubRouteTest
{
    /**
     * Driver 20 took the system's Same Day offer of orders 30 and 31, collected both and is on
     * the way: the pickup stop is done and the two patient stops are left.
     */
    private function onTheWay(): object
    {
        $this->assertNull(SameDayOffers::save(['on' => '1'], 1));
        $this->order(30, 101, ['delivery_time_id' => 2, 'count_bags' => 2]);
        $this->order(31, 102, ['delivery_time_id' => 2]);
        app(OfferSameDayOrder::class)->handle(30);
        $offer = app(OfferSameDayOrder::class)->handle(31);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk()->assertJsonPath('orders', 2);
        DB::table('routes_priority')->where('driver_id', 20)->where('type', 'pharmacy')->delete();
        DB::table('orders')->whereIn('id', [30, 31])->update(['statuse_id' => 3]);
        $this->assertSame([['patient', 101, '30'], ['patient', 102, '31']], $this->stops());

        return DB::table('route_offers')->where('id', $offer->id)->first();
    }

    /** The delivery of the order failed at the door, as the driver's report or dispatch's approval records it. */
    private function failAtTheDoor(int $orderId, int $driverId, int $status = 8): void
    {
        $stop = DB::table('routes_priority')->where('order_id', $orderId)->where('driver_id', $driverId)->where('type', 'patient')->first();
        (new ReflectionMethod(FinalizeFailedDelivery::class, 'addReturnStop'))->invoke(app(FinalizeFailedDelivery::class), $orderId, $driverId, null, $stop);
        DB::table('routes_priority')->where('id', $stop->id)->delete();
        DB::table('orders')->where('id', $orderId)->update(['statuse_id' => $status]);
    }

    private function asStaff(int $userId): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId]);
    }

    public function test_an_order_on_the_systems_same_day_offer_goes_back_to_the_pharmacy_it_came_from(): void
    {
        $offer = $this->onTheWay();

        $this->assertSame([1, 1, null, null], [SameDayReturns::pharmacyFor(30, 20), SameDayReturns::pharmacyFor(31, 20), SameDayReturns::pharmacyFor(30, 21), SameDayReturns::pharmacyFor(999, 20)]);
        $this->assertSame([1, null], [(int) $offer->same_day, $offer->hub_office_id]);

        // Not delivered at the door: a stop at the pharmacy, after what is left of the route, in place of the patient's.
        $this->failAtTheDoor(30, 20);
        $this->assertSame([['patient', 102, '31'], ['pharmacy', 1, '30']], $this->stops());
        // Sent back by dispatch, or moved to another day while the driver has it: it joins that stop.
        app(ReturnOrderToOffice::class)->handle(DB::table('orders')->where('id', 31)->first());
        $this->assertSame([['pharmacy', 1, '30,31']], $this->stops());
        $this->assertSame(0, DB::table('routes_priority')->where('type', 'office')->count());
        // The patient's stop is kept in the route's history.
        $this->assertSame(['patient'], DB::table('routes_priority_logs')->where('order_id', 31)->pluck('type')->all());
    }

    public function test_an_order_on_a_route_dispatch_made_goes_back_to_the_office_as_before(): void
    {
        $this->order(32, 103, ['delivery_time_id' => 2]);
        $offer = $this->publish([32]);
        $this->asDriver(21)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        DB::table('orders')->where('id', 32)->update(['statuse_id' => 3]);

        $this->assertNull(SameDayReturns::pharmacyFor(32, 21));
        app(ReturnOrderToOffice::class)->handle(DB::table('orders')->where('id', 32)->first());

        $this->assertSame([0, 1], [DB::table('routes_priority')->where('order_id', 32)->where('type', 'patient')->count(), DB::table('routes_priority')->where('order_id', 32)->where('type', 'office')->where('type_id', self::HUB)->count()]);
    }

    public function test_the_drivers_list_says_return_to_pharmacy_and_a_pickup_stays_a_pickup(): void
    {
        // An order's status has to be one of the statuses: Refused is not among those every test here starts with.
        $this->add('statuses', ['id' => 9, 'name' => 'Refused']);
        $this->onTheWay();
        $this->failAtTheDoor(30, 20);
        $this->failAtTheDoor(31, 20, 9);

        $stops = DriverManifest::for(20)['stops'];

        $this->assertCount(1, $stops);
        $this->assertSame(['pharmacy', 1, 'return_to_pharmacy', 'Return to pharmacy', true, 'Corner Pharmacy', [30, 31]],
            [$stops[0]['type'], $stops[0]['id'], $stops[0]['action'], $stops[0]['action_label'], $stops[0]['returning'], $stops[0]['name'], array_column($stops[0]['packages'], 'order_id')]);
        $this->assertStringContainsString('Hand every package listed here back to the pharmacy staff.', $stops[0]['instructions'][0]);
        $this->assertArrayNotHasKey('pickup_by', $stops[0]);

        // Another driver's pickup at the same pharmacy is what it was.
        $this->order(32, 103, ['delivery_time_id' => 2]);
        $offer = $this->publish([32]);
        $this->asDriver(21)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        $pickup = DriverManifest::for(21)['stops'][0];
        $this->assertSame(['pharmacy', 'pick_up', 'Pick up'], [$pickup['type'], $pickup['action'], $pickup['action_label']]);
        $this->assertArrayNotHasKey('returning', $pickup);
    }

    public function test_the_pharmacy_sees_what_is_coming_back_and_confirms_it_has_it(): void
    {
        $this->add('pharmacys', ['id' => 2, 'name' => 'Other Pharmacy', 'address' => '2 Court St, Brooklyn', 'location' => '40.6600,-73.9600', 'phone' => '7182222222', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 3, 'name' => 'Pat', 'email' => 'pat@example.test', 'phone' => '3', 'role' => 'medic', 'pharmacy_id' => 1, 'isactive' => 1, 'isblocked' => 0]);
        $this->add('statuses', ['id' => 9, 'name' => 'Refused']);
        $this->add('statuses', ['id' => 10, 'name' => 'Returned']);
        $this->add('users', ['id' => 4, 'name' => 'Max', 'email' => 'max@example.test', 'phone' => '4', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->onTheWay();
        // Nothing is coming back while both are on their way to the patients.
        $this->assertSame([], SameDayReturns::comingBack(1));
        $this->failAtTheDoor(30, 20);
        app(ReturnOrderToOffice::class)->handle(DB::table('orders')->where('id', 31)->first());

        $this->assertSame([[30, 8, 'Patient101 Test', 'Dee Driver', 2], [31, 3, 'Patient102 Test', 'Dee Driver', 1]],
            array_map(fn (object $package): array => [$package->order_id, (int) $package->statuse_id, $package->patient, $package->driver, (int) $package->bags], SameDayReturns::comingBack(1)));
        $this->assertSame([], SameDayReturns::comingBack(2));
        // Until the pharmacy has it, the route is not finished and the driver takes no other.
        $this->assertTrue(AcceptRouteOffer::holdsUnfinishedOffer(20));

        $this->asStaff(3)->get('/orders/1')->assertOk()->assertSee('id="coming-back"', false)->assertSee('2 packages are on the way back to the pharmacy.')
            ->assertSee('action="/orders/1/received-back/30"', false)->assertSee('action="/orders/1/received-back/31"', false);

        // Another pharmacy's staff cannot confirm it, and neither order is another pharmacy's to confirm.
        $this->asStaff(4)->post('/orders/1/received-back/30')->assertForbidden();
        $this->asStaff(4)->post('/orders/2/received-back/30')->assertRedirect('orders/2')->assertSessionHas('service_error', 'Package #30 is not on its way back to this pharmacy.');
        $this->assertSame(2, DB::table('routes_priority')->where('driver_id', 20)->count());

        // The failed delivery: Returned, with its driver kept for the record and out of the driver's hands.
        $this->asStaff(3)->post('/orders/1/received-back/30')->assertRedirect('orders/1')->assertSessionHas('returned_notice', 'Package #30 is recorded as back at the pharmacy.');
        $order = DB::table('orders')->where('id', 30)->first();
        $this->assertSame([10, 20, 0], [(int) $order->statuse_id, (int) $order->driver_id, DB::table('routes_priority')->where('order_id', 30)->count()]);
        $handOver = DB::table('packages_transitions')->where('order_id', 30)->where('target', 'returned')->first();
        $this->assertSame([1, 20, 3], [(int) $handOver->pharmacy_id, (int) $handOver->driver_id, (int) $handOver->user_id]);
        $this->assertSame(['pharmacy'], DB::table('routes_priority_logs')->where('order_id', 30)->pluck('type')->all());
        // Confirmed once.
        $this->asStaff(3)->post('/orders/1/received-back/30')->assertSessionHas('service_error', 'Package #30 is not on its way back to this pharmacy.');
        $this->assertSame(1, DB::table('packages_transitions')->where('target', 'returned')->count());

        // The one sent back for another day: it waits at the pharmacy for a driver again. Dispatch can confirm it as well.
        $this->asDispatch()->post('/orders/1/received-back/31')->assertSessionHas('returned_notice');
        $order = DB::table('orders')->where('id', 31)->first();
        $this->assertSame([1, null, 0], [(int) $order->statuse_id, $order->driver_id, DB::table('routes_priority')->where('driver_id', 20)->count()]);
        $this->assertSame([], SameDayReturns::comingBack(1));
        // The route is finished: the driver can take another.
        $this->assertFalse(AcceptRouteOffer::holdsUnfinishedOffer(20));
        $this->asStaff(3)->get('/orders/1')->assertOk()->assertDontSee('id="coming-back"', false);
    }

    public function test_a_pickup_that_is_going_on_is_not_taken_for_a_return(): void
    {
        $this->assertNull(SameDayOffers::save(['on' => '1'], 1));
        $this->order(30, 101, ['delivery_time_id' => 2, 'count_bags' => 2]);
        $offer = app(OfferSameDayOrder::class)->handle(30);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();

        // Waiting to be collected, and then with its first bag scanned: the pickup stop and the patient's stop are both there.
        $this->assertSame([], SameDayReturns::comingBack(1));
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 3]);
        $this->assertSame([], SameDayReturns::comingBack(1));
        $this->assertSame('pick_up', DriverManifest::for(20)['stops'][0]['action']);
    }
}
