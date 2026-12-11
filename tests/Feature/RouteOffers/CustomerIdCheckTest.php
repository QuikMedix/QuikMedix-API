<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\CustomerIdCheck;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * An order the pharmacy marks "ID check": at the door the driver scans the customer's ID,
 * which has to be valid and in the customer's name, and photographs the front of it. The order
 * cannot be handed over without both, and the pharmacy sees the result on the order's page.
 *
 * Order 33 of pharmacy 1 is for patient 103, "Patient103 Test", and needs the check; order 31 does not.
 */
class CustomerIdCheckTest extends HubRouteTest
{
    use \Tests\Support\SpeaksMySql;

    protected function setUp(): void
    {
        parent::setUp();
        // Delivery photos are written under a public folder of the test's own; ID photos go to a private disk of the test's own.
        $this->app->usePublicPath(sys_get_temp_dir().'/qm-id-'.uniqid());
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    /** The barcode of an ID card: the name on it and the day it expires (MMDDYYYY). */
    private function id(string $first = 'PATIENT', string $last = 'TEST', string $expires = '05122031'): string
    {
        return "@\n\x1e\rANSI 636001080002ID00410278ZN03190008IDDAQ987654321\nDCS$last\nDAC$first\nDADQ\nDBA$expires\nDBB01011960\nDAG12 SECRET STREET\n";
    }

    /** Not in setUp: the inherited tests make orders of their own. The driver has taken the route and loaded both packages. */
    private function atTheDoor(): void
    {
        config(['dispatch.hub_check_in' => false]);
        $this->order(31, 101, ['delivery_time_id' => 2]);
        $this->order(33, 103, ['delivery_time_id' => 2, 'id_check' => 1]);
        $this->add('users', ['id' => 40, 'name' => 'Pat', 'email' => 'pat@example.test', 'phone' => '40', 'role' => 'medic', 'pharmacy_id' => 1, 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 41, 'name' => 'Other', 'email' => 'other@example.test', 'phone' => '41', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $offer = $this->publish([31, 33]);
        $this->asDriver()->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
        foreach (['31_1', '33_1'] as $code) {
            $this->asDriver()->postJson('/api/orders/qr_scaned', ['order_id' => $code])->assertOk();
        }
    }

    private function scanId(string $barcode, string $order = '33', int $driver = 20): TestResponse
    {
        return $this->asDriver($driver)->postJson('/api/orders/id_check', ['order_id' => $order, 'barcode' => $barcode]);
    }

    private function photo(string $order = '33', int $driver = 20, ?UploadedFile $image = null): TestResponse
    {
        return $this->asDriver($driver)->post('/api/orders/id_photo', ['order_id' => $order, 'image' => $image ?? UploadedFile::fake()->image('id-front.jpg', 60, 40)], ['Accept' => 'application/json']);
    }

    private function handOver(string $order): TestResponse
    {
        return $this->asDriver()->post('/api/orders/signature', ['order_id' => $order.'_1', 'signature_type' => 'patient', 'image' => UploadedFile::fake()->image('signature.png', 20, 20)], ['Accept' => 'application/json']);
    }

    private function as(int $userId): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId]);
    }

    public function test_the_order_is_not_handed_over_until_the_id_was_scanned_and_photographed(): void
    {
        $this->atTheDoor();
        $this->travelTo('2026-12-11 14:30:00');

        // Neither the signature nor the door photo nor a bare "delivered" completes it.
        $this->handOver('33')->assertStatus(409)->assertJsonPath('message', "This order needs an ID check. Scan the customer's ID and take a picture of the front of it before handing the order over.")
            ->assertJsonPath('id_check', ['needed' => true, 'scanned' => false, 'photo' => false, 'done' => false]);
        $this->asDriver()->post('/api/orders/drop_off', ['order_id' => '33_1', 'image' => UploadedFile::fake()->image('door.jpg', 20, 20)], ['Accept' => 'application/json'])->assertStatus(409);
        $this->asDriver()->postJson('/api/orders/update_status', ['order_id' => '33', 'status_id' => 4])->assertStatus(409);
        $this->assertSame(3, (int) DB::table('orders')->where('id', 33)->value('statuse_id'));
        // The order beside it needs no ID and goes as always.
        $this->handOver('31')->assertOk();

        // The scan alone is half of it.
        $this->scanId($this->id())->assertOk()->assertJsonPath('message', 'ID verified: Patient Test. Now take a picture of the front of the ID.')
            ->assertJsonPath('id_check', ['needed' => true, 'scanned' => true, 'photo' => false, 'done' => false]);
        $this->handOver('33')->assertStatus(409)->assertJsonPath('message', "This order needs an ID check. Take a picture of the front of the customer's ID before handing the order over.");

        $this->photo()->assertCreated()->assertJsonPath('message', 'ID photo saved. The order can be handed over.')->assertJsonPath('id_check.done', true);
        $this->handOver('33')->assertOk();
        $this->asDriver()->post('/api/orders/drop_off', ['order_id' => '33_1', 'image' => UploadedFile::fake()->image('door.jpg', 20, 20)], ['Accept' => 'application/json'])->assertOk();

        $order = DB::table('orders')->where('id', 33)->first();
        $this->assertSame([4, 'Patient Test', '2031-05-12', '2026-12-11 14:30:00', 20, '2026-12-11 14:30:00'],
            [(int) $order->statuse_id, $order->id_check_name, substr((string) $order->id_check_expires, 0, 10), $order->id_check_at, (int) $order->id_check_by, $order->id_photo_at]);
        // Nothing else that was on the ID is kept anywhere on the order.
        $this->assertStringNotContainsString('987654321', json_encode($order));
        $this->assertStringNotContainsString('SECRET STREET', json_encode($order));
        $this->assertStringNotContainsString('1960', json_encode($order));
    }

    public function test_the_photo_first_and_the_scan_second_works_too_and_a_new_photo_takes_the_place_of_the_old(): void
    {
        $this->atTheDoor();

        $this->photo()->assertCreated()->assertJsonPath('message', "ID photo saved. Now scan the barcode on the customer's ID.")->assertJsonPath('id_check', ['needed' => true, 'scanned' => false, 'photo' => true, 'done' => false]);
        $first = DB::table('orders')->where('id', 33)->value('id_photo');
        $this->handOver('33')->assertStatus(409)->assertJsonPath('message', "This order needs an ID check. Scan the barcode on the customer's ID before handing the order over.");
        $this->photo()->assertCreated();
        $second = DB::table('orders')->where('id', 33)->value('id_photo');
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);
        $this->assertMatchesRegularExpression('#^customer-ids/33-[A-Za-z0-9]{32}\.jpg$#', $second);

        $this->scanId($this->id())->assertOk()->assertJsonPath('message', 'ID verified: Patient Test. The order can be handed over.');
        $this->handOver('33')->assertOk();
    }

    public function test_an_id_that_does_not_verify_the_customer_is_refused_and_says_why(): void
    {
        $this->atTheDoor();
        $this->travelTo('2026-12-11 14:30:00');

        $this->scanId('33_1')->assertStatus(422)->assertJsonPath('message', "That is not the barcode of a driver's license or ID card. Scan the barcode on the back of the customer's ID.");
        $this->scanId($this->id('MARIA', 'LOPEZ'))->assertStatus(422)
            ->assertJsonPath('message', "This ID is in the name of Maria Lopez. The order is for Patient103 Test. Hand it over only against Patient103 Test's own ID, or message dispatch.");
        $this->scanId($this->id('PATIENT', 'TEST', '12102026'))->assertStatus(422)->assertJsonPath('message', 'This ID expired on Dec 10, 2026. Ask for a valid ID, or message dispatch.');
        $this->assertNull(DB::table('orders')->where('id', 33)->value('id_check_at'));
        $this->handOver('33')->assertStatus(409);
        // An ID that expires today is still good today; capitals and a middle name do not matter.
        $this->scanId($this->id('Patient Q', 'test', '12112026'))->assertOk();

        // Not the driver's order, an order that asks for no ID, an order already closed, and somebody who is not a driver.
        $this->scanId($this->id(), '33', 21)->assertForbidden()->assertJsonPath('message', 'This order is not on your route.');
        $this->photo('33', 21)->assertForbidden();
        $this->scanId($this->id('PATIENT', 'TEST'), '31')->assertStatus(409)->assertJsonPath('message', 'This order does not need an ID check.');
        $this->photo('31')->assertStatus(409);
        DB::table('orders')->where('id', 33)->update(['statuse_id' => 5]);
        $this->scanId($this->id())->assertStatus(409)->assertJsonPath('message', 'This order is already closed.');
        $this->asDispatch()->postJson('/api/orders/id_check', ['order_id' => '33', 'barcode' => $this->id()])->assertForbidden();
        // What is sent has to be a picture.
        $this->photo('33', 20, UploadedFile::fake()->create('id.pdf', 10, 'application/pdf'))->assertStatus(422);
        $this->scanId('')->assertStatus(422);
    }

    public function test_the_drivers_route_says_which_orders_need_the_id_and_how_far_the_check_is(): void
    {
        $this->atTheDoor();
        $this->add('locations', ['user_id' => 20, 'location' => '40.65,-73.95']);
        $orders = function (): array {
            $found = [];
            $walk = function (mixed $value) use (&$walk, &$found): void {
                if (is_array($value)) {
                    foreach ($value['orders'] ?? [] as $order) {
                        if (is_array($order) && isset($order['id'])) {
                            $found[(int) $order['id']] = $order;
                        }
                    }
                    array_map($walk, $value);
                }
            };
            $walk($this->asDriver()->getJson('/api/routes')->assertOk()->json());

            return $found;
        };

        $before = $orders();
        $this->assertSame([1, false, false, false], [$before[33]['id_check'], $before[33]['id_check_scanned'], $before[33]['id_photo_taken'], $before[33]['id_check_done']]);
        $this->assertSame([0, true], [$before[31]['id_check'], $before[31]['id_check_done']]);

        $this->scanId($this->id())->assertOk();
        $this->photo()->assertCreated();
        $after = $orders()[33];
        $this->assertSame([1, true, true, true], [$after['id_check'], $after['id_check_scanned'], $after['id_photo_taken'], $after['id_check_done']]);
        // Where the photo is kept does not travel to the phone.
        $this->assertArrayNotHasKey('id_photo', $after);
        $this->assertStringNotContainsString('customer-ids', json_encode($this->asDriver()->getJson('/api/routes')->json()));
    }

    public function test_the_pharmacy_asks_for_the_check_on_the_order_form_and_sees_the_result_and_the_photo(): void
    {
        $this->atTheDoor();
        $this->travelTo('2026-12-11 14:30:00');

        // The switch is on both forms, and saving the edit form sets it.
        $this->as(40)->get('/orders/1/add')->assertOk()->assertSee('name="id_check" id="id_check"', false)->assertSee('ID check');
        $this->as(40)->get('/orders/1/edit/31')->assertOk()->assertSee('<input type="hidden" name="id_check" value="0">', false)->assertDontSee('name="id_check" id="id_check" checked', false);
        $this->as(40)->get('/orders/1/edit/33')->assertOk()->assertSee('name="id_check" id="id_check" checked', false);
        CustomerIdCheck::ask(31, true);
        $this->assertSame(1, (int) DB::table('orders')->where('id', 31)->value('id_check'));
        CustomerIdCheck::ask(31, false);

        // The order's page: required, then verified with the name on the ID and the picture.
        $this->as(40)->get('/orders/1/show/33')->assertOk()->assertSeeInOrder(['id="id-check"', 'ID check:', 'Required', 'The order cannot be handed over without both.'], false);
        $this->as(40)->get('/orders/1/show/31')->assertOk()->assertDontSee('id="id-check"', false);
        $this->scanId($this->id())->assertOk();
        $this->as(40)->get('/orders/1/show/33')->assertOk()->assertSeeInOrder(['Not finished', 'ID scanned: in the name of <b>Patient Test</b>, valid until May 12, 2031', 'Checked by Dee Driver, Dec 11, 2026 2:30 PM', 'The picture of the front of the ID has not been taken yet.'], false);
        $this->photo()->assertCreated();
        $this->as(40)->get('/orders/1/show/33')->assertOk()->assertSeeInOrder(['Verified', 'Front of the ID, photographed Dec 11, 2026 2:30 PM', 'src="/orders/1/id-photo/33"'], false);

        // The picture itself: the order's pharmacy and QuikMedix managers, and nobody else. It is not in the public folder.
        $picture = $this->as(40)->get('/orders/1/id-photo/33')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', (string) $picture->headers->get('Cache-Control'));
        $this->assertSame(Storage::disk('local')->get(DB::table('orders')->where('id', 33)->value('id_photo')), $picture->getContent());
        $this->asDispatch()->get('/orders/1/id-photo/33')->assertOk();
        $this->as(41)->get('/orders/1/id-photo/33')->assertForbidden();
        $this->as(41)->get('/orders/2/id-photo/33')->assertNotFound();
        $this->add('users', ['id' => 2, 'name' => 'Lee', 'email' => 'lee@example.test', 'phone' => '2', 'role' => 'logist', 'isactive' => 1, 'isblocked' => 0]);
        $this->as(2)->get('/orders/1/id-photo/33')->assertForbidden();
        $this->as(2)->get('/orders/0/show/33')->assertOk()->assertSee('A picture of the front of the ID is on file.')->assertDontSee('/id-photo/33', false);
        $this->as(20)->get('/orders/1/id-photo/33')->assertForbidden();
        $this->as(40)->get('/orders/1/id-photo/31')->assertNotFound();
        $this->get('/images/customer-ids/'.basename((string) DB::table('orders')->where('id', 33)->value('id_photo')))->assertNotFound();
        $this->assertDirectoryDoesNotExist(public_path('customer-ids'));
    }

    public function test_before_the_migration_no_order_asks_for_an_id(): void
    {
        $this->atTheDoor();
        Schema::table('orders', fn ($table) => $table->dropColumn(['id_check', 'id_check_at', 'id_check_by', 'id_check_name', 'id_check_expires', 'id_photo', 'id_photo_at']));
        $this->app->forgetInstance(CustomerIdCheck::class.'.ready');

        $this->scanId($this->id())->assertStatus(503)->assertJsonPath('message', 'ID checks are not set up on the server yet.');
        $this->photo()->assertStatus(503);
        $this->as(40)->get('/orders/1/add')->assertOk()->assertDontSee('name="id_check"', false);
        $this->as(40)->get('/orders/1/edit/33')->assertOk()->assertDontSee('name="id_check"', false);
        $this->as(40)->get('/orders/1/show/33')->assertOk()->assertDontSee('id="id-check"', false);
        $this->as(40)->get('/orders/1/id-photo/33')->assertNotFound();
        $this->handOver('33')->assertOk();
    }
}
