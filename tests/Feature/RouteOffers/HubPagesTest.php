<?php

namespace Tests\Feature\RouteOffers;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The hub pages: sorting packages into the bins of the routes, and checking a driver out with
 * what is missing and the co-pays owed.
 */
class HubPagesTest extends HubRouteTest
{
    private function sort(string $code, ?string $bin = null): \Illuminate\Testing\TestResponse
    {
        return $this->asDispatch()->postJson('/hub/sort', ['code' => $code, 'bin' => $bin]);
    }

    private function takeRoute(array $orderIds): object
    {
        $offer = $this->publish($orderIds);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();

        return $offer;
    }

    public function test_a_scanned_package_is_sent_to_its_routes_bin_and_confirmed_by_scanning_the_bin(): void
    {
        $this->order(30, 101, ['statuse_id' => 7, 'count_bags' => 2]);
        $this->order(31, 102, ['statuse_id' => 7]);
        $this->publish([30], ['name' => 'Brooklyn north']);
        $this->publish([31], ['name' => 'Brooklyn south']);

        $this->sort('30_1')->assertOk()->assertJson(['bin' => 'A01', 'route' => 'Brooklyn north', 'sorted' => false, 'sorted_bags' => 0, 'bags' => 2,
            'message' => 'Put order #30 in bin A01 (route Brooklyn north), then scan the bin.']);
        $this->sort('30_1', 'BIN-A01')->assertOk()->assertJson(['sorted' => true, 'sorted_bags' => 1, 'message' => 'Order #30, bag 1, is in bin A01.']);
        // The same bag again counts once; the second bag, with the bin typed without its prefix, completes the order.
        $this->sort('30_1', 'bin-a01')->assertOk()->assertJson(['sorted_bags' => 1]);
        $this->sort('30_2', 'a01')->assertOk()->assertJson(['sorted_bags' => 2]);

        $this->assertSame([30 => 2, 31 => 0], DB::table('route_offer_orders')->orderBy('order_id')->pluck('sorted_bags', 'order_id')->map(fn ($bags) => (int) $bags)->all());
        $this->assertSame([[30, 1, self::HUB, 'bin', 'A01'], [30, 2, self::HUB, 'bin', 'A01']], DB::table('packages_transitions')->orderBy('bag')->get()->map(fn ($row) => [(int) $row->order_id, (int) $row->bag, (int) $row->office_id, $row->target, $row->location])->all());
        // The page lists the bins with how far each is sorted, and marks the finished one.
        $this->asDispatch()->get('/hub')->assertOk()->assertSeeInOrder(['A01', 'BIN-A01', 'Brooklyn north', 'Ready', '2', 'of 2 bags', 'A02', 'Brooklyn south', '0', 'of 1 bags'], false);
    }

    public function test_the_wrong_bin_and_a_package_without_a_route_are_refused(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);
        $this->order(31, 102, ['statuse_id' => 7]);
        $this->order(32, 103);
        $this->publish([30]);
        $this->publish([32]);

        $this->sort('30_1', 'BIN-B07')->assertStatus(422)->assertJson(['message' => 'Wrong bin. Order #30 belongs in bin A01 (route Brooklyn), not in B07.']);
        // At the hub but in no route yet, collected by a route but never at the hub, and not a code at all.
        $this->sort('31_1')->assertNotFound()->assertJson(['message' => 'Order #31 is not in a route that loads at the hub yet. Put it in a route on Route Offers first.']);
        $this->sort('32_1')->assertNotFound();
        $this->sort('hello')->assertNotFound()->assertJson(['message' => 'That is not a package code.']);
        $this->asDispatch()->postJson('/hub/sort', [])->assertStatus(422);

        $this->assertSame(0, DB::table('packages_transitions')->count());
    }

    public function test_check_out_lists_what_is_missing_and_the_cash_and_checks_owed(): void
    {
        $this->order(30, 101, ['statuse_id' => 7]);                 // delivered below
        $this->order(31, 102);                                        // next day: collected, to hand in
        $this->order(32, 103, ['delivery_time_id' => 2]);            // same day: collected, still to deliver
        $this->order(33, 104);                                        // next day: not collected
        $this->takeRoute([30, 31, 32, 33]);
        foreach (['30_1', '31_1', '32_1'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }
        // Order 30 was delivered with a cash co-pay and a check for another one.
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 4, 'finish' => now()]);
        DB::table('routes_priority')->where('order_id', 30)->delete();
        $this->add('cash_log', ['order_id' => 30, 'driver_id' => 20, 'copay' => 25.50, 'method' => 'cash', 'return' => '0']);
        $this->add('cash_log', ['order_id' => 30, 'driver_id' => 20, 'copay' => 40, 'method' => 'check', 'return' => '0']);
        $this->add('cash_log', ['order_id' => 30, 'driver_id' => 20, 'copay' => 99, 'method' => 'cash', 'return' => '1']);

        $page = $this->asDispatch()->get('/hub/checkout/20')->assertOk();

        $page->assertViewHas('checkout', fn (array $checkout) => [
            array_column($checkout['to_return'], 'order_id'), array_column($checkout['to_return'], 'reason'), array_column($checkout['to_deliver'], 'order_id'),
            array_column($checkout['to_collect'], 'order_id'), $checkout['delivered'], $checkout['cash_expected'], $checkout['check_expected'],
        ] === [[31, 33], ['Next-day pickup', 'Next-day pickup'], [32], [33], 1, 25.5, 40.0]);
        $page->assertSeeInOrder(['Check out Dee Driver', 'Packages missing', '#31', 'Deliveries not done', '#32', 'Pickups not done', '#33', 'collected: $25.50', 'collected: $40.00'], false);
        // The hub page lists the driver with the same figures.
        $this->asDispatch()->get('/hub')->assertOk()->assertSeeInOrder(['Driver check-out', 'Dee Driver', '$25.50', '$40.00', '/hub/checkout/20'], false);
    }

    public function test_a_check_out_with_everything_in_hand_is_settled(): void
    {
        $this->add('cash_log', ['order_id' => 30, 'driver_id' => 20, 'copay' => 25.50, 'method' => 'cash', 'return' => '0']);
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 40, 'method' => 'check', 'return' => '0']);

        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '25.50', 'check_received' => '40', 'note' => 'All good'])
            ->assertRedirect('/hub/checkout/20')->assertSessionHas('success', 'Dee Driver is checked out. Everything is accounted for.');

        $settlement = DB::table('driver_settlements')->sole();
        $this->assertSame([20, self::HUB, 25.5, 40.0, 25.5, 40.0, 0, 'All good', 'settled', 1], [
            (int) $settlement->driver_id, (int) $settlement->office_id, (float) $settlement->cash_expected, (float) $settlement->check_expected,
            (float) $settlement->cash_received, (float) $settlement->check_received, (int) $settlement->packages_missing, $settlement->note, $settlement->status, (int) $settlement->created_by,
        ]);
        // The co-pays are handed in: the driver owes nothing more, and the hand-in is credited to the person who took it.
        $this->assertSame([['1', 1], ['1', 1]], DB::table('cash_log')->get()->map(fn ($row) => [(string) $row->return, (int) $row->admin_id])->all());
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSee('Every package is accounted for.')->assertSee('Settled');
    }

    public function test_a_shortage_or_a_missing_package_goes_to_a_manager_and_touches_no_pay(): void
    {
        $this->order(31, 102);
        $this->takeRoute([31]);
        $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => '31_1'])->assertOk();
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 50, 'method' => 'cash', 'return' => '0']);
        $this->add('cash_log', ['order_id' => 31, 'driver_id' => 20, 'copay' => 30, 'method' => 'check', 'return' => '0']);
        $payouts = DB::table('payouts_driver')->get()->toArray();

        // Checks are complete and cash is five dollars short: more checks do not make up for missing cash.
        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '45', 'check_received' => '35'])->assertSessionHas('error');

        $settlement = DB::table('driver_settlements')->sole();
        $this->assertSame(['review', 1, 50.0, 45.0], [$settlement->status, (int) $settlement->packages_missing, (float) $settlement->cash_expected, (float) $settlement->cash_received]);
        $this->assertEquals($payouts, DB::table('payouts_driver')->get()->toArray());
        $this->asDispatch()->get('/hub')->assertOk()->assertSeeInOrder(['Check-outs for a manager to review', 'Dee Driver', '$45.00 of $50.00', '$35.00 of $30.00'], false);

        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '-1', 'check_received' => ''])->assertSessionHasErrors(['cash_received', 'check_received']);
        $this->asDispatch()->get('/hub/checkout/101')->assertNotFound();
    }

    public function test_only_dispatch_uses_the_hub_pages(): void
    {
        DB::table('users')->where('id', 1)->update(['role' => 'medic', 'pharmacy_id' => 1]);

        $this->asDispatch()->get('/hub')->assertForbidden();
        $this->asDispatch()->postJson('/hub/sort', ['code' => '30_1'])->assertForbidden();
        $this->asDispatch()->get('/hub/checkout/20')->assertForbidden();
        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => 0, 'check_received' => 0])->assertForbidden();
        $this->assertSame(0, DB::table('driver_settlements')->count());
    }
}
