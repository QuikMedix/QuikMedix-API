<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\NotHome;
use App\Models\User;
use App\Support\OrderTimeline;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/**
 * "Manage your delivery" in the patient app.
 *
 * I won't be home: only for an order the pharmacy lets be left unattended. The patient names the
 * exact spot, confirms who they are with a code texted to their phone, lets the camera take
 * their picture while they sign, and ticks that they understand; a co-pay is paid in the app or
 * the pharmacy is asked to leave it unpaid. Every request waits for the pharmacy's approval,
 * and only an approved one reaches the driver, whose photo at the spot completes the delivery.
 * The patient can withdraw it until the driver arrives. A note for the driver authorizes
 * nothing. Reschedule: the order moves to the day picked and comes off the driver's stops; a
 * package the driver carries goes back to the hub. Nothing is taken once the driver has tapped
 * Arrived. Dispatch, the super admin and the pharmacy are alerted, and every step is on the
 * order's timeline.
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
        // The pictures taken while signing go to a private disk of the test's own.
        Storage::fake('local');
        $this->texts = [];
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

    /** What the camera took while the patient signed, as the app sends it: a JPEG as base64 text. Blank is a covered lens. */
    private function photo(bool $blank = false, int $width = 480, int $height = 640): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 20, 20));
        if (! $blank) {
            imagefilledellipse($image, intdiv($width, 2), intdiv($height, 3), intdiv($width, 2), intdiv($height, 3), imagecolorallocate($image, 205, 170, 140));
            imagefilledrectangle($image, intdiv($width, 4), intdiv($height * 2, 3), intdiv($width * 3, 4), $height, imagecolorallocate($image, 60, 90, 160));
        }
        ob_start();
        imagejpeg($image, null, 85);

        return base64_encode((string) ob_get_clean());
    }

    /** Has a code texted for the order and gives the six digits as the patient reads them on the phone. */
    private function textedCode(int $order, int $patient): string
    {
        $this->asPatient($patient)->postJson("/api/orders/$order/not-home/code")->assertOk();
        preg_match('/QuikMedix: (\d{6}) is your code/', (string) collect($this->texts)->last()['body'], $found);

        return $found[1];
    }

    /** The patient has the code texted and types it in. */
    private function confirmIdentity(int $order, int $patient): void
    {
        $this->asPatient($patient)->postJson("/api/orders/$order/not-home/verify", ['code' => $this->textedCode($order, $patient)])->assertOk()->assertJsonPath('verified', true);
    }

    /**
     * The patient sends the request: the spot, the signature, the picture taken meanwhile and
     * "I understand", after confirming who they are unless the test leaves that out.
     */
    private function leave(int $order, int $patient, array $more = [], bool $identity = true): TestResponse
    {
        if ($identity) {
            $this->confirmIdentity($order, $patient);
        }

        return $this->asPatient($patient)->postJson("/api/orders/$order/not-home/leave", $more + ['spot' => 'Behind the blue planter on the back porch', 'signature' => $this->signature(),
            'photo' => $this->photo(), 'photo_consent' => 1, 'understood' => 1]);
    }

    /** The pharmacy answers the request that waits on the order. */
    private function answer(int $order, string $decision = 'approve', array $more = [], int $by = 40): TestResponse
    {
        return $this->as($by)->post("/orders/1/show/$order/not-home/".DB::table('not_home_requests')->where('order_id', $order)->where('status', 'awaiting_approval')->value('id'), $more + ['decision' => $decision]);
    }

    /** A request the pharmacy approved: the driver has the instructions. */
    private function approvedLeave(int $order, int $patient, array $more = []): void
    {
        $this->leave($order, $patient, $more)->assertCreated();
        $this->answer($order)->assertRedirect();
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
        // Nothing was asked: the two buttons show, and no card.
        $this->assertSame([true, null, null, null], [$options['leave']['allowed'], $options['leave']['request'], $options['reschedule']['request'], $options['card']]);
        $this->assertSame(['amount' => 0, 'due' => false, 'can_pay_now' => false], $options['leave']['copay']);
        // What a request takes, who answers it, and where the code goes: the number is not spelled out.
        $this->assertSame(['text_code' => true, 'photo' => true, 'pharmacy_approval' => true], $options['leave']['needs']);
        $this->assertSame(['phone' => 'ending in 0101', 'verified' => false], $options['leave']['identity']);
        $this->assertSame(['name' => 'Corner Pharmacy', 'phone' => '7181111111'], $options['pharmacy']);
        // The next two weeks, without today's date, which is the day it is set for.
        $this->assertSame('2026-11-27', $options['reschedule']['current_date']);
        $this->assertSame(['2026-11-28', '2026-12-11', 14], [$options['reschedule']['dates'][0], end($options['reschedule']['dates']), count($options['reschedule']['dates'])]);
        // Reading changes nothing and texts nobody.
        $this->assertSame([0, 0, 0, []], [DB::table('not_home_requests')->count(), DB::table('order_events')->count(), DB::table('not_home_codes')->count(), $this->texts]);

        $withCopay = $this->asPatient(102)->getJson('/api/orders/32/not-home')->assertOk()->json('leave');
        $this->assertSame([true, ['amount' => 12.5, 'due' => true, 'can_pay_now' => true]], [$withCopay['allowed'], $withCopay['copay']]);
        // An order the pharmacy wants handed to someone offers the other day only.
        $this->asPatient(103)->getJson('/api/orders/33/not-home')->assertOk()->assertJsonPath('leave.allowed', false)->assertJsonPath('available', true);

        // Another patient's order, and anyone who is not a patient, get nothing.
        $this->asPatient(102)->getJson('/api/orders/31/not-home')->assertNotFound();
        $this->asDriver()->getJson('/api/orders/31/not-home')->assertNotFound();
        $this->asPatient(101)->getJson('/api/orders/999/not-home')->assertNotFound();
        foreach (['code', 'verify', 'leave', 'withdraw', 'by-phone', 'reschedule'] as $action) {
            $this->asPatient(102)->postJson("/api/orders/31/not-home/$action", ['code' => '123456', 'date' => '2026-12-01'])->assertNotFound();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/orders/31/not-home')->assertUnauthorized();
        $this->assertSame([0, 0, []], [DB::table('not_home_requests')->count(), DB::table('not_home_codes')->count(), $this->texts]);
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
        // Where it may not be left, no code is texted, no request is taken and the pharmacy is not asked for a call about it.
        $refused = 'Your pharmacy asks that this order is handed to someone. Choose another day instead.';
        $this->asPatient(101)->postJson('/api/orders/31/not-home/code')->assertForbidden()->assertJsonPath('message', $refused);
        $this->leave(31, 101, identity: false)->assertForbidden()->assertJsonPath('message', $refused);
        $this->asPatient(101)->postJson('/api/orders/31/not-home/by-phone')->assertForbidden();
        NotHome::allow(31, '');
        $this->assertTrue($allowed(31, 101));
        // An order handed over against ID is never left.
        DB::table('orders')->where('id', 33)->update(['id_check' => 1]);
        $this->assertFalse($allowed(33, 103));
        $this->leave(33, 103, identity: false)->assertForbidden();
        $this->assertSame([0, 0, 0, []], [DB::table('not_home_requests')->count(), DB::table('not_home_codes')->count(), DB::table('order_events')->count(), $this->texts]);

        // The pharmacy sets it on the order forms.
        $this->as(40)->get('/orders/1/add')->assertOk()->assertSee('name="unattended"', false)->assertSee('May be left unattended')->assertSee('By delivery option');
        $this->as(40)->get('/orders/1/edit/33')->assertOk()->assertSee('<option value="1" selected>Yes, if the customer asks</option>', false);
        $this->as(40)->get('/orders/1/edit/31')->assertOk()->assertSee('<option value="" selected>By delivery option</option>', false);
    }

    public function test_a_request_takes_every_check_and_waits_for_the_pharmacy_before_the_driver_has_anything(): void
    {
        $this->onTheWay();
        $this->assertSame([null, null], [$this->onDriversRoute(31)->leave_spot, $this->onDriversRoute(31)->leave_signature]);
        $this->travelTo('2026-11-27 10:00:00');
        $this->confirmIdentity(31, 101);
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('leave.identity.verified', true);

        // The exact spot, a drawn signature and "I understand" are each needed; a refused request leaves nothing behind.
        $this->leave(31, 101, ['spot' => 'Door'], identity: false)->assertStatus(422)->assertJsonPath('errors', 'Spot');
        $this->leave(31, 101, ['signature' => ''], identity: false)->assertStatus(422)->assertJsonPath('errors', 'Signature');
        $this->leave(31, 101, ['signature' => $this->signature(blank: true)], identity: false)->assertStatus(422)->assertJsonPath('message', 'Sign for this delivery before you confirm.');
        $this->leave(31, 101, ['signature' => base64_encode('not a picture')], identity: false)->assertStatus(422);
        foreach ([['understood' => 0], ['understood' => '']] as $unticked) {
            $this->leave(31, 101, $unticked, identity: false)->assertStatus(422)->assertJson(['errors' => 'Confirm', 'message' => 'Tick "I understand and confirm this request" to send it.']);
        }
        $this->assertSame([0, 0, [], []], [DB::table('not_home_requests')->count(), DB::table('order_events')->count(), glob(public_path('images/signature/*')) ?: [], Storage::disk('local')->allFiles()]);

        $this->travelTo('2026-11-27 10:15:00');
        $this->leave(31, 101, ['spot' => "  Behind the blue planter \n on the back porch "], identity: false)->assertCreated()->assertJsonPath('status', 'awaiting_approval')
            ->assertJsonPath('message', 'Sent. Your pharmacy has been asked to approve leaving your medication unattended. Your driver gets your instructions only once it does.');

        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['leave', 'awaiting_approval', 'Behind the blue planter on the back porch', 'none', 101, '0101', null], [$request->kind, $request->status, $request->spot, $request->copay_state, (int) $request->patient_id, $request->verified_phone, $request->sent_at]);
        $this->assertNotNull($request->verified_at);
        $this->assertSame(1, preg_match('#^/images/signature/[A-Za-z0-9]{40}\.png$#', $request->signature));
        $this->assertSame('image/png', mime_content_type(public_path(ltrim($request->signature, '/'))));

        // Sent, signed, checked, and still not with the driver: the pharmacy has not answered.
        $onRoute = $this->onDriversRoute(31);
        $this->assertSame([null, null, null, null], [$onRoute->leave_spot, $onRoute->leave_signature, $onRoute->leave_signed_at, $onRoute->leave_copay]);
        // The driver's photo does not complete a delivery on a request nobody approved.
        $this->dropOffPhoto(31)->assertOk();
        $this->assertSame(3, (int) DB::table('orders')->where('id', 31)->value('statuse_id'));
        DB::table('orders')->where('id', 31)->update(['drop_off_photo' => null]);
        // Dispatch and the super admin know at once; the pharmacy that placed the order is asked, and no other pharmacy.
        $this->assertSame([[1, 5], [40]], [$this->alerted('not_home'), $this->alerted('not_home_approval')]);
        $this->assertStringContainsString('Order #31: the customer asks to have it left unattended at "Behind the blue planter on the back porch". Waiting for the pharmacy\'s approval.', DB::table('notifications')->where('user_id', 1)->value('text'));
        $this->assertStringContainsString('asks to have the medication left unattended at "Behind the blue planter on the back porch". Approve or decline it on the order.', DB::table('notifications')->where('user_id', 40)->value('text'));
        // Who did what and when.
        $events = OrderTimeline::of(31);
        $this->assertSame(['leave_requested', 'identity', 'photo'], $events->pluck('kind')->all());
        $this->assertSame(['Patient101 Test', 'customer', 101, $request->signature, '2026-11-27 10:15:00'], [$events[0]->actor_name, $events[0]->actor_role, (int) $events[0]->actor_id, $events[0]->file, (string) $events[0]->created_at]);
        $this->assertSame('Will not be home. Asked for the medication to be left unattended at: "Behind the blue planter on the back porch", and confirmed understanding that it needs the pharmacy\'s approval. Signed in the app.', $events[0]->text);
        $this->assertSame(['Identity confirmed with a code texted to the number ending in 0101.', null], [$events[1]->text, $events[1]->file]);
        // The picture is spoken of on the timeline and not linked from it.
        $this->assertSame(["Agreed to photo verification: the app's camera took a picture while they signed. The pharmacy sees it with the request.", null], [$events[2]->text, $events[2]->file]);

        // The pharmacy approves: now the driver's app has the signed instructions on the stop.
        $this->travelTo('2026-11-27 10:40:00');
        DB::table('notifications')->delete();
        $this->answer(31, 'approve', ['note' => 'Known customer'])->assertRedirect('/orders/1/show/31')->assertSessionHas('success', "Approved. The driver has the customer's instructions.");
        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['active', 'none', 40, '2026-11-27 10:40:00', 'Known customer', '2026-11-27 10:40:00'], [$request->status, $request->copay_state, (int) $request->decided_by, (string) $request->decided_at, $request->decision_note, (string) $request->sent_at]);
        $onRoute = $this->onDriversRoute(31);
        $this->assertSame(['Behind the blue planter on the back porch', $request->signature, '2026-11-27 10:15:00', 'none'], [$onRoute->leave_spot, $onRoute->leave_signature, $onRoute->leave_signed_at, $onRoute->leave_copay]);
        $this->assertNull($this->onDriversRoute(33)->leave_spot);
        $events = OrderTimeline::of(31)->slice(3)->values();
        $this->assertSame(['approved', 'instructions_sent'], $events->pluck('kind')->all());
        $this->assertSame(['Approved leaving the medication unattended at "Behind the blue planter on the back porch". Note: Known customer', 'Pat Pharmacist', 'pharmacy'], [$events[0]->text, $events[0]->actor_name, $events[0]->actor_role]);
        $this->assertSame(['The signed drop-off instructions were sent to the driver, Dee Driver.', 'QuikMedix', 'system'], [$events[1]->text, $events[1]->actor_name, $events[1]->actor_role]);
        $this->assertSame([1, 5], $this->alerted('not_home'));
        $this->assertTrue(collect($this->texts)->contains(fn (array $text): bool => str_contains($text['body'], 'Your pharmacy approved leaving order #31 unattended. Your driver has your instructions.')));
        // Answered once.
        $this->as(1)->post("/orders/1/show/31/not-home/{$request->id}", ['decision' => 'deny'])->assertRedirect()->assertSessionHas('error', 'This request has already been answered.');
        $this->assertSame('active', DB::table('not_home_requests')->value('status'));

        // A new request needs its own code, and takes the place of the old one only once it is sent.
        $this->leave(31, 101, ['spot' => 'With the doorman, in the package room'], identity: false)->assertStatus(422)
            ->assertJson(['errors' => 'Identity', 'message' => 'Confirm who you are with the code we text you before you send this request.']);
        $this->assertSame('Behind the blue planter on the back porch', $this->onDriversRoute(31)->leave_spot);
        $this->leave(31, 101, ['spot' => 'With the doorman, in the package room'])->assertCreated();
        $this->assertSame(['replaced', 'awaiting_approval'], DB::table('not_home_requests')->orderBy('id')->pluck('status')->all());
        // The approval was for the other spot: the driver has nothing until the new one is approved.
        $this->assertNull($this->onDriversRoute(31)->leave_spot);
    }

    public function test_who_is_asking_is_confirmed_with_a_code_texted_to_the_phone_on_the_account(): void
    {
        $this->onTheWay();
        $this->travelTo('2026-11-27 10:00:00');

        $this->asPatient(101)->postJson('/api/orders/31/not-home/code')->assertOk()->assertJson(['message' => 'We texted a code to your number ending in 0101.', 'phone' => 'ending in 0101', 'expires_in' => 600]);
        $text = collect($this->texts)->sole();
        $this->assertSame('+15550100101', $text['to']);
        $this->assertSame(1, preg_match('/^QuikMedix: (\d{6}) is your code to confirm a delivery request for order #31\. It expires in 10 minutes\. If you did not ask for it, ignore this text\.$/', $text['body'], $found));
        $code = $found[1];
        // The code itself is not kept, and no answer carries it.
        $kept = DB::table('not_home_codes')->sole();
        $this->assertSame([31, 101, '0101', 64, 0, null], [(int) $kept->order_id, (int) $kept->patient_id, $kept->phone, strlen($kept->code_hash), (int) $kept->attempts, $kept->verified_at]);
        $this->assertStringNotContainsString($code, json_encode($kept));

        // Without it nothing is sent, and a wrong code counts.
        $this->leave(31, 101, identity: false)->assertStatus(422)->assertJsonPath('errors', 'Identity');
        $wrong = $code === '111111' ? '222222' : '111111';
        $this->asPatient(101)->postJson('/api/orders/31/not-home/verify', ['code' => $wrong])->assertStatus(422)->assertJson(['verified' => false, 'message' => 'That code is not right. You have 4 tries left.']);
        $this->asPatient(101)->postJson('/api/orders/31/not-home/verify', ['code' => ''])->assertStatus(422)->assertJsonPath('message', 'That code is not right. You have 3 tries left.');
        // The code of one order confirms nothing for another, nor one patient's for another's.
        $this->asPatient(102)->postJson('/api/orders/32/not-home/verify', ['code' => $code])->assertStatus(422)->assertJsonPath('message', 'That code has expired. Ask for a new one.');
        $this->leave(31, 101, identity: false)->assertStatus(422)->assertJsonPath('errors', 'Identity');
        // Typed as the text shows it, spaces and all.
        $this->asPatient(101)->postJson('/api/orders/31/not-home/verify', ['code' => ' '.substr($code, 0, 3).' '.substr($code, 3)])->assertOk()->assertJson(['verified' => true, 'message' => 'Your identity is confirmed.']);
        // Confirmed for this order, it sends nothing for another order of the same patient.
        $this->order(36, 101, ['delivery_time_id' => 2, 'delivery_method_id' => 3, 'delivery_date' => '2026-11-27', 'copay' => 0, 'statuse_copay' => 1]);
        $this->leave(36, 101, identity: false)->assertStatus(422)->assertJsonPath('errors', 'Identity');
        $this->asPatient(101)->getJson('/api/orders/36/not-home')->assertJsonPath('leave.identity.verified', false);
        // It stands for half an hour, and for one request.
        $this->travelTo('2026-11-27 10:31:00');
        $this->leave(31, 101, identity: false)->assertStatus(422)->assertJsonPath('errors', 'Identity');
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('leave.identity.verified', false);

        // Five wrong tries and the code is void, even when the right one follows.
        $code = $this->textedCode(31, 101);
        $wrong = $code === '111111' ? '222222' : '111111';
        foreach ([4, 3, 2, 1] as $left) {
            $this->asPatient(101)->postJson('/api/orders/31/not-home/verify', ['code' => $wrong])->assertStatus(422)->assertJsonPath('message', 'That code is not right. You have '.$left.($left === 1 ? ' try' : ' tries').' left.');
        }
        $this->asPatient(101)->postJson('/api/orders/31/not-home/verify', ['code' => $wrong])->assertStatus(422)->assertJsonPath('message', 'That code is not right. Ask for a new code.');
        $this->asPatient(101)->postJson('/api/orders/31/not-home/verify', ['code' => $code])->assertStatus(422)->assertJsonPath('message', 'Too many wrong tries. Ask for a new code.');
        // A code is good for ten minutes.
        $code = $this->textedCode(31, 101);
        $this->travelTo('2026-11-27 10:42:00');
        $this->asPatient(101)->postJson('/api/orders/31/not-home/verify', ['code' => $code])->assertStatus(422)->assertJsonPath('message', 'That code has expired. Ask for a new one.');

        // Three codes for an order in a quarter of an hour, and no more.
        $this->asPatient(101)->postJson('/api/orders/31/not-home/code')->assertOk();
        $texts = count($this->texts);
        $this->asPatient(101)->postJson('/api/orders/31/not-home/code')->assertStatus(429)->assertJsonPath('message', 'Too many codes were asked for. Wait a few minutes and try again.');
        $this->assertCount($texts, $this->texts);
        $this->travelTo('2026-11-27 11:00:00');
        $this->confirmIdentity(31, 101);
        $this->leave(31, 101, identity: false)->assertCreated();
        $this->assertNotNull(DB::table('not_home_codes')->orderByDesc('id')->value('used_at'));
    }

    public function test_a_patient_who_cannot_be_texted_is_sent_to_the_pharmacy(): void
    {
        $this->onTheWay();
        // No mobile number on the account.
        DB::table('users')->where('id', 101)->update(['phone' => '']);
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('leave.identity.phone', null);
        $this->asPatient(101)->postJson('/api/orders/31/not-home/code')->assertStatus(422)->assertJson(['errors' => 'Phone', 'pharmacy' => ['name' => 'Corner Pharmacy', 'phone' => '7181111111'],
            'message' => 'A code cannot be texted to you: there is no mobile number on your account. Call your pharmacy to ask for this by phone.']);
        // The text service refuses the message: no code stands that nobody received.
        $this->fakeSms(['code' => 21211, 'message' => 'Invalid To number']);
        $this->asPatient(102)->postJson('/api/orders/32/not-home/code')->assertStatus(503)->assertJson(['errors' => 'Sms', 'message' => 'The code could not be texted right now. Try again, or call your pharmacy.', 'pharmacy' => ['phone' => '7181111111']]);
        $this->assertSame(0, DB::table('not_home_codes')->count());
        // No text service set up at all.
        config(['app.twilio_sid' => null]);
        $this->asPatient(102)->postJson('/api/orders/32/not-home/code')->assertStatus(422)->assertJsonPath('message', 'A code cannot be texted to you right now. Call your pharmacy to ask for this by phone.');
    }

    public function test_the_picture_taken_while_signing_is_needed_kept_private_and_shown_to_the_pharmacy_alone(): void
    {
        $this->onTheWay();
        $this->confirmIdentity(31, 101);

        // Refused, the request is not made in the app: the patient is sent to the pharmacy.
        foreach ([['photo_consent' => 0], ['photo_consent' => 0, 'photo' => '']] as $refused) {
            $this->leave(31, 101, $refused, identity: false)->assertStatus(422)->assertJson(['errors' => 'Photo', 'pharmacy' => ['name' => 'Corner Pharmacy', 'phone' => '7181111111'],
                'message' => 'This request needs photo verification. Without it, call your pharmacy to ask for approval by phone.']);
        }
        // Agreed, and nothing usable taken: a covered lens, a scrap, something that is no picture.
        foreach ([$this->photo(blank: true), $this->photo(width: 120, height: 90), base64_encode('not a picture'), ''] as $unusable) {
            $this->leave(31, 101, ['photo' => $unusable], identity: false)->assertStatus(422)->assertJson(['errors' => 'Photo', 'message' => 'The picture taken while you signed could not be used. Uncover the camera and sign again.']);
        }
        $this->assertSame([0, [], []], [DB::table('not_home_requests')->count(), Storage::disk('local')->allFiles(), glob(public_path('images/signature/*')) ?: []]);

        // A large one is kept smaller, as a JPEG, on the private disk and nowhere under the public folder.
        $this->leave(31, 101, ['photo' => $this->photo(width: 1800, height: 2400)], identity: false)->assertCreated();
        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(1, preg_match('#^not-home/photos/[A-Za-z0-9]{40}\.jpg$#', $request->photo));
        $this->assertSame([$request->photo], Storage::disk('local')->allFiles());
        [$width, $height, $type] = getimagesizefromstring(Storage::disk('local')->get($request->photo));
        $this->assertSame([960, 1280, IMAGETYPE_JPEG], [$width, $height, $type]);
        $this->assertSame([], glob(public_path('images/*/*.jpg')) ?: []);
        // Neither the patient's app nor the driver's is given it.
        $this->assertStringNotContainsString('not-home/photos', (string) $this->asPatient(101)->getJson('/api/orders/31/not-home')->getContent());

        // The pharmacy that is asked sees it beside the signature, with what was checked.
        $address = "/orders/1/show/31/not-home/{$request->id}/photo";
        $this->as(40)->get('/orders/1/show/31')->assertOk()->assertSeeInOrder(['id="not-home-approval"', 'asks to have this order left unattended', 'Behind the blue planter on the back porch', 'Nothing has been given to the driver.',
            'id="not-home-checks"', 'confirmed with a code texted to the number ending in <b>0101</b>', 'Co-pay: none on this order.', 'I understand and confirm this request',
            'src="'.$request->signature.'"', 'id="not-home-photo" src="http://localhost'.$address.'"', 'Check that it is your customer.', 'A note for the driver is never permission to leave an order.',
            'id="not-home-approve">Approve unattended delivery</button>', 'id="not-home-deny">Decline</button>'], false);
        $shown = $this->as(40)->get($address)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $shown->headers->get('Cache-Control'));
        $this->assertSame(Storage::disk('local')->get($request->photo), $shown->getContent());
        $this->as(1)->get($address)->assertOk();
        // Dispatch reads the request without the picture; another pharmacy, the driver and the patient get nothing.
        $this->as(5)->get('/orders/1/show/31')->assertOk()->assertSee('id="not-home-approval"', false)->assertDontSee('id="not-home-photo"', false)->assertDontSee('id="not-home-approve"', false)
            ->assertSee('The pharmacy that placed the order has been asked to approve or decline it.');
        foreach ([5, 41, 20, 101] as $other) {
            $this->as($other)->get($address)->assertForbidden();
        }
        $this->as(40)->get("/orders/1/show/32/not-home/{$request->id}/photo")->assertNotFound();
        $this->as(40)->get('/orders/1/show/31/not-home/999/photo')->assertNotFound();
        // Only the pharmacy that placed the order answers, or a manager.
        $this->as(41)->post("/orders/1/show/31/not-home/{$request->id}", ['decision' => 'approve'])->assertForbidden();
        $this->as(5)->post("/orders/1/show/31/not-home/{$request->id}", ['decision' => 'approve'])->assertForbidden();
        $this->as(40)->post("/orders/1/show/32/not-home/{$request->id}", ['decision' => 'approve'])->assertNotFound();
        $this->as(40)->post("/orders/1/show/31/not-home/{$request->id}", ['decision' => 'maybe'])->assertStatus(422);
        $this->assertSame('awaiting_approval', DB::table('not_home_requests')->value('status'));
    }

    public function test_a_copay_is_paid_in_the_app_or_the_pharmacy_is_asked_to_leave_it_unpaid_and_paying_approves_nothing(): void
    {
        $this->onTheWay();

        // Neither paid nor asked: nothing is sent.
        $this->leave(32, 102)->assertStatus(422)->assertJsonPath('errors', 'Copay')->assertJsonPath('copay_due', true)
            ->assertJsonPath('message', 'This order has a co-pay of $12.50. Pay it in the app, or ask your pharmacy to approve leaving it unpaid.');
        $this->assertSame([0, []], [DB::table('not_home_requests')->count(), Storage::disk('local')->allFiles()]);

        $this->leave(32, 102, ['copay' => 'approval'], identity: false)->assertCreated()->assertJsonPath('status', 'awaiting_approval');
        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['awaiting_approval', 'approval_pending', '12.50'], [$request->status, $request->copay_state, number_format((float) $request->copay_amount, 2)]);
        $this->assertStringContainsString('The co-pay of $12.50 is unpaid and they ask to leave it so. Approve or decline it on the order.', DB::table('notifications')->where('user_id', 40)->value('text'));
        $this->assertSame('Co-pay $12.50 is not paid. Asked the pharmacy to approve leaving it unpaid too.', OrderTimeline::of(32)->firstWhere('kind', 'copay')->text);
        $this->as(40)->get('/orders/1/show/32')->assertOk()->assertSeeInOrder(['id="not-home-checks"', '<b>$12.50 is unpaid</b>, and the customer asks to leave it unpaid.', 'id="not-home-approve">Approve unattended delivery, co-pay unpaid</button>'], false);

        $this->answer(32, 'approve', ['note' => 'Bill next visit'])->assertSessionHas('success');
        $this->assertSame(['active', 'approved'], [DB::table('not_home_requests')->value('status'), DB::table('not_home_requests')->value('copay_state')]);
        $onRoute = $this->onDriversRoute(32);
        $this->assertSame(['Behind the blue planter on the back porch', 'approved_unpaid'], [$onRoute->leave_spot, $onRoute->leave_copay]);
        $this->assertSame('Approved leaving the medication unattended at "Behind the blue planter on the back porch", with the co-pay of $12.50 unpaid. Note: Bill next visit', OrderTimeline::of(32)->firstWhere('kind', 'approved')->text);
        $this->as(40)->get('/orders/1/show/32')->assertOk()->assertDontSee('id="not-home-approval"', false)->assertSee('left unpaid with the pharmacy&#039;s approval', false);
        // The driver's photo at the spot completes it; the co-pay is recorded as not paid, not as collected.
        $this->dropOffPhoto(32)->assertOk();
        $order = DB::table('orders')->where('id', 32)->first();
        $this->assertSame([4, 5, DB::table('not_home_requests')->value('signature'), 'Patient'], [(int) $order->statuse_id, (int) $order->statuse_copay, $order->signature_photo, $order->signature_type]);
        $this->assertStringContainsString('The co-pay was left unpaid, as the pharmacy approved.', OrderTimeline::of(32)->last()->text);

        // Paying while the pharmacy is asked settles the co-pay and approves nothing.
        DB::table('orders')->where('id', 34)->update(['copay' => 5, 'statuse_copay' => 2]);
        $this->leave(34, 104, ['copay' => 'approval'])->assertCreated();
        DB::table('orders')->where('id', 34)->update(['statuse_copay' => 3]);
        NotHome::copayPaid(34, User::find(104));
        $waiting = DB::table('not_home_requests')->where('order_id', 34)->sole();
        $this->assertSame(['awaiting_approval', 'paid', null], [$waiting->status, $waiting->copay_state, $waiting->sent_at]);
        $this->assertSame('Co-pay $5.00 paid by card in the app.', OrderTimeline::of(34)->last()->text);
        $this->as(40)->get('/orders/1/show/34')->assertOk()->assertSeeInOrder(['id="not-home-approval"', 'Co-pay: $5.00, paid.', 'id="not-home-approve">Approve unattended delivery</button>'], false);
        // Payment with no request standing is a payment and nothing else.
        DB::table('orders')->where('id', 31)->update(['copay' => 3, 'statuse_copay' => 3]);
        NotHome::copayPaid(31, User::find(101));
        $this->assertSame(0, DB::table('not_home_requests')->where('order_id', 31)->count());
        // With the co-pay paid the request says so, and the driver collects nothing once it is approved.
        $this->leave(31, 101)->assertCreated();
        $this->assertSame('Co-pay $3.00 is paid: paid by card.', OrderTimeline::of(31)->where('kind', 'copay')->last()->text);
        $this->answer(31)->assertSessionHas('success');
        $this->assertSame('paid', $this->onDriversRoute(31)->leave_copay);
    }

    public function test_a_declined_request_never_reaches_the_driver_and_the_patient_is_sent_to_the_pharmacy(): void
    {
        $this->onTheWay();
        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated();

        // A manager answers too.
        $this->answer(32, 'deny', ['note' => 'Controlled medication'], by: 1)->assertRedirect()->assertSessionHas('success', 'Declined. The customer has been told.');
        $declined = DB::table('not_home_requests')->sole();
        $this->assertSame(['denied', 'denied', 1, null], [$declined->status, $declined->copay_state, (int) $declined->decided_by, $declined->sent_at]);
        $this->assertNotNull($declined->closed_at);
        $this->assertNull($this->onDriversRoute(32)->leave_spot);
        $this->assertSame(['Declined leaving the medication unattended at "Behind the blue planter on the back porch", with the co-pay of $12.50 unpaid. Note: Controlled medication', 'super admin'], [OrderTimeline::of(32)->last()->text, OrderTimeline::of(32)->last()->actor_role]);
        $this->assertTrue(collect($this->texts)->contains(fn (array $text): bool => str_contains($text['body'], 'did not approve leaving order #32 unattended, with the co-pay of $12.50 unpaid. Please contact your pharmacy, or pick another day in the app.')));
        // The app shows it and what is left to do.
        $this->asPatient(102)->getJson('/api/orders/32/not-home')->assertJsonPath('leave.request.status', 'denied')->assertJsonPath('available', true)
            ->assertJsonPath('card', ['state' => 'declined', 'title' => 'Request declined', 'text' => 'Please contact your pharmacy. Their note: Controlled medication Someone needs to receive this delivery, or pick another day.', 'actions' => ['call_pharmacy', 'reschedule']]);
        // The photo alone does not complete a delivery nobody signed for at the door.
        $this->dropOffPhoto(32)->assertOk();
        $this->assertSame(3, (int) DB::table('orders')->where('id', 32)->value('statuse_id'));
        $this->as(40)->get('/orders/1/show/32')->assertOk()->assertDontSee('id="not-home-approval"', false)->assertSeeInOrder(['id="not-home-requests"', 'Declined', 'unpaid, declined'], false);
    }

    public function test_the_patient_withdraws_a_request_until_the_driver_arrives(): void
    {
        $this->onTheWay();
        // Nothing to withdraw.
        $this->asPatient(101)->postJson('/api/orders/31/not-home/withdraw')->assertStatus(409)->assertJson(['errors' => 'Nothing', 'message' => 'There is no request to withdraw.']);

        // Before the pharmacy answered.
        $this->leave(31, 101)->assertCreated();
        DB::table('notifications')->delete();
        $this->travelTo('2026-11-27 10:20:00');
        $this->asPatient(101)->postJson('/api/orders/31/not-home/withdraw')->assertOk()
            ->assertJson(['status' => 'withdrawn', 'message' => 'Your request is withdrawn. Your delivery goes ahead as usual: someone needs to be there to receive it.']);
        $request = DB::table('not_home_requests')->sole();
        $this->assertSame(['withdrawn', '2026-11-27 10:20:00'], [$request->status, (string) $request->closed_at]);
        $last = OrderTimeline::of(31)->last();
        $this->assertSame(['withdrawn', 'Withdrew the request to have the medication left at "Behind the blue planter on the back porch", before the pharmacy answered. The delivery goes ahead as usual.', 'customer'], [$last->kind, $last->text, $last->actor_role]);
        // Dispatch, the super admin and the pharmacy are told; the pharmacy has nothing left to answer.
        $this->assertSame([[1, 5], [40]], [$this->alerted('not_home'), $this->alerted('not_home_approval')]);
        $this->as(40)->get('/orders/1/show/31')->assertOk()->assertDontSee('id="not-home-approval"', false)->assertSee('Withdrawn by the customer');
        $this->as(40)->post("/orders/1/show/31/not-home/{$request->id}", ['decision' => 'approve'])->assertSessionHas('error', 'This request has already been answered.');
        // The two buttons are back.
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('card', null)->assertJsonPath('leave.request.status', 'withdrawn');

        // After the pharmacy approved: the driver no longer has the instructions, and is told.
        $this->approvedLeave(31, 101);
        $this->assertSame('Behind the blue planter on the back porch', $this->onDriversRoute(31)->leave_spot);
        $this->texts = [];
        $this->asPatient(101)->postJson('/api/orders/31/not-home/withdraw')->assertOk();
        $this->assertNull($this->onDriversRoute(31)->leave_spot);
        $this->assertStringContainsString('which the pharmacy had approved. The delivery goes ahead as usual.', OrderTimeline::of(31)->last()->text);
        $this->assertTrue(collect($this->texts)->contains(fn (array $text): bool => $text['to'] === '+17185550120' && str_contains($text['body'], 'Order #31: the customer withdrew the drop-off instructions. Do not leave it unattended: hand it over as usual.')));
        // The photo alone no longer completes it.
        $this->dropOffPhoto(31)->assertOk();
        $this->assertSame(3, (int) DB::table('orders')->where('id', 31)->value('statuse_id'));

        // Once the driver has arrived, what stands stays.
        $this->approvedLeave(32, 102, ['copay' => 'approval']);
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 102, 'latitude' => 40.6600, 'longitude' => -73.9500])->assertOk()->assertJsonPath('arrived', true);
        $this->asPatient(102)->postJson('/api/orders/32/not-home/withdraw')->assertStatus(409)->assertJson(['errors' => 'Arrived', 'driver_arrived' => true]);
        $this->assertSame('active', DB::table('not_home_requests')->where('order_id', 32)->value('status'));
        $this->assertSame('Behind the blue planter on the back porch', $this->onDriversRoute(32)->leave_spot);
    }

    public function test_the_order_screen_gets_a_card_for_what_was_asked_in_place_of_the_buttons(): void
    {
        $this->onTheWay();
        $card = fn (int $order, int $patient): ?array => $this->asPatient($patient)->getJson("/api/orders/$order/not-home")->json('card');
        $this->assertNull($card(31, 101));

        $this->leave(31, 101)->assertCreated();
        $this->assertSame(['state' => 'pending', 'title' => 'Waiting for pharmacy approval',
            'text' => 'You asked to have your medication left at "Behind the blue planter on the back porch". Your driver gets these instructions only if your pharmacy approves.', 'actions' => ['withdraw']], $card(31, 101));
        $this->answer(31)->assertRedirect();
        $this->assertSame(['state' => 'approved', 'title' => 'Unattended delivery approved',
            'text' => 'Your driver will leave your medication at "Behind the blue planter on the back porch" and take a photo of it there.', 'actions' => ['withdraw']], $card(31, 101));

        // The driver arrives: locked, with what stands said.
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 101, 'latitude' => 40.6520, 'longitude' => -73.9500])->assertOk();
        $this->assertSame(['state' => 'arrived', 'title' => 'Driver arrived',
            'text' => 'Changes are no longer available. Your driver has your approved instructions: leave it at "Behind the blue planter on the back porch".', 'actions' => ['contact_dispatch']], $card(31, 101));
        // Arrived with nothing asked, and with a request the pharmacy has not answered.
        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated();
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 102, 'latitude' => 40.6600, 'longitude' => -73.9500])->assertOk();
        $this->assertSame('Changes are no longer available. Your pharmacy has not answered your request, so someone needs to receive the delivery.', $card(32, 102)['text']);
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 103, 'latitude' => 40.6700, 'longitude' => -73.9500])->assertOk();
        $this->assertSame(['arrived', 'Changes are no longer available.', ['contact_dispatch']], [$card(33, 103)['state'], $card(33, 103)['text'], $card(33, 103)['actions']]);

        // A new date: shown until that day comes, when the delivery is managed like any other again.
        $this->asPatient(104)->postJson('/api/orders/34/not-home/reschedule', ['date' => '2026-11-30'])->assertOk();
        $this->assertSame(['state' => 'rescheduled', 'title' => 'New delivery date confirmed', 'text' => 'Your delivery is set for Monday, November 30.', 'actions' => ['reschedule']], $card(34, 104));
        $this->travelTo('2026-11-29 23:00:00');
        $this->assertSame('rescheduled', $card(34, 104)['state']);
        $this->travelTo('2026-11-30 07:00:00');
        $this->assertNull($card(34, 104));
        // An order that is over has no card: its screen shows neither buttons nor requests.
        DB::table('orders')->where('id', 34)->update(['statuse_id' => 4]);
        $this->assertNull($card(34, 104));
    }

    public function test_a_patient_who_does_not_want_a_picture_taken_asks_the_pharmacy_for_a_call_and_nothing_is_approved(): void
    {
        $this->onTheWay();
        $this->travelTo('2026-11-27 10:00:00');
        $this->asPatient(101)->postJson('/api/orders/31/not-home/by-phone', ['message' => "  I'm away until 6.\n Leave it with the doorman?  "])->assertOk()
            ->assertJson(['sent' => true, 'message' => 'Your pharmacy has your message and will call you. Nothing changes for your delivery until they do.', 'pharmacy' => ['name' => 'Corner Pharmacy', 'phone' => '7181111111']]);

        // No request stands and the driver has nothing: the pharmacy was told to call, and dispatch that it was.
        $this->assertSame([0, null], [DB::table('not_home_requests')->count(), $this->onDriversRoute(31)->leave_spot]);
        $this->assertSame([[1, 5], [40]], [$this->alerted('not_home'), $this->alerted('not_home_approval')]);
        $this->assertStringContainsString("Order #31: the customer will not be home and asks you to call 5550100101 about leaving the medication unattended. Nothing was approved in the app. Message: I'm away until 6. Leave it with the doorman?", DB::table('notifications')->where('user_id', 40)->value('text'));
        $event = OrderTimeline::of(31)->sole();
        $this->assertSame(['asked_by_phone', "Will not be home, did not agree to photo verification, and asked the pharmacy to call about leaving the medication unattended. Message: I'm away until 6. Leave it with the doorman?", 'customer'], [$event->kind, $event->text, $event->actor_role]);
        $this->assertNull($this->asPatient(101)->getJson('/api/orders/31/not-home')->json('card'));

        // Once in a quarter of an hour.
        $this->asPatient(101)->postJson('/api/orders/31/not-home/by-phone')->assertStatus(429)->assertJson(['message' => 'Your pharmacy already has your message. Call them if it is urgent.', 'pharmacy' => ['phone' => '7181111111']]);
        $this->travelTo('2026-11-27 10:16:00');
        $this->asPatient(101)->postJson('/api/orders/31/not-home/by-phone')->assertOk();
        $this->assertSame(2, OrderTimeline::of(31)->count());
    }

    public function test_a_note_for_the_driver_is_never_permission_to_leave_the_order(): void
    {
        $this->onTheWay();
        // The patient writes it where instructions for reaching them go.
        $this->asPatient(101)->postJson('/api/orders/31/add_note', ['note' => 'Leave it outside by the door, I will not be home'])->assertOk();

        // The driver reads the note, and has no drop-off instructions: nothing was asked for and approved.
        $onRoute = $this->onDriversRoute(31);
        $this->assertSame(['Leave it outside by the door, I will not be home', null, null], [$onRoute->customer_note, $onRoute->leave_spot, $onRoute->leave_signature]);
        // A photo of it left there does not complete the delivery, and nothing asks the pharmacy.
        $this->dropOffPhoto(31)->assertOk();
        $this->assertSame([3, 0, []], [(int) DB::table('orders')->where('id', 31)->value('statuse_id'), DB::table('not_home_requests')->count(), $this->alerted('not_home_approval')]);
        // Whoever reads the note on the order's page is told the same.
        foreach ([40, 5, 1] as $reader) {
            $this->as($reader)->get('/orders/1/show/31')->assertOk()->assertSeeInOrder(['Customer Notes', 'id="customer-notes-rule"', 'A note is not permission to leave an order unattended. That takes a request the pharmacy approved.', 'Leave it outside by the door, I will not be home'], false);
        }
    }

    public function test_the_drivers_photo_at_the_spot_completes_an_approved_delivery(): void
    {
        $this->onTheWay();
        $this->approvedLeave(31, 101);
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
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', false)->assertJsonPath('reason', 'This order is no longer on its way.')->assertJsonPath('card', null);
        // The delivered order can no longer be withdrawn from.
        $this->asPatient(101)->postJson('/api/orders/31/not-home/withdraw')->assertStatus(409)->assertJsonPath('errors', 'Closed');
    }

    public function test_a_driver_who_cannot_reach_the_spot_tells_dispatch(): void
    {
        $this->onTheWay();
        $this->approvedLeave(31, 101);
        DB::table('notifications')->delete();

        // Only the driver who has the order, and only where there are approved instructions.
        $this->leave(32, 102, ['copay' => 'approval'])->assertCreated();
        DB::table('notifications')->delete();
        $this->asDriver(21)->postJson('/api/orders/31/not-home/no-access', ['note' => 'x'])->assertNotFound();
        $this->asDriver()->postJson('/api/orders/33/not-home/no-access')->assertNotFound();
        $this->asDriver()->postJson('/api/orders/32/not-home/no-access')->assertNotFound();
        $this->asPatient(101)->postJson('/api/orders/31/not-home/no-access')->assertForbidden();

        $this->asDriver()->postJson('/api/orders/31/not-home/no-access', ['note' => 'Gate to the back yard is locked'])->assertOk()
            ->assertJsonPath('message', 'Dispatch has been told. Keep the package and contact dispatch.')->assertJsonPath('dispatch_contact', '(929) 969-8910');
        $this->assertSame('no_access', DB::table('not_home_requests')->where('order_id', 31)->value('status'));
        $this->assertSame([1, 5], $this->alerted('not_home'));
        $this->assertStringContainsString('Order #31: Dee Driver cannot get to "Behind the blue planter on the back porch". Gate to the back yard is locked', DB::table('notifications')->where('user_id', 5)->value('text'));
        $last = OrderTimeline::of(31)->last();
        $this->assertSame(['no_access', 'Could not reach the drop-off spot "Behind the blue planter on the back porch". Dispatch was told. Note: Gate to the back yard is locked', 'driver'], [$last->kind, $last->text, $last->actor_role]);
        // The instruction no longer stands: the package is not left somewhere else on a photo alone.
        $this->assertNull($this->onDriversRoute(31)->leave_spot);
        $this->dropOffPhoto(31)->assertOk();
        $this->assertSame(3, (int) DB::table('orders')->where('id', 31)->value('statuse_id'));
        // The patient's screen says so.
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('card', ['state' => 'declined', 'title' => 'The driver could not reach the spot',
            'text' => 'Dispatch has been told and will contact you. Your medication was not left.', 'actions' => ['contact_dispatch', 'reschedule']]);
    }

    public function test_rescheduling_moves_the_order_and_a_package_the_driver_carries_goes_back_to_the_hub(): void
    {
        $this->onTheWay();
        $this->approvedLeave(31, 101);
        DB::table('notifications')->delete();
        $this->texts = [];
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
        // Dispatch, the super admin and the pharmacy are told at once; the pharmacy has nothing to answer.
        $this->assertSame([[1, 5, 40], []], [$this->alerted('not_home'), $this->alerted('not_home_approval')]);
        $this->assertStringContainsString('Order #31 was moved from 11/27/2026 to 12/01/2026 by the customer. The driver has the package and brings it back to the hub.', DB::table('notifications')->where('user_id', 1)->value('text'));
        $this->assertStringContainsString('Order #31 was moved from 11/27/2026 to 12/01/2026 by the customer.', DB::table('notifications')->where('user_id', 40)->value('text'));
        // The instructions the pharmacy approved were for the old day: the driver no longer has them.
        $this->assertNull(DB::table('not_home_requests')->where('kind', 'leave')->where('status', 'active')->value('id'));
        $this->assertTrue(collect($this->texts)->contains(fn (array $text): bool => str_contains($text['body'], 'Order #31: the customer moved the delivery to 12/01/2026. Do not deliver it. Bring it back to the hub.')));
        $events = OrderTimeline::of(31)->slice(5)->values();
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
        // The patient opens the screen and confirms who they are while the driver is still on the way.
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', true);
        $this->confirmIdentity(31, 101);
        $this->texts = [];
        // The driver taps Arrived at the door.
        $this->asDriver()->postJson('/api/driver/arrived', ['type' => 'patient', 'id' => 101, 'latitude' => 40.6520, 'longitude' => -73.9500])->assertOk()->assertJsonPath('arrived', true);
        $before = [DB::table('orders')->where('id', 31)->value('delivery_date'), $this->stops(), DB::table('notifications')->count()];

        // Checked again at every step: nothing is taken, no code is texted, and the app is told to offer dispatch.
        foreach ([$this->leave(31, 101, identity: false), $this->asPatient(101)->postJson('/api/orders/31/not-home/reschedule', ['date' => '2026-12-01']),
            $this->asPatient(101)->postJson('/api/orders/31/not-home/code'), $this->asPatient(101)->postJson('/api/orders/31/not-home/by-phone')] as $answer) {
            $answer->assertStatus(409)->assertJson(['errors' => 'Arrived', 'driver_arrived' => true, 'dispatch_contact' => '(929) 969-8910',
                'message' => 'Your driver has already arrived, so this delivery stays as it is. Contact dispatch if you need help.']);
        }
        $this->assertSame($before, [DB::table('orders')->where('id', 31)->value('delivery_date'), $this->stops(), DB::table('notifications')->count()]);
        $this->assertSame([0, 0, [], [], []], [DB::table('not_home_requests')->count(), DB::table('order_events')->count(), glob(public_path('images/signature/*')) ?: [], Storage::disk('local')->allFiles(), $this->texts]);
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
            $this->leave(31, 101, identity: false)->assertStatus(409)->assertJsonPath('errors', 'Closed');
            $this->asPatient(101)->postJson('/api/orders/31/not-home/code')->assertStatus(409);
            $this->asPatient(101)->postJson('/api/orders/31/not-home/reschedule', ['date' => '2026-12-01'])->assertStatus(409);
            $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertJsonPath('available', false)->assertJsonPath('reschedule.dates', []);
        }
        $this->assertSame([0, []], [DB::table('not_home_requests')->count(), $this->texts]);
    }

    public function test_the_pharmacy_dispatch_and_the_super_admin_read_the_same_timeline_on_the_order(): void
    {
        $this->onTheWay();
        $this->approvedLeave(32, 102, ['copay' => 'approval']);
        $this->dropOffPhoto(32)->assertOk();

        $rows = [];
        foreach ([40 => 'the pharmacy', 5 => 'dispatch', 1 => 'the super admin'] as $viewer => $who) {
            $page = $this->as($viewer)->get('/orders/1/show/32')->assertOk();
            $page->assertSeeInOrder(['id="not-home-requests"', 'Done', 'leave it unattended at <b>Behind the blue planter on the back porch</b>', 'co-pay $12.50', 'left unpaid with the pharmacy&#039;s approval'], false);
            $page->assertSeeInOrder(['id="order-timeline"', 'Patient102 Test', '(customer)', 'Will not be home. Asked for the medication to be left unattended at:', 'Signature</a>',
                'Identity confirmed with a code texted to the number ending in 0102.', 'Agreed to photo verification', 'Co-pay $12.50 is not paid.',
                'Pat Pharmacist', '(pharmacy)', 'Approved leaving the medication unattended at', 'with the co-pay of $12.50 unpaid.', 'The signed drop-off instructions were sent to the driver, Dee Driver.',
                'Dee Driver', '(driver)', 'and photographed it there. The co-pay was left unpaid, as the pharmacy approved.', 'Photo</a>'], false);
            // The customer's own picture is linked from no timeline.
            $page->assertDontSee('not-home/photos', false);
            preg_match('#<table class="table table-striped" id="order-timeline">.*?</table>#s', (string) $page->getContent(), $table);
            $rows[$who] = $table[0];
        }
        // The same rows, whoever reads them.
        $this->assertSame($rows['the pharmacy'], $rows['dispatch']);
        $this->assertSame($rows['the pharmacy'], $rows['the super admin']);
        // An order nobody asked anything about shows neither block.
        $this->as(40)->get('/orders/1/show/33')->assertOk()->assertDontSee('id="order-timeline"', false)->assertDontSee('id="not-home-requests"', false);
    }

    public function test_before_the_migrations_have_run_nothing_of_it_is_there_and_deliveries_go_on(): void
    {
        $this->onTheWay();
        // The newer of the two migrations is missing: the checks a request needs cannot be made, so none is taken.
        Schema::dropIfExists('not_home_codes');
        $this->app->forgetInstance(NotHome::class.'.ready');
        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertNotFound();
        $this->asPatient(101)->postJson('/api/orders/31/not-home/code')->assertNotFound();
        $this->leave(31, 101, identity: false)->assertNotFound();
        $this->as(40)->get('/orders/1/show/31')->assertOk();

        Schema::dropIfExists('not_home_requests');
        Schema::dropIfExists('order_events');
        Schema::table('orders', fn ($table) => $table->dropColumn('unattended'));
        $this->app->forgetInstance(NotHome::class.'.ready');
        $this->app->forgetInstance(OrderTimeline::class.'.ready');

        $this->asPatient(101)->getJson('/api/orders/31/not-home')->assertNotFound();
        $this->leave(31, 101, identity: false)->assertNotFound();
        $this->assertNull($this->onDriversRoute(31)->leave_spot);
        $this->as(40)->get('/orders/1/show/31')->assertOk()->assertDontSee('not-home', false);
        $this->as(40)->get('/orders/1/add')->assertOk()->assertDontSee('name="unattended"', false);
        // The driver delivers as before: signature at the door, then the photo.
        $this->asDriver()->post('/api/orders/signature', ['order_id' => '31_1', 'signature_type' => 'patient', 'image' => UploadedFile::fake()->image('signature.png', 20, 20)], ['Accept' => 'application/json'])->assertOk();
        $this->dropOffPhoto(31)->assertOk();
        $this->assertSame(4, (int) DB::table('orders')->where('id', 31)->value('statuse_id'));
    }
}
