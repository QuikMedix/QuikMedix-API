<?php

namespace Tests\Feature\Pricing;

use App\Actions\CalculateOrderTariff;
use App\Actions\QuoteDelivery;
use App\Billing\BillingCalendar;
use App\Billing\IssueWeekInvoices;
use App\Exceptions\PriceUnavailable;
use App\Models\User;
use App\Support\NycBoroughs;
use App\Support\PriceTable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InsertsRows;
use Tests\Support\SpeaksMySql;
use Tests\TestCase;

/**
 * Delivery prices by service and destination, set by a Super Admin on a tariff plan.
 *
 * Plan 1 "Standard" has the table in use, and older area prices and markups that must not be
 * added to it. QA Test Pharmacy 2 (Brooklyn) is on it with no prices of its own. Pharmacy 3 is
 * on it with a price of its own; pharmacy 4 is on plan 2, which has no table; pharmacy 5 is on
 * plan 1 and stands in Albany.
 *
 * The map service is faked: it answers the metres in self::$meters for the delivery address.
 */
class DeliveryPriceTableTest extends TestCase
{
    use InsertsRows;
    use SpeaksMySql;

    protected const float MILE = 1609.344;

    /** A customer of QA Test Pharmacy 2 at each kind of address, by user id. */
    private const array PLACES = [
        11 => ['Brooklyn', '40.6782,-73.9442'], 12 => ['Queens', '40.7282,-73.7949'], 13 => ['Manhattan', '40.7831,-73.9712'], 14 => ['the Bronx', '40.8448,-73.8648'],
        15 => ['Staten Island', '40.5795,-74.1502'], 21 => ['Yonkers', '40.9312,-73.8988'], 22 => ['Albany', '42.6526,-73.7562'], 23 => ['Nowhere', null],
    ];

    /** Metres by road the faked map service answers, by "lat,lng" of the destination; null makes it fail. */
    protected static array $meters = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->speakMySql();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        // The older calculation asks MySQL which area holds the address; here an area holds a point when its polygon text is the point's latitude.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('POINT', fn ($latitude, $longitude): string => (string) (float) $latitude);
        $pdo->sqliteCreateFunction('ST_CONTAINS', fn ($polygon, $point): int => (string) $polygon === (string) $point ? 1 : 0);
        Redis::shouldReceive('get')->andReturnUsing(fn (string $key): ?string => $key === 'here_access_token' ? 'test-token' : null);
        Redis::shouldReceive('setex')->andReturn(true);
        config(['dispatch.same_day_minimum' => 0]);

        $older = ['tariff' => 5, 'tariff_area2' => 7, 'tariff_area3' => 9, 'tariff_area_more' => 20, 'tariff_next_day' => 1, 'tariff_same_day' => 2, 'tariff_asap' => 3, 'tariff_after_hours' => 4, 'tariff_fridge' => 2.5, 'order_rate' => 100];
        $this->row('plans', ['id' => 1, 'name' => 'Standard', 'price_table' => json_encode(PriceTable::STANDARD), 'price_table_active' => 1] + $older);
        $this->row('plans', ['id' => 2, 'name' => 'Old plan'] + $older);
        $none = array_fill_keys(['tariff', 'tariff_area2', 'tariff_area3', 'tariff_area_more', 'tariff_next_day', 'tariff_same_day', 'tariff_asap', 'tariff_after_hours', 'tariff_fridge'], null);
        $pharmacy = ['isactive' => 1, 'isblocked' => 0, 'copay_bill' => '1', 'balance' => 0, 'location' => '40.6501,-73.9496', 'address' => '900 Flatbush Ave, Brooklyn'] + $none;
        $this->row('pharmacys', ['id' => 2, 'name' => 'QA Test Pharmacy 2', 'plan_id' => 1] + $pharmacy);
        $this->row('pharmacys', ['id' => 3, 'name' => 'Own Price Pharmacy', 'plan_id' => 1, 'tariff' => 6, 'tariff_same_day' => 2.5] + $pharmacy);
        $this->row('pharmacys', ['id' => 4, 'name' => 'Old Plan Pharmacy', 'plan_id' => 2] + $pharmacy);
        $this->row('pharmacys', ['id' => 5, 'name' => 'Albany Pharmacy', 'plan_id' => 1, 'location' => '42.6526,-73.7562'] + $pharmacy);
        $this->row('users', ['id' => 1, 'name' => 'Root', 'email' => 'root@example.test', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 2, 'name' => 'Adam', 'email' => 'adam@example.test', 'role' => 'admin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 7, 'name' => 'Mia', 'email' => 'mia@example.test', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        foreach (self::PLACES as $id => [$name, $location]) {
            $this->row('users', ['id' => $id, 'name' => $name, 'last_name' => 'Patient', 'email' => "p$id@example.test", 'role' => 'user', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0,
                'primary_address' => 1, 'location' => $location, 'address' => "1 Main St, $name", 'zip' => '10000']);
        }
        $this->row('delivery_methods', ['id' => 1, 'name' => 'Hand to patient']);
        foreach ([1 => 'Next day', 2 => 'Same day', 3 => 'ASAP', 4 => 'Urgent'] as $id => $name) {
            $this->row('delivery_times', ['id' => $id, 'name' => $name]);
        }
        foreach ([1 => 'Ready for pickup', 4 => 'Delivered', 7 => 'Hub'] as $id => $name) {
            $this->row('statuses', ['id' => $id, 'name' => $name]);
        }

        self::$meters = ['40.9312,-73.8988' => 12.4 * self::MILE, '42.6526,-73.7562' => 150 * self::MILE];
        Http::preventStrayRequests();
        Http::fake(['router.hereapi.com/*' => function (\Illuminate\Http\Client\Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $asked);
            $meters = self::$meters[$asked['destination']] ?? null;

            return $meters === null ? Http::response(['title' => 'Service unavailable'], 503) : Http::response(['routes' => [['sections' => [['summary' => ['length' => $meters, 'duration' => 900]]]]]]);
        }]);
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    /** An order as the forms and the saved row describe it. */
    protected function order(int $patient, int $service, array $more = []): object
    {
        return (object) ($more + ['id' => null, 'pharmacy_id' => 2, 'user_id' => $patient, 'delivery_time_id' => $service, 'fridge' => 0, 'type_driver' => 1, 'extra_charge_driver' => 0, 'created' => now()->toDateTimeString()]);
    }

    protected function fee(int $patient, int $service, array $more = []): float
    {
        return app(QuoteDelivery::class)->forOrder($this->order($patient, $service, $more));
    }

    protected function saved(array $order): object
    {
        $id = $this->row('orders', $order + ['pharmacy_id' => 2, 'statuse_id' => 1, 'delivery_method_id' => 1, 'type_driver' => 1, 'fridge' => 0, 'extra_charge_driver' => 0, 'copay' => 0, 'statuse_copay' => '1',
            'invoice_payed' => '0', 'created' => now()->toDateTimeString(), 'count_bags' => 1]);

        return DB::table('orders')->where('id', $id)->first();
    }

    protected function as(int $userId): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId]);
    }

    protected function askQuote(array $form, int $pharmacy = 2, int $as = 7): TestResponse
    {
        return $this->as($as)->postJson("/orders/$pharmacy/quote", $form);
    }

    protected function routingRequests(): int
    {
        return Http::recorded(fn ($request): bool => str_contains($request->url(), 'router.hereapi.com'))->count();
    }

    /**
     * @return array<string, array{int, int, float}>
     */
    public static function ninePrices(): array
    {
        return [
            'Manhattan, Next Day' => [13, 1, 8.50], 'Manhattan, Same Day' => [13, 2, 12.00], 'Manhattan, ASAP' => [13, 3, 25.00],
            'Brooklyn, Next Day' => [11, 1, 8.00], 'Brooklyn, Same Day' => [11, 2, 12.00], 'Brooklyn, ASAP' => [11, 3, 25.00],
            'Queens, Next Day' => [12, 1, 8.00], 'the Bronx, Next Day' => [14, 1, 8.00], 'Staten Island, Next Day' => [15, 1, 8.00],
            'up to 50 miles, Next Day' => [21, 1, 9.00], 'up to 50 miles, Same Day' => [21, 2, 15.00], 'up to 50 miles, ASAP' => [21, 3, 30.00],
            'over 50 miles, Next Day' => [22, 1, 11.00], 'over 50 miles, Same Day' => [22, 2, 20.00], 'over 50 miles, ASAP' => [22, 3, 40.00],
        ];
    }

    #[DataProvider('ninePrices')]
    public function test_each_service_price_is_the_whole_fee_of_the_first_attempt(int $patient, int $service, float $price): void
    {
        // The plan's older area price ($5 to $20) and service markup ($1 to $3) are not added again.
        $this->assertSame($price, $this->fee($patient, $service));
        $quote = app(QuoteDelivery::class)->quote($this->order($patient, $service));
        $this->assertSame([true, 'table', $price, 'Plan Standard: price table', 1], [$quote['ok'], $quote['pricing'], $quote['fee'], $quote['source'], count($quote['lines'])]);
    }

    public function test_each_of_the_five_boroughs_is_a_city_row_without_asking_for_a_distance_and_manhattan_has_its_own(): void
    {
        foreach ([11 => 'Brooklyn', 12 => 'Queens', 13 => 'Manhattan', 14 => 'The Bronx', 15 => 'Staten Island'] as $patient => $borough) {
            $quote = app(QuoteDelivery::class)->quote($this->order($patient, 2));
            $this->assertSame([12.00, $borough === 'Manhattan' ? 'manh' : 'nyc', null, "NYC ($borough), Same Day"], [$quote['fee'], $quote['zone'], $quote['miles'], $quote['lines'][0]['label']], $borough);
        }
        // Manhattan's own row is its own price: raised, it moves Manhattan and no other borough.
        DB::table('plans')->where('id', 1)->update(['price_table' => json_encode(['manh' => [1 => 9.75, 2 => 13, 3 => 26, 'a2' => 6, 'a3' => 6]] + PriceTable::STANDARD)]);
        $this->assertSame([9.75, 8.0, 8.0], [$this->fee(13, 1), $this->fee(11, 1), $this->fee(14, 1)]);
        $this->assertSame(0, $this->routingRequests());
        // Places next to the city are not in it.
        foreach (['40.9312,-73.8988' => 'Yonkers', '40.7178,-74.0431' => 'Jersey City', '40.7268,-73.6343' => 'Garden City', '0,0' => 'no place', '' => 'nothing'] as $location => $name) {
            $this->assertNull(NycBoroughs::of($location), $name);
        }
        $this->assertSame(['Queens', 'Staten Island', 'the Bronx'], [NycBoroughs::of('40.6054,-73.7551'), NycBoroughs::of('40.5083,-74.2365'), NycBoroughs::of('40.9005,-73.9060')]);
    }

    public function test_an_address_in_the_city_is_the_nyc_row_however_far_the_pickup_pharmacy_is(): void
    {
        // The pharmacy handing over the package is in Albany, some 160 driving miles from Staten Island.
        self::$meters['40.5795,-74.1502'] = 160 * self::MILE;
        $this->row('users', ['id' => 31, 'name' => 'Island', 'email' => 'p31@example.test', 'role' => 'user', 'pharmacy_id' => 5, 'primary_address' => 1, 'location' => '40.5795,-74.1502']);

        $quote = app(QuoteDelivery::class)->quote($this->order(31, 3, ['pharmacy_id' => 5]));

        $this->assertSame([25.00, 'nyc'], [$quote['fee'], $quote['zone']]);
        $this->assertSame(0, $this->routingRequests());
    }

    /**
     * @return array<string, array{float, float, string}>
     */
    public static function aroundFiftyMiles(): array
    {
        return [
            '49.99 miles' => [49.99 * self::MILE, 9.00, 'near'],
            'exactly 50.00 miles' => [50.00 * self::MILE, 9.00, 'near'],
            '50.01 miles' => [50.01 * self::MILE, 11.00, 'far'],
            // The map service answers whole metres: the last metre inside 50 miles and the first one outside.
            '80,467 metres' => [80467.0, 9.00, 'near'],
            '80,468 metres' => [80468.0, 11.00, 'far'],
            // 50.004 miles would read "50.00" when rounded; it is compared as measured.
            '50.004 miles' => [50.004 * self::MILE, 11.00, 'far'],
        ];
    }

    #[DataProvider('aroundFiftyMiles')]
    public function test_outside_the_city_the_driving_distance_from_the_pickup_pharmacy_picks_the_band(float $meters, float $price, string $zone): void
    {
        self::$meters['40.9312,-73.8988'] = $meters;

        $quote = app(QuoteDelivery::class)->quote($this->order(21, 1));

        $this->assertSame([$price, $zone], [$quote['fee'], $quote['zone']]);
        $this->assertEqualsWithDelta($meters / self::MILE, $quote['miles'], 0.0000001);
        // Asked of the map service by road, from the pharmacy's own place and not from a hub.
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'transportMode=car&origin=40.6501,-73.9496&destination=40.9312,-73.8988'));
    }

    public function test_the_distance_is_from_the_pharmacy_even_when_the_order_goes_through_a_hub(): void
    {
        $this->row('offices', ['id' => 1, 'name' => 'Bronx Hub', 'address' => '1 Hub Way', 'location' => '40.8200,-73.9000', 'phone' => '1']);
        $order = $this->saved(['user_id' => 21, 'delivery_time_id' => 1, 'statuse_id' => 7]);

        $this->assertSame(9.00, app(CalculateOrderTariff::class)->handle($order));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'origin=40.6501,-73.9496&'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '40.8200'));
    }

    public function test_refrigerated_after_hours_extra_charge_and_the_pharmacys_own_driver_keep_their_rules(): void
    {
        // Refrigerated: the plan's fridge markup on top of the cell; the pharmacy's own fridge price where it has one.
        $this->assertSame(12.00 + 2.5, $this->fee(11, 2, ['fridge' => 1]));
        DB::table('pharmacys')->where('id', 2)->update(['tariff_fridge' => 4]);
        $quote = app(QuoteDelivery::class)->quote($this->order(21, 3, ['fridge' => 1, 'extra_charge_driver' => 1.25]));
        $this->assertSame(30.00 + 4 + 1.25, $quote['fee']);
        $this->assertSame(['Outside NYC, 12.40 driving miles (up to 50), ASAP', 'Refrigerated package', 'Extra charge on this order'], array_column($quote['lines'], 'label'));
        // The fridge price of its own does not take the pharmacy off the table.
        $this->assertTrue(PriceTable::appliesTo(DB::table('pharmacys')->find(2), DB::table('plans')->find(1)));

        // A lone Same Day order is the Same Day cell: the fee quoted does not turn into the ASAP price at the end of a slow day.
        config(['dispatch.same_day_minimum' => 5]);
        $this->assertSame(12.00, $this->fee(11, 2));
        config(['dispatch.same_day_minimum' => 0]);

        // After Hours is not in the table: area price and After Hours markup as before (outside every area: $20 + $4), and the fridge.
        $after = app(QuoteDelivery::class)->quote($this->order(11, 4, ['fridge' => 1]));
        $this->assertSame([20 + 4 + 4.0, 'plan', 'Plan Standard: After Hours price (area price and After Hours markup)'], [$after['fee'], $after['pricing'], $after['source']]);
        // The pharmacy's own driver: the area price alone, as before.
        $own = app(QuoteDelivery::class)->quote($this->order(11, 2, ['type_driver' => 2, 'fridge' => 1]));
        $this->assertSame([20.0, 'plan'], [$own['fee'], $own['pricing']]);
    }

    public function test_a_pharmacy_with_prices_of_its_own_keeps_them_and_a_plan_without_a_table_prices_as_before(): void
    {
        $this->row('users', ['id' => 41, 'email' => 'p41@example.test', 'role' => 'user', 'pharmacy_id' => 3, 'primary_address' => 1, 'location' => '40.6782,-73.9442']);
        $this->row('users', ['id' => 42, 'email' => 'p42@example.test', 'role' => 'user', 'pharmacy_id' => 4, 'primary_address' => 1, 'location' => '40.6782,-73.9442']);

        // Its own Same Day markup ($2.50) on the plan's price for an address outside its areas ($20): not the table's $12.
        $own = app(QuoteDelivery::class)->quote($this->order(41, 2, ['pharmacy_id' => 3]));
        $this->assertSame([22.5, 'plan', "Own Price Pharmacy's own prices"], [$own['fee'], $own['pricing'], $own['source']]);
        $old = app(QuoteDelivery::class)->quote($this->order(42, 2, ['pharmacy_id' => 4]));
        $this->assertSame([22.0, 'plan', 'Plan Old plan: area price and service markup'], [$old['fee'], $old['pricing'], $old['source']]);
        $this->assertSame(0, $this->routingRequests());

        // A table that is saved but not switched on prices nobody.
        DB::table('plans')->where('id', 1)->update(['price_table_active' => 0]);
        $this->assertSame(21.0, $this->fee(11, 1));
    }

    public function test_an_order_that_cannot_be_verified_is_not_priced_and_says_what_is_missing(): void
    {
        // No place on the map for the address.
        $none = app(QuoteDelivery::class)->quote($this->order(23, 1));
        $this->assertSame([false, ['the delivery address on the map (open the customer and save the address again)']], [$none['ok'], $none['missing']]);
        $this->assertArrayNotHasKey('fee', $none);
        // The map service is down: no band is guessed, although the straight line is plainly short.
        self::$meters['40.9312,-73.8988'] = null;
        $down = app(QuoteDelivery::class)->quote($this->order(21, 1));
        $this->assertSame([false, ['the driving distance from QA Test Pharmacy 2 to the delivery address (the map service did not answer; try again)']], [$down['ok'], $down['missing']]);
        // The pharmacy has no place on the map.
        DB::table('pharmacys')->where('id', 2)->update(['location' => '']);
        $this->assertSame(['the location of QA Test Pharmacy 2 on the map (save the pharmacy\'s address again)'], app(QuoteDelivery::class)->quote($this->order(22, 1))['missing']);
        // Inside the city nothing of that is needed.
        $this->assertSame(8.00, $this->fee(11, 1));
        DB::table('pharmacys')->where('id', 2)->update(['location' => '40.6501,-73.9496']);

        // Saving a price: an error that says what is missing, and at delivery no price rather than $0.
        $order = $this->saved(['user_id' => 21, 'delivery_time_id' => 1]);
        try {
            app(CalculateOrderTariff::class)->handle($order);
            $this->fail('An order whose distance is unknown was priced.');
        } catch (PriceUnavailable $problem) {
            $this->assertStringContainsString('the driving distance from QA Test Pharmacy 2', $problem->getMessage());
        }
        $this->assertNull(app(CalculateOrderTariff::class)->orNull($order));
        $this->assertNull(DB::table('orders')->where('id', $order->id)->value('quote_fee'));

        // Tried again once the map service answers: priced. The failure was not remembered.
        self::$meters['40.9312,-73.8988'] = 12.4 * self::MILE;
        $this->assertSame(9.00, app(CalculateOrderTariff::class)->handle($order));
        // A distance that answers nothing usable is a failure too.
        self::$meters['42.6526,-73.7562'] = 0;
        $this->assertFalse(app(QuoteDelivery::class)->quote($this->order(22, 1))['ok']);
    }

    public function test_the_order_form_is_answered_by_the_same_calculation(): void
    {
        $this->askQuote(['user' => 21, 'delivery_time' => 2, 'fridge' => 1, 'type_driver' => 1, 'extra_charge_driver' => 0])->assertOk()->assertExactJson([
            'ok' => true, 'fee' => 17.5, 'pricing' => 'table', 'source' => 'Plan Standard: price table',
            'lines' => [['label' => 'Outside NYC, 12.40 driving miles (up to 50), Same Day', 'amount' => 15], ['label' => 'Refrigerated package', 'amount' => 2.5]],
        ]);
        $this->askQuote(['user' => 11, 'delivery_time' => 1])->assertOk()->assertJsonPath('fee', 8);
        // Nothing chosen yet, an address not on the map, and the map service down: each says so, none is a price.
        $this->askQuote(['delivery_time' => 1])->assertStatus(422)->assertExactJson(['ok' => false, 'missing' => ['a customer: choose one to see the delivery fee']]);
        $this->askQuote(['user' => 23, 'delivery_time' => 1])->assertStatus(422)->assertJsonPath('missing.0', 'the delivery address on the map (open the customer and save the address again)')->assertJsonMissingPath('fee');
        self::$meters['42.6526,-73.7562'] = null;
        $this->askQuote(['user' => 22, 'delivery_time' => 1])->assertStatus(422)->assertJsonPath('ok', false);
        // Another pharmacy's customer, and another pharmacy's staff.
        $this->row('users', ['id' => 41, 'email' => 'p41@example.test', 'role' => 'user', 'pharmacy_id' => 3, 'location' => '40.6782,-73.9442']);
        $this->askQuote(['user' => 41, 'delivery_time' => 1])->assertStatus(422)->assertJsonPath('missing.0', 'a customer of this pharmacy');
        $this->askQuote(['user' => 41, 'delivery_time' => 1], 3)->assertForbidden();
        // A pharmacy priced the older way gets its fee from the same place: a number, never "NaN".
        $this->askQuote(['user' => 41, 'delivery_time' => 2], 3, 1)->assertOk()->assertJsonPath('fee', 22.5)->assertJsonPath('pricing', 'plan');

        $edited = $this->saved(['user_id' => 11, 'delivery_time_id' => 1, 'medic_id' => 7]);
        foreach (['/orders/2/add', "/orders/2/edit/{$edited->id}"] as $form) {
            $page = $this->as(7)->get($form)->assertOk();
            $page->assertSee('id="tariff" data-state="idle"', false)->assertSee('id="tariff-detail"', false)->assertSee('id="tariff-retry"', false)->assertSee('/js/order-quote.js', false)
                ->assertSee("function start() { OrderQuote.start(document, window, { url: '/orders/2/quote'", false)->assertDontSee('#tariff b', false);
            // Started once, when the page is ready, and not from inside another handler.
            $this->assertSame(1, substr_count($page->getContent(), 'OrderQuote.start('));
        }
    }

    public function test_the_fee_quoted_is_the_fee_saved_and_the_fee_billed_with_a_copay_and_a_refrigerated_package(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $quoted = $this->askQuote(['user' => 21, 'delivery_time' => 2, 'fridge' => 1, 'type_driver' => 1, 'extra_charge_driver' => 0])->assertOk()->json('fee');
        $this->assertSame(17.5, $quoted);

        // The order is made on the order form, refrigerated, with a $20 co-pay.
        $this->as(7)->post('/orders/2/add', ['save' => 1, 'user' => 21, 'count_bags' => 1, 'copay' => '20', 'fridge' => 1, 'delivery_method' => 1, 'delivery_time' => 2, 'type_driver' => 1,
            'rx_id' => ['1234567'], 'rf_id' => ['0'], 'rx_date' => ['2026-12-10'], 'rx_count' => [1]])->assertRedirect()->assertSessionHasNoErrors();
        $order = DB::table('orders')->orderByDesc('id')->first();
        $this->assertSame([21, 17.5, 'near', 12.4, 20.0], [(int) $order->user_id, (float) $order->quote_fee, $order->quote_zone, round((float) $order->quote_miles, 4), (float) $order->copay]);
        $this->assertSame('Plan Standard: Outside NYC, 12.40 driving miles (up to 50), Same Day $15.00 + Refrigerated package $2.50', $order->quote_basis);
        $this->assertEmpty($order->tariff);
        // The form's question and the saved order used one measurement: the distance was asked for once.
        $this->assertSame(1, $this->routingRequests());
        $this->as(7)->get("/orders/2/show/{$order->id}")->assertOk()->assertSeeInOrder(['Delivery fee:', '$17.50', 'quoted', 'Plan Standard: Outside NYC, 12.40 driving miles'], false);

        // Before it is delivered the prices are raised and the road gets longer: the order keeps the fee it was quoted.
        DB::table('plans')->where('id', 1)->update(['price_table' => json_encode(['nyc' => [1 => 80, 2 => 120, 3 => 250], 'near' => [1 => 90, 2 => 150, 3 => 300], 'far' => [1 => 110, 2 => 200, 3 => 400]]), 'tariff_fridge' => 9]);
        \Illuminate\Support\Facades\Cache::flush();
        self::$meters['40.9312,-73.8988'] = 70 * self::MILE;
        $requests = $this->routingRequests();
        $saved = app(CalculateOrderTariff::class)->orNull(DB::table('orders')->where('id', $order->id)->first());
        $this->assertSame($quoted, $saved);
        $this->assertSame($requests, $this->routingRequests());
        // Delivered, the co-pay collected by the driver; the price is saved as the delivery code saves it.
        DB::table('orders')->where('id', $order->id)->update(['statuse_id' => 4, 'finish' => now(), 'tariff' => $saved, 'statuse_copay' => '3']);
        $this->assertTrue(\App\Support\CopayStatus::isCollected('3'));

        // A new order of the same kind is priced by the new table: only the quoted one was held.
        $this->assertSame(200.0 + 9, $this->fee(21, 2, ['fridge' => 1]));

        // The weekly invoice (made the Tuesday after) bills the saved price, with the co-pay kept apart from it.
        $this->travelTo('2026-12-15 12:00:00');
        $week = BillingCalendar::lastClosedWeek(now());
        $made = IssueWeekInvoices::handle($week['from'], $week['to'], 2);
        $this->assertSame([[IssueWeekInvoices::MADE, 1, 0]], array_map(fn (array $result): array => [$result['outcome'], $result['lines'], $result['unpriced']], $made));
        $invoice = DB::table('billing_invoices')->where('pharmacy_id', 2)->first();
        // The pharmacy is charged the fee less the co-pay the driver took for it, never less than nothing: $17.50 - $20.00.
        $this->assertSame([1, 17.5, 20.0, 0.0], [(int) $invoice->line_count, (float) $invoice->charges, (float) $invoice->copay_credit, (float) $invoice->total]);
        $this->assertSame(17.5, (float) DB::table('orders')->where('id', $order->id)->value('tariff'));
        // Making the invoice does not touch the balance.
        $this->assertSame(0.0, (float) DB::table('pharmacys')->where('id', 2)->value('balance'));
    }

    public function test_an_order_changed_before_delivery_is_quoted_again_and_one_already_priced_keeps_its_price(): void
    {
        $order = $this->saved(['user_id' => 21, 'delivery_time_id' => 1]);
        $this->assertNull(app(QuoteDelivery::class)->remember($order->id));
        $this->assertSame(9.0, (float) DB::table('orders')->where('id', $order->id)->value('quote_fee'));

        // Made ASAP and refrigerated: a new fee, from the distance measured the first time.
        $requests = $this->routingRequests();
        DB::table('orders')->where('id', $order->id)->update(['delivery_time_id' => 3, 'fridge' => 1]);
        $this->assertSame(32.5, app(CalculateOrderTariff::class)->handle(DB::table('orders')->where('id', $order->id)->first()));
        $this->assertSame([32.5, $requests], [(float) DB::table('orders')->where('id', $order->id)->value('quote_fee'), $this->routingRequests()]);

        // History: an order delivered and priced before the table was switched on is billed at the price saved on it.
        $old = $this->saved(['user_id' => 11, 'delivery_time_id' => 2, 'statuse_id' => 4, 'finish' => '2026-11-20 12:00:00', 'tariff' => 6.75]);
        $this->travelTo('2026-12-15 12:00:00');
        $week = BillingCalendar::weekOf(Carbon::parse('2026-11-20', BillingCalendar::TIMEZONE));
        IssueWeekInvoices::handle($week['from'], $week['to'], 2);
        $this->assertSame([['2026-11-16', 6.75]], DB::table('billing_invoices')->where('pharmacy_id', 2)->get()->map(fn (object $invoice): array => [substr((string) $invoice->week_from, 0, 10), (float) $invoice->charges])->all());
        $this->assertSame([6.75, null], [(float) DB::table('orders')->where('id', $old->id)->value('tariff'), DB::table('orders')->where('id', $old->id)->value('quote_fee')]);
    }

    public function test_the_weekly_invoice_prices_what_had_no_price_at_the_door_and_waits_for_what_still_cannot_be_priced(): void
    {
        // Delivered while the map service did not answer: the order outside the city could not be priced, and was left without a price.
        self::$meters['40.9312,-73.8988'] = null;
        $far = $this->saved(['user_id' => 21, 'delivery_time_id' => 1, 'statuse_id' => 4, 'finish' => '2026-12-05 12:00:00', 'tariff' => null]);
        $tariff = fn (object $order): ?float => ($saved = DB::table('orders')->where('id', $order->id)->value('tariff')) === null ? null : (float) $saved;
        $this->travelTo('2026-12-08 12:00:00');
        $week = BillingCalendar::lastClosedWeek(now());
        $run = fn (array $week): array => array_map(fn (array $result): array => [$result['outcome'], $result['lines'], $result['total'], $result['unpriced']], IssueWeekInvoices::handle($week['from'], $week['to'], 2));

        // It is not billed at $0 or at a guess: no invoice is made for it, and nothing is changed.
        $this->assertSame([[IssueWeekInvoices::NOTHING, 0, 0.0, 1]], $run($week));
        $this->assertSame([0, null, 0.0], [DB::table('billing_invoices')->count(), $tariff($far), (float) DB::table('pharmacys')->where('id', 2)->value('balance')]);

        // Once the map service answers, the next run prices it and makes the invoice.
        self::$meters['40.9312,-73.8988'] = 12.4 * self::MILE;
        $this->assertSame([[IssueWeekInvoices::MADE, 1, 9.0, 0]], $run($week));
        $this->assertSame([9.0, 0.0], [$tariff($far), (float) DB::table('pharmacys')->where('id', 2)->value('balance')]);

        // The week after: one order that can be priced where it is and one that cannot. The first is priced and invoiced;
        // the other is left out of that invoice, without a price.
        \Illuminate\Support\Facades\Cache::flush();
        self::$meters['40.9312,-73.8988'] = null;
        $fine = $this->saved(['user_id' => 11, 'delivery_time_id' => 1, 'statuse_id' => 4, 'finish' => '2026-12-09 13:00:00', 'tariff' => null]);
        $stuck = $this->saved(['user_id' => 21, 'delivery_time_id' => 1, 'statuse_id' => 4, 'finish' => '2026-12-09 14:00:00', 'tariff' => null]);
        $this->travelTo('2026-12-15 12:00:00');
        $this->assertSame([[IssueWeekInvoices::MADE, 1, 8.0, 1]], $run(BillingCalendar::lastClosedWeek(now())));
        $this->assertSame([8.0, null], [$tariff($fine), $tariff($stuck)]);
    }

    public function test_a_super_admin_edits_the_table_on_the_tariff_plan_and_sees_who_keeps_their_own_prices_before_switching_it_on(): void
    {
        DB::table('plans')->where('id', 1)->update(['price_table' => null, 'price_table_active' => 0]);
        $form = ['save' => 1, 'name' => 'Standard', 'order_rate' => 100, 'tariff' => 5, 'tariff_next_day' => 1, 'tariff_same_day' => 2, 'tariff_asap' => 3, 'tariff_after_hours' => 4, 'tariff_fridge' => 2.5,
            'tariff_area2' => 7, 'tariff_area3' => 9, 'tariff_area_more' => 20];
        $table = ['manh' => [1 => '8.50', 2 => '12.00', 3 => '25.00', 'a2' => '6.00', 'a3' => '6.00'], 'nyc' => [1 => '8.00', 2 => '12.00', 3 => '25.00', 'a2' => '6.00', 'a3' => '6.00'],
            'near' => [1 => '9.00', 2 => '15.00', 3 => '30.00', 'a2' => '7.00', 'a3' => '7.00'], 'far' => [1 => '11.00', 2 => '20.00', 3 => '40.00', 'a2' => '9.00', 'a3' => '9.00']];

        // The editor: the standard prices to begin with, and each pharmacy on the plan with the price in force and its source.
        $page = $this->as(1)->get('/settings/plans/1/edit')->assertOk();
        $page->assertSeeInOrder(['Delivery prices by service and destination (USD)', 'Next Day', 'Same Day', 'ASAP', '2nd attempt', '3rd attempt',
            '<td>Manhattan</td>', 'name="price_table[manh][1]" value="8.50"', 'name="price_table[manh][3]" value="25.00"', 'name="price_table[manh][a2]" value="6.00"', 'name="price_table[manh][a3]" value="6.00"',
            'Brooklyn, Queens, the Bronx and Staten Island', 'name="price_table[nyc][1]" value="8.00"', 'name="price_table[nyc][3]" value="25.00"', 'name="price_table[nyc][a2]" value="6.00"',
            'Outside NYC, up to 50 driving miles', 'name="price_table[near][2]" value="15.00"', 'name="price_table[near][a2]" value="7.00"', 'name="price_table[near][a3]" value="7.00"',
            'Outside NYC, over 50 driving miles', 'name="price_table[far][3]" value="40.00"', 'name="price_table[far][a2]" value="9.00"', 'name="price_table[far][a3]" value="9.00"',
            'They are not saved on this plan yet.', 'Not in use', 'Pharmacies on this plan'], false);
        $page->assertSeeInOrder(['data-pharmacy="5" data-priced-by="table"', 'data-pharmacy="3" data-priced-by="own"', 'Its own prices', 'Area 1 price: <strong>$6.00</strong>', "pharmacy's own", 'Area 2 price: <strong>$7.00</strong>', 'plan',
            'Same Day markup: <strong>$2.50</strong>', "pharmacy's own", 'data-pharmacy="2" data-priced-by="table"', 'This table', 'I have seen which pharmacies keep their own prices'], false);

        // Switched on without having seen them: the prices are saved, the table stays off, and the page says why.
        $this->as(1)->post('/settings/plans/1/edit', $form + ['price_table' => $table, 'price_table_active' => 1])->assertRedirect('settings/plans/1/edit');
        $plan = DB::table('plans')->find(1);
        $this->assertSame([PriceTable::STANDARD, 0, 1], [PriceTable::of($plan), (int) $plan->price_table_active, (int) $plan->price_table_by]);
        $this->as(1)->get('/settings/plans/1/edit')->assertOk()->assertSee('the table was not switched on: 1 pharmacy on this plan has prices of their own and would keep them (Own Price Pharmacy)');
        $this->assertSame(21.0, $this->fee(11, 1));

        // Seen, and a price changed by hand.
        $table['nyc'][1] = '8.50';
        $this->as(1)->post('/settings/plans/1/edit', $form + ['price_table' => $table, 'price_table_active' => 1, 'conflicts_seen' => 1])->assertRedirect('settings/plans');
        $this->assertTrue(PriceTable::active(DB::table('plans')->find(1)));
        $this->assertSame(8.5, $this->fee(11, 1));
        $this->as(1)->get('/settings/plans')->assertOk()->assertSeeInOrder(['Price table', 'Standard', 'In use'], false);
        $this->as(1)->get('/settings/plans/1/edit')->assertOk()->assertSee('name="price_table[nyc][1]" value="8.50"', false)->assertSee('In use')->assertDontSee('I have seen which pharmacies keep their own prices');

        // A price that is no price is refused, and what was saved stays.
        $this->as(1)->post('/settings/plans/1/edit', $form + ['price_table' => ['nyc' => [1 => '-1']] + $table, 'price_table_active' => 1])->assertRedirect('settings/plans/1/edit');
        $this->as(1)->get('/settings/plans/1/edit')->assertOk()->assertSee('The delivery price table was not saved. Enter a price from 0 to 9999.99 for Next Day, Brooklyn, Queens, the Bronx and Staten Island.');
        $this->assertSame(8.5, PriceTable::of(DB::table('plans')->find(1))['nyc'][1]);
        // So is a table that leaves out what going back costs, or Manhattan.
        $without = $table;
        unset($without['far']['a3']);
        $this->as(1)->post('/settings/plans/1/edit', $form + ['price_table' => $without, 'price_table_active' => 1])->assertRedirect('settings/plans/1/edit');
        $this->as(1)->get('/settings/plans/1/edit')->assertOk()->assertSee('Enter a price from 0 to 9999.99 for 3rd attempt, Outside NYC, over 50 driving miles.');
        $this->as(1)->post('/settings/plans/1/edit', $form + ['price_table' => array_diff_key($table, ['manh' => 1]), 'price_table_active' => 1])->assertRedirect('settings/plans/1/edit');
        $this->as(1)->get('/settings/plans/1/edit')->assertOk()->assertSee('Enter a price from 0 to 9999.99 for Next Day, Manhattan.');
        // A repeat price is changed like any other.
        $this->as(1)->post('/settings/plans/1/edit', $form + ['price_table' => ['near' => ['a2' => '7.25'] + $table['near']] + $table, 'price_table_active' => 1])->assertRedirect('settings/plans');
        $this->assertSame([7.25, 7.0], [PriceTable::of(DB::table('plans')->find(1))['near']['a2'], PriceTable::of(DB::table('plans')->find(1))['near']['a3']]);

        // Only a Super Admin changes the table: an admin sees it and saves the rest of the plan.
        $this->as(2)->get('/settings/plans/1/edit')->assertOk()->assertSee('Only a Super Admin changes these prices.')->assertSee('name="price_table[nyc][1]" value="8.50" aria-label="Next Day, Brooklyn, Queens, the Bronx and Staten Island" disabled', false);
        $table['nyc'][1] = '1.00';
        $this->as(2)->post('/settings/plans/1/edit', ['tariff' => 5.5] + $form + ['price_table' => $table, 'price_table_active' => 0])->assertRedirect('settings/plans');
        $plan = DB::table('plans')->find(1);
        $this->assertSame([5.5, 8.5, 1], [(float) $plan->tariff, PriceTable::of($plan)['nyc'][1], (int) $plan->price_table_active]);

        // Switched off again by the Super Admin: the older prices are back.
        $this->as(1)->post('/settings/plans/1/edit', $form + ['price_table' => $table, 'price_table_active' => 0])->assertRedirect('settings/plans');
        $this->assertSame(21.0, $this->fee(11, 1));
    }

    public function test_a_new_plan_can_be_made_with_the_table_for_one_pharmacy_first(): void
    {
        $this->as(1)->get('/settings/plans/add')->assertOk()->assertSee('name="price_table[far][3]" value="40.00"', false)->assertDontSee('Pharmacies on this plan');
        $this->as(1)->post('/settings/plans/add', ['save' => 1, 'name' => 'Standard 2027', 'order_rate' => 100, 'tariff' => 5, 'tariff_next_day' => 1, 'tariff_same_day' => 2, 'tariff_asap' => 3, 'tariff_after_hours' => 4,
            'tariff_fridge' => 2.5, 'tariff_area2' => 7, 'tariff_area3' => 9, 'tariff_area_more' => 20, 'price_table' => PriceTable::STANDARD, 'price_table_active' => 1])->assertRedirect('settings/plans');
        $plan = DB::table('plans')->where('name', 'Standard 2027')->first();
        $this->assertTrue(PriceTable::active($plan));

        // QA Test Pharmacy 2 alone is moved to it; the pharmacy on the old plan is not touched by it.
        DB::table('plans')->where('id', 1)->update(['price_table_active' => 0]);
        DB::table('pharmacys')->where('id', 2)->update(['plan_id' => $plan->id]);
        $this->assertSame(12.0, $this->fee(11, 2));
        $this->row('users', ['id' => 42, 'email' => 'p42@example.test', 'role' => 'user', 'pharmacy_id' => 4, 'primary_address' => 1, 'location' => '40.6782,-73.9442']);
        $this->assertSame(22.0, $this->fee(42, 2, ['pharmacy_id' => 4]));
    }

    public function test_the_tariff_map_shows_the_prices_in_force(): void
    {
        $this->as(1)->get('/pharmacys/tariff_map/2')->assertOk()->assertSeeInOrder(['id="price-table-in-force"', 'Delivery prices in force: the price table of plan Standard', '2nd attempt', '3rd attempt', '<td>Manhattan</td>', '$8.50', '$12.00', '$25.00', '$6.00', '$6.00',
            'Brooklyn, Queens, the Bronx and Staten Island', '$8.00', 'Outside NYC, up to 50 driving miles', '$7.00', '$7.00', 'Outside NYC, over 50 driving miles', '$40.00', '$9.00', '$9.00'], false);
        $this->as(1)->get('/pharmacys/tariff_map/3')->assertOk()->assertSee("Delivery prices in force: Own Price Pharmacy's own prices", false)->assertSee('Area 1 price $6.00, Same Day markup $2.50');
        $this->as(1)->get('/pharmacys/tariff_map/4')->assertOk()->assertDontSee('id="price-table-in-force"', false);
    }

    public function test_before_the_migration_everything_is_priced_as_before(): void
    {
        Schema::table('orders', fn ($table) => $table->dropColumn(['quote_fee', 'quote_zone', 'quote_miles', 'quote_key', 'quote_basis']));
        Schema::table('plans', fn ($table) => $table->dropColumn(['price_table', 'price_table_active', 'price_table_by', 'price_table_at']));
        $this->app->forgetInstance(PriceTable::class.'.ready');

        $order = $this->saved(['user_id' => 11, 'delivery_time_id' => 1]);
        $this->assertSame(21.0, app(CalculateOrderTariff::class)->handle($order));
        $this->assertNull(app(QuoteDelivery::class)->remember($order->id));
        $this->as(1)->get('/settings/plans/1/edit')->assertOk()->assertDontSee('Delivery prices by service and destination');
        $this->as(1)->get('/settings/plans')->assertOk();
        $this->askQuote(['user' => 11, 'delivery_time' => 1])->assertOk()->assertJsonPath('fee', 21)->assertJsonPath('pricing', 'plan');
    }
}
