<?php

namespace Tests\Feature\RouteOffers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Pharmacy pickups are added to a route a driver is already running: by dispatch from Route
 * Offers, or by the system once a cut-off has passed.
 */
class AddToRouteTest extends HubRouteTest
{
    /** Driver 20 takes a route of three hub packages, loads them, and is on the way: stops at 101, 102, 104. */
    private function runningRoute(): object
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 7]);
        $this->order(32, 104, ['statuse_id' => 7]);
        $offer = $this->publish([30, 31, 32]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        foreach (['30_1', '31_1', '32_1'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }

        return DB::table('route_offers')->where('id', $offer->id)->first();
    }

    public function test_dispatch_adds_a_pickup_between_the_deliveries_of_a_running_route(): void
    {
        $route = $this->runningRoute();
        $this->assertSame([['patient', 101, '30'], ['patient', 102, '31'], ['patient', 104, '32']], $this->stops());
        // The pharmacy enters three orders: ASAP for a patient between two stops, next day, and same day for a patient already on the route.
        $this->order(40, 103, ['delivery_time_id' => 3]);
        $this->order(41, 103);
        $this->order(42, 104, ['delivery_time_id' => 2]);

        $page = $this->asDispatch()->get('/route-offers?zone='.self::ZONE)->assertOk();
        $page->assertSeeInOrder(['Or add the ticked orders to a route a driver is running', 'Brooklyn (BK-1127-01), Dee Driver', 'Add to this route'], false);
        $this->asDispatch()->from('/route-offers?zone='.self::ZONE)->post('/route-offers/add', ['route_offer_id' => $route->id, 'order_ids' => [40, 41, 42]])
            ->assertRedirect('/route-offers?zone='.self::ZONE)->assertSessionHas('success', '3 orders were added to route Brooklyn (BK-1127-01). The driver was notified.');

        $this->assertSame([
            ['patient', 101, '30'],          // the stop the driver is heading to stays first
            ['pharmacy', 1, '40,41,42'],     // the pharmacy is next to it, so the pickup comes right after
            ['patient', 102, '31'],
            ['patient', 103, '40'],          // ASAP: delivered where it fits after the pickup
            ['patient', 104, '32,42'],       // same day: with the package this patient already had coming
            ['office', self::HUB, '41'],     // next day: to the hub at the end
        ], $this->stops());
        $this->assertSame([20, 20, 20], DB::table('orders')->whereIn('id', [40, 41, 42])->pluck('driver_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([40 => 'deliver', 41 => 'to_hub', 42 => 'deliver'], DB::table('route_offer_orders')->where('route_offer_id', $route->id)->whereIn('order_id', [40, 41, 42])->orderBy('order_id')->pluck('leg', 'order_id')->all());
        // They no longer wait on the board.
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSee('No order is waiting for a driver.');
    }

    public function test_only_orders_waiting_at_a_pharmacy_join_and_only_a_running_route_takes_them(): void
    {
        $route = $this->runningRoute();
        $this->order(40, 103, ['statuse_id' => 7]);       // at the hub: it belongs in a route that loads there
        $this->order(41, 103, ['driver_id' => 21]);       // another driver has it

        $this->asDispatch()->post('/route-offers/add', ['route_offer_id' => $route->id, 'order_ids' => [40, 41, 999]])->assertSessionHas('error');
        $this->asDispatch()->post('/route-offers/add', ['route_offer_id' => $route->id])->assertSessionHasErrors('order_ids');
        // An offer nobody took is not a running route.
        $this->order(42, 103);
        $open = $this->publish([42]);
        $this->asDispatch()->post('/route-offers/add', ['route_offer_id' => $open->id, 'order_ids' => [40]])->assertNotFound();

        $this->assertCount(3, $this->stops());
    }

    public function test_the_system_adds_due_pickups_only_when_switched_on(): void
    {
        $this->runningRoute();
        $this->order(40, 103, ['delivery_time_id' => 3]);

        $this->artisan('quikmedix:add-pickups')->expectsOutputToContain('Automatic pickups are off.')->assertSuccessful();

        $this->assertNull(DB::table('orders')->where('id', 40)->value('driver_id'));
    }

    public function test_urgent_orders_are_added_at_once_and_the_others_after_their_cut_off(): void
    {
        config(['dispatch.auto_pickups' => true]);
        $this->runningRoute();
        $this->order(40, 103, ['delivery_time_id' => 3]);     // ASAP
        $this->order(41, 103, ['delivery_time_id' => 2]);     // same day
        $this->order(42, 103);                                 // next day

        // 9 AM: only the ASAP order is due.
        $this->artisan('quikmedix:add-pickups')->expectsOutputToContain('Orders added to running routes: 1. Still waiting for a route: 0.')->assertSuccessful();
        $this->assertSame([20, null, null], DB::table('orders')->whereIn('id', [40, 41, 42])->orderBy('id')->pluck('driver_id')->map(fn ($id) => $id === null ? null : (int) $id)->all());

        // 2 PM: same day orders are due.
        $this->travelTo('2026-11-27 14:00:00');
        $this->artisan('quikmedix:add-pickups')->assertSuccessful();
        $this->assertSame([20, 20, null], DB::table('orders')->whereIn('id', [40, 41, 42])->orderBy('id')->pluck('driver_id')->map(fn ($id) => $id === null ? null : (int) $id)->all());

        // 5 PM: next day orders are due, and ride to the hub.
        $this->travelTo('2026-11-27 17:00:00');
        $this->artisan('quikmedix:add-pickups')->assertSuccessful();
        $this->assertSame(20, (int) DB::table('orders')->where('id', 42)->value('driver_id'));
        $this->assertSame(['office', self::HUB, '42'], collect($this->stops())->last());
        // Run again: nothing is added twice.
        $this->artisan('quikmedix:add-pickups')->expectsOutputToContain('Orders added to running routes: 0.')->assertSuccessful();
    }

    public function test_due_orders_stay_waiting_when_no_route_is_running(): void
    {
        config(['dispatch.auto_pickups' => true]);
        $this->order(40, 103, ['delivery_time_id' => 4]);

        $this->artisan('quikmedix:add-pickups')->expectsOutputToContain('Orders added to running routes: 0. Still waiting for a route: 1.')->assertSuccessful();

        $this->assertNull(DB::table('orders')->where('id', 40)->value('driver_id'));
    }

    public function test_the_driver_of_the_added_pickup_is_notified_in_the_app(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        config(['services.fcm.credentials' => json_encode(['project_id' => 'quikmedix', 'client_email' => 'push@quikmedix.iam.gserviceaccount.com', 'private_key' => $privateKey, 'token_uri' => 'https://oauth2.googleapis.com/token'])]);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'a', 'expires_in' => 3600]), 'fcm.googleapis.com/*' => Http::response(['name' => 'm'])]);
        $route = $this->runningRoute();
        DB::table('users')->where('id', 20)->update(['device_token' => 'dee-phone']);
        $this->order(40, 103, ['delivery_time_id' => 3]);
        $this->order(41, 103);

        $this->asDispatch()->post('/route-offers/add', ['route_offer_id' => $route->id, 'order_ids' => [40, 41]])->assertSessionHas('success');

        $pushes = Http::recorded(fn ($request) => str_contains($request->url(), 'fcm.googleapis.com'))->map(fn (array $exchange) => $exchange[0]['message'])->values();
        $this->assertSame([['dee-phone', 'Pickup added to your route', 'Corner Pharmacy: 2 orders: 1 ASAP, 1 Next day. Open your route to see where it fits.']], $pushes->map(fn ($m) => [$m['token'], $m['notification']['title'], $m['notification']['body']])->all());
    }
}
