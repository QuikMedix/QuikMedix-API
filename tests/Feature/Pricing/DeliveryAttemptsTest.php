<?php

namespace Tests\Feature\Pricing;

use App\Actions\CalculateOrderTariff;
use App\Billing\BillingCalendar;
use App\Billing\IssueWeekInvoices;
use App\Models\User;
use App\Support\OrderAttempts;
use App\Support\PriceTable;
use Chatify\Facades\ChatifyMessenger as Chatify;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Tests\Support\FakesSms;
use Tests\Support\InsertsRows;

/**
 * Repeat attempts: the service price for the first time a driver goes to the door, and the
 * destination's repeat price once for each time the driver has to go back, whatever the service.
 *
 * Built on the price table's test: plan 1 "Standard" with the standard table in use, QA Test
 * Pharmacy 2 on it, customers 11 to 15 in the five boroughs (13 in Manhattan), 21 in Yonkers
 * (12.4 miles), 22 in Albany (150 miles). Dee Driver (20) delivers; Lou (5) is dispatch.
 *
 * An attempt ends the way it does in use: the driver's app reports the customer unavailable or
 * the order refused and dispatch confirms it, or the driver's photo completes the delivery.
 */
class DeliveryAttemptsTest extends DeliveryPriceTableTest
{
    use FakesSms;
    use InsertsRows;

    private string $publicFolder;

    protected function setUp(): void
    {
        parent::setUp();
        // Delivery photos are written under a public folder of the test's own.
        $this->publicFolder = sys_get_temp_dir().'/qm-attempts-'.uniqid();
        $this->app->usePublicPath($this->publicFolder);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->publicFolder.'/images/*/*') ?: [] as $file) {
            unlink($file);
        }
        parent::tearDown();
    }

    /** The people and the statuses a delivery needs; called by the tests of this class. */
    private function crew(): void
    {
        $this->fakeSms();
        // A report from the door is passed on in the dispatch chat; nothing is pushed to a chat service here.
        Chatify::partialMock()->shouldReceive('push')->andReturn(true)->byDefault();
        $this->row('users', ['id' => 20, 'name' => 'Dee', 'last_name' => 'Driver', 'email' => 'dee@example.test', 'phone' => '7185550120', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 5, 'name' => 'Lou', 'last_name' => 'Dispatch', 'email' => 'lou@example.test', 'role' => 'logist', 'isactive' => 1, 'isblocked' => 0]);
        foreach ([3 => 'On the way', 8 => 'Patient unavailable', 9 => 'Refused', 10 => 'Returned'] as $id => $name) {
            $this->row('statuses', ['id' => $id, 'name' => $name]);
        }
        $this->row('locations', ['user_id' => 20, 'location' => '40.7000,-73.9500']);
        DB::table('notifications')->delete();
    }

    /** An order of QA Test Pharmacy 2 on Dee's route, on its way to the customer. */
    private function onTheWay(int $patient, int $service, array $more = []): int
    {
        $order = $this->saved($more + ['user_id' => $patient, 'delivery_time_id' => $service, 'statuse_id' => 3, 'driver_id' => 20, 'signature' => 0]);
        $this->goesOut($order->id, $patient);

        return (int) $order->id;
    }

    /** The order is put on the driver's route again, as it is after the hub took it back. */
    private function goesOut(int $order, ?int $patient = null): void
    {
        $patient ??= (int) DB::table('orders')->where('id', $order)->value('user_id');
        DB::table('orders')->where('id', $order)->update(['statuse_id' => 3, 'driver_id' => 20, 'finish' => null]);
        DB::table('routes_priority')->where('order_id', $order)->delete();
        $this->row('routes_priority', ['driver_id' => 20, 'order_id' => $order, 'type' => 'patient', 'type_id' => $patient, 'type_pay' => 1, 'pay_value' => 4, 'priority' => 1]);
    }

    private function asDriver(): static
    {
        $this->app['auth']->forgetGuards();
        Passport::actingAs(User::findOrFail(20));

        return $this;
    }

    /** The driver reports it from the door and dispatch confirms it with the pharmacy: 8 unavailable, 9 refused. */
    private function fails(int $order, int $status = 8): void
    {
        $report = $this->asDriver()->postJson('/api/orders/update_status', ['order_id' => (string) $order, 'status_id' => $status, 'note' => 'Nobody answered'])->assertOk()->assertJsonPath('pending_approval', true);
        $this->as(5)->post("/orders/2/exceptions/$order/".$report->json('exception_id').'/approve', ['pharmacy_approval' => 1, 'statuse' => $status])->assertSessionHasNoErrors();
        $this->assertSame($status, (int) DB::table('orders')->where('id', $order)->value('statuse_id'));
    }

    /** The driver's photo at the door completes the delivery (the signature is there already). */
    private function delivered(int $order): void
    {
        DB::table('orders')->where('id', $order)->update(['signature_photo' => '/images/signature/signed.png', 'signature_type' => 'Patient']);
        $this->asDriver()->post('/api/orders/drop_off', ['order_id' => $order.'_1', 'image' => UploadedFile::fake()->image('door.jpg', 60, 40)], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(4, (int) DB::table('orders')->where('id', $order)->value('statuse_id'));
    }

    private function tariff(int $order): ?float
    {
        $tariff = DB::table('orders')->where('id', $order)->value('tariff');

        return $tariff === null ? null : (float) $tariff;
    }

    /** @return list<array{int, string, ?float}> number, outcome and charge of each attempt */
    private function attempts(int $order): array
    {
        return DB::table('order_attempts')->where('order_id', $order)->orderBy('number')->get()
            ->map(fn (object $attempt): array => [(int) $attempt->number, $attempt->outcome, $attempt->charge === null ? null : (float) $attempt->charge])->all();
    }

    public function test_a_manhattan_asap_order_costs_25_then_31_then_37(): void
    {
        $this->crew();
        $order = $this->onTheWay(13, 3);

        // Nobody home: the first attempt is charged the service price.
        $this->fails($order);
        $this->assertSame(25.0, $this->tariff($order));
        $this->assertSame([[1, 'unavailable', 25.0]], $this->attempts($order));

        // The driver goes back and the customer refuses it: the repeat price once.
        $this->goesOut($order);
        $this->fails($order, 9);
        $this->assertSame(31.0, $this->tariff($order));

        // And back a third time, when it is delivered.
        $this->goesOut($order);
        $this->delivered($order);
        $this->assertSame(37.0, $this->tariff($order));
        $this->assertSame([[1, 'unavailable', 25.0], [2, 'refused', 6.0], [3, 'delivered', 6.0]], $this->attempts($order));
        $this->assertSame(['Plan Standard: NYC (Manhattan), ASAP $25.00', 'Plan Standard: 2nd attempt, Manhattan $6.00', 'Plan Standard: 3rd attempt, Manhattan $6.00'],
            DB::table('order_attempts')->where('order_id', $order)->orderBy('number')->pluck('basis')->all());
        $this->assertSame([20, 20, 20], DB::table('order_attempts')->where('order_id', $order)->orderBy('number')->pluck('driver_id')->map(fn ($id): int => (int) $id)->all());

        // The photo sent once more does not make a fourth attempt.
        $this->asDriver()->post('/api/orders/drop_off', ['order_id' => $order.'_1', 'image' => UploadedFile::fake()->image('door.jpg', 60, 40)], ['Accept' => 'application/json']);
        $this->assertCount(3, $this->attempts($order));
        $this->assertSame(37.0, $this->tariff($order));
    }

    public function test_an_order_delivered_the_first_time_costs_its_service_price_and_no_more(): void
    {
        $this->crew();
        foreach ([[13, 1, 8.5], [11, 1, 8.0], [21, 2, 15.0], [22, 3, 40.0]] as [$patient, $service, $price]) {
            $order = $this->onTheWay($patient, $service);
            $this->delivered($order);
            $this->assertSame($price, $this->tariff($order));
            $this->assertSame([[1, 'delivered', $price]], $this->attempts($order));
        }
    }

    public function test_the_repeat_price_is_the_destinations_whatever_the_service_and_a_fourth_attempt_costs_what_the_third_does(): void
    {
        $this->crew();
        // Each destination, each with a different service: the repeat price does not follow the service.
        foreach ([[13, 1, 8.5, 6.0, 'Manhattan'], [11, 2, 12.0, 6.0, 'Brooklyn, Queens, the Bronx and Staten Island'], [14, 3, 25.0, 6.0, 'Brooklyn, Queens, the Bronx and Staten Island'],
            [21, 1, 9.0, 7.0, 'Outside NYC, up to 50 driving miles'], [21, 3, 30.0, 7.0, 'Outside NYC, up to 50 driving miles'], [22, 2, 20.0, 9.0, 'Outside NYC, over 50 driving miles']] as [$patient, $service, $price, $repeat, $row]) {
            $order = $this->onTheWay($patient, $service);
            $this->fails($order);
            $this->goesOut($order);
            $this->delivered($order);
            $this->assertSame($price + $repeat, $this->tariff($order), "$row, service $service");
            $this->assertSame("Plan Standard: 2nd attempt, $row $".number_format($repeat, 2), DB::table('order_attempts')->where('order_id', $order)->where('number', 2)->value('basis'));
        }

        // The 2nd and the 3rd attempt have a price each; a 4th is priced as a 3rd.
        DB::table('plans')->where('id', 1)->update(['price_table' => json_encode(['far' => [1 => 11, 2 => 20, 3 => 40, 'a2' => 9, 'a3' => 10.5]] + PriceTable::STANDARD)]);
        $order = $this->onTheWay(22, 1);
        foreach ([8, 9, 8] as $status) {
            $this->fails($order, $status);
            $this->goesOut($order);
        }
        $this->delivered($order);
        $this->assertSame([[1, 'unavailable', 11.0], [2, 'refused', 9.0], [3, 'unavailable', 10.5], [4, 'delivered', 10.5]], $this->attempts($order));
        $this->assertSame(41.0, $this->tariff($order));
        $this->assertSame('Plan Standard: 4th attempt (priced as a 3rd attempt), Outside NYC, over 50 driving miles $10.50', DB::table('order_attempts')->where('order_id', $order)->where('number', 4)->value('basis'));
    }

    public function test_the_fridge_surcharge_and_the_extra_charge_are_in_the_first_attempt_only(): void
    {
        $this->crew();
        $order = $this->onTheWay(21, 2, ['fridge' => 1, 'extra_charge_driver' => 3]);
        $this->fails($order);
        // $15 Same Day up to 50 miles + $2.50 refrigerated + $3 extra.
        $this->assertSame(20.5, $this->tariff($order));
        $this->goesOut($order);
        $this->delivered($order);
        $this->assertSame([[1, 'unavailable', 20.5], [2, 'delivered', 7.0]], $this->attempts($order));
        $this->assertSame(27.5, $this->tariff($order));
    }

    public function test_an_attempt_charged_keeps_its_charge_when_the_table_changes(): void
    {
        $this->crew();
        $order = $this->onTheWay(11, 1);
        $this->fails($order);
        $this->goesOut($order);
        $this->fails($order);
        $this->assertSame(14.0, $this->tariff($order));

        // Every price is raised before the third attempt: the order keeps its quoted fee and what its second attempt cost.
        DB::table('plans')->where('id', 1)->update(['price_table' => json_encode(array_map(fn (array $row): array => array_map(fn (float $price): float => $price * 2, $row), PriceTable::STANDARD))]);
        $this->goesOut($order);
        $this->delivered($order);
        $this->assertSame([[1, 'unavailable', 8.0], [2, 'unavailable', 6.0], [3, 'delivered', 12.0]], $this->attempts($order));
        $this->assertSame(26.0, $this->tariff($order));
        // Worked out again for the invoice, it is the same.
        $this->assertSame(26.0, app(CalculateOrderTariff::class)->handle(DB::table('orders')->where('id', $order)->first()));
    }

    public function test_orders_the_table_does_not_price_have_their_attempts_listed_and_no_repeat_price(): void
    {
        $this->crew();
        // A pharmacy with a Same Day markup of its own ($2.50), and one on a plan without a table ($2); the address is in neither's areas ($20).
        foreach ([3 => [22.5, "Own Price Pharmacy's own prices"], 4 => [22.0, 'Plan Old plan: area price and service markup']] as $pharmacy => [$price, $source]) {
            $this->row('users', ['id' => 60 + $pharmacy, 'email' => "p6$pharmacy@example.test", 'role' => 'user', 'pharmacy_id' => $pharmacy, 'primary_address' => 1, 'location' => '40.6782,-73.9442']);
            $order = $this->onTheWay(60 + $pharmacy, 2, ['pharmacy_id' => $pharmacy]);
            $report = $this->asDriver()->postJson('/api/orders/update_status', ['order_id' => (string) $order, 'status_id' => 8])->assertOk();
            $this->as(5)->post("/orders/$pharmacy/exceptions/$order/".$report->json('exception_id').'/approve', ['pharmacy_approval' => 1, 'statuse' => 8])->assertSessionHasNoErrors();
            // The older calculation prices the failed delivery as it always did.
            $this->assertSame($price, $this->tariff($order));
            $this->goesOut($order);
            $this->delivered($order);
            $this->assertSame($price, $this->tariff($order));
            $this->assertSame([[1, 'unavailable', $price], [2, 'delivered', 0.0]], $this->attempts($order));
            $this->assertSame("2nd attempt: no repeat-attempt price. $source.", DB::table('order_attempts')->where('order_id', $order)->where('number', 2)->value('basis'));
        }

        // After Hours is not in the table: the area price and its markup, and no repeat price.
        $order = $this->onTheWay(11, 4);
        $this->fails($order);
        $this->goesOut($order);
        $this->delivered($order);
        $this->assertSame(24.0, $this->tariff($order));
        $this->assertSame([[1, 'unavailable', 24.0], [2, 'delivered', 0.0]], $this->attempts($order));

        // A failed delivery priced the older way keeps its own older sum: the Same Day markup, with no look at how many Same Day orders the day had.
        config(['dispatch.same_day_minimum' => 5]);
        $order = $this->onTheWay(64, 2, ['pharmacy_id' => 4]);
        $report = $this->asDriver()->postJson('/api/orders/update_status', ['order_id' => (string) $order, 'status_id' => 8])->assertOk();
        $this->as(5)->post("/orders/4/exceptions/$order/".$report->json('exception_id').'/approve', ['pharmacy_approval' => 1, 'statuse' => 8])->assertSessionHasNoErrors();
        $this->assertSame(22.0, $this->tariff($order));
    }

    public function test_an_order_quoted_before_manhattan_had_its_own_row_keeps_its_fee_and_pays_manhattans_repeat_price(): void
    {
        $this->crew();
        DB::table('plans')->where('id', 1)->update(['price_table' => json_encode(['manh' => [1 => 8.5, 2 => 12, 3 => 25, 'a2' => 6.5, 'a3' => 6.75]] + PriceTable::STANDARD)]);
        $order = $this->onTheWay(13, 1);
        // As it was quoted then: by the one row of the five boroughs, $8.00.
        app(CalculateOrderTariff::class)->handle(DB::table('orders')->where('id', $order)->first());
        DB::table('orders')->where('id', $order)->update(['quote_zone' => 'nyc', 'quote_fee' => 8, 'quote_basis' => 'Plan Standard: NYC (Manhattan), Next Day $8.00']);

        $this->fails($order);
        $this->goesOut($order);
        $this->delivered($order);
        // The fee quoted is held; going back is priced where the address is.
        $this->assertSame([[1, 'unavailable', 8.0], [2, 'delivered', 6.5]], $this->attempts($order));
        $this->assertSame('Plan Standard: 2nd attempt, Manhattan $6.50', DB::table('order_attempts')->where('order_id', $order)->where('number', 2)->value('basis'));
        $this->assertSame(14.5, $this->tariff($order));
    }

    public function test_an_order_that_cannot_be_priced_yet_keeps_its_attempts_and_is_priced_with_them_later(): void
    {
        $this->crew();
        // The map service does not answer for this address outside the city.
        self::$meters['40.9312,-73.8988'] = null;
        $order = $this->onTheWay(21, 1);
        $this->fails($order);
        $this->goesOut($order);
        $this->delivered($order);
        $this->assertNull($this->tariff($order));
        $this->assertSame([[1, 'unavailable', null], [2, 'delivered', null]], $this->attempts($order));
        $this->as(7)->get("/orders/2/show/$order")->assertOk()->assertSeeInOrder(['id="order-attempts"', 'not priced yet', 'not priced yet', 'Total for 2 attempts', 'not priced yet', 'An attempt is priced as soon as'], false);

        // The distance can be had again: the order is priced with both attempts (the weekly invoice does this before it is made).
        self::$meters['40.9312,-73.8988'] = 12.4 * self::MILE;
        $this->assertSame(16.0, app(CalculateOrderTariff::class)->handle(DB::table('orders')->where('id', $order)->first()));
        $this->assertSame([[1, 'unavailable', 9.0], [2, 'delivered', 7.0]], $this->attempts($order));
    }

    public function test_marking_an_order_delivered_by_hand_is_the_attempt_that_delivered_it_and_only_once(): void
    {
        $this->crew();
        $order = $this->onTheWay(13, 2);
        $this->fails($order);
        $this->goesOut($order);

        // The pharmacy's staff set it to Delivered on the order's page.
        $this->as(1)->post("/orders/2/status/$order", ['statuse' => 4])->assertSessionHasNoErrors();
        $this->assertSame([4, 18.0], [(int) DB::table('orders')->where('id', $order)->value('statuse_id'), $this->tariff($order)]);
        $this->assertSame([[1, 'unavailable', 12.0], [2, 'delivered', 6.0]], $this->attempts($order));
        $this->assertSame([20, 1], [(int) DB::table('order_attempts')->where('order_id', $order)->where('number', 2)->value('driver_id'), (int) DB::table('order_attempts')->where('order_id', $order)->where('number', 2)->value('recorded_by')]);

        // Put back and set to Delivered again: it was delivered once.
        $this->as(1)->post("/orders/2/status/$order", ['statuse' => 3])->assertSessionHasNoErrors();
        $this->as(1)->post("/orders/2/status/$order", ['statuse' => 4])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->attempts($order));
        $this->assertSame(18.0, $this->tariff($order));

        // Returned to the pharmacy is no attempt: the order costs what its attempts did.
        $returned = $this->onTheWay(11, 1);
        $this->fails($returned);
        $this->as(1)->post("/orders/2/status/$returned", ['statuse' => 3])->assertSessionHasNoErrors();
        $this->as(1)->post("/orders/2/status/$returned", ['statuse' => 10])->assertSessionHasNoErrors();
        $this->assertSame([[1, 'unavailable', 8.0]], $this->attempts($returned));
        $this->assertSame(8.0, $this->tariff($returned));
    }

    public function test_the_order_page_shows_each_attempt_and_its_charge_to_the_pharmacy_and_to_quikmedix_and_the_weekly_invoice_bills_each_attempt(): void
    {
        $this->crew();
        $this->travelTo('2026-12-11 09:00:00');
        $order = $this->onTheWay(13, 3);
        $this->fails($order);
        $this->travelTo('2026-12-12 10:30:00');
        $this->goesOut($order);
        $this->fails($order, 9);
        $this->travelTo('2026-12-13 15:45:00');
        $this->goesOut($order);
        $this->delivered($order);

        $rows = [];
        foreach ([7 => 'the pharmacy', 5 => 'dispatch', 1 => 'the super admin'] as $viewer => $who) {
            $page = $this->as($viewer)->get("/orders/2/show/$order")->assertOk();
            $page->assertSeeInOrder(['id="order-attempts"', 'Delivery attempts and charges',
                '<td>1st</td>', '12/11/2026 9:00 AM', 'Customer unavailable', 'Dee Driver', '$25.00', 'Plan Standard: NYC (Manhattan), ASAP $25.00',
                '<td>2nd</td>', '12/12/2026 10:30 AM', 'Refused', 'Dee Driver', '$6.00', 'Plan Standard: 2nd attempt, Manhattan $6.00',
                '<td>3rd</td>', '12/13/2026 3:45 PM', 'Delivered', 'Dee Driver', '$6.00', 'Plan Standard: 3rd attempt, Manhattan $6.00',
                'Total for 3 attempts', 'id="order-attempts-total">$37.00'], false);
            $page->assertSeeInOrder(['Delivery fee:', '$37.00', 'saved on the order'], false)->assertDontSee('id="order-attempts-saved"', false);
            preg_match('#<table class="table table-sm mb-2" id="order-attempts-table">.*?</table>#s', (string) $page->getContent(), $table);
            $rows[$who] = $table[0];
        }
        // The same rows, whoever reads them.
        $this->assertSame($rows['the pharmacy'], $rows['dispatch']);
        $this->assertSame($rows['the pharmacy'], $rows['the super admin']);
        // The driver sees the order and not what the pharmacy is charged for it.
        $this->as(20)->get("/orders/2/show/$order")->assertOk()->assertDontSee('id="order-attempts"', false);
        // An order nobody has been out with has no such block.
        $waiting = $this->saved(['user_id' => 11, 'delivery_time_id' => 1]);
        $this->as(7)->get("/orders/2/show/{$waiting->id}")->assertOk()->assertDontSee('id="order-attempts"', false);

        // A second order, delivered the first time.
        $once = $this->onTheWay(11, 1);
        $this->delivered($once);

        // The weekly invoice bills each attempt by itself, on the day it was made: together, each order's total.
        $this->travelTo('2026-12-15 12:00:00');
        $week = BillingCalendar::lastClosedWeek(now());
        IssueWeekInvoices::handle($week['from'], $week['to'], 2);
        $billed = fn (int $id): array => DB::table('billing_invoice_lines')->where('order_id', $id)->where('kind', 'attempt')->orderBy('number')->get()
            ->map(fn (object $line): array => [(int) $line->number, $line->outcome, substr((string) $line->happened_at, 0, 10), (float) $line->amount])->all();
        $this->assertSame([[1, 'unavailable', '2026-12-11', 25.0], [2, 'refused', '2026-12-12', 6.0], [3, 'delivered', '2026-12-13', 6.0]], $billed($order));
        $this->assertSame([[1, 'delivered', '2026-12-13', 8.0]], $billed($once));
        $invoice = DB::table('billing_invoices')->where('pharmacy_id', 2)->first();
        $this->assertSame([4, 45.0], [(int) $invoice->line_count, (float) $invoice->charges]);

        // A fee changed by hand since is said beside the attempts: the invoice takes the saved one.
        DB::table('orders')->where('id', $once)->update(['tariff' => 5]);
        $this->as(7)->get("/orders/2/show/$once")->assertOk()->assertSeeInOrder(['id="order-attempts-total">$8.00', 'id="order-attempts-saved"', 'is $5.00.'], false);
    }

    public function test_a_table_saved_before_is_given_manhattan_and_the_repeat_prices_and_keeps_what_was_typed(): void
    {
        $this->crew();
        // As saved before this: three rows of three prices, the city's Next Day raised by hand to $10.
        $old = ['nyc' => [1 => 10, 2 => 12, 3 => 25], 'near' => [1 => 9, 2 => 15, 3 => 30], 'far' => [1 => 11, 2 => 20, 3 => 40]];
        DB::table('plans')->where('id', 1)->update(['price_table' => json_encode($old)]);
        DB::table('plans')->where('id', 2)->update(['price_table' => json_encode(['far' => ['a2' => 4.5] + $old['far']] + $old)]);

        // Until the migration runs the table is still whole: Manhattan is priced by the city's row, as it was, and going back costs nothing more.
        $this->assertTrue(PriceTable::active(DB::table('plans')->find(1)));
        $this->assertSame([10.0, 10.0], [$this->fee(13, 1), $this->fee(11, 1)]);
        $before = $this->onTheWay(12, 1);
        $this->fails($before);
        $this->goesOut($before);
        $this->delivered($before);
        $this->assertSame([[1, 'unavailable', 10.0], [2, 'delivered', 0.0]], $this->attempts($before));

        $migration = require database_path('migrations/2026_12_15_000000_create_order_attempts.php');
        $migration->up();
        $this->assertSame(['manh' => [1 => 8.5, 2 => 12.0, 3 => 25.0, 'a2' => 6.0, 'a3' => 6.0], 'nyc' => [1 => 10.0, 2 => 12.0, 3 => 25.0, 'a2' => 6.0, 'a3' => 6.0],
            'near' => [1 => 9.0, 2 => 15.0, 3 => 30.0, 'a2' => 7.0, 'a3' => 7.0], 'far' => [1 => 11.0, 2 => 20.0, 3 => 40.0, 'a2' => 9.0, 'a3' => 9.0]], PriceTable::of(DB::table('plans')->find(1)));
        // A repeat price that was there stays; a plan without a table gets none; run again, nothing moves.
        $this->assertSame([4.5, 9.0], [PriceTable::of(DB::table('plans')->find(2))['far']['a2'], PriceTable::of(DB::table('plans')->find(2))['far']['a3']]);
        $saved = DB::table('plans')->pluck('price_table', 'id')->all();
        $migration->up();
        $this->assertSame($saved, DB::table('plans')->pluck('price_table', 'id')->all());
        // The attempts already written were kept.
        $this->assertCount(2, $this->attempts($before));

        $this->assertSame([8.5, 10.0], [$this->fee(13, 1), $this->fee(11, 1)]);
        $after = $this->onTheWay(12, 2);
        $this->fails($after);
        $this->goesOut($after);
        $this->delivered($after);
        $this->assertSame(18.0, $this->tariff($after));
    }

    public function test_before_the_migration_deliveries_are_priced_and_completed_as_before(): void
    {
        $this->crew();
        Schema::drop('order_attempts');
        $this->app->forgetInstance(OrderAttempts::class.'.ready');

        $order = $this->onTheWay(13, 3);
        $this->fails($order);
        $this->assertSame(25.0, $this->tariff($order));
        $this->goesOut($order);
        $this->delivered($order);
        $this->assertSame(25.0, $this->tariff($order));
        $this->as(7)->get("/orders/2/show/$order")->assertOk()->assertDontSee('id="order-attempts"', false);
        $this->as(1)->post("/orders/2/status/$order", ['statuse' => 3])->assertSessionHasNoErrors();
        $this->as(1)->post("/orders/2/status/$order", ['statuse' => 4])->assertSessionHasNoErrors();
        $this->assertSame(25.0, $this->tariff($order));
    }
}
