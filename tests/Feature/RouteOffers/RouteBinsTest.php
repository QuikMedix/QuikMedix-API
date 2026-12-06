<?php

namespace Tests\Feature\RouteOffers;

use App\Support\HubBoard;
use App\Support\RouteBins;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * A route whose packages do not fit in one bin: hub staff give it another, sorting goes on in
 * the new one, the driver scans each of them in the morning and each comes back in the evening.
 *
 * Order 30 has three bags and goes out on a route from bin A01.
 */
class RouteBinsTest extends HubRouteTest
{
    private const string LICENSE = "@\n\x1e\rANSI 636001080002DL00410278ZN03190008DLDAQ123456789\nDCSDRIVER\nDACDEE\nDADQ\nDBA05122028\nDBB01011990\n";

    /** Not in setUp: the inherited tests make orders of their own. */
    private function route(): object
    {
        $this->order(30, 101, ['statuse_id' => 7, 'count_bags' => 3]);

        return $this->publish([30]);
    }

    private function sort(string $code, ?string $bin = null): TestResponse
    {
        return $this->asDispatch()->postJson('/hub/sort', ['code' => $code, 'bin' => $bin]);
    }

    private function addBin(int $routeId, array $form = []): TestResponse
    {
        return $this->asDispatch()->post("/hub/routes/$routeId/bins", $form);
    }

    /**
     * @return array<string, string> the state of each bin that is held, by code
     */
    private function held(): array
    {
        return HubBoard::holding()->mapWithKeys(fn (object $route): array => [$route->bin => $route->bin_state])->sortKeys()->all();
    }

    public function test_a_route_whose_bin_is_full_gets_another_and_sorting_goes_on_in_it(): void
    {
        $route = $this->route();
        $this->assertSame(['A01'], RouteBins::codes($route));
        $this->sort('30_1', 'BIN-A01')->assertOk()->assertJsonPath('bin', 'A01');
        $this->asDispatch()->get('/hub/packages?tab=sort')->assertOk()->assertSeeInOrder(['data-route-bins="A01"', 'Bin full: add a bin'], false)->assertDontSee('filling now');

        // The bin is full: the route takes the next free one, and the next package is sent there.
        $this->addBin($route->id)->assertRedirect('/hub/packages?tab=sort')->assertSessionHas('success', "Route {$route->code} now also has bin A02. Its next packages go there.");
        $this->assertSame(['A01', 'A02'], RouteBins::codes($route));
        $this->assertSame('A02', RouteBins::current($route));
        $this->sort('30_2')->assertOk()->assertJsonPath('bin', 'A02')->assertJsonPath('bins', ['A01', 'A02'])->assertJsonPath('route_id', $route->id)
            ->assertJsonPath('message', "Put order #30 in bin A02 (route {$route->name}), then scan the bin.");
        $this->sort('30_2', 'BIN-A02')->assertOk()->assertJsonPath('sorted', true)->assertJsonPath('bin', 'A02')->assertJsonPath('sorted_bags', 2);
        // A bag that still fits in the first bin is taken there; a bin of another route is not.
        $this->sort('30_3', 'BIN-Z09')->assertStatus(422)->assertJsonPath('message', "Wrong bin. Order #30 belongs in bin A01 or A02 (route {$route->name}), not in Z09.");
        $this->sort('30_3', 'BIN-A01')->assertOk()->assertJsonPath('bin', 'A01')->assertJsonPath('sorted_bags', 3);
        // Scanned again into the other bin: it stays where it was put, and counts once.
        $this->sort('30_2', 'BIN-A01')->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('bin', 'A02')->assertJsonPath('message', 'Order #30, bag 2, was already in bin A02. It counts once.');
        $this->assertSame(['A01', 'A01', 'A02'], DB::table('packages_transitions')->where('target', 'bin')->orderBy('location')->pluck('location')->all());

        // Ready with every bag in one of its bins; both bins are the route's on every page.
        $board = HubBoard::routes()->firstWhere('id', $route->id);
        $this->assertSame(['ready', 3, ['A01', 'A02']], [$board->stage, $board->sorted_bags, $board->bins->pluck('code')->all()]);
        $this->asDispatch()->get('/hub/packages?tab=sort')->assertOk()->assertSeeInOrder(['data-route-bins="A01,A02"', 'A01', 'A02', 'filling now', 'alt="BIN-A01"', 'alt="BIN-A02"'], false);
        $this->asDispatch()->get('/hub/routes?tab=ready')->assertOk()->assertSeeInOrder([$route->code, 'A01', 'A02', "/hub/routes/{$route->id}/bins/1/remove", '3 of 3'], false);
        $this->asDispatch()->get('/hub/routes?tab=ready&q=a02')->assertOk()->assertSee($route->code);
        $this->asDispatch()->get('/hub/packages?tab=inventory')->assertOk()->assertSee('A01 or A02');
        $this->asDispatch()->getJson('/hub/progress')->assertOk()->assertJsonPath('routes.0.bins', ['A01', 'A02']);
        // Both are held, so the next route gets the third.
        $this->assertSame(['A01' => 'occupied', 'A02' => 'occupied'], $this->held());
        $this->order(31, 102, ['statuse_id' => 7]);
        $this->assertSame('A03', $this->publish([31])->bin);
        $this->assertSame(3, $this->asDispatch()->getJson('/hub/counts')->json('bins_occupied'));
        // A package received for the route is sent to the bin it is filling now.
        $this->order(32, 103, ['statuse_id' => 6, 'driver_id' => 21]);
        DB::table('route_offer_orders')->insert(['route_offer_id' => $route->id, 'order_id' => 32, 'leg' => 'from_hub']);
        $this->asDispatch()->postJson('/hub/receive-scan', ['code' => '32_1'])->assertOk()->assertJsonPath('bin', 'A02')->assertJsonPath('next', 'Sort it into bin A02.');
    }

    public function test_a_bin_added_by_mistake_comes_off_while_it_is_empty_and_none_is_added_once_the_route_has_left(): void
    {
        config(['dispatch.hub_check_in' => false]);
        $route = $this->route();
        $this->addBin($route->id, ['from' => 'routes'])->assertRedirect('/hub/routes?tab=preparing')->assertSessionHas('success');
        $row = (int) DB::table('route_offer_bins')->value('id');

        // Empty: it comes off, and is free for another route.
        $this->asDispatch()->post("/hub/routes/{$route->id}/bins/$row/remove", ['from' => 'routes'])->assertRedirect('/hub/routes')->assertSessionHas('success', "The extra bin was taken off route {$route->code}.");
        $this->assertSame(['A01' => 'occupied'], $this->held());
        // With a package in it, it stays.
        $this->addBin($route->id)->assertSessionHas('success');
        $row = (int) DB::table('route_offer_bins')->value('id');
        $this->sort('30_1', 'BIN-A02')->assertOk();
        $this->asDispatch()->post("/hub/routes/{$route->id}/bins/$row/remove")->assertSessionHas('error', 'That bin has packages scanned into it, or is not on this route. It stays.');
        $this->assertSame(['A01', 'A02'], RouteBins::codes($route));
        $this->asDispatch()->post("/hub/routes/{$route->id}/bins/999/remove")->assertSessionHas('error');
        $this->asDispatch()->post('/hub/routes/999/bins/1/remove')->assertNotFound();
        $this->addBin(999)->assertNotFound();

        // Once the driver has loaded and left, the route's bins are what they are.
        $this->asDriver()->postJson("/api/route-offers/{$route->id}/accept")->assertOk();
        foreach (['30_1', '30_2', '30_3'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }
        $this->addBin($route->id)->assertSessionHas('error', "Route {$route->code} has left the hub. A bin cannot be added to it now.");
        $this->assertSame(['A01', 'A02'], RouteBins::codes($route));
        // A driver and a pharmacy do not add bins.
        DB::table('users')->where('id', 1)->update(['role' => 'medic', 'pharmacy_id' => 1]);
        $this->addBin($route->id)->assertForbidden();
    }

    public function test_the_driver_scans_each_bin_in_the_morning_and_each_comes_back_in_the_evening(): void
    {
        $this->travelTo('2026-12-08 07:00:00');
        $route = $this->route();
        $this->addBin($route->id)->assertSessionHas('success');
        foreach (['30_1' => 'A01', '30_2' => 'A02', '30_3' => 'A02'] as $code => $bin) {
            $this->sort($code, "BIN-$bin")->assertOk();
        }
        $this->asDriver()->postJson("/api/route-offers/{$route->id}/accept")->assertOk();
        $this->asDriver()->postJson('/api/driver/session/check-in', ['latitude' => '40.6401', 'longitude' => '-73.9400'])->assertCreated();
        $this->asDriver()->postJson('/api/driver/session/license', ['barcode' => self::LICENSE])->assertOk();

        // Both bins are named; the step is done when both were scanned.
        $state = $this->asDriver()->getJson('/api/driver/session')->assertOk();
        $state->assertJsonPath('route.bin', 'A01, A02')->assertJsonPath('route.bins', ['A01', 'A02'])->assertJsonPath('steps.2.title', 'Scan your route bins')->assertJsonPath('steps.2.detail', 'Bins A01 and A02: 0 of 2 scanned');
        $this->asDriver()->postJson('/api/driver/session/bin', ['code' => 'BIN-A03'])->assertStatus(422)->assertJsonPath('message', "Wrong bin. Your route {$route->name} loads from bin A01 and A02, not from A03.");
        $this->asDriver()->postJson('/api/driver/session/bin', ['code' => 'BIN-A02'])->assertOk()->assertJsonPath('message', 'Bin A02 is yours. Now scan bin A01.')->assertJsonPath('steps.2.done', false)
            ->assertJsonPath('steps.2.detail', 'Bins A01 and A02: 1 of 2 scanned');
        $this->assertContains("Scan your route's bins: A01 still to scan.", $this->asDriver()->getJson('/api/routes/start')->assertStatus(409)->json('blockers'));
        $this->asDriver()->postJson('/api/driver/session/bin', ['code' => 'bin-a01'])->assertOk()->assertJsonPath('message', 'Bins A01 and A02 are yours. Scan every package in them.')->assertJsonPath('steps.2.done', true)
            ->assertJsonPath('bin.bin', 'A01, A02');
        foreach (['30_1', '30_2', '30_3'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }
        $this->asDriver()->getJson('/api/routes/start')->assertOk();
        $this->assertSame(['A01' => 'out', 'A02' => 'out'], $this->held());

        // Evening: delivered; each bin is scanned back in, and the route waits for the last one.
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 4, 'finish' => now()]);
        DB::table('routes_priority')->where('order_id', 30)->delete();
        $scan = fn (string $code) => $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => $code]);
        $settle = fn () => $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '0', 'check_received' => '0']);
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertSeeInOrder(['Route bins to bring back: 2', 'data-bin-due="A01"', 'Not back yet', 'data-bin-due="A02"', 'Not back yet', 'Scan the code on each bin'], false);
        $settle()->assertSessionHas('error', 'The route stays open: Bin A01 went out with the driver and was not scanned back in. Bin A02 went out with the driver and was not scanned back in.');
        $scan('BIN-A03')->assertSessionHas('error', "That is bin A03. This driver's route went out with bin A01 and A02.");
        $scan('BIN-A01')->assertSessionHas('success', 'Bin A01 is back at the hub. Still to come: bin A02.');
        $scan('BIN-A01')->assertSessionHas('error', 'Bin A01 was already scanned back in. It counts once.');
        $this->assertSame(['A02' => 'out'], $this->held());
        $settle()->assertSessionHas('error', 'The route stays open: Bin A02 went out with the driver and was not scanned back in.');
        $this->assertSame('accepted', DB::table('route_offers')->where('id', $route->id)->value('status'));

        // A manager closes it without the second bin: that one is kept from other routes until it turns up.
        $this->asDispatch()->post('/hub/checkout/20/reconcile', ['reconcile_note' => 'Second bin left at the last stop'])->assertSessionHas('success');
        $this->assertSame('closed', DB::table('route_offers')->where('id', $route->id)->value('status'));
        $this->assertSame(['A02' => 'missing'], $this->held());
        $this->assertNull(DB::table('route_offers')->where('id', $route->id)->value('bin_missing_at'));
        $this->order(31, 102, ['statuse_id' => 7]);
        $this->assertSame('A01', $this->publish([31])->bin);
        $this->order(32, 103, ['statuse_id' => 7]);
        $this->assertSame('A03', $this->publish([32])->bin);
        $this->asDispatch()->get('/hub/routes?tab=bins')->assertOk()->assertSeeInOrder(['data-bin="A02"', 'Not brought back', 'name="bin" value="A02"', 'The bin is back'], false);
        $this->asDispatch()->post('/hub/bins/return', ['route_offer_id' => $route->id, 'bin' => 'A02'])->assertSessionHas('success', 'Bin A02 is back at the hub and free for the next route.');
        $this->assertSame(['A01' => 'occupied', 'A03' => 'occupied'], $this->held());
        $this->asDispatch()->post('/hub/bins/return', ['route_offer_id' => $route->id, 'bin' => 'A02'])->assertSessionHas('error');
    }

    public function test_both_bins_scanned_back_close_the_route(): void
    {
        config(['dispatch.hub_check_in' => false]);
        $route = $this->route();
        $this->addBin($route->id)->assertSessionHas('success');
        $this->asDriver()->postJson("/api/route-offers/{$route->id}/accept")->assertOk();
        foreach (['30_1', '30_2', '30_3'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }
        DB::table('orders')->where('id', 30)->update(['statuse_id' => 4, 'finish' => now()]);
        DB::table('routes_priority')->where('order_id', 30)->delete();

        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => 'BIN-A02'])->assertSessionHas('success', 'Bin A02 is back at the hub. Still to come: bin A01.');
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => 'BIN-A01'])->assertSessionHas('success', 'Bin A01 is back at the hub.');
        $this->asDispatch()->get('/hub/checkout/20')->assertOk()->assertDontSee('Not back yet')->assertDontSee('Scan the code on each bin');
        $this->asDispatch()->post('/hub/checkout/20', ['cash_received' => '0', 'check_received' => '0'])->assertSessionHas('success');
        $this->assertSame('closed', DB::table('route_offers')->where('id', $route->id)->value('status'));
        $this->assertSame([], $this->held());
        $this->assertSame([true, null], [DB::table('route_offer_bins')->value('returned_at') !== null, DB::table('route_offer_bins')->value('missing_at')]);
    }

    public function test_before_the_migration_a_route_has_its_one_bin(): void
    {
        $route = $this->route();
        Schema::dropIfExists('route_offer_bins');
        $this->app->forgetInstance(RouteBins::class.'.ready');

        $this->asDispatch()->get('/hub/packages?tab=sort')->assertOk()->assertSee('data-route-bins="A01"', false)->assertDontSee('Bin full: add a bin');
        $this->asDispatch()->get('/hub/routes')->assertOk()->assertDontSee('Bin full: add a bin');
        $this->addBin($route->id)->assertSessionHas('error', 'A route cannot be given another bin yet: the database migration has not run.');
        $this->sort('30_1', 'BIN-A01')->assertOk()->assertJsonPath('bins', ['A01']);
        $this->asDispatch()->get('/hub/routes?tab=bins')->assertOk()->assertSee('data-bin="A01"', false);
        $this->asDispatch()->getJson('/hub/counts')->assertOk()->assertJsonPath('bins_occupied', 1);
    }
}
