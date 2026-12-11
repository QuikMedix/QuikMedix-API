<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\NotHome;
use App\Models\User;
use App\Support\OrderTimeline;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/**
 * "I won't be home" in the patient app.
 *
 * Leave my package: only for an order the pharmacy lets be left unattended; the patient names the
 * exact spot and signs; a co-pay is paid in the app or the pharmacy approves leaving it unpaid;
 * only then does the driver get the signed instructions, and the driver's photo at the spot
 * completes the delivery. Reschedule: the order moves to the day picked and comes off the driver's
 * stops; a package the driver carries goes back to the hub. Neither is taken once the driver has
 * tapped Arrived. Dispatch and the super admin are alerted, the pharmacy when its approval is
 * needed, and every step is on the order's timeline.
 *
 * Pharmacy 1's orders, all on driver 20's route: 31 for patient 101 (leave at door, no co-pay),
 * 32 for 102 (leave at door, co-pay $12.50 due), 33 for 103 (hand to patient), 34 for 104 (leave
 * at door, still at the pharmacy).
 */
class NotHomeTest extends HubRouteTest
{
    use \Tests\Support\SpeaksMySql;

    protected function setUp(): void
    {
        parent::setUp();
        // Signatures and delivery photos are written under a public folder of the test's own.
        $this->app->usePublicPath(sys_get_temp_dir().'/qm-nh-'.uniqid());
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    /** Not in setUp: the inherited tests make orders of their own. The driver took the route and loaded 31, 32 and 33. */
    private function onTheWay(): void
    {
        config(['dispatch.hub_check_in' => false]);
        foreach ([2 => 'Signature required', 3 => 'Leave at door', 4 => 'Leave with front desk'] as $id => $name) {
            $this->add('delivery_methods', ['id' => $id, 'name' => $name]);
        }
        foreach ([2 => 'In process', 9 => 'Refused', 10 => 'Returned to pharmacy'] as $id => $name) {
            $this->add('statuses', ['id' => $id, 'name' => $name]);
        }
        foreach ([1 => 'No copay', 2 => 'Copay due', 3 => 'Paid by card', 4 => 'Paid in cash', 5 => 'Not paid', 6 => 'Paid at pharmacy', 7 => 'Paid by check'] as $id => $name) {
            DB::table('statuses_copay')->where('id', $id)->exists() ? DB::table('statuses_copay')->where('id', $id)->update(['name' => $name]) : $this->add('statuses_copay', ['id' => $id, 'name' => $name]);
        }
        $this->add('pharmacys', ['id' => 2, 'name' => 'Other Pharmacy', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 5, 'name' => 'Lou', 'last_name' => 'Dispatch', 'email' => 'lou@example.test', 'phone' => '5', 'role' => 'logist', 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 40, 'name' => 'Pat', 'last_name' => 'Pharmacist', 'email' => 'pat@example.test', 'phone' => '40', 'role' => 'medic', 'pharmacy_id' => 1, 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 41, 'name' => 'Other', 'email' => 'other@example.test', 'phone' => '41', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->order(31, 101, ['delivery_time_id' => 2, 'delivery_method_id' => 3, 'delivery_date' => '2026-11-27', 'copay' => 0, 'statuse_copay' => 1]);
        $this->order(32, 102, ['delivery_time_id' => 2, 'delivery_method_id' => 3, 'delivery_date' => '2026-11-27', 'copay' => 12.5, 'statuse_copay' => 2]);
        $this->order(33, 103, ['delivery_time_id' => 2, 'delivery_method_id' => 1, 'delivery_date' => '2026-11-27', 'copay' => 0, 'statuse_copay' => 1]);
        $this->order(34, 104, ['delivery_time_id' => 2, 'delivery_method_id' => 3, 'delivery_date' => '2026-11-27', 'copay' => 0, 'statuse_copay' => 1]);
        $offer = $this->publish([31, 32, 33, 34]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        foreach (['31_1', '32_1', '33_1'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }
        // A phone the driver can be texted on, as the driver has no app token here.
        DB::table('users')->where('id', 20)->update(['phone' => '7185550120']);
        // The driver's app sends where the driver is; the route is not given without it.
        $this->add('locations', ['user_id' => 20, 'location' => '40.6500,-73.9500']);
        DB::table('notifications')->delete();
    }

    private function asPatient(int $id): static
    {
        $this->app['auth']->forgetGuards();
        Passport::actingAs(User::findOrFail($id));

        return $this;
    }

    private function as(int $userId): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId]);
    }

    /** A signature as the app sends it: a PNG, as base64 text. Blank is the pad with nothing drawn on it. */
    private function signature(bool $blank = false): string
    {
        $image = imagecreatetruecolor(300, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        if (! $blank) {
            imagesetthickness($image, 4);
            imageline($image, 20, 90, 120, 30, imagecolorallocate($image, 10, 10, 60));
            imageline($image, 120, 30, 280, 80, imagecolorallocate($image, 10, 10, 60));
        }
        ob_start();
        imagepng($image);

        return base64_encode((string) ob_get_clean());
    }

    private function leave(int $order, int $patient, array $more = []): TestResponse
    {
        return $this->asPatient($patient)->postJson("/api/orders/$order/not-home/leave", $more + ['spot' => 'Behind the blue planter on the back porch', 'signature' => $this->signature()]);
    }

    /** The order as the driver's app gets it on its route. */
    private function onDriversRoute(int $order, int $driver = 20): ?object
    {
        foreach ($this->asDriver($driver)->getJson('/api/routes')->assertOk()->json('routes') as $stop) {
            foreach ($stop['orders'] ?? [] as $each) {
                if ((int) $each['id'] === $order) {
                    return (object) $each;
                }
            }
        }

        return null;
    }

    /** @return list<string> the kinds of the order's timeline, oldest first */
    private function timeline(int $order): array
    {
        return OrderTimeline::of($order)->pluck('kind')->all();
    }

    /** @return list<int> who was alerted with this kind of notice, each once */
    private function alerted(string $kind): array
    {
        return DB::table('notifications')->where('type_text', $kind)->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    private function dropOffPhoto(int $order, int $driver = 20): TestResponse
    {
        return $this->asDriver($driver)->post('/api/orders/drop_off', ['order_id' => $order.'_1', 'image' => UploadedFile::fake()->image('spot.jpg', 60, 40)], ['Accept' => 'application/json']);
    }

    public function test_the_app_is_told_what_can_be_asked_and_only_for_the_patients_own_order(): void
    {
        $this->onTheWay();

        $options = $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertOk()->json();
        $this->assertSame([31, true, null, false, '(929) 969-8910'], [$options['order_id'], $options['available'], $options['reason'], $options['driver_arrived'], $options['dispatch_contact']]);
        // Both choices come without anything chosen or asked yet.
        $this->assertSame([true, null, null], [$options['leave']['allowed'], $options['leave']['request'], $options['reschedule']['request']]);
        $this->assertSame(['amount' => 0, 'due' => false, 'can_pay_now' => false], $options['leave']['copay']);
        // The next two weeks, without today's date, which is the day it is set for.
        $this->assertSame('2026-11-27', $options['reschedule']['current_date']);
        $this->assertSame(['2026-11-28', '2026-12-11', 14], [$options['reschedule']['dates'][0], end($options['reschedule']['dates']), count($options['reschedule']['dates'])]);
        // Reading changes nothing.
        $this->assertSame([0, 0], [DB::table('not_home_requests')->count(), DB::table('order_events')->count()]);

        $withCopay = $this->asPatient(102)->getJson('/api/orders/32/not-home')->assertOk()->json('leave');
        $this->assertSame([true, ['amount' => 12.5, 'due' => true, 'can_pay_now' => true]], [$withCopay['allowed'], $withCopay['copay']]);
        // An order the pharmacy wants handed to someone offers the other day only.
        $this->asPatient(103)->getJson('/api/orders/33/not-home')->assertOk()->assertJsonPath('leave.allowed', false)->assertJsonPath('available', true);

        // Another patient's order, and anyone who is not a patient, get nothing.
        $this->asPatient(102)->getJson('/api/orders/31/not-home')->assertNotFound();
        $this->asDriver()->getJson('/api/orders/31/not-home')->assertNotFound();
        $this->asPatient(101)->getJson('/api/orders/999/not-home')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/orders/31/not-home')->assertUnauthorized();
    }

    public function test_the_pharmacy_decides_which_orders_may_be_left_unattended(): void
    {
        $this->onTheWay();
        $allowed = fn (int $order, int $patient): bool => $this->asPatient($patient)->getJson("/api/orders/$order/not-home")->json('leave.allowed');

        // Without the pharmacy's own word, its delivery option decides.
        $this->assertSame([true, false], [$allowed(31, 101), $allowed(33, 103)]);
        DB::table('orders')->where('id', 33)->update(['delivery_method_id' => 4]);
        $this->assertTrue($allowed(33, 103));
        DB::table('orders')->where('id', 33)->update(['delivery_method_id' => 2]);
        $this->assertFalse($allowed(33, 103));
        // Its yes or no on the order goes before the delivery option.
        NotHome::allow(33, '1');
        NotHome::allow(31, '0');
        $this->assertSame([false, true], [$allowed(31, 101), $allowed(33, 103)]);
        $this->leave(31, 101)->assertForbidden()->assertJsonPath('message', 'Your pharmacy asks that this order is handed to someone. Choose another day instead.');
        NotHome::allow(31, '');
        $this->assertTrue($allowed(31, 101));
        // An order handed over against ID is never left.
        DB::table('orders')->where('id', 33)->update(['id_check' => 1]);
        $this->assertFalse($allowed(33, 103));
        $this->leave(33, 103)->assertForbidden();
        $this->assertSame(0, DB::table('not_home_requests')->count());

        // The pharmacy sets it on the order forms.
        $this->as(40)->get('/orders/1/add')->assertOk()->assertSee('name="unattended"', false)->assertSee('May be left unattended')->assertSee('By delivery option');
        $this->as(40)->get('/orders/1/edit/33')->assertOk()->assertSee('<option value="1" selected>Yes, if the customer asks</option>', false);
        $this->as(40)->get('/orders/1/edit/31')->assertOk()->assertSee('<option value="" selected>By delivery option</option>', false);
    }

    public function test_leaving_the_package_takes_the_spot_and_a_signature_and_goes_to_the_driver_once_confirmed(): void
    {
        $this->onTheWay();
        // Until the patient confirms, the driver has nothing.
        $this->assertSame([null, null], [$this->onDriversRoute(31)->leave_spot, $this->onDriversRoute(31)->leave_signature]);

        // The exact spot and a drawn signature are both needed; a refused request leaves nothing behind.
        $this->leave(31, 101, ['spot' => 'Door'])->assertStatus(422)->assertJsonPath('errors', 'Spot');
        $this->leave(31, 101, ['signature' => ''])->assertStatus(422)->assertJsonPath('errors', 'Signature');
        $this->leave(31, 101, ['signature' => $this->signature(blank: true)])->assertStatus(422)->assertJsonPath('message', 'Sign for this delivery before you confirm.');
        $this->leave(31, 101, ['signature' => base64_encode('not a picture')])->assertStatus(422);
        $this->assertSame([0, 0, []], [DB::table('not_home_requests')->count(), DB::table('order_events')->count(), glob(public_path('images/signature/*')) ?: []]);

        $this->travelTo('2026-11-27 10:15:00');
        $this->leave(31, 101, ['spot' => "  Behind the blue planter \n on the back porch "])->assertCreated()->assertJsonPath('status', 'active')
            ->assertJsonPath('message', 'Confirmed. Your driver has your signed instructions.');

        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['leave', 'active', 'Behind the blue planter on the back porch', 'none', 101, 20], [$request->kind, $request->status, $request->spot, $request->copay_state, (int) $request->patient_id, (int) $request->driver_id]);
        $this->assertNotNull($request->sent_at);
        $this->assertSame(1, preg_match('#^/images/signature/[A-Za-z0-9]{40}\.png$#', $request->signature));
        $this->assertFileExists(public_path(ltrim($request->signature, '/')));
        $this->assertSame('image/png', mime_content_type(public_path(ltrim($request->signature, '/'))));

        // The driver's app has the signed instructions on the stop.
        $onRoute = $this->onDriversRoute(31);
        $this->assertSame(['Behind the blue planter on the back porch', $request->signature, '2026-11-27 10:15:00', 'none'], [$onRoute->leave_spot, $onRoute->leave_signature, $onRoute->leave_signed_at, $onRoute->leave_copay]);
        $this->assertNull($this->onDriversRoute(33)->leave_spot);
        // Dispatch and the super admin were alerted at once; the pharmacy has nothing to approve.
        $this->assertSame([[1, 5], []], [$this->alerted('not_home'), $this->alerted('not_home_approval')]);
        $this->assertStringContainsString('Order #31: leave the package at "Behind the blue planter on the back porch". The signed instructions are with the driver.', DB::table('notifications')->where('user_id', 1)->value('text'));
        // Who did what and when.
        $events = OrderTimeline::of(31);
        $this->assertSame(['leave_requested', 'instructions_sent'], $events->pluck('kind')->all());
        $this->assertSame(['Patient101 Test', 'customer', 101, $request->signature, '2026-11-27 10:15:00'], [$events[0]->actor_name, $events[0]->actor_role, (int) $events[0]->actor_id, $events[0]->file, (string) $events[0]->created_at]);
        $this->assertSame('Will not be home. Asked for the package to be left at: "Behind the blue planter on the back porch". Signed for this delivery in the app.', $events[0]->text);
        $this->assertSame(['The signed drop-off instructions were sent to the driver, Dee Driver.', 'QuikMedix', 'system'], [$events[1]->text, $events[1]->actor_name, $events[1]->actor_role]);
        // The app shows the patient what stands.
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('leave.request.status', 'active')->assertJsonPath('leave.request.spot', 'Behind the blue planter on the back porch');

        // A new spot takes the place of the old one: one instruction stands.
        $this->leave(31, 101, ['spot' => 'With the doorman, in the package room'])->assertCreated();
        $this->assertSame(['replaced', 'active'], DB::table('not_home_requests')->orderBy('id')->pluck('status')->all());
        $this->assertSame('With the doorman, in the package room', $this->onDriversRoute(31)->leave_spot);
    }

    public function test_a_copay_is_paid_in_the_app_or_the_pharmacy_approves_leaving_it_unpaid(): void
    {
        $this->onTheWay();

        // Neither paid nor approval asked: nothing is confirmed.
        $this->leave(32, 102)->assertStatus(422)->assertJsonPath('errors', 'Copay')->assertJsonPath('copay_due', true)
            ->assertJsonPath('message', 'This order has a co-pay of $12.50. Pay it in the app, or ask your pharmacy to approve leaving it unpaid.');
        $this->assertSame(0, DB::table('not_home_requests')->count());

        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated()->assertJsonPath('status', 'awaiting_approval')
            ->assertJsonPath('message', 'Your pharmacy has been asked to approve leaving the co-pay unpaid. The driver gets your instructions once it does.');
        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['awaiting_approval', 'approval_pending', '12.50', null], [$request->status, $request->copay_state, number_format((float) $request->copay_amount, 2), $request->sent_at]);
        // Confirmed, and still not with the driver: the approval is missing.
        $this->assertNull($this->onDriversRoute(32)->leave_spot);
        // Dispatch and the super admin know at once; the pharmacy that placed the order is asked, and no other pharmacy.
        $this->assertSame([[1, 5], [40]], [$this->alerted('not_home'), $this->alerted('not_home_approval')]);
        $this->assertStringContainsString('asks to have the package left with the co-pay of $12.50 unpaid. Approve or deny it on the order.', DB::table('notifications')->where('user_id', 40)->value('text'));
        $this->assertSame(['leave_requested', 'copay'], $this->timeline(32));
        $this->assertSame('Co-pay $12.50 is not paid. Asked the pharmacy to approve leaving the package with it unpaid.', OrderTimeline::of(32)[1]->text);

        // The pharmacy's order page asks for the answer; another pharmacy cannot give it.
        $page = $this->as(40)->get('/orders/1/show/32')->assertOk();
        $page->assertSeeInOrder(['id="not-home-approval"', 'The customer will not be home', 'Behind the blue planter on the back porch', '$12.50', 'src="'.$request->signature.'"', 'id="not-home-approve"', 'id="not-home-deny"'], false);
        $this->as(41)->post("/orders/1/show/32/not-home/{$request->id}", ['decision' => 'approve'])->assertForbidden();
        $this->as(40)->post("/orders/1/show/31/not-home/{$request->id}", ['decision' => 'approve'])->assertNotFound();
        $this->as(40)->post("/orders/1/show/32/not-home/{$request->id}", ['decision' => 'maybe'])->assertStatus(422);
        $this->assertSame('awaiting_approval', DB::table('not_home_requests')->value('status'));

        $this->travelTo('2026-11-27 10:40:00');
        DB::table('notifications')->delete();
        $this->as(40)->post("/orders/1/show/32/not-home/{$request->id}", ['decision' => 'approve', 'note' => 'Regular customer, bill next visit'])
            ->assertRedirect('/orders/1/show/32')->assertSessionHas('success', "Approved. The driver has the customer's instructions.");
        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['active', 'approved', 40, '2026-11-27 10:40:00', 'Regular customer, bill next visit'], [$request->status, $request->copay_state, (int) $request->decided_by, (string) $request->decided_at, $request->decision_note]);
        $onRoute = $this->onDriversRoute(32);
        $this->assertSame(['Behind the blue planter on the back porch', 'approved_unpaid'], [$onRoute->leave_spot, $onRoute->leave_copay]);
        $events = OrderTimeline::of(32);
        $this->assertSame(['leave_requested', 'copay', 'approved', 'instructions_sent'], $events->pluck('kind')->all());
        $this->assertSame(['Approved leaving the package with the co-pay of $12.50 unpaid. Note: Regular customer, bill next visit', 'Pat Pharmacist', 'pharmacy', '2026-11-27 10:40:00'],
            [$events[2]->text, $events[2]->actor_name, $events[2]->actor_role, (string) $events[2]->created_at]);
        $this->assertSame([1, 5], $this->alerted('not_home'));
        // Answered once.
        $this->as(1)->post("/orders/1/show/32/not-home/{$request->id}", ['decision' => 'deny'])->assertRedirect()->assertSessionHas('error', 'This request has already been answered.');
        $this->assertSame('active', DB::table('not_home_requests')->value('status'));
        $this->as(40)->get('/orders/1/show/32')->assertOk()->assertDontSee('id="not-home-approval"', false)->assertSee('left unpaid with the pharmacy&#039;s approval', false);

        // The driver's photo at the spot completes it; the co-pay is recorded as not paid, not as collected.
        $this->dropOffPhoto(32)->assertOk();
        $order = DB::table('orders')->where('id', 32)->first();
        $this->assertSame([4, 5, $request->signature, 'Patient'], [(int) $order->statuse_id, (int) $order->statuse_copay, $order->signature_photo, $order->signature_type]);
        $this->assertStringContainsString('The co-pay was left unpaid, as the pharmacy approved.', OrderTimeline::of(32)->last()->text);
    }

    public function test_a_denied_request_is_not_sent_and_paying_in_the_app_needs_no_approval(): void
    {
        $this->onTheWay();
        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated();
        $first = (int) DB::table('not_home_requests')->value('id');

        // A manager answers too. Denied: the driver never gets it, and the patient is told.
        $this->as(1)->post("/orders/1/show/32/not-home/$first", ['decision' => 'deny', 'note' => 'Balance already owed'])->assertRedirect()->assertSessionHas('success', 'Denied. The customer has been told.');
        $denied = DB::table('not_home_requests')->where('id', $first)->first();
        $this->assertSame(['denied', 'denied', 1, null], [$denied->status, $denied->copay_state, (int) $denied->decided_by, $denied->sent_at]);
        $this->assertNotNull($denied->closed_at);
        $this->assertNull($this->onDriversRoute(32)->leave_spot);
        $this->assertSame(['Denied leaving the package with the co-pay of $12.50 unpaid. Note: Balance already owed', 'super admin'], [OrderTimeline::of(32)->last()->text, OrderTimeline::of(32)->last()->actor_role]);
        $this->assertTrue(collect($this->texts)->contains(fn (array $text): bool => str_contains($text['body'], 'did not approve leaving order #32 with the co-pay of $12.50 unpaid. Pay it in the app and confirm the drop-off again, or pick another day.')));
        $this->asPatient(102)->getJson('/api/orders/32/not-home')->assertJsonPath('leave.request.status', 'denied')->assertJsonPath('leave.request.note', 'Balance already owed')->assertJsonPath('available', true);
        // The photo alone does not complete a delivery nobody signed for.
        $this->dropOffPhoto(32)->assertOk();
        $this->assertSame(3, (int) DB::table('orders')->where('id', 32)->value('statuse_id'));

        // Payment alone confirms nothing: no request stands, so the driver still has no instructions.
        DB::table('orders')->where('id', 32)->update(['statuse_copay' => 3, 'drop_off_photo' => null]);
        NotHome::copayPaid(32, User::find(102));
        $this->assertSame(['denied'], DB::table('not_home_requests')->pluck('status')->all());
        $this->assertNull($this->onDriversRoute(32)->leave_spot);
        $this->assertSame('Co-pay $12.50 paid by card in the app.', OrderTimeline::of(32)->last()->text);
        // Paid, the patient confirms again and it goes straight to the driver.
        $this->leave(32, 102)->assertCreated()->assertJsonPath('status', 'active');
        $this->assertSame(['paid', 'paid'], [$this->onDriversRoute(32)->leave_copay, DB::table('not_home_requests')->orderByDesc('id')->value('copay_state')]);
        $this->assertSame('Co-pay $12.50 is paid: paid by card.', OrderTimeline::of(32)->firstWhere('id', OrderTimeline::of(32)->where('kind', 'copay')->last()->id)->text);
    }

    public function test_paying_while_the_approval_is_awaited_sends_the_instructions_without_it(): void
    {
        $this->onTheWay();
        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated()->assertJsonPath('status', 'awaiting_approval');

        // The card payment went through in the app.
        DB::table('orders')->where('id', 32)->update(['statuse_copay' => 3]);
        NotHome::copayPaid(32, User::find(102));

        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['active', 'paid'], [$request->status, $request->copay_state]);
        $this->assertSame('paid', $this->onDriversRoute(32)->leave_copay);
        $this->assertSame(['leave_requested', 'copay', 'copay', 'approval_not_needed', 'instructions_sent'], $this->timeline(32));
        // The pharmacy no longer has anything to answer.
        $this->as(40)->get('/orders/1/show/32')->assertOk()->assertDontSee('id="not-home-approval"', false);
        $this->as(40)->post("/orders/1/show/32/not-home/{$request->id}", ['decision' => 'deny'])->assertSessionHas('error', 'This request has already been answered.');
        // The delivery leaves the co-pay as paid by card.
        $this->dropOffPhoto(32)->assertOk();
        $this->assertSame([4, 3], [(int) DB::table('orders')->where('id', 32)->value('statuse_id'), (int) DB::table('orders')->where('id', 32)->value('statuse_copay')]);
    }

    public function test_the_drivers_photo_at_the_spot_completes_the_delivery(): void
    {
        $this->onTheWay();
        $this->leave(31, 101)->assertCreated();
        $signature = DB::table('not_home_requests')->value('signature');

        // An order without instructions is not delivered by a photo alone: someone signs at the door.
        $this->dropOffPhoto(33)->assertOk();
        $this->assertSame(3, (int) DB::table('orders')->where('id', 33)->value('statuse_id'));

        $this->travelTo('2026-11-27 13:05:00');
        $this->dropOffPhoto(31)->assertOk();
        $order = DB::table('orders')->where('id', 31)->first();
        // Signed for by the patient in the app; photographed by the driver at the spot.
        $this->assertSame([4, $signature, 'Patient'], [(int) $order->statuse_id, $order->signature_photo, $order->signature_type]);
        $this->assertNotEmpty($order->finish);
        $this->assertNotEmpty($order->drop_off_photo);
        $this->assertSame(['done', '2026-11-27 13:05:00'], [DB::table('not_home_requests')->value('status'), (string) DB::table('not_home_requests')->value('closed_at')]);
        $last = OrderTimeline::of(31)->last();
        $this->assertSame(['delivery_photo', 'Left the package at "Behind the blue planter on the back porch" and photographed it there.', 'Dee Driver', 'driver', $order->drop_off_photo],
            [$last->kind, $last->text, $last->actor_name, $last->actor_role, $last->file]);
        // The stop is off the driver's route, as after any delivery.
        $this->assertSame(0, DB::table('routes_priority')->where('order_id', 31)->where('type', 'patient')->count());
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', false)->assertJsonPath('reason', 'This order is no longer on its way.');
    }

    public function test_a_driver_who_cannot_reach_the_spot_tells_dispatch(): void
    {
        $this->onTheWay();
        $this->leave(31, 101)->assertCreated();
        DB::table('notifications')->delete();

        // Only the driver who has the order, and only where there are instructions.
        $this->asDriver(21)->postJson('/api/orders/31/not-home/no-access', ['note' => 'x'])->assertNotFound();
        $this->asDriver()->postJson('/api/orders/33/not-home/no-access')->assertNotFound();
        $this->asPatient(101)->postJson('/api/orders/31/not-home/no-access')->assertForbidden();

        $this->asDriver()->postJson('/api/orders/31/not-home/no-access', ['note' => 'Gate to the back yard is locked'])->assertOk()
            ->assertJsonPath('message', 'Dispatch has been told. Keep the package and contact dispatch.')->assertJsonPath('dispatch_contact', '(929) 969-8910');
        $this->assertSame('no_access', DB::table('not_home_requests')->value('status'));
        $this->assertSame([1, 5], $this->alerted('not_home'));
        $this->assertStringContainsString('Order #31: Dee Driver cannot get to "Behind the blue planter on the back porch". Gate to the back yard is locked', DB::table('notifications')->where('user_id', 5)->value('text'));
        $last = OrderTimeline::of(31)->last();
        $this->assertSame(['no_access', 'Could not reach the drop-off spot "Behind the blue planter on the back porch". Dispatch was told. Note: Gate to the back yard is locked', 'driver'], [$last->kind, $last->text, $last->actor_role]);
        // The instruction no longer stands: the package is not left somewhere else on a photo alone.
        $this->assertNull($this->onDriversRoute(31)->leave_spot);
        $this->dropOffPhoto(31)->assertOk();
        $this->assertSame(3, (int) DB::table('orders')->where('id', 31)->value('statuse_id'));
    }

    public function test_rescheduling_moves_the_order_and_a_package_the_driver_carries_goes_back_to_the_hub(): void
    {
        $this->onTheWay();
        $this->leave(31, 101)->assertCreated();
        DB::table('notifications')->delete();
        $this->assertContains(['patient', 101, '31'], $this->stops());

        // Only a day that was offered.
        foreach (['2026-11-27', '2026-11-26', '2026-12-12', 'tomorrow', ''] as $bad) {
            $this->asPatient(101)->postJson('/api/orders/31/not-home/reschedule', ['date' => $bad])->assertStatus(422);
        }
        $this->assertSame(['2026-11-27', 1], [DB::table('orders')->where('id', 31)->value('delivery_date'), DB::table('not_home_requests')->count()]);

        $this->travelTo('2026-11-27 11:00:00');
        $this->asPatient(101)->postJson('/api/orders/31/not-home/reschedule', ['date' => '2026-12-01'])->assertOk()
            ->assertJson(['status' => 'returning', 'old_date' => '2026-11-27', 'new_date' => '2026-12-01', 'message' => 'Your delivery is now set for 12/01/2026.']);

        // Moved, off the delivery stops, and a stop at the hub for the package the driver has.
        $order = DB::table('orders')->where('id', 31)->first();
        $this->assertSame(['2026-12-01', 3, 20], [$order->delivery_date, (int) $order->statuse_id, (int) $order->driver_id]);
        $this->assertNotContains(['patient', 101, '31'], $this->stops());
        $this->assertSame(1, DB::table('routes_priority')->where('driver_id', 20)->where('order_id', 31)->where('type', 'office')->count());
        // The instruction to leave it was for the old day.
        $this->assertSame(['replaced', 'returning'], DB::table('not_home_requests')->orderBy('id')->pluck('status')->all());
        $this->assertNull(DB::table('not_home_requests')->where('kind', 'reschedule')->value('closed_at'));
        $this->assertSame([1, 5], $this->alerted('not_home'));
        $this->assertStringContainsString('Order #31 was moved from 11/27/2026 to 12/01/2026 by the customer. The driver has the package and brings it back to the hub.', DB::table('notifications')->where('user_id', 1)->value('text'));
        $this->assertTrue(collect($this->texts)->contains(fn (array $text): bool => str_contains($text['body'], 'Order #31: the customer moved the delivery to 12/01/2026. Do not deliver it. Bring it back to the hub.')));
        $events = OrderTimeline::of(31)->slice(2)->values();
        $this->assertSame(['rescheduled', 'off_route'], $events->pluck('kind')->all());
        $this->assertSame(['Will not be home. Moved the delivery from 11/27/2026 to 12/01/2026.', 'Patient101 Test', 'customer', '2026-11-27 11:00:00'], [$events[0]->text, $events[0]->actor_name, $events[0]->actor_role, (string) $events[0]->created_at]);
        $this->assertSame('Taken off the delivery stops of Dee Driver, who has the package: a return-to-hub stop stays on the route until the hub scans the package in.', $events[1]->text);
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('reschedule.current_date', '2026-12-01')->assertJsonPath('reschedule.request.status', 'returning');

        // The hub scans it back in: the return is over and the package waits for its new day.
        $this->travelTo('2026-11-27 16:20:00');
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => '31_1'])->assertSessionHas('success');
        $order = DB::table('orders')->where('id', 31)->first();
        $this->assertSame([7, null, '2026-12-01'], [(int) $order->statuse_id, $order->driver_id, $order->delivery_date]);
        $this->assertSame(0, DB::table('routes_priority')->where('order_id', 31)->count());
        $this->assertSame(['done', '2026-11-27 16:20:00'], [DB::table('not_home_requests')->where('kind', 'reschedule')->value('status'), (string) DB::table('not_home_requests')->where('kind', 'reschedule')->value('closed_at')]);
        $last = OrderTimeline::of(31)->last();
        $this->assertSame(['return_scan', 'Scanned back in at the hub. It waits there for its delivery on 12/01/2026.', 'Root', 'super admin', '2026-11-27 16:20:00'], [$last->kind, $last->text, $last->actor_name, $last->actor_role, (string) $last->created_at]);
        // A package that was never rescheduled is scanned in without a word on a timeline.
        $this->asDispatch()->post('/hub/checkout/20/scan', ['code' => '33_1'])->assertSessionHas('success');
        $this->assertSame([], $this->timeline(33));
    }

    public function test_rescheduling_an_order_the_driver_does_not_have_only_takes_it_off_the_stops(): void
    {
        $this->onTheWay();
        // Order 34 was not collected yet: its pickup stays on the route, its delivery does not.
        $this->assertSame([1, 20], [(int) DB::table('orders')->where('id', 34)->value('statuse_id'), (int) DB::table('orders')->where('id', 34)->value('driver_id')]);
        $this->asPatient(104)->postJson('/api/orders/34/not-home/reschedule', ['date' => '2026-11-30'])->assertOk()->assertJsonPath('status', 'done');

        $this->assertSame('2026-11-30', DB::table('orders')->where('id', 34)->value('delivery_date'));
        $this->assertSame(0, DB::table('routes_priority')->where('order_id', 34)->whereIn('type', ['patient', 'office'])->count());
        $this->assertNotNull(DB::table('not_home_requests')->value('closed_at'));
        $this->assertSame(['rescheduled', 'off_route'], $this->timeline(34));
        $this->assertSame('Taken off the stops of Dee Driver.', OrderTimeline::of(34)->last()->text);
        $this->assertTrue(collect($this->texts)->contains(fn (array $text): bool => str_contains($text['body'], 'Order #34: the customer moved the delivery to 11/30/2026. Do not deliver it. It is off your route.')));

        // An order waiting at the hub with no driver: the day changes and nothing else.
        $this->order(35, 104, ['statuse_id' => 7, 'delivery_method_id' => 1, 'delivery_date' => '2026-11-28']);
        $this->asPatient(104)->postJson('/api/orders/35/not-home/reschedule', ['date' => '2026-12-02'])->assertOk()->assertJsonPath('old_date', '2026-11-28');
        $this->assertSame(['2026-12-02', 7], [DB::table('orders')->where('id', 35)->value('delivery_date'), (int) DB::table('orders')->where('id', 35)->value('statuse_id')]);
        $this->assertSame(['rescheduled'], $this->timeline(35));
    }

    public function test_only_days_the_pharmacy_is_open_are_offered(): void
    {
        $this->onTheWay();
        // Open Monday to Friday; the schedule counts Monday as 0.
        $week = array_map(fn (): array => ['open' => '09:00', 'close' => '18:00'], range(0, 4));
        DB::table('pharmacys')->where('id', 1)->update(['schedule' => json_encode($week)]);

        $dates = $this->asPatient(101)->getJson('/api/orders/31/not-home')->json('reschedule.dates');
        // Today is Friday 11/27: the weekend days are not offered.
        $this->assertSame(['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'], $dates);
        $this->asPatient(101)->postJson('/api/orders/31/not-home/reschedule', ['date' => '2026-11-28'])->assertStatus(422)->assertJsonPath('dates.0', '2026-11-30');
    }

    public function test_once_the_driver_has_arrived_the_delivery_stays_as_it_is(): void
    {
        $this->onTheWay();
        // The patient opens the choices while the driver is still on the way.
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', true);
        // The driver taps Arrived at the door.
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 101, 'latitude' => 40.6520, 'longitude' => -73.9500])->assertOk()->assertJsonPath('arrived', true);
        $before = [DB::table('orders')->where('id', 31)->value('delivery_date'), $this->stops(), DB::table('notifications')->count()];

        // Checked again when the patient confirms: neither request is taken, and the app is told to offer dispatch.
        foreach ([$this->leave(31, 101), $this->asPatient(101)->postJson('/api/orders/31/not-home/reschedule', ['date' => '2026-12-01'])] as $answer) {
            $answer->assertStatus(409)->assertJson(['errors' => 'Arrived', 'driver_arrived' => true, 'dispatch_contact' => '(929) 969-8910',
                'message' => 'Your driver has already arrived, so this delivery stays as it is. Contact dispatch if you need help.']);
        }
        $this->assertSame($before, [DB::table('orders')->where('id', 31)->value('delivery_date'), $this->stops(), DB::table('notifications')->count()]);
        $this->assertSame([0, 0, []], [DB::table('not_home_requests')->count(), DB::table('order_events')->count(), glob(public_path('images/signature/*')) ?: []]);
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', false)->assertJsonPath('driver_arrived', true)
            ->assertJsonPath('reason', 'Your driver has already arrived, so this delivery stays as it is. Contact dispatch if you need help.');

        // Arriving at one patient's door does not close another patient's choices, and an arrival of another day does not count.
        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated();
        $this->travelTo('2026-11-28 09:00:00');
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', true);
    }

    public function test_an_order_that_is_over_takes_no_request(): void
    {
        $this->onTheWay();
        foreach ([4, 5, 8, 9, 10] as $status) {
            DB::table('orders')->where('id', 31)->update(['statuse_id' => $status]);
            $this->leave(31, 101)->assertStatus(409)->assertJsonPath('errors', 'Closed');
            $this->asPatient(101)->postJson('/api/orders/31/not-home/reschedule', ['date' => '2026-12-01'])->assertStatus(409);
            $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', false)->assertJsonPath('reschedule.dates', []);
        }
        $this->assertSame(0, DB::table('not_home_requests')->count());
    }

    public function test_the_pharmacy_dispatch_and_the_super_admin_read_the_same_timeline_on_the_order(): void
    {
        $this->onTheWay();
        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated();
        $request = (int) DB::table('not_home_requests')->value('id');
        $this->as(40)->post("/orders/1/show/32/not-home/$request", ['decision' => 'approve'])->assertRedirect();
        $this->dropOffPhoto(32)->assertOk();

        $rows = [];
        foreach ([40 => 'the pharmacy', 5 => 'dispatch', 1 => 'the super admin'] as $viewer => $who) {
            $page = $this->as($viewer)->get('/orders/1/show/32')->assertOk();
            $page->assertSeeInOrder(['id="not-home-requests"', 'Done', 'leave the package at <b>Behind the blue planter on the back porch</b>', 'co-pay $12.50', 'left unpaid with the pharmacy&#039;s approval'], false);
            $page->assertSeeInOrder(['id="order-timeline"', 'Patient102 Test', '(customer)', 'Will not be home. Asked for the package to be left at:', 'Signature</a>', 'Co-pay $12.50 is not paid.',
                'Pat Pharmacist', '(pharmacy)', 'Approved leaving the package with the co-pay of $12.50 unpaid.', 'The signed drop-off instructions were sent to the driver, Dee Driver.',
                'Dee Driver', '(driver)', 'and photographed it there. The co-pay was left unpaid, as the pharmacy approved.', 'Photo</a>'], false);
            preg_match('#<table class="table table-striped" id="order-timeline">.*?</table>#s', (string) $page->getContent(), $table);
            $rows[$who] = $table[0];
        }
        // The same rows, whoever reads them.
        $this->assertSame($rows['the pharmacy'], $rows['dispatch']);
        $this->assertSame($rows['the pharmacy'], $rows['the super admin']);
        // An order nobody asked anything about shows neither block.
        $this->as(40)->get('/orders/1/show/33')->assertOk()->assertDontSee('id="order-timeline"', false)->assertDontSee('id="not-home-requests"', false);
        // Dispatch reads the approval that is waited for, and does not answer for the pharmacy.
        $this->leave(31, 101)->assertCreated();
        DB::table('orders')->where('id', 34)->update(['copay' => 5, 'statuse_copay' => 2]);
        $this->leave(34, 104, ['copay' => 'approval'])->assertCreated();
        $this->as(5)->get('/orders/1/show/34')->assertOk()->assertSee('id="not-home-approval"', false)->assertSee('The pharmacy that placed the order has been asked to approve or deny it.')->assertDontSee('id="not-home-approve"', false);
        $this->as(5)->post('/orders/1/show/34/not-home/'.DB::table('not_home_requests')->where('order_id', 34)->value('id'), ['decision' => 'approve'])->assertForbidden();
    }

    public function test_before_the_migration_has_run_nothing_of_it_is_there_and_deliveries_go_on(): void
    {
        $this->onTheWay();
        Schema::dropIfExists('not_home_requests');
        Schema::dropIfExists('order_events');
        Schema::table('orders', fn ($table) => $table->dropColumn('unattended'));
        $this->app->forgetInstance(NotHome::class.'.ready');
        $this->app->forgetInstance(OrderTimeline::class.'.ready');

        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertNotFound();
        $this->leave(31, 101)->assertNotFound();
        $this->assertNull($this->onDriversRoute(31)->leave_spot);
        $this->as(40)->get('/orders/1/show/31')->assertOk()->assertDontSee('not-home', false);
        $this->as(40)->get('/orders/1/add')->assertOk()->assertDontSee('name="unattended"', false);
        // The driver delivers as before: signature at the door, then the photo.
        $this->asDriver()->post('/api/orders/signature', ['order_id' => '31_1', 'signature_type' => 'patient', 'image' => UploadedFile::fake()->image('signature.png', 20, 20)], ['Accept' => 'application/json'])->assertOk();
        $this->dropOffPhoto(31)->assertOk();
        $this->assertSame(4, (int) DB::table('orders')->where('id', 31)->value('statuse_id'));
    }
}
