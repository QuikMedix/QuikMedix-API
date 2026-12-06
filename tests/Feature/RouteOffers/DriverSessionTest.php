<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\DriverSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * A driver's day at the hub: check in, the driver's license, the route's bin, every package,
 * the start of the route, the return and the check-out by hub staff.
 *
 * Dee Driver (20) takes a route that loads orders 30 and 31 at the hub from bin A01 and
 * collects order 32 at the pharmacy. The hub is at 40.6400,-73.9400.
 */
class DriverSessionTest extends HubRouteTest
{
    private const string AT_HUB = '40.6401,-73.9400';

    private const string LICENSE = "@\n\x1e\rANSI 636001080002DL00410278ZN03190008DLDAQ123456789\nDCSDRIVER\nDACDEE\nDADQ\nDBA05122028\nDBB01011990\n";

    /** The route, taken by the driver. Not in setUp: the inherited tests make orders of their own. */
    private function route(int $driverId = 20): object
    {
        $this->travelTo('2026-12-05 08:00:00');
        $this->order(30, 101, ['statuse_id' => 7, 'copay' => 20, 'statuse_copay' => 2]);
        $this->order(31, 102, ['statuse_id' => 7, 'delivery_time_id' => 2, 'count_bags' => 2]);
        $this->order(32, 103, ['delivery_time_id' => 3]);
        $offer = $this->publish([30, 31, 32]);
        $this->asDriver($driverId)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();

        return DB::table('route_offers')->where('id', $offer->id)->first();
    }

    private function checkIn(string $at = self::AT_HUB, int $driverId = 20): TestResponse
    {
        [$latitude, $longitude] = explode(',', $at);

        return $this->asDriver($driverId)->postJson('/api/driver/session/check-in', ['latitude' => $latitude, 'longitude' => $longitude]);
    }

    private function license(string $barcode = self::LICENSE): TestResponse
    {
        return $this->asDriver()->postJson('/api/driver/session/license', ['barcode' => $barcode]);
    }

    private function bin(string $code): TestResponse
    {
        return $this->asDriver()->postJson('/api/driver/session/bin', ['code' => $code]);
    }

    private function scan(string $code): TestResponse
    {
        return $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code]);
    }

    private function start(): TestResponse
    {
        return $this->asDriver()->getJson('/api/routes/start');
    }

    /**
     * @return array{0: int, 1: int, 2: int} today's drivers checked in, on route and waiting for a check-out, as the overview counts them
     */
    private function standing(): array
    {
        $counts = $this->asDispatch()->getJson('/hub/counts')->assertOk()->json();

        return [$counts['drivers_checked_in'], $counts['drivers_on_route'], $counts['pending_checkouts']];
    }

    /**
     * @return array<string, bool> which steps are done, by key
     */
    private function done(): array
    {
        return collect($this->asDriver()->getJson('/api/driver/session')->assertOk()->json('steps'))->mapWithKeys(fn (array $step): array => [$step['key'] => $step['done']])->all();
    }

    public function test_the_route_starts_only_after_every_step_at_the_hub(): void
    {
        $route = $this->route();
        $state = $this->asDriver()->getJson('/api/driver/session')->assertOk();
        $state->assertJsonPath('required', true)->assertJsonPath('status.label', 'Not checked in')->assertJsonPath('can_start', false)
            ->assertJsonPath('blockers', [DriverSession::CHECK_IN_FIRST])->assertJsonPath('route.bin', $route->bin)->assertJsonPath('hub.name', 'Brooklyn Hub');
        $this->start()->assertStatus(409)->assertJsonPath('message', 'The route cannot start yet. '.DriverSession::CHECK_IN_FIRST);
        $this->assertNotSame('started', DB::table('users')->where('id', 20)->value('route_status'));

        // 1. Check in, at the hub.
        $this->checkIn()->assertCreated()->assertJsonPath('message', 'Checked in at Brooklyn Hub at 8:00 AM.')->assertJsonPath('status.label', 'Checked in')->assertJsonPath('ok', true);
        $session = DB::table('driver_sessions')->first();
        $this->assertSame([20, self::HUB, (int) $route->id, '2026-12-05 08:00:00', self::AT_HUB, null], [(int) $session->driver_id, (int) $session->hub_office_id, (int) $session->route_offer_id, $session->checked_in_at, $session->check_in_location, $session->check_in_by]);
        $this->assertLessThan(100, $session->check_in_distance_feet);
        $this->start()->assertStatus(409)->assertJsonPath('blockers.0', "Scan your driver's license.");

        // 2. The driver's license.
        $this->license()->assertOk()->assertJsonPath('message', 'License verified. It expires 05/12/2028.')->assertJsonPath('status.label', 'License verified');
        $this->start()->assertStatus(409)->assertJsonPath('blockers.0', "Scan your route's bin, {$route->bin}.");

        // 3. The route's bin shows what is in it; the packages are still to scan.
        $bin = $this->bin('BIN-'.$route->bin)->assertOk()->assertJsonPath('status.label', 'Scanning packages');
        $this->assertSame(['bin' => $route->bin, 'route' => $route->code, 'area' => 'Brooklyn', 'next_day' => 1, 'same_day' => 1, 'asap' => 0, 'packages' => 3, 'pharmacy_pickups' => 1, 'copays_expected' => 20, 'final_stop' => 'Brooklyn Hub'], $bin->json('bin'));
        $this->start()->assertStatus(409)->assertJsonPath('blockers', ['Scan every package: 0 of 3 scanned.']);

        // 4. Every package, one by one.
        $this->scan('30_1')->assertOk();
        $this->scan('31_1')->assertOk();
        $this->assertSame(['check_in' => true, 'license' => true, 'bin' => true, 'packages' => false, 'start' => false], $this->done());
        $this->start()->assertStatus(409)->assertJsonPath('blockers', ['Scan every package: 2 of 3 scanned.']);
        $this->scan('31_2')->assertOk();
        $this->asDriver()->getJson('/api/driver/session')->assertJsonPath('can_start', true)->assertJsonPath('blockers', []);

        // 5. Start.
        $this->travelTo('2026-12-05 08:20:00');
        $this->start()->assertOk()->assertJsonPath('message', 'OK');
        $this->assertSame(['started', '2026-12-05 08:20:00'], [DB::table('users')->where('id', 20)->value('route_status'), DB::table('driver_sessions')->value('started_at')]);
        $this->asDriver()->getJson('/api/driver/session')->assertJsonPath('status.label', 'On route');
        $this->assertSame(['check_in' => true, 'license' => true, 'bin' => true, 'packages' => true, 'start' => true], $this->done());
        // Starting again is not refused.
        $this->start()->assertOk();
    }

    public function test_check_in_works_only_at_the_hub_and_only_once(): void
    {
        $this->route();

        $this->asDriver()->postJson('/api/driver/session/check-in')->assertStatus(422)->assertJsonPath('message', 'Turn on location to check in.');
        // About a mile and a half north of the hub.
        $far = $this->checkIn('40.6620,-73.9400')->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertSame('You are about 1.5 miles from Brooklyn Hub. Check in when you are there, or ask hub staff to check you in.', $far->json('message'));
        $this->assertSame(500, $far->json('radius_feet'));
        $this->assertDatabaseCount('driver_sessions', 0);

        $this->checkIn()->assertCreated();
        $this->checkIn()->assertOk()->assertJsonPath('message', 'You are already checked in.');
        $this->assertDatabaseCount('driver_sessions', 1);
        // Another driver, with no route, checks in at the hub they are standing at.
        $this->checkIn(self::AT_HUB, 21)->assertCreated()->assertJsonPath('required', false)->assertJsonPath('can_start', true);
        $this->assertSame([self::HUB, null], [(int) DB::table('driver_sessions')->where('driver_id', 21)->value('hub_office_id'), DB::table('driver_sessions')->where('driver_id', 21)->value('route_offer_id')]);
    }

    public function test_a_license_in_another_name_expired_or_unreadable_does_not_verify_and_nothing_of_it_is_kept(): void
    {
        $this->route();
        $this->license()->assertStatus(409)->assertJsonPath('message', DriverSession::CHECK_IN_FIRST);
        $this->checkIn()->assertCreated();

        $this->license('https://example.test/not-a-license')->assertStatus(422)->assertJsonPath('license', 'unreadable')
            ->assertJsonPath('message', "That is not the barcode on the back of a driver's license. Scan the wide barcode on the back of the card.");
        $this->license(str_replace('DCSDRIVER', 'DCSSECOND', self::LICENSE))->assertStatus(422)->assertJsonPath('license', 'name_mismatch')
            ->assertJsonPath('message', 'The license is in another name than your account. See hub staff.');
        $this->license(str_replace('DBA05122028', 'DBA12042026', self::LICENSE))->assertStatus(422)->assertJsonPath('license', 'expired')
            ->assertJsonPath('message', 'This license expired on 12/04/2026. See hub staff.');
        $this->start()->assertStatus(409)->assertJsonPath('blockers.0', 'This license expired on 12/04/2026. See hub staff.');
        $this->assertNull(DB::table('driver_sessions')->value('license_verified_at'));

        // A Canadian card writes the year first; capitals and a second given name do not matter.
        $this->license(str_replace(['DBA05122028', 'DACDEE'], ['DBA20280512', 'DACdee ann'], self::LICENSE))->assertOk()->assertJsonPath('license', 'verified');
        $kept = (array) DB::table('driver_sessions')->first();
        $this->assertSame(['verified', '2028-05-12'], [$kept['license_result'], substr((string) $kept['license_expires_on'], 0, 10)]);
        // Neither the number nor the date of birth nor the name on the card is anywhere in the record.
        $this->assertStringNotContainsString('123456789', json_encode($kept));
        $this->assertStringNotContainsString('1990', json_encode($kept));
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_management_is_told_when_a_verified_license_expires_soon(): void
    {
        $this->route();
        $this->checkIn()->assertCreated();

        $this->license(str_replace('DBA05122028', 'DBA12202026', self::LICENSE))->assertOk()->assertJsonPath('message', 'License verified. It expires 12/20/2026.');

        $notice = DB::table('notifications')->get();
        $this->assertSame([1], $notice->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertStringContainsString("Dee Driver's driver's license expires on 12/20/2026.", $notice[0]->text);
    }

    public function test_the_wrong_bin_is_refused(): void
    {
        $route = $this->route();
        $this->bin($route->bin)->assertStatus(409)->assertJsonPath('message', DriverSession::CHECK_IN_FIRST);
        $this->checkIn()->assertCreated();

        $name = $route->name ?: $route->code;
        $this->bin('BIN-Z99')->assertStatus(422)->assertJsonPath('message', "Wrong bin. Your route $name loads from bin {$route->bin}, not from Z99.");
        $this->assertNull(DB::table('driver_sessions')->value('bin_scanned_at'));
        $this->bin(strtolower($route->bin))->assertOk()->assertJsonPath('bin.packages', 3);
    }

    public function test_hub_staff_check_a_driver_in_by_hand_and_a_manager_accepts_a_license_or_a_short_load_with_the_reason(): void
    {
        $route = $this->route();
        $this->add('users', ['id' => 2, 'name' => 'Lee', 'email' => 'lee@example.test', 'phone' => '2', 'role' => 'logist', 'isactive' => 1, 'isblocked' => 0]);
        $staff = fn () => tap($this, fn () => $this->app['auth']->forgetGuards())->actingAs(\App\Models\User::findOrFail(2))->withSession(['user_2fa' => 2])->from('/hub/attendance');

        // A reason is asked for.
        $staff()->post('/hub/attendance/check-in', ['driver_id' => 20])->assertSessionHasErrors('note');
        $staff()->post('/hub/attendance/check-in', ['driver_id' => 20, 'note' => 'Phone battery is dead'])->assertRedirect('/hub/attendance')->assertSessionHas('success', 'Dee Driver is checked in.');
        $session = DB::table('driver_sessions')->first();
        $this->assertSame([2, 'Phone battery is dead', null], [(int) $session->check_in_by, $session->check_in_note, $session->check_in_location]);

        // The dispatcher is not a manager: the license and the load are a manager's to accept.
        $staff()->post("/hub/attendance/{$session->id}/license", ['note' => 'Seen the card myself'])->assertForbidden();
        $staff()->post("/hub/attendance/{$session->id}/load", ['note' => 'Bag 2 is damaged'])->assertForbidden();
        $this->asDispatch()->from('/hub/attendance')->post("/hub/attendance/{$session->id}/license", ['note' => ''])->assertSessionHasErrors('note');
        $this->asDispatch()->from('/hub/attendance')->post("/hub/attendance/{$session->id}/license", ['note' => 'Seen the card myself'])->assertSessionHas('success');
        $this->asDispatch()->post('/hub/attendance/999/license', ['note' => 'Seen the card myself'])->assertNotFound();
        $this->asDriver()->getJson('/api/driver/session')->assertJsonPath('steps.1.done', true)->assertJsonPath('steps.1.detail', 'Accepted by a manager.');

        $this->bin($route->bin)->assertOk();
        $this->scan('30_1')->assertOk();
        $this->start()->assertStatus(409)->assertJsonPath('blockers', ['Scan every package: 1 of 3 scanned.']);
        $this->asDispatch()->from('/hub/attendance')->post("/hub/attendance/{$session->id}/load", ['note' => 'Order 31 is held back by the pharmacy'])->assertSessionHas('success');
        $this->start()->assertOk();
        $kept = DB::table('driver_sessions')->first();
        $this->assertSame([1, 'Seen the card myself', 1, 'Order 31 is held back by the pharmacy'], [(int) $kept->license_accepted_by, $kept->license_note, (int) $kept->load_accepted_by, $kept->load_note]);
    }

    public function test_the_return_and_the_check_out_are_written_down_and_attendance_shows_the_day(): void
    {
        $route = $this->route();
        $this->checkIn()->assertCreated();
        $this->license()->assertOk();
        $this->bin($route->bin)->assertOk();
        foreach (['30_1', '31_1', '31_2'] as $code) {
            $this->scan($code)->assertOk();
        }
        $this->start()->assertOk();
        // The old address of the attendance page leads to its new place.
        $this->asDispatch()->get('/hub/attendance')->assertRedirect('/hub/drivers?tab=history&date=2026-12-05');
        $page = $this->asDispatch()->get('/hub/drivers?tab=history')->assertOk();
        $page->assertSeeInOrder(['Driver attendance, 12/05/2026', 'Dee Driver', 'Brooklyn Hub', '8:00 AM', 'Verified. Expires 05/12/2028.', 'On route'], false);
        $this->asDispatch()->get('/hub/drivers?tab=check-in')->assertOk()->assertSeeInOrder(["Morning: today's check-ins", 'Dee Driver', 'On route', 'Check a driver in by hand'], false);
        $this->assertSame([1, 1, 0], $this->standing());

        // Back at the hub in the afternoon: the driver marks the arrival, staff count what comes back.
        $this->travelTo('2026-12-05 17:10:00');
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'office', 'id' => self::HUB, 'latitude' => 40.6401, 'longitude' => -73.94])->assertOk();
        $this->assertSame('2026-12-05 17:10:00', DB::table('driver_sessions')->value('returned_at'));
        $this->assertSame([1, 0, 1], $this->standing());

        // The count does not match: the time of the check-out is kept, and it waits for a manager.
        $this->travelTo('2026-12-05 17:30:00');
        $this->asDispatch()->from('/hub/checkout/20')->post('/hub/checkout/20', ['cash_received' => '0', 'check_received' => '0'])->assertSessionHas('error');
        $session = DB::table('driver_sessions')->first();
        $this->assertSame(['2026-12-05 17:30:00', 1], [$session->checked_out_at, (int) $session->checked_out_by]);
        $page = $this->asDispatch()->get('/hub/drivers?tab=history')->assertOk()->assertSee('Pending reconciliation')->assertSee('Settle the difference');
        $this->assertSame([1, 0, 1], $this->standing());
        $this->assertSame(9.5, $page->viewData('sessions')[0]->hours);

        // Another day shows nothing; the day's file has the row.
        $this->asDispatch()->get('/hub/drivers?tab=history&date=2026-12-04')->assertOk()->assertSee('No driver checked in on this day.');
        $file = $this->asDispatch()->get('/hub/attendance/export?date=2026-12-05')->assertOk()->assertHeader('content-disposition', 'attachment; filename=driver-attendance-2026-12-05.csv')->getContent();
        $rows = array_map('str_getcsv', explode("\n", trim($file)));
        $this->assertSame(['Driver ID', 'Driver', 'Hub', 'Route', 'Checked in'], array_slice($rows[0], 0, 5));
        $this->assertSame(['20', 'Dee Driver', 'Brooklyn Hub', '2026-12-05 08:00', 'Driver', 'verified', '2028-05-12'], [$rows[1][0], $rows[1][1], $rows[1][2], $rows[1][4], $rows[1][5], $rows[1][6], substr($rows[1][7], 0, 10)]);
        $this->assertSame(['2026-12-05 17:30', 'Pending reconciliation'], [$rows[1][11], $rows[1][14]]);
    }

    public function test_a_driver_with_nothing_to_hand_in_is_checked_out_from_attendance(): void
    {
        $this->travelTo('2026-12-05 08:00:00');
        $this->checkIn(self::AT_HUB, 21)->assertCreated();
        $session = DB::table('driver_sessions')->first();

        $this->travelTo('2026-12-05 12:00:00');
        $this->asDispatch()->from('/hub/attendance')->post("/hub/attendance/{$session->id}/check-out")->assertRedirect('/hub/attendance')->assertSessionHas('success', 'The driver is checked out.');

        $this->assertSame('2026-12-05 12:00:00', DB::table('driver_sessions')->value('checked_out_at'));
        $this->assertSame([1, 0, 0], $this->standing());
        $this->asDispatch()->get('/hub/drivers?tab=history')->assertOk()->assertSee('Checked out');
        // Checked out, the driver can check in again.
        $this->checkIn(self::AT_HUB, 21)->assertCreated();
    }

    public function test_a_route_that_loads_nothing_at_the_hub_starts_as_before_and_so_does_every_route_when_the_rule_is_off(): void
    {
        $this->travelTo('2026-12-05 08:00:00');
        $this->order(35, 104, ['delivery_time_id' => 3]);
        $offer = $this->publish([35]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        $this->asDriver()->getJson('/api/driver/session')->assertOk()->assertJsonPath('required', false)->assertJsonPath('can_start', true)->assertJsonPath('steps.3.needed', false);
        $this->start()->assertOk();

        $this->route(21);
        config(['dispatch.hub_check_in' => false]);
        $this->asDriver(21)->getJson('/api/routes/start')->assertOk();
    }

    public function test_before_the_migration_nothing_is_asked_and_nothing_breaks(): void
    {
        $this->route();
        Schema::drop('driver_sessions');
        $this->app->forgetInstance(DriverSession::class.'.ready');

        $this->asDriver()->getJson('/api/driver/session')->assertOk()->assertJsonPath('ready', false)->assertJsonPath('required', false)->assertJsonPath('can_start', true);
        $this->checkIn()->assertStatus(503)->assertJsonPath('message', DriverSession::NOT_READY);
        $this->start()->assertOk();
        $this->asDispatch()->get('/hub/drivers?tab=history')->assertOk()->assertSee('Attendance is not set up yet');
        $this->asDispatch()->get('/hub')->assertOk();
        $this->asDispatch()->from('/hub/checkout/20')->post('/hub/checkout/20', ['cash_received' => '0', 'check_received' => '0'])->assertRedirect();
    }

    public function test_the_hub_steps_are_the_drivers_and_attendance_is_dispatchs(): void
    {
        foreach (['/api/driver/session'] as $address) {
            $this->app['auth']->forgetGuards();
            \Laravel\Passport\Passport::actingAs(\App\Models\User::findOrFail(1));
            $this->getJson($address)->assertForbidden();
            $this->postJson('/api/driver/session/check-in')->assertForbidden();
            $this->postJson('/api/driver/session/license', ['barcode' => 'x'])->assertForbidden();
            $this->postJson('/api/driver/session/bin', ['code' => 'x'])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->actingAs(\App\Models\User::findOrFail(20))->withSession(['user_2fa' => 20])->get('/hub/drivers')->assertForbidden();
    }
}
