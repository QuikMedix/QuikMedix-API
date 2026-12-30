<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\Support\InsertsRows;
use Tests\Support\MakesPdf;
use Tests\Support\SpeaksMySql;
use Tests\TestCase;

/**
 * Upload Delivery Slip on a pharmacy's Orders page: a PDF goes to /import/{pharmacy}/order,
 * which shows a review screen and makes the order when that screen is sent.
 *
 * Reported from QA Test Pharmacy 2 on 2026-12-09: a one-page PDF that was not the pharmacy
 * system's slip answered 500, because the reading took fixed positions of that one layout.
 */
class DeliverySlipImportTest extends TestCase
{
    use InsertsRows;
    use MakesPdf;
    use SpeaksMySql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->speakMySql();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        $this->row('pharmacys', ['id' => 2, 'name' => 'QA Test Pharmacy 2', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 7, 'name' => 'Mia', 'email' => 'mia@example.test', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('delivery_methods', ['id' => 1, 'name' => 'Hand to patient']);
        foreach ([1 => 'Next day', 2 => 'Same day', 3 => 'ASAP', 4 => 'Urgent'] as $id => $name) {
            $this->row('delivery_times', ['id' => $id, 'name' => $name]);
        }
        $this->row('statuses', ['id' => 1, 'name' => 'Ready for pickup']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    private function send(array $form): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail(7))->withSession(['user_2fa' => 7])->post('/import/2/order', $form);
    }

    /** The slip the pharmacy system prints: the address, the phones, the patient, and one prescription between the two headings. */
    private function slip(): string
    {
        $lines = [[30, 760, '12 Court St APT 4B, Brooklyn, NY 11201'], [30, 748, 'Ph#: (718) 555-0101'], [30, 736, 'Cell#: (917) 555-0102']];
        foreach (range(3, 10) as $filler) {
            $lines[] = [300, 760 - $filler * 4, "line $filler"];
        }
        array_push($lines, [30, 700, 'DOE, JANE'], [30, 690, 'Date'], [50, 690, 'Rx#'], [110, 690, 'Rf#'],
            [12, 678, '12/01/2026'], [50, 678, '1234567'], [110, 678, '00'], [200, 678, 'AMOXICILLIN 500MG'],
            [30, 640, 'Total Rx Count:'], [200, 640, '$12.50']);

        return $this->pdfBytes($lines);
    }

    public function test_a_pdf_that_is_not_the_pharmacy_systems_slip_reaches_the_review_screen_with_nothing_saved(): void
    {
        $before = [DB::table('orders')->count(), DB::table('users')->count()];

        // The reported case: a fictional one-page PDF.
        $page = $this->send(['step2' => 1, 'import' => $this->upload($this->pdfBytes([[72, 720, 'QuikMedix QA slip'], [72, 700, 'Fictional patient, 1 Test Street']]), 'QuikMedix-QA-Slip-1209.pdf')]);
        $page->assertOk()->assertSee('This PDF could not be read as a delivery slip, so nothing was filled in and nothing was saved.')
            ->assertSee('name="name" value=""', false)->assertSee('name="address" value=""', false)->assertSee('name="rx_id[]"', false);
        // A page with no text at all, and a file that only calls itself a PDF.
        $this->send(['step2' => 1, 'import' => $this->upload($this->pdfBytes([]), 'blank.pdf')])->assertOk()->assertSee('could not be read as a delivery slip');
        $this->send(['step2' => 1, 'import' => $this->upload("%PDF-1.4\nthis is not really a pdf\n%%EOF\n", 'broken.pdf')])->assertOk()->assertSee('could not be read as a delivery slip');
        // One heading of the slip without the other is still not the slip.
        $this->send(['step2' => 1, 'import' => $this->upload($this->pdfBytes([[30, 700, 'Rf#'], [30, 690, 'nothing else']]), 'half.pdf')])->assertOk()->assertSee('could not be read as a delivery slip');

        $this->assertSame($before, [DB::table('orders')->count(), DB::table('users')->count()]);
    }

    public function test_a_file_that_is_not_a_pdf_and_no_file_at_all_are_refused_without_an_error_page(): void
    {
        $this->send(['step2' => 1, 'import' => $this->upload('name,phone', 'patients.csv', 'text/csv')])->assertRedirect()->assertSessionHasErrors('import');
        $this->send(['step2' => 1])->assertRedirect()->assertSessionHasErrors('import');
    }

    public function test_the_pharmacy_systems_slip_is_still_read(): void
    {
        $page = $this->send(['step2' => 1, 'import' => $this->upload($this->slip(), 'slip.pdf')])->assertOk();

        $page->assertDontSee('could not be read as a delivery slip');
        // The slip prints the patient as "LAST, FIRST".
        foreach (['name="name" value="JANE"', 'name="last_name" value="DOE"', 'name="phone" id="phone" value="(917) 555-0102"', 'name="address" value="12 Court St APT 4B, Brooklyn, NY 11201"',
            'name="apartment" value="4B"', 'name="zip" value="11201"', 'value="12.5" name="copay"', 'name="rx_id[]" value="1234567-00"', 'name="rx_date[]" value="2026-12-01"'] as $field) {
            $page->assertSee($field, false);
        }
    }

    public function test_a_review_screen_sent_with_a_gap_comes_back_with_what_was_typed(): void
    {
        $form = ['save' => 1, 'name' => 'Jane', 'last_name' => 'Doe', 'phone' => '(917) 555-0102', 'address' => '12 Court St, Brooklyn, NY 11201', 'zip' => '11201', 'copay' => '4.50',
            'delivery_method' => 1, 'delivery_time' => 1, 'count_bags' => 1, 'type_driver' => 1, 'rx_id' => ['1234567-00'], 'rx_date' => ['2026-12-01']];
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'ZERO_RESULTS', 'results' => []])]);

        $this->send(['rx_id' => [''], 'rx_date' => ['']] + $form)->assertOk()->assertSee('The order was not saved: enter at least one RX number.')->assertSee('name="name" value="Jane"', false);
        $this->send(array_diff_key($form, ['rx_id' => 1, 'rx_date' => 1]))->assertOk()->assertSee('enter at least one RX number');
        $this->send(['zip' => ''] + $form)->assertOk()->assertSee('The order was not saved: enter the ZIP code.');
        $this->send(['delivery_time' => ''] + $form)->assertOk()->assertSee('choose the delivery option and the delivery time');
        // The address is not on the map.
        $this->send($form)->assertOk()->assertSee('The order was not saved: the address could not be found on the map. Check it and send again.')
            ->assertSee('name="rx_id[]" value="1234567-00"', false)->assertSee('value="4.5" name="copay"', false);

        $this->assertSame([0, 0], [DB::table('orders')->count(), DB::table('rxs')->count()]);
    }

    public function test_the_review_screen_sent_whole_makes_the_patient_and_the_order(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [['formatted_address' => '12 Court St, Brooklyn, NY 11201, USA', 'geometry' => ['location' => ['lat' => 40.6935, 'lng' => -73.9916]]]]]), '*' => Http::response([])]);

        $this->send(['save' => 1, 'name' => 'Jane', 'last_name' => 'Doe', 'phone' => '(917) 555-0102', 'address' => '12 Court St, Brooklyn, NY 11201', 'zip' => '11201', 'copay' => '4.50',
            'delivery_method' => 1, 'delivery_time' => 2, 'count_bags' => 1, 'type_driver' => 1, 'rx_id' => ['1234567-00', ''], 'rx_date' => ['2026-12-01', '']])->assertRedirect();

        $order = DB::table('orders')->first();
        $this->assertNotNull($order);
        $patient = DB::table('users')->where('id', $order->user_id)->first();
        $this->assertSame([2, 2, '4.50', 'Jane', '40.6935,-73.9916'], [(int) $order->pharmacy_id, (int) $order->delivery_time_id, number_format((float) $order->copay, 2), $patient->name, $patient->location]);
        $this->assertSame([['1234567-00', '2026-12-01']], DB::table('rxs')->where('order_id', $order->id)->get()->map(fn (object $rx): array => [$rx->rx_id, $rx->rx_date])->all());
    }

    public function test_a_review_screen_is_not_saved_where_the_delivery_asked_for_is_closed(): void
    {
        // The check of new orders against the Service Areas, switched on: as installed Same Day is open in New York and Next Day nowhere.
        config(['service.enforce' => true]);
        $form = ['save' => 1, 'name' => 'Jane', 'last_name' => 'Doe', 'phone' => '(917) 555-0102', 'address' => '12 Court St, Brooklyn, NY 11201', 'zip' => '11201', 'copay' => '4.50',
            'delivery_method' => 1, 'delivery_time' => 1, 'count_bags' => 1, 'type_driver' => 1, 'rx_id' => ['1234567-00'], 'rx_date' => ['2026-12-01']];

        $this->send($form)->assertOk()->assertSee('The order was not saved: Next Day delivery is not open in New York yet.')->assertSee('name="name" value="Jane"', false);
        $this->send(['delivery_time' => 2, 'address' => '500 Elm Ave, Columbus, OH 43215', 'zip' => '43215'] + $form)->assertOk()->assertSee('The order was not saved: Same Day delivery is not open in Ohio yet.');

        $this->assertSame([0, 0, 0], [DB::table('orders')->count(), DB::table('rxs')->count(), DB::table('users')->where('role', 'user')->count()]);
    }
}
