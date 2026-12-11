<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use App\Support\OwnDriverTools;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\InsertsRows;
use Tests\Support\SpeaksMySql;
use Tests\TestCase;

/**
 * Drivers, Process and Routes in a pharmacy's portal belong to the software subscription for
 * pharmacies that deliver with their own drivers (pharmacys.saas). A pharmacy without it does not
 * see them and cannot open them; QuikMedix staff are not affected.
 */
class OwnDriverToolsTest extends TestCase
{
    use InsertsRows;
    use SpeaksMySql;

    /** Pharmacy 2 has no subscription and pharmacy 3 has one. */
    private const int WITHOUT = 2;

    private const int WITH = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->speakMySql();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::spy();
        foreach (['statuses' => 10, 'statuses_copay' => 6, 'delivery_methods' => 2, 'delivery_times' => 4, 'plans' => 1, 'offices' => 1] as $table => $count) {
            for ($id = 1; $id <= $count; $id++) {
                if (! DB::table($table)->where('id', $id)->exists()) {
                    $this->row($table, ['id' => $id]);
                }
            }
        }
        foreach ([self::WITHOUT => 0, self::WITH => 1] as $id => $subscribed) {
            $this->row('pharmacys', ['id' => $id, 'name' => "Pharmacy $id", 'email' => "p$id@example.test", 'phone' => '(718) 555-0100', 'address' => '1 Main St, Brooklyn, NY', 'site' => 'example.test',
                'isactive' => 1, 'isblocked' => 0, 'plan_id' => 1, 'location' => '40.65,-73.95', 'saas' => $subscribed]);
        }
        $people = [1 => ['superadmin', 0], 5 => ['logist', 0], 7 => ['medic', self::WITHOUT], 8 => ['medic', self::WITH], 20 => ['driver', self::WITHOUT], 21 => ['driver', self::WITH],
            22 => ['driver', self::WITH], 30 => ['driver', 0], 40 => ['user', self::WITHOUT], 41 => ['user', self::WITH]];
        foreach ($people as $id => [$role, $pharmacy]) {
            $this->row('users', ['id' => $id, 'name' => ucfirst($role).$id, 'email' => "u$id@example.test", 'role' => $role, 'isactive' => 1, 'isblocked' => 0, 'pharmacy_id' => $pharmacy,
                'location' => '40.7,-74.0', 'work_now' => $id === 22 ? '0' : '1']);
        }
        foreach ([[1, self::WITHOUT, 40, 20], [2, self::WITH, 41, 21]] as [$id, $pharmacy, $patient, $driver]) {
            $this->row('orders', ['id' => $id, 'pharmacy_id' => $pharmacy, 'user_id' => $patient, 'driver_id' => $driver, 'statuse_id' => 3, 'delivery_time_id' => 1, 'delivery_method_id' => 1, 'type_driver' => 2, 'count_bags' => 1]);
            $this->row('routes_priority', ['driver_id' => $driver, 'order_id' => $id, 'type' => 'patient', 'type_id' => $patient, 'priority' => 1]);
        }
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    private function as(int $userId): static
    {
        $this->app['auth']->forgetGuards();
        // Each request reads the switch afresh, as each real request does.
        OwnDriverTools::forget(self::WITHOUT);
        OwnDriverTools::forget(self::WITH);

        return $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId]);
    }

    /**
     * The pages of a pharmacy's portal for its own drivers.
     *
     * @return list<array{0: string, 1: string}> method and address
     */
    private function pages(int $pharmacy, int $driver, int $order): array
    {
        return [
            ['get', "/drivers/$pharmacy/users"], ['get', "/drivers/$pharmacy/users/add"], ['get', "/drivers/$pharmacy/users/edit/$driver"],
            ['post', "/drivers/$pharmacy/users"], ['post', "/drivers/$pharmacy/users/add"], ['post', "/drivers/$pharmacy/users/edit/$driver"],
            ['get', "/process/$pharmacy"], ['get', "/process/$pharmacy/show/$driver"],
            ['get', '/routes-drivers'], ['get', '/routes-list'], ['get', "/routes-list/show/$order"], ['post', "/routes-list/show/$order"],
            ['get', "/routes-list/driver/$driver"], ['post', "/routes-list/driver/$driver"],
            ['get', '/route-templates'], ['post', '/route-templates'], ['get', '/route-templates/1'], ['delete', '/route-templates/1'],
            ['post', '/route-templates/1/items'], ['post', '/route-templates/1/assign'],
        ];
    }

    private function refused(TestResponse $response, string $what): void
    {
        $this->assertSame([403, OwnDriverTools::REFUSAL], [$response->getStatusCode(), $response->exception?->getMessage()], $what);
    }

    public function test_a_pharmacy_without_the_subscription_cannot_open_the_pages_for_its_own_drivers(): void
    {
        $before = [DB::table('users')->count(), DB::table('routes_priority')->count(), DB::table('orders')->where('id', 1)->value('driver_id')];

        foreach ($this->pages(self::WITHOUT, 20, 1) as [$method, $address]) {
            $this->refused($this->as(7)->$method($address, ['save' => 1, 'name' => 'New', 'driver' => 30, 'driver_id' => 30]), "$method $address");
        }
        $this->as(7)->get('/process/'.self::WITHOUT)->assertSee('QuikMedix software subscription for pharmacies that deliver with their own drivers');

        $this->assertSame($before, [DB::table('users')->count(), DB::table('routes_priority')->count(), DB::table('orders')->where('id', 1)->value('driver_id')]);
    }

    public function test_a_pharmacy_with_the_subscription_opens_them_as_before(): void
    {
        foreach ([['/drivers/'.self::WITH.'/users', 'Driver21'], ['/drivers/'.self::WITH.'/users/add', 'name="name"'], ['/drivers/'.self::WITH.'/users/edit/21', 'Driver21'],
            ['/process/'.self::WITH, 'Driver21'], ['/process/'.self::WITH.'/show/21', 'Driver21'], ['/routes-drivers', 'Driver21'], ['/routes-list', ''], ['/routes-list/driver/21', 'Driver21'],
            ['/route-templates', '']] as [$address, $shows]) {
            $page = $this->as(8)->get($address);
            $this->assertSame(200, $page->getStatusCode(), $address.': '.($page->exception?->getMessage() ?? ''));
            if ($shows !== '') {
                $page->assertSee($shows, false);
            }
        }
        // Its own pharmacy only, as before: the subscription opens no one else's drivers.
        $this->as(8)->get('/drivers/'.self::WITHOUT.'/users')->assertForbidden();
        $this->as(8)->get('/process/'.self::WITHOUT)->assertForbidden();
    }

    public function test_quikmedix_staff_are_not_affected(): void
    {
        foreach ([[1, '/drivers/'.self::WITHOUT.'/users'], [1, '/process/'.self::WITHOUT], [1, '/process/'.self::WITHOUT.'/show/20'], [1, '/routes-drivers'], [1, '/routes-list/driver/20'],
            [5, '/routes-drivers'], [5, '/routes-list'], [5, '/route-templates'], [1, '/dispatching'], [5, '/dispatching']] as [$user, $address]) {
            $page = $this->as($user)->get($address);
            $this->assertSame(200, $page->getStatusCode(), "user $user $address: ".($page->exception?->getMessage() ?? ''));
        }
    }

    public function test_the_menu_and_the_dashboard_show_them_only_with_the_subscription(): void
    {
        $without = $this->as(7)->get('/')->assertOk();
        foreach (['id="topnav-own-drivers"', 'id="topnav-own-process"', 'id="topnav-routes"', 'id="topnav-dispatching"', 'id="own-drivers-panel"', 'Available drivers in your area',
            '/drivers/'.self::WITHOUT.'/users', '/process/'.self::WITHOUT, '/routes-drivers', '/dispatching'] as $hidden) {
            $without->assertDontSee($hidden, false);
        }
        // The rest of the portal is as it was.
        foreach (['/orders/'.self::WITHOUT, '/patients/'.self::WITHOUT, '/billing/'.self::WITHOUT, '/delivery-calendar', '/refills'] as $kept) {
            $without->assertSee('href="'.$kept.'"', false);
        }

        $with = $this->as(8)->get('/')->assertOk();
        foreach (['id="topnav-own-drivers"', 'id="topnav-own-process"', 'id="topnav-routes"', 'href="/drivers/'.self::WITH.'/users"', 'href="/process/'.self::WITH.'"', 'href="/routes-drivers"',
            'id="own-drivers-panel"', 'Available drivers in your area'] as $shown) {
            $with->assertSee($shown, false);
        }
        // Its own drivers on shift: one of the two; not a number picked at random.
        $with->assertSee('Your drivers on shift now - <strong>1</strong>', false);
        // The dispatching board has always refused a pharmacy's staff; they are not shown the way to it.
        $with->assertDontSee('id="topnav-dispatching"', false);
        $this->as(8)->get('/dispatching')->assertForbidden();

        $staff = $this->as(1)->get('/orders/'.self::WITHOUT)->assertOk();
        $staff->assertSee('id="topnav-routes"', false)->assertSee('id="topnav-dispatching"', false)->assertSee('href="/route-offers"', false);
    }

    public function test_handing_packages_to_a_quikmedix_driver_stays_open_to_every_pharmacy(): void
    {
        $page = $this->as(7)->get('/drivers/30/packages');

        $this->assertSame(200, $page->getStatusCode(), $page->exception?->getMessage() ?? '');
    }

    public function test_a_manager_turns_the_subscription_on_and_off_on_the_pharmacy_form(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [['formatted_address' => '1 Main St, Brooklyn, NY 11201, USA', 'geometry' => ['location' => ['lat' => 40.65, 'lng' => -73.95]]]]])]);
        $form = ['save' => 1, 'name' => 'Pharmacy 2', 'email' => 'p2@example.test', 'phone' => '(718) 555-0100', 'address' => '1 Main St, Brooklyn, NY', 'site' => 'example.test', 'plan_id' => 1];

        $this->as(1)->get('/pharmacys/edit/'.self::WITHOUT)->assertOk()->assertSee('name="saas"', false)->assertSee('Software subscription (SaaS): own drivers')->assertDontSee('name="saas" id="saas" checked', false);
        $this->as(1)->post('/pharmacys/edit/'.self::WITHOUT, $form + ['saas' => 1])->assertRedirect();

        $this->assertSame(1, (int) DB::table('pharmacys')->where('id', self::WITHOUT)->value('saas'));
        $this->assertSame(['pharmacy subscription', 1, 'Pharmacy #2 (Pharmacy 2): software subscription for own drivers turned on.'],
            array_values((array) DB::table('action_log')->orderByDesc('id')->first(['type', 'action_user_id', 'comment'])));
        $this->assertSame(200, $this->as(7)->get('/drivers/'.self::WITHOUT.'/users')->getStatusCode());
        $this->as(7)->get('/')->assertSee('id="topnav-own-drivers"', false);
        $this->as(1)->get('/pharmacys')->assertOk()->assertSee('>SaaS</span>', false);

        // Saved again without a change, nothing more is recorded; unticked, it is off again.
        $this->as(1)->post('/pharmacys/edit/'.self::WITHOUT, $form + ['saas' => 1])->assertRedirect();
        $this->assertSame(1, DB::table('action_log')->where('type', 'pharmacy subscription')->count());
        $this->as(1)->post('/pharmacys/edit/'.self::WITHOUT, $form)->assertRedirect();
        $this->assertSame([0, 2], [(int) DB::table('pharmacys')->where('id', self::WITHOUT)->value('saas'), DB::table('action_log')->where('type', 'pharmacy subscription')->count()]);
        $this->refused($this->as(7)->get('/drivers/'.self::WITHOUT.'/users'), 'after turning it off');

        // The pharmacy's own staff cannot turn it on for themselves.
        $this->as(8)->post('/pharmacys/edit/'.self::WITHOUT, $form + ['saas' => 1])->assertForbidden();
        $this->as(7)->post('/pharmacys/edit/'.self::WITHOUT, $form + ['saas' => 1])->assertForbidden();
        $this->assertSame(0, (int) DB::table('pharmacys')->where('id', self::WITHOUT)->value('saas'));
    }

    public function test_before_the_migration_has_run_nothing_is_taken_away(): void
    {
        Schema::table('pharmacys', fn (Blueprint $table) => $table->dropColumn('saas'));
        $this->app->forgetInstance(OwnDriverTools::class.'.ready');

        $this->assertSame(200, $this->as(7)->get('/drivers/'.self::WITHOUT.'/users')->getStatusCode());
        $this->as(7)->get('/')->assertOk()->assertSee('id="topnav-own-drivers"', false);
        $this->as(1)->get('/pharmacys/edit/'.self::WITHOUT)->assertOk()->assertDontSee('name="saas"', false);
    }
}
