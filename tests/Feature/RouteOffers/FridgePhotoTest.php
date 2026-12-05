<?php

namespace Tests\Feature\RouteOffers;

use App\Actions\FridgePhoto;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * A fridge order travels in the driver's portable fridge. The driver photographs the medication
 * inside it after collecting the order, and the pharmacy sees the photo on the order's page.
 *
 * Order 33 is a fridge order of pharmacy 1 for patient 103; order 31 is not refrigerated.
 */
class FridgePhotoTest extends HubRouteTest
{
    // The driver's route is read with MySQL's own SQL.
    use \Tests\Support\SpeaksMySql;

    private string $public;

    protected function setUp(): void
    {
        parent::setUp();
        // Photos are written under a public folder of the test's own.
        $this->app->usePublicPath($this->public = sys_get_temp_dir().'/qm-fridge-'.uniqid());
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    /** The two orders and the pharmacies' staff. Not in setUp: the inherited tests make orders of their own. */
    private function orders(): void
    {
        $this->order(31, 101, ['delivery_time_id' => 2]);
        $this->order(33, 103, ['delivery_time_id' => 3, 'fridge' => 1]);
        $this->add('users', ['id' => 40, 'name' => 'Pat', 'email' => 'pat@example.test', 'phone' => '40', 'role' => 'medic', 'pharmacy_id' => 1, 'isactive' => 1, 'isblocked' => 0]);
        $this->add('users', ['id' => 41, 'name' => 'Other', 'email' => 'other@example.test', 'phone' => '41', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
    }

    /** The driver takes a route with both orders. */
    private function collect(array $orderIds = [31, 33], int $driverId = 20): void
    {
        $this->orders();
        $offer = $this->publish($orderIds);
        $this->asDriver($driverId)->postJson("/api/route-offers/{$offer->id}/accept")->assertOk();
    }

    private function scan(string $code, int $driverId = 20): TestResponse
    {
        return $this->asDriver($driverId)->postJson('/api/orders/qr_scaned', ['order_id' => $code]);
    }

    private function photo(string $orderId, int $driverId = 20, ?UploadedFile $image = null): TestResponse
    {
        return $this->asDriver($driverId)->post('/api/orders/fridge_photo', ['order_id' => $orderId, 'image' => $image ?? UploadedFile::fake()->image('fridge.jpg', 40, 40)], ['Accept' => 'application/json']);
    }

    /**
     * The fridge order as the driver's route carries it: whether it is refrigerated, and its photo.
     *
     * @return array{0: int, 1: ?string}
     */
    private function orderOnTheRoute(): array
    {
        $this->add('locations', ['user_id' => 20, 'location' => '40.65,-73.95']);
        $found = null;
        array_walk_recursive_orders($this->asDriver()->getJson('/api/routes')->assertOk()->json(), $found);

        return [(int) $found['fridge'], $found['fridge_photo']];
    }

    public function test_the_scan_of_a_fridge_order_asks_for_the_photo_and_the_drivers_packages_keep_asking(): void
    {
        $this->collect();

        $this->scan('31_1')->assertOk()->assertJsonPath('fridge', false)->assertJsonPath('fridge_photo_needed', false);
        // Before the fridge order is collected nothing is asked for it.
        $this->asDriver()->getJson('/api/driver/packages')->assertOk()->assertJsonPath('fridge_photos_needed', []);

        $this->scan('33_1')->assertOk()->assertJsonPath('fridge', true)->assertJsonPath('fridge_photo_needed', true);
        $this->asDriver()->getJson('/api/driver/packages')->assertOk()->assertJsonPath('fridge_photos_needed', [33]);
        // The driver's route carries the order's row, with no photo yet.
        $this->assertSame([1, null], $this->orderOnTheRoute());

        $this->photo('33')->assertCreated();

        $this->assertSame([1, DB::table('orders')->where('id', 33)->value('fridge_photo')], $this->orderOnTheRoute());

        $this->scan('33_1')->assertOk()->assertJsonPath('fridge_photo_needed', false);
        $this->asDriver()->getJson('/api/driver/packages')->assertJsonPath('fridge_photos_needed', []);
    }

    public function test_the_photo_is_saved_and_the_pharmacy_is_told_and_sees_it_on_the_orders_page(): void
    {
        $this->collect();
        $this->scan('33_1')->assertOk();
        $this->travelTo('2026-12-04 18:30:00');

        // The package code works as well as the order's number.
        $saved = $this->photo('33_1')->assertCreated();

        $path = DB::table('orders')->where('id', 33)->value('fridge_photo');
        $this->assertMatchesRegularExpression('#^/images/fridge/[A-Za-z0-9]+\.jpg$#', $path);
        $this->assertFileExists($this->public.$path);
        $saved->assertExactJson(['message' => FridgePhoto::SAVED, 'order_id' => 33, 'fridge_photo' => url($path), 'fridge_photos_needed' => []]);
        $this->assertSame([20, '2026-12-04 18:30:00'], [(int) DB::table('orders')->where('id', 33)->value('fridge_photo_by'), (string) DB::table('orders')->where('id', 33)->value('fridge_photo_at')]);
        // The order itself is as it was: a photo changes no status.
        $this->assertSame(3, (int) DB::table('orders')->where('id', 33)->value('statuse_id'));

        // The staff of the order's pharmacy get a notice that leads to the order; another pharmacy's do not.
        $notice = DB::table('notifications')->get();
        $this->assertSame([40], $notice->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertStringContainsString('Order #33: the driver sent a photo of the medication in the portable fridge.', $notice[0]->text);
        $this->assertSame('/orders/1/show/33', $notice[0]->link);

        $this->app['auth']->forgetGuards();
        $page = $this->actingAs(User::findOrFail(40))->withSession(['user_2fa' => 40])->get('/orders/1/show/33')->assertOk();
        $page->assertSeeInOrder(['Fridge:</b> yes', 'id="fridge-photo"', 'taken by Dee Driver, 12/04/2026 6:30 PM', 'src="'.$path.'" alt="Medication in the portable fridge"'], false);
        $page->assertDontSee('Not taken yet');
    }

    public function test_the_orders_page_says_when_no_photo_was_taken_and_says_nothing_for_other_orders(): void
    {
        $this->orders();
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(40))->withSession(['user_2fa' => 40])->get('/orders/1/show/33')->assertOk()
            ->assertSeeInOrder(['id="fridge-photo"', 'Not taken yet', 'The driver photographs the medication inside the portable fridge after collecting it.'], false);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(40))->withSession(['user_2fa' => 40])->get('/orders/1/show/31')->assertOk()->assertSee('Fridge:</b> no', false)->assertDontSee('id="fridge-photo"', false);
    }

    public function test_a_new_photo_takes_the_place_of_the_earlier_one(): void
    {
        $this->collect();
        $this->scan('33_1')->assertOk();

        $this->photo('33')->assertCreated();
        $first = DB::table('orders')->where('id', 33)->value('fridge_photo');
        $this->photo('33', image: UploadedFile::fake()->image('again.png', 40, 40))->assertCreated();

        $second = DB::table('orders')->where('id', 33)->value('fridge_photo');
        $this->assertNotSame($first, $second);
        $this->assertStringEndsWith('.png', $second);
    }

    public function test_only_a_fridge_order_on_the_drivers_own_route_that_is_still_open_takes_a_photo(): void
    {
        $this->collect();
        $this->scan('33_1')->assertOk();
        $this->scan('31_1')->assertOk();

        $this->photo('31')->assertStatus(409)->assertJsonPath('message', FridgePhoto::NOT_FRIDGE);
        $this->photo('33', 21)->assertForbidden()->assertJsonPath('message', FridgePhoto::NOT_YOURS);
        $this->photo('999')->assertForbidden();
        $this->asDriver()->post('/api/orders/fridge_photo', ['order_id' => '33'], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->photo('33', image: UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        \Laravel\Passport\Passport::actingAs(User::findOrFail(40));
        $this->post('/api/orders/fridge_photo', ['order_id' => '33', 'image' => UploadedFile::fake()->image('fridge.jpg')], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertNull(DB::table('orders')->where('id', 33)->value('fridge_photo'));

        DB::table('orders')->where('id', 33)->update(['statuse_id' => 4]);
        $this->photo('33')->assertStatus(409)->assertJsonPath('message', FridgePhoto::CLOSED);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_delivered_or_unrefrigerated_order_is_not_asked_for(): void
    {
        $this->collect();
        $this->scan('33_1')->assertOk();
        $this->assertSame([33], FridgePhoto::needed(20));

        // Another driver's fridge order is theirs to photograph.
        $this->assertSame([], FridgePhoto::needed(21));
        DB::table('orders')->where('id', 33)->update(['statuse_id' => 4]);
        $this->assertSame([], FridgePhoto::needed(20));
    }

    public function test_before_the_migration_nothing_is_asked_and_the_pages_and_the_scan_still_work(): void
    {
        $this->collect();
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['fridge_photo', 'fridge_photo_at', 'fridge_photo_by']));
        $this->app->forgetInstance(FridgePhoto::class.'.ready');

        $this->scan('33_1')->assertOk()->assertJsonPath('fridge', true)->assertJsonPath('fridge_photo_needed', false);
        $this->asDriver()->getJson('/api/driver/packages')->assertOk()->assertJsonPath('fridge_photos_needed', []);
        $this->photo('33')->assertStatus(503)->assertJsonPath('message', FridgePhoto::NOT_READY);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail(40))->withSession(['user_2fa' => 40])->get('/orders/1/show/33')->assertOk()->assertSee('Fridge:</b> yes', false)->assertDontSee('id="fridge-photo"', false);
    }
}

/** Finds order 33 wherever the routes answer holds it. */
function array_walk_recursive_orders(mixed $value, ?array &$found): void
{
    if (! is_array($value)) {
        return;
    }
    if (isset($value['order']) && is_array($value['order']) && (int) ($value['order']['id'] ?? 0) === 33) {
        $found = $value['order'];

        return;
    }
    foreach ($value as $child) {
        array_walk_recursive_orders($child, $found);
    }
}
