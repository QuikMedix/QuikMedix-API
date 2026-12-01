<?php

namespace Tests\Feature\Refills;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Passport\Passport;
use Tests\Support\FakesSms;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Refills: a patient asks their pharmacy in the app, the pharmacy approves or declines in the
 * web app, and the patient is told.
 */
class RefillRequestTest extends TestCase
{
    use FakesSms;
    use InsertsRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        config(['services.fcm.credentials' => null, 'services.beams.instance_id' => null]);
        Http::preventStrayRequests();
        $this->fakeSms();
        $this->travelTo('2026-11-27 09:00:00');

        foreach ([1 => 'Corner Pharmacy', 2 => 'Other Pharmacy'] as $id => $name) {
            $this->row('pharmacys', ['id' => $id, 'name' => $name, 'address' => "$id Court St", 'location' => '40.65,-73.95', 'phone' => "718111111$id", 'isactive' => 1, 'isblocked' => 0]);
        }
        $this->row('statuses', ['id' => 1, 'name' => 'Ready for pickup']);
        $this->row('statuses', ['id' => 4, 'name' => 'Delivered']);
        $this->row('delivery_methods', ['id' => 1, 'name' => 'Standard']);
        $this->row('delivery_times', ['id' => 1, 'name' => 'Next day']);
        $person = fn (int $id, string $role, array $values = []) => $this->row('users', $values + ['id' => $id, 'name' => "Person$id", 'last_name' => 'Test', 'email' => "p$id@example.test", 'phone' => "55501000$id", 'role' => $role, 'isactive' => 1, 'isblocked' => 0]);
        $person(1, 'superadmin');
        $person(11, 'medic', ['pharmacy_id' => 1]);
        $person(12, 'medic', ['pharmacy_id' => 2]);
        $person(20, 'driver');
        $person(31, 'user', ['pharmacy_id' => 1, 'address' => '31 Main St', 'location' => '40.66,-73.95']);
        $person(32, 'user', ['pharmacy_id' => 1]);
        // Patient 31's delivered order with two prescriptions, and an order of another patient.
        $this->row('orders', ['id' => 500, 'pharmacy_id' => 1, 'user_id' => 31, 'statuse_id' => 4, 'type_driver' => 1, 'delivery_method_id' => 1, 'delivery_time_id' => 1, 'count_bags' => 1, 'copay' => 4.5]);
        $this->row('rxs', ['order_id' => 500, 'rx_id' => 'RX-1001']);
        $this->row('rxs', ['order_id' => 500, 'rx_id' => 'RX-1002']);
        $this->row('orders', ['id' => 501, 'pharmacy_id' => 1, 'user_id' => 32, 'statuse_id' => 4, 'type_driver' => 1, 'delivery_method_id' => 1, 'delivery_time_id' => 1, 'count_bags' => 1]);
    }

    private function asApp(int $userId): static
    {
        $this->app['auth']->forgetGuards();
        Passport::actingAs(User::query()->findOrFail($userId));

        return $this;
    }

    private function asWeb(int $userId): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::query()->findOrFail($userId))->withSession(['user_2fa' => 1]);
    }

    public function test_a_patient_asks_for_a_refill_of_an_earlier_order_and_sees_it_waiting(): void
    {
        $this->asApp(31)->getJson('/api/refills')->assertOk()->assertExactJson(['refills' => [], 'pharmacy_name' => 'Corner Pharmacy', 'can_request' => true]);

        $asked = $this->asApp(31)->postJson('/api/refills', ['order_id' => 500, 'note' => 'The blood pressure pills only'])->assertCreated();
        $asked->assertJson(['message' => 'Your pharmacy has your request.', 'refill' => ['order_id' => 500, 'note' => 'The blood pressure pills only', 'status' => 'pending', 'answer' => null, 'answered_at' => null, 'new_order_id' => null]]);
        $this->assertDatabaseHas('refill_requests', ['user_id' => 31, 'pharmacy_id' => 1, 'order_id' => 500, 'status' => 'pending']);
        // The pharmacy's own staff get the notice in the web app; the other pharmacy's do not.
        $this->assertSame([11], DB::table('notifications')->where('type_text', 'refill')->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        // Asking again for the same order while it waits is the same request, not a second one.
        $this->asApp(31)->postJson('/api/refills', ['order_id' => 500])->assertOk()->assertJsonPath('refill.id', $asked->json('refill.id'));
        $this->assertSame(1, DB::table('refill_requests')->count());

        $this->asApp(31)->getJson('/api/refills')->assertOk()->assertJsonCount(1, 'refills')->assertJsonPath('refills.0.status', 'pending')->assertJsonPath('can_request', true);
        // Nothing went to the patient's phone for asking.
        $this->assertSame([], $this->texts);
    }

    public function test_a_refill_can_be_asked_for_in_words_alone(): void
    {
        $this->asApp(31)->postJson('/api/refills', ['note' => 'My inhaler, please'])->assertCreated()->assertJsonPath('refill.order_id', null)->assertJsonPath('refill.note', 'My inhaler, please');
        $this->assertDatabaseHas('refill_requests', ['user_id' => 31, 'pharmacy_id' => 1, 'order_id' => null, 'note' => 'My inhaler, please']);
    }

    public function test_what_a_refill_request_refuses(): void
    {
        // Neither an order nor a note.
        $this->asApp(31)->postJson('/api/refills', [])->assertStatus(400)->assertJsonPath('errors', 'Bad Request');
        $this->asApp(31)->postJson('/api/refills', ['note' => '   '])->assertStatus(400);
        // Another patient's order, and one that does not exist.
        $this->asApp(31)->postJson('/api/refills', ['order_id' => 501])->assertStatus(400)->assertJsonPath('message', 'This order was not found.');
        $this->asApp(31)->postJson('/api/refills', ['order_id' => 999])->assertStatus(400);
        // A note longer than the pharmacy's page shows.
        $this->asApp(31)->postJson('/api/refills', ['note' => str_repeat('a', 501)])->assertStatus(400);
        // Drivers and pharmacy staff have no refills in the app.
        $this->asApp(20)->getJson('/api/refills')->assertStatus(403);
        $this->asApp(20)->postJson('/api/refills', ['note' => 'x'])->assertStatus(403);
        $this->asApp(11)->postJson('/api/refills', ['order_id' => 500])->assertStatus(403);
        $this->assertSame(0, DB::table('refill_requests')->count());

        // Five requests can wait for an answer; the sixth is refused until the pharmacy answers.
        foreach (range(1, 5) as $number) {
            $this->asApp(31)->postJson('/api/refills', ['note' => "Request $number"])->assertCreated();
        }
        $this->asApp(31)->getJson('/api/refills')->assertJsonPath('can_request', false);
        $this->asApp(31)->postJson('/api/refills', ['note' => 'Request 6'])->assertStatus(409)->assertJsonPath('errors', 'Conflict');
        $this->assertSame(5, DB::table('refill_requests')->count());
        // Another patient is not held back by them.
        $this->asApp(32)->postJson('/api/refills', ['note' => 'Mine'])->assertCreated();
    }

    public function test_the_pharmacy_approves_a_refill_makes_the_new_order_and_the_patient_is_told(): void
    {
        $refillId = $this->asApp(31)->postJson('/api/refills', ['order_id' => 500])->json('refill.id');

        $page = $this->asWeb(11)->get('/refills')->assertOk();
        $page->assertSee('Person31 Test')->assertSee('Order #500')->assertSee('RX-1001, RX-1002')->assertSee('Waiting')->assertSee("/refills/$refillId/answer", false);

        $answer = $this->asWeb(11)->post("/refills/$refillId/answer", ['decision' => 'approve', 'answer' => 'Ready tomorrow.', 'make_order' => 1]);
        $newOrderId = (int) DB::table('orders')->max('id');
        $this->assertGreaterThan(501, $newOrderId);
        $answer->assertRedirect("orders/1/edit/$newOrderId");
        // The new order is a copy of the earlier one for the same patient, new, for tomorrow (by the server's own clock) and with its prescriptions.
        $this->assertDatabaseHas('orders', ['id' => $newOrderId, 'pharmacy_id' => 1, 'user_id' => 31, 'statuse_id' => 1, 'medic_id' => 11, 'delivery_date' => date('Y-m-d', strtotime('+1 day'))]);
        $this->assertSame(['RX-1001', 'RX-1002'], DB::table('rxs')->where('order_id', $newOrderId)->orderBy('rx_id')->pluck('rx_id')->all());
        $this->assertDatabaseHas('refill_requests', ['id' => $refillId, 'status' => 'approved', 'answer' => 'Ready tomorrow.', 'answered_by' => 11, 'new_order_id' => $newOrderId]);
        // The patient has no app on a device here, so the notice went as a text.
        $this->assertCount(1, $this->texts);
        $this->assertSame('+15550100031', $this->texts[0]['to']);
        $this->assertStringContainsString('Your pharmacy approved your refill request.', $this->texts[0]['body']);
        $this->assertStringContainsString('Ready tomorrow.', $this->texts[0]['body']);

        $this->asApp(31)->getJson('/api/refills')->assertJsonPath('refills.0.status', 'approved')->assertJsonPath('refills.0.answer', 'Ready tomorrow.')->assertJsonPath('refills.0.new_order_id', $newOrderId)
            ->assertJsonPath('refills.0.answered_at', '2026-11-27T09:00:00-05:00');

        // Answered once: a second answer changes nothing, makes no order and sends no text.
        $this->asWeb(11)->post("/refills/$refillId/answer", ['decision' => 'decline'])->assertRedirect('/refills')->assertSessionHas('error');
        $this->assertDatabaseHas('refill_requests', ['id' => $refillId, 'status' => 'approved']);
        $this->assertSame($newOrderId, (int) DB::table('orders')->max('id'));
        $this->assertCount(1, $this->texts);
    }

    public function test_approving_without_making_an_order_and_declining(): void
    {
        $first = $this->asApp(31)->postJson('/api/refills', ['order_id' => 500])->json('refill.id');
        $second = $this->asApp(31)->postJson('/api/refills', ['note' => 'My inhaler'])->json('refill.id');
        $orders = DB::table('orders')->count();

        $this->asWeb(11)->post("/refills/$first/answer", ['decision' => 'approve'])->assertRedirect('/refills')->assertSessionHas('success');
        $this->assertDatabaseHas('refill_requests', ['id' => $first, 'status' => 'approved', 'new_order_id' => null]);
        // A request made in words has no order to copy, even when one is asked for.
        $this->asWeb(11)->post("/refills/$second/answer", ['decision' => 'decline', 'answer' => 'The doctor has to renew it.', 'make_order' => 1])->assertRedirect('/refills');
        $this->assertDatabaseHas('refill_requests', ['id' => $second, 'status' => 'declined', 'answer' => 'The doctor has to renew it.']);
        $this->assertSame($orders, DB::table('orders')->count());

        $this->assertCount(2, $this->texts);
        $this->assertStringContainsString('could not approve your refill request', $this->texts[1]['body']);
        $this->assertStringContainsString('The doctor has to renew it.', $this->texts[1]['body']);

        $this->asWeb(11)->get('/refills')->assertOk()->assertSee('Approved')->assertSee('Declined')->assertSee('The doctor has to renew it.');
    }

    public function test_a_pharmacy_sees_and_answers_only_its_own_requests(): void
    {
        $refillId = $this->asApp(31)->postJson('/api/refills', ['order_id' => 500, 'note' => 'Private note'])->json('refill.id');

        // The other pharmacy's staff: not on their page, and not theirs to answer.
        $this->asWeb(12)->get('/refills')->assertOk()->assertDontSee('Person31')->assertDontSee('Private note')->assertSee('No refill requests yet.');
        $this->asWeb(12)->post("/refills/$refillId/answer", ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('refill_requests', ['id' => $refillId, 'status' => 'pending']);
        // Drivers and patients have no such page.
        foreach ([20, 31] as $userId) {
            $this->assertNotSame(200, $this->asWeb($userId)->get('/refills')->getStatusCode());
            $this->asWeb($userId)->post("/refills/$refillId/answer", ['decision' => 'approve']);
            $this->assertDatabaseHas('refill_requests', ['id' => $refillId, 'status' => 'pending']);
        }
        // An administrator sees every pharmacy's, with the pharmacy named, and can answer.
        $this->asWeb(1)->get('/refills')->assertOk()->assertSee('Person31 Test')->assertSee('Corner Pharmacy');
        $this->asWeb(1)->post("/refills/$refillId/answer", ['decision' => 'approve'])->assertRedirect('/refills');
        $this->assertDatabaseHas('refill_requests', ['id' => $refillId, 'status' => 'approved', 'answered_by' => 1]);
        $this->assertSame([], array_values(array_filter($this->texts, fn (array $text): bool => $text['to'] !== '+15550100031')));

        // What the form refuses.
        $other = $this->asApp(31)->postJson('/api/refills', ['note' => 'Another'])->json('refill.id');
        $this->asWeb(11)->post("/refills/$other/answer", ['decision' => 'maybe'])->assertSessionHasErrors('decision');
        $this->asWeb(11)->post('/refills/9999/answer', ['decision' => 'approve'])->assertNotFound();
        $this->assertDatabaseHas('refill_requests', ['id' => $other, 'status' => 'pending']);
    }
}
