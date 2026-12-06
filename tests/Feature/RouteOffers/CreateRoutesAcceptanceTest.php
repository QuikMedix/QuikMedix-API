<?php

namespace Tests\Feature\RouteOffers;

use Chatify\Facades\ChatifyMessenger as Chatify;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The acceptance run of Create Routes, with fictional orders: a pharmacy pickup of one ASAP, one
 * same-day and one next-day package is put in a route on the map, published, taken by one of two
 * drivers, run, and checked in at the hub.
 */
class CreateRoutesAcceptanceTest extends HubRouteTest
{
    use \Tests\Support\SpeaksMySql;

    private const ASAP = 31;

    private const SAME_DAY = 32;

    private const NEXT_DAY = 33;

    /** Files the delivery wrote under public/images, removed afterwards. */
    private array $uploads = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        // The run asks the app's requests many times over; a phone is limited to sixty a minute.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        // HERE is asked with a token that is already on hand, and answers nothing: no arrival times.
        $redis = \Mockery::mock();
        $redis->shouldReceive('get')->andReturnUsing(fn (string $key): ?string => $key === 'here_access_token' ? 'token' : null);
        $redis->shouldReceive('setex')->andReturn(true);
        \Illuminate\Support\Facades\Redis::swap($redis);
        Chatify::partialMock()->shouldReceive('push')->andReturn(true)->byDefault();
        // The price of a delivery is worked out with MySQL's area functions; here no patient is in a priced area.
        DB::connection()->getPdo()->sqliteCreateFunction('ST_CONTAINS', fn (): int => 0);
        DB::connection()->getPdo()->sqliteCreateFunction('POINT', fn (): string => '');
        $this->add('plans', ['id' => 1, 'tariff_area_more' => 8, 'tariff_asap' => 3, 'tariff_same_day' => 2]);
        DB::table('pharmacys')->where('id', 1)->update(['plan_id' => 1]);
        $this->add('statuses', ['id' => 9, 'name' => 'Refused']);
        foreach ([1 => 'No copay', 2 => 'Copay due', 4 => 'Paid in cash', 7 => 'Paid by check'] as $id => $name) {
            if (! DB::table('statuses_copay')->where('id', $id)->exists()) {
                $this->add('statuses_copay', ['id' => $id, 'name' => $name]);
            }
        }
    }

    /** One pharmacy pickup of an ASAP, a same-day and a next-day package; and a package of another driver, to hand in by mistake. */
    private function fictionalOrders(): void
    {
        $made = ['created' => '2026-11-27 08:00:00'];
        $this->order(self::ASAP, 102, $made + ['delivery_time_id' => 3, 'copay' => 10, 'statuse_copay' => 2, 'signature' => 1]);
        $this->order(self::SAME_DAY, 103, $made + ['delivery_time_id' => 2, 'statuse_copay' => 1]);
        $this->order(self::NEXT_DAY, 104, $made + ['delivery_time_id' => 1, 'statuse_copay' => 1]);
        $this->order(40, 101, $made + ['statuse_id' => 3, 'driver_id' => 21]);
        // The driver's phone has shared where it is, at the pharmacy; the app's stop list needs that.
        $this->add('locations', ['user_id' => 20, 'location' => '40.6500,-73.9500']);
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        foreach ($this->uploads as $file) {
            @unlink(public_path(ltrim($file, '/')));
        }
        parent::tearDown();
    }

    /** The route's status as each of the three views shows it: dispatch, the driver, the hub. */
    private function statusEverywhere(int $offerId): array
    {
        $key = fn (string $html): ?string => preg_match('/data-route-status="([a-z_]+)"/', $html, $found) ? $found[1] : null;
        $dispatch = $this->asDispatch()->get('/route-offers')->assertOk()->viewData('offers')->firstWhere('id', $offerId)->standing['label'];
        $driver = $this->asDriver()->getJson('/api/driver/manifest')->assertOk()->json('route.status.label');
        // The hub's Routes & Bins page is drawn from this list.
        $hub = \App\Support\HubBoard::routes()->firstWhere('id', $offerId)?->standing['label'];

        return [$dispatch, $driver, $hub];
    }

    /**
     * The pages and app requests around a driver's route, opened as they stand now. They are
     * written in MySQL's dialect and run here through a translation, so this finds faults in
     * the PHP and the pages, not in MySQL itself.
     */
    private function everythingOpens(string $when): void
    {
        foreach (['/routes-list/driver/20', '/routes-drivers', '/dispatching', '/dispatching/show/20', '/drivers/20/packages', '/hub', '/hub/packages?tab=sort', '/hub/packages?tab=inventory', '/hub/packages?tab=exceptions', '/hub/routes', '/hub/routes?tab=bins', '/hub/drivers', '/hub/drivers?tab=check-out', '/hub/drivers?tab=review', '/hub/drivers?tab=history', '/hub/settings', '/hub/settings?tab=bins', '/hub/settings?tab=operations', '/hub/checkout/20', '/route-offers', '/routes/create', '/routes-list', '/orders/1', '/'] as $page) {
            $response = $this->asDispatch()->get($page);
            $this->assertSame(200, $response->getStatusCode(), "$page $when: ".($response->exception?->getMessage() ?? ''));
        }
        foreach (['/api/routes', '/api/driver/manifest', '/api/driver/packages', '/api/route-offers', '/api/routes-logs', '/api/orders'] as $request) {
            $response = $this->asDriver()->getJson($request);
            $this->assertSame(200, $response->getStatusCode(), "$request $when: ".($response->exception?->getMessage() ?? substr($response->getContent(), 0, 200)));
        }
    }

    private function image(string $name): UploadedFile
    {
        return UploadedFile::fake()->image($name, 20, 20);
    }

    public function test_a_route_is_drawn_published_taken_by_one_driver_run_and_checked_in_at_the_hub(): void
    {
        $this->fictionalOrders();

        // --- Dispatch: Routes, Drivers and Dispatching are tabs of their own, and Routes has the button. ---
        $routes = $this->asDispatch()->get('/route-offers')->assertOk();
        $routes->assertSeeInOrder(['href="/routes/create" class="dropdown-item font-weight-bold">+ Create Routes', 'href="/routes-drivers" id="topnav-drivers"', 'id="topnav-hub"', 'href="/dispatching"'], false);
        $routes->assertSeeInOrder(['id="create-routes"', 'Create Routes', 'Route Templates', 'Delivery Calendar', 'Hub'], false);

        // --- The map shows the pharmacy with its three packages, each with its service level, and the hub. ---
        $data = $this->asDispatch()->get('/routes/create')->assertOk()->viewData('data');
        $this->assertSame([[self::ASAP, 'ASAP'], [self::SAME_DAY, 'Same day'], [self::NEXT_DAY, 'Next day']], array_map(fn (array $order) => [$order['id'], $order['service']], $data['orders']));
        $this->assertSame([1, [self::ASAP, self::SAME_DAY, self::NEXT_DAY]], [$data['pharmacies'][0]['id'], $data['pharmacies'][0]['packages']]);
        $this->assertSame('Brooklyn Hub', $data['hubs'][0]['name']);

        // --- Drawing around the pharmacy selects its three packages. The preview: one pickup, two deliveries, the hub last. ---
        $ids = [self::ASAP, self::SAME_DAY, self::NEXT_DAY];
        $preview = $this->asDispatch()->postJson('/routes/preview', ['order_ids' => $ids, 'hub_office_id' => self::HUB, 'date' => '2026-11-27'])->assertOk()->json();
        $this->assertSame([
            ['Pick up', 'Corner Pharmacy', $ids],
            ['Deliver', 'Patient102 Test', [self::ASAP]],
            ['Deliver', 'Patient103 Test', [self::SAME_DAY]],
            ['Return to hub', 'Brooklyn Hub', [self::NEXT_DAY]],
        ], array_map(fn (array $stop) => [$stop['action'], $stop['name'], array_column($stop['packages'], 'order_id')], $preview['stops']));
        $this->assertSame([1, 2, 3, true], [$preview['pickup_stops'], $preview['delivery_stops'], $preview['orders'], end($preview['stops'])['final']]);
        $this->assertNotNull($preview['miles']);
        $this->assertNotNull($preview['minutes']);

        // --- Publish. ---
        $this->asDispatch()->post('/route-offers', ['zone_id' => self::ZONE, 'any_zone' => 1, 'hub_office_id' => self::HUB, 'name' => 'Brooklyn noon', 'delivery_date' => '2026-11-27',
            'pickup_time' => $preview['pickup_window'], 'order_ids' => $ids])->assertSessionHasNoErrors()->assertSessionHas('success');
        $offer = DB::table('route_offers')->sole();
        $this->assertSame(['open', 'Brooklyn noon', self::HUB, 3], [$offer->status, $offer->name, (int) $offer->hub_office_id, (int) $offer->stops]);
        // Three paid stops: the pickup carried to the hub and two deliveries. The hub is not one of them.
        $this->assertSame(11.25, (float) $offer->pay);

        $this->everythingOpens('published');
        // --- Both drivers see the offer, without anything about the patients. ---
        foreach ([20, 21] as $driver) {
            $listed = $this->asDriver($driver)->getJson('/api/route-offers')->assertOk();
            $listed->assertJsonPath('offers.0.name', 'Brooklyn noon')->assertJsonPath('offers.0.hub.name', 'Brooklyn Hub')->assertJsonPath('offers.0.bring_to_hub', 1)->assertJsonPath('can_accept', true);
            $this->assertStringNotContainsString('Patient10', $listed->getContent());
            $this->assertStringNotContainsString('Main St', $listed->getContent());
        }
        $this->assertSame('Published', $this->asDispatch()->get('/route-offers')->viewData('offers')->firstWhere('id', $offer->id)->standing['label']);

        // --- Two drivers accept: exactly one gets it. ---
        $first = $this->asDriver(20)->postJson("/api/route-offers/{$offer->id}/accept");
        $second = $this->asDriver(21)->postJson("/api/route-offers/{$offer->id}/accept");
        $this->assertSame([200, 409], [$first->getStatusCode(), $second->getStatusCode()]);
        $second->assertJsonPath('message', 'This route was just taken by another driver.');
        $this->assertSame([20, 'accepted'], [(int) DB::table('route_offers')->value('driver_id'), DB::table('route_offers')->value('status')]);
        $this->assertSame([20], DB::table('routes_priority')->distinct()->pluck('driver_id')->map(intval(...))->all());
        // It is gone from the other driver's list, and dispatch sees who has it.
        $this->asDriver(21)->getJson('/api/route-offers')->assertOk()->assertExactJson(['offers' => [], 'mine' => null, 'can_accept' => true]);
        $this->asDispatch()->get('/route-offers')->assertOk()->assertSeeInOrder(['Brooklyn noon', 'Accepted', 'Taken by Dee Driver'], false);
        $this->assertSame(['Accepted', 'Accepted', 'Accepted'], $this->statusEverywhere($offer->id));

        $this->everythingOpens('accepted');
        // --- The driver's manifest: one action at each stop, the patients now named, the hub last. ---
        $manifest = $this->asDriver()->getJson('/api/driver/manifest')->assertOk()->json();
        $this->assertSame([
            [1, 'pick_up', 'Pick up', 'Corner Pharmacy', $ids],
            [2, 'deliver', 'Deliver', 'Patient102 Test', [self::ASAP]],
            [3, 'deliver', 'Deliver', 'Patient103 Test', [self::SAME_DAY]],
            [4, 'return_to_hub', 'Return to hub', 'Brooklyn Hub', []],
        ], array_map(fn (array $stop) => [$stop['position'], $stop['action'], $stop['action_label'], $stop['name'], array_column($stop['packages'], 'order_id')], $manifest['stops']));
        $this->assertSame([['ASAP', 'red', 'patient'], ['Same day', 'orange', 'patient'], ['Next day', 'blue', 'hub']], array_map(fn (array $package) => [$package['service'], $package['color'], $package['destination']], $manifest['stops'][0]['packages']));
        $this->assertSame(['102 Main St 11201', ['due' => 10, 'cash_collected' => 0, 'check_collected' => 0], ['Take a photo at the door.', 'Get a signature.', 'Delivery: Standard.']],
            [$manifest['stops'][1]['address'], $manifest['stops'][1]['copay'], $manifest['stops'][1]['instructions']]);
        $this->assertSame([true, 120, ['packages' => [], 'cash' => 0, 'checks' => 0]], [$manifest['stops'][3]['final'], $manifest['arrive_radius_feet'], $manifest['hand_in']]);
        // Another driver has no such manifest.
        $this->asDriver(21)->getJson('/api/driver/manifest')->assertOk()->assertJsonPath('route', null)->assertJsonPath('stops', []);

        // --- The driver scans all three packages at the pharmacy: one stop, three scans. ---
        foreach ([[self::ASAP, 'Priority delivery', 'red'], [self::SAME_DAY, 'Deliver today', 'orange'], [self::NEXT_DAY, 'Bring to hub', 'blue']] as [$id, $instruction, $color]) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => "{$id}_1"])->assertOk()->assertJsonPath('instruction', $instruction)->assertJsonPath('color', $color)->assertJsonPath('duplicate', false);
        }
        // A scan repeated is flagged and is not a second handoff; a package that is not the driver's is refused.
        $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => self::ASAP.'_1'])->assertOk()->assertJsonPath('duplicate', true);
        $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => '40_1'])->assertStatus(400);
        $this->assertSame(3, DB::table('packages_transitions')->where('target', 'pickup')->count());
        $this->assertSame([3, 3, 6], DB::table('orders')->whereIn('id', $ids)->orderBy('id')->pluck('statuse_id')->map(intval(...))->all());
        $this->assertSame(0, DB::table('routes_priority')->where('type', 'pharmacy')->count());
        $this->assertSame(['In progress', 'In progress', 'In progress'], $this->statusEverywhere($offer->id));

        $this->everythingOpens('collected');
        // --- Arrived works only near the stop. ---
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 102, 'latitude' => 40.6700, 'longitude' => -73.9500])->assertStatus(422)->assertJsonPath('arrived', false)->assertJsonPath('radius_feet', 120);
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 102, 'latitude' => 40.6601, 'longitude' => -73.9500])->assertOk()->assertJsonPath('arrived', true);
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 999, 'latitude' => 40.66, 'longitude' => -73.95])->assertNotFound();
        $this->assertSame(1, DB::table('stop_arrivals')->count());

        // --- The ASAP package is delivered, with its $10 co-pay taken in cash once. ---
        $this->asDriver()->postJson('/api/orders/copay/pay_cash/'.self::ASAP)->assertOk();
        $this->asDriver()->postJson('/api/orders/copay/pay_cash/'.self::ASAP)->assertStatus(403);
        $this->asDriver()->postJson('/api/orders/copay/pay_check/'.self::ASAP)->assertStatus(403);
        $this->assertSame([[10.0, 'cash']], DB::table('cash_log')->get()->map(fn ($row) => [(float) $row->copay, $row->method])->all());
        $this->asDriver()->post('/api/orders/signature', ['order_id' => self::ASAP.'_1', 'signature_type' => 'patient', 'image' => $this->image('signature.png')])->assertOk();
        $this->asDriver()->post('/api/orders/drop_off', ['order_id' => self::ASAP.'_1', 'image' => $this->image('door.jpg')])->assertOk();
        $delivered = DB::table('orders')->where('id', self::ASAP)->first();
        $this->uploads = array_filter([$delivered->signature_photo, $delivered->drop_off_photo]);
        $this->assertSame([4, 4], [(int) $delivered->statuse_id, (int) $delivered->statuse_copay]);
        $this->assertSame([10, 0], [$this->asDriver()->getJson('/api/driver/manifest')->json('hand_in.cash'), $this->asDriver()->getJson('/api/driver/manifest')->json('hand_in.checks')]);

        $this->everythingOpens('one delivered');
        // --- The same-day patient is not home: the driver reports it, dispatch approves the return. ---
        $report = $this->asDriver()->postJson('/api/orders/update_status', ['order_id' => (string) self::SAME_DAY, 'status_id' => 8, 'note' => 'Nobody answered, called twice'])->assertOk()->assertJsonPath('pending_approval', true);
        // Until dispatch approves, the stop is still the driver's to deliver.
        $this->assertSame(3, (int) DB::table('orders')->where('id', self::SAME_DAY)->value('statuse_id'));
        $this->asDispatch()->post('/orders/1/exceptions/'.self::SAME_DAY.'/'.$report->json('exception_id').'/approve', ['pharmacy_approval' => 1, 'statuse' => 8])->assertSessionHasNoErrors();
        $this->assertSame([8, 20], [(int) DB::table('orders')->where('id', self::SAME_DAY)->value('statuse_id'), (int) DB::table('orders')->where('id', self::SAME_DAY)->value('driver_id')]);
        // The attempt is on record with the driver's note and who approved it.
        $attempt = DB::table('order_exceptions')->where('order_id', self::SAME_DAY)->sole();
        $this->assertSame([20, 'Nobody answered, called twice', 'approved', 1], [(int) $attempt->driver_id, $attempt->driver_note, $attempt->status, (int) $attempt->reviewed_by]);

        $this->everythingOpens('returning to the hub');
        // --- The final hub stop expects exactly the same-day and the next-day package, $10 cash and $0 checks. ---
        $manifest = $this->asDriver()->getJson('/api/driver/manifest')->assertOk()->json();
        $this->assertSame([['return_to_hub', [self::SAME_DAY, self::NEXT_DAY]]], array_map(fn (array $stop) => [$stop['action'], array_column($stop['packages'], 'order_id')], $manifest['stops']));
        $this->assertSame(['packages' => [self::SAME_DAY, self::NEXT_DAY], 'cash' => 10, 'checks' => 0], $manifest['hand_in']);
        $this->assertSame(['Returning to hub', 'Returning to hub', 'Returning to hub'], $this->statusEverywhere($offer->id));
        $hub = $this->asDispatch()->get('/hub/checkout/20')->assertOk();
        $hub->assertViewHas('checkout', fn (array $checkout) => [array_column($checkout['expected'], 'order_id'), array_column($checkout['expected'], 'reason'), $checkout['cash_expected'], $checkout['check_expected']]
            === [[self::SAME_DAY, self::NEXT_DAY], ['Undelivered: Patient unavailable', 'Next-day pickup, for sorting'], 10.0, 0.0]);
        $hub->assertSeeInOrder(['Packages expected back: 2', '#'.self::SAME_DAY, '#'.self::NEXT_DAY, 'Cash expected', '$10.00', 'Checks expected', '$0.00'], false);
        // The driver cannot take another route before this one is closed.
        $this->asDriver()->getJson('/api/route-offers')->assertJsonPath('can_accept', false)->assertJsonPath('mine.status.label', 'Returning to hub');

        // --- A wrong package flags a discrepancy. ---
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => '40_1'])->assertSessionHas('error', "Package #40 is not one of this driver's packages. Nothing was received. Set it aside.");
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => self::SAME_DAY.'_1'])->assertSessionHas('success');
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => self::NEXT_DAY.'_1'])->assertSessionHas('success');
        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '10', 'check_received' => '0'])
            ->assertSessionHas('error', "The route stays open: Package #40 was scanned but is not one of this driver's packages.");
        $this->assertSame(['Hub check-out: discrepancy', 'Hub check-out: discrepancy', 'Hub check-out: discrepancy'], $this->statusEverywhere($offer->id));
        $this->asDispatch()->post('/hub/checkout/20/set-aside', ['order_id' => 40])->assertSessionHas('success');

        $this->everythingOpens('with a discrepancy');
        // --- A $5 cash handoff flags a discrepancy. ---
        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '5', 'check_received' => '0'])->assertSessionHas('error', 'The route stays open: Cash: $10.00 expected, $5.00 handed in.');
        $this->assertSame(['accepted', 'review', '0'], [DB::table('route_offers')->value('status'), DB::table('driver_settlements')->value('status'), (string) DB::table('cash_log')->value('return')]);
        $this->assertSame(['Hub check-out: discrepancy', 'Hub check-out: discrepancy', 'Hub check-out: discrepancy'], $this->statusEverywhere($offer->id));

        // --- The correct handoff closes the route. ---
        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '10', 'check_received' => '0'])->assertSessionHas('success', 'Dee Driver is checked out and the route is closed. Everything is accounted for.');
        $closed = DB::table('route_offers')->sole();
        $settlement = DB::table('driver_settlements')->sole();
        $this->assertSame(['closed', 1, 'settled', 1, 10.0, 0.0, '{"32":[1],"33":[1]}'], [$closed->status, (int) $closed->closed_by, $settlement->status, (int) $settlement->closed_by, (float) $settlement->cash_received, (float) $settlement->check_received, $settlement->received]);
        $this->assertNotNull($closed->closed_at);
        $this->assertSame('1', (string) DB::table('cash_log')->value('return'));

        $this->everythingOpens('closed');
        // --- Dispatch, the driver and the hub all show the route closed. ---
        $this->assertSame('Closed', $this->asDispatch()->get('/route-offers')->viewData('offers')->firstWhere('id', $offer->id)->standing['label']);
        $this->asDispatch()->get('/hub/routes?tab=completed')->assertOk()->assertSee($offer->code)->assertSee('Closed');
        $this->asDriver()->getJson('/api/driver/manifest')->assertOk()->assertJsonPath('route', null)->assertJsonPath('stops', []);
        $this->asDriver()->getJson('/api/route-offers')->assertJsonPath('mine', null)->assertJsonPath('can_accept', true);

        // --- The hub trip was not paid: the hub stop's payouts are nothing, and the route's amount is for three stops. ---
        $this->assertSame([0.0, 0.0], DB::table('payouts_driver')->whereIn('order_id', [self::SAME_DAY, self::NEXT_DAY])->where('amount', '>=', 0)->pluck('amount')->map(floatval(...))->all());
        // --- Both packages are at the hub and wait for tomorrow's route; live records of other drivers were not touched. ---
        $this->assertSame([self::SAME_DAY, self::NEXT_DAY], \App\Support\RouteOffers::waitingOrders()->orderBy('orders.id')->pluck('orders.id')->all());
        $this->assertSame([3, 21], [(int) DB::table('orders')->where('id', 40)->value('statuse_id'), (int) DB::table('orders')->where('id', 40)->value('driver_id')]);
        $tomorrow = $this->asDispatch()->get('/routes/create?date=2026-11-28')->assertOk()->viewData('data');
        $this->assertSame([[self::SAME_DAY, 'hub'], [self::NEXT_DAY, 'hub']], array_map(fn (array $order) => [$order['id'], $order['at']], $tomorrow['orders']));
    }
}
