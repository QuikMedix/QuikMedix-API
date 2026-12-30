<?php

namespace Tests\Feature\Http\Controllers;

use App\Exceptions\UnreadableSheet;
use App\Http\Controllers\OrderSheetImportController;
use App\Models\User;
use App\Support\Assets;
use App\Support\SheetReader;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesSms;
use Tests\Support\InsertsRows;
use Tests\Support\SpeaksMySql;
use Tests\TestCase;

/**
 * Import Spreadsheet, in the Upload Delivery Slip panel of a pharmacy's Orders page: a workbook or CSV file with one delivery a row
 * goes to /orders/{pharmacy}/import, which shows every row checked, and makes the orders when
 * that page is sent.
 */
class OrderSheetImportTest extends TestCase
{
    use FakesSms;
    use InsertsRows;
    use SpeaksMySql;

    private const array HEADINGS = ['First name', 'Last name', 'Phone', 'Delivery address', 'Apartment', 'ZIP', 'RX numbers', 'RX date', 'Copay', 'Copay paid at pharmacy',
        'Bags', 'Refrigerated', 'ID check', 'Delivery time', 'Delivery option', 'Delivery date', 'Notes', 'Date of birth', 'Email'];

    /** @var list<string> the addresses the map was asked for */
    private array $lookedUp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->speakMySql();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        Storage::fake('local');
        config(['app.googlemaps_apikey' => 'test-key']);
        $this->fakeSms();
        $this->row('pharmacys', ['id' => 2, 'name' => 'QA Test Pharmacy 2', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('pharmacys', ['id' => 3, 'name' => 'Other Pharmacy', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 1, 'name' => 'Root', 'email' => 'root@example.test', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 2, 'name' => 'Ada', 'email' => 'ada@example.test', 'role' => 'admin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 7, 'name' => 'Mia', 'email' => 'mia@example.test', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 8, 'name' => 'Noor', 'email' => 'noor@example.test', 'role' => 'medic', 'pharmacy_id' => 3, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 9, 'name' => 'Dee', 'email' => 'dee@example.test', 'role' => 'driver', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        foreach ([1 => 'Hand to patient', 2 => 'Signature required', 3 => 'Leave at door', 4 => 'Leave with front desk'] as $id => $name) {
            $this->row('delivery_methods', ['id' => $id, 'name' => $name]);
        }
        foreach ([1 => 'Next day', 2 => 'Same day', 3 => 'ASAP', 4 => 'Urgent (After Hours)'] as $id => $name) {
            $this->row('delivery_times', ['id' => $id, 'name' => $name]);
        }
        foreach ([1 => 'Ready for pickup', 4 => 'Delivered', 5 => 'Cancelled'] as $id => $name) {
            $this->row('statuses', ['id' => $id, 'name' => $name]);
        }
        // The map knows a few streets; "Nowhere" is not on it.
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $address = (string) ($request->data()['address'] ?? '');
            $this->lookedUp[] = $address;
            $known = ['12 Court St' => [40.6935, -73.9916, '12 Court St, Brooklyn, NY 11201, USA', '11201'], '1 Main St' => [40.7359, -74.0303, '1 Main St, Hoboken, NJ 07030, USA', '07030'],
                '500 Fifth Ave' => [40.7540, -73.9808, '500 5th Ave, New York, NY 10110, USA', '10110'], '9 Vague Rd' => [40.7, -73.9, 'Vague Rd, NY, USA', '']];
            foreach ($known as $street => [$lat, $lng, $formatted, $zip]) {
                if (str_contains($address, $street)) {
                    return Http::response(['status' => 'OK', 'results' => [['formatted_address' => $formatted, 'geometry' => ['location' => ['lat' => $lat, 'lng' => $lng]],
                        'address_components' => $zip === '' ? [] : [['short_name' => $zip, 'types' => ['postal_code']]]]]]);
                }
            }

            return Http::response(['status' => 'ZERO_RESULTS', 'results' => []]);
        });
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    private function as(int $userId): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId]);
    }

    /**
     * @param  list<list<string|int|float>>  $rows  the heading row first
     */
    private function csv(array $rows, string $name = 'orders.csv'): UploadedFile
    {
        $lines = array_map(fn (array $row): string => implode(',', array_map(fn ($cell): string => '"'.str_replace('"', '""', (string) $cell).'"', $row)), $rows);

        return UploadedFile::fake()->createWithContent($name, implode("\r\n", $lines)."\r\n");
    }

    /**
     * A row of the template, from the cells that matter to a test.
     *
     * @param  array<string, string|int|float>  $cells  by heading
     * @return list<string>
     */
    private function line(array $cells): array
    {
        return array_map(fn (string $heading): string => (string) ($cells[$heading] ?? ''), self::HEADINGS);
    }

    /**
     * @param  array<string, string|int|float>  $more
     * @return list<string>
     */
    private function jane(array $more = []): array
    {
        return $this->line($more + ['First name' => 'Jane', 'Last name' => 'Doe', 'Phone' => '(718) 555-0101', 'Delivery address' => '12 Court St, Brooklyn, NY', 'RX numbers' => '1234567']);
    }

    /**
     * @param  array<string, string|int|float>  $more
     * @return list<string>
     */
    private function sam(array $more = []): array
    {
        return $this->line($more + ['First name' => 'Sam', 'Last name' => 'Lee', 'Phone' => '9175550102', 'Delivery address' => '1 Main St, Hoboken, NJ', 'RX numbers' => '7654321']);
    }

    private function check(UploadedFile $file, int $as = 7, array $form = []): TestResponse
    {
        return $this->as($as)->post('/orders/2/import', $form + ['sheet' => $file, 'delivery_time' => 1, 'delivery_method' => 1]);
    }

    /** Sends the check page's Create button. */
    private function create(TestResponse $checked, array $form = [], int $as = 7): TestResponse
    {
        $this->assertSame(1, preg_match('#/orders/2/import/([A-Za-z0-9]{40})"#', (string) $checked->getContent(), $found), 'The check page has no Create form.');

        return $this->as($as)->post('/orders/2/import/'.$found[1], $form);
    }

    /** @return array{0: int, 1: int, 2: int} orders, prescriptions and accounts */
    private function saved(): array
    {
        return [DB::table('orders')->count(), DB::table('rxs')->count(), DB::table('users')->count()];
    }

    public function test_the_upload_page_and_the_template_it_offers(): void
    {
        $this->as(7)->get('/orders/2/import')->assertOk()->assertSee('Import orders from a spreadsheet')->assertSee('name="sheet"', false)
            ->assertSee('/orders/2/import/template', false)->assertSee('Urgent (After Hours)')->assertSee('Leave with front desk');

        $template = $this->as(7)->get('/orders/2/import/template')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="QuikMedix-order-import.xlsx"');
        $path = tempnam(sys_get_temp_dir(), 'tpl');
        file_put_contents($path, $template->getContent());
        // The template's own headings are the ones the import reads.
        $this->assertSame([1 => self::HEADINGS], (new SheetReader)->rows($path, 'xlsx', 501));
        // Uploaded as it is, it says it has no rows; nothing breaks.
        $this->check(new UploadedFile($path, 'QuikMedix-order-import.xlsx', null, null, true))->assertOk()->assertSee('has the column headings and no rows under them');
        unlink($path);
    }

    public function test_the_orders_page_leads_to_the_import_from_the_slip_panel_alone_and_no_browser_keeps_a_stale_script(): void
    {
        $page = $this->as(7)->get('/orders/2')->assertOk();
        // Who opens Upload Delivery Slip looking for Excel finds the way there, written by the page itself.
        $page->assertSeeInOrder(['id="offcanvasRight"', 'Drop PDF file here or click to upload.', 'Many orders from Excel', 'id="import-sheet-link" href="http://localhost/orders/2/import"'], false);
        // That link is the one way in: the bar above the list has no second Import Spreadsheet button.
        // The bar's buttons are added by a script, whose address follows what is in the file, so a browser
        // that kept an older script asks for it again.
        $script = public_path('js/pages/table-responsive.init.js');
        $this->assertStringContainsString('Upload Delivery Slip', (string) file_get_contents($script));
        $this->assertStringNotContainsString('Import Spreadsheet', (string) file_get_contents($script));
        $this->assertSame(1, substr_count((string) $page->getContent(), 'Import Spreadsheet'));
        $page->assertSee('/js/pages/table-responsive.init.js?v='.substr((string) md5_file($script), 0, 10).'"', false)->assertDontSee('page-routes-2');

        $folder = sys_get_temp_dir().'/qm-assets-'.uniqid();
        mkdir($folder);
        file_put_contents("$folder/a.js", 'one');
        file_put_contents("$folder/b.js", 'two');
        file_put_contents("$folder/c.js", 'one');
        $real = public_path();
        $this->app->usePublicPath($folder);
        try {
            [$a, $b, $c, $none] = [Assets::versioned('/a.js'), Assets::versioned('/b.js'), Assets::versioned('/c.js'), Assets::versioned('/none.js')];
        } finally {
            $this->app->usePublicPath($real);
            array_map('unlink', glob("$folder/*") ?: []);
            rmdir($folder);
        }
        $this->assertMatchesRegularExpression('#^http://localhost/a\.js\?v=[0-9a-f]{10}$#', $a);
        $this->assertNotSame(substr($a, -10), substr($b, -10));
        $this->assertSame(substr($a, -10), substr($c, -10));
        $this->assertSame('http://localhost/none.js?v=0', $none);
    }

    public function test_a_workbook_saved_by_a_spreadsheet_program_is_read_with_its_numbers_and_dates(): void
    {
        $rows = (new SheetReader)->rows(base_path('tests/Fixtures/order-sheet.xlsx'), 'xlsx', 501);

        // Row 3 and 4 are empty in the workbook; the rows keep the numbers the person sees in Excel.
        $this->assertSame([1, 2, 5], array_keys($rows));
        $this->assertSame(['Jane', 'Doe', '(718) 555-0101', '12 Court St, Brooklyn, NY', '4B', '11201', '1234567, 1234568', '2026-12-01', '12.5', 'No', '2', 'Yes', 'Yes', 'Same day',
            'Signature required', '', 'Ring twice', '1960-02-29', 'jane@example.test'], $rows[2]);
        // A phone and an RX number typed as numbers, a ZIP that lost its zero, 0.1 + 0.2, and a ticked cell.
        $this->assertSame(['Sam', 'Lee', '9175550102', '1 Main St, Hoboken, NJ', '', '7030', '7654321', '', '0.3', '', '', 'yes'], $rows[5]);
        // The same workbook saved again by LibreOffice, which writes its parts another way, reads the same.
        $again = (new SheetReader)->rows(base_path('tests/Fixtures/order-sheet-libreoffice.xlsx'), 'xlsx', 501);
        $this->assertSame([1, 2, 5], array_keys($again));
        $this->assertSame([$rows[1], $rows[2], $rows[5]], [$again[1], $again[2], array_slice($again[5], 0, 12)]);
    }

    public function test_csv_files_from_other_programs_are_read(): void
    {
        $reader = new SheetReader;
        $path = tempnam(sys_get_temp_dir(), 'csv');
        // Semicolons, a byte-order mark, a quoted comma, a line break inside a cell, an empty line.
        file_put_contents($path, "\xEF\xBB\xBFCustomer name;Phone;Address;Rx #\r\n\"DOE, JANE\";718-555-0101;\"12 Court St, Brooklyn\";1234567\r\n\r\nSam Lee;9175550102;\"1 Main\nSt\";7654321\r\n");
        $this->assertSame([1 => ['Customer name', 'Phone', 'Address', 'Rx #'], 2 => ['DOE, JANE', '718-555-0101', '12 Court St, Brooklyn', '1234567'], 4 => ['Sam Lee', '9175550102', "1 Main\nSt", '7654321']],
            $reader->rows($path, 'csv', 501));
        // Windows-1252, as Excel saves "CSV (Comma delimited)" on Windows.
        file_put_contents($path, "Name,Phone\r\nJos\xE9 N\xFA\xF1ez,7185550101\r\n");
        $this->assertSame('José Núñez', $reader->rows($path, 'csv', 501)[2][0]);

        foreach ([['xls', 'older Excel file'], ['pdf', 'Upload an Excel workbook (.xlsx) or a CSV file.'], ['xlsx', 'could not be opened as an Excel workbook']] as [$extension, $message]) {
            try {
                $reader->rows($path, $extension, 501);
                $this->fail("A .$extension file that is not a workbook was read.");
            } catch (UnreadableSheet $problem) {
                $this->assertStringContainsString($message, $problem->getMessage());
            }
        }
        file_put_contents($path, "a\n".str_repeat("x\n", 501));
        try {
            $reader->rows($path, 'csv', 501);
            $this->fail('A file over the limit was read.');
        } catch (UnreadableSheet $problem) {
            $this->assertStringContainsString('more than 500 rows', $problem->getMessage());
        }
        unlink($path);
    }

    public function test_a_workbook_is_checked_without_saving_and_then_made_into_orders(): void
    {
        $before = $this->saved();
        $checked = $this->check(new UploadedFile(base_path('tests/Fixtures/order-sheet.xlsx'), 'orders.xlsx', null, null, true))->assertOk();

        $checked->assertSee('2 rows were read.')->assertSee('2 orders are ready to create.')->assertSee('Nothing has been created yet.')->assertSee('Create 2 orders')
            ->assertSee('12 Court St, Brooklyn, NY 11201, USA, Apt 4B')->assertSee('1234567, 1234568')->assertSee('$12.50')->assertSee('Same day')->assertSee('Signature required')
            ->assertSee('1 Main St, Hoboken, NJ 07030, USA')->assertSee('(917) 555-0102')->assertSee('Refrigerated')->assertSee('ID check')->assertSee('Text the 2 new customers')
            ->assertDontSee('Left out');
        // Checking saves nothing to the pharmacy's records.
        $this->assertSame($before, $this->saved());

        $done = $this->create($checked)->assertOk()->assertSee('2 orders were created.');
        $this->assertSame([$before[0] + 2, $before[1] + 3, $before[2] + 2], $this->saved());

        $jane = DB::table('users')->where('phone', '(718) 555-0101')->first();
        $this->assertSame(['Jane', 'Doe', 'user', 2, '12 Court St, Brooklyn, NY 11201, USA', '40.6935,-73.9916', '11201', '4B', '1960-02-29', 'jane@example.test', 1],
            [$jane->name, $jane->last_name, $jane->role, (int) $jane->pharmacy_id, $jane->address, $jane->location, $jane->zip, $jane->apartment, $jane->birth_date, $jane->email, (int) $jane->isactive]);
        $order = DB::table('orders')->where('user_id', $jane->id)->first();
        $this->assertSame([2, 7, 1, 2, 2, '12.50', 2, 2, 1, 1, 1, 'Ring twice', now()->toDateString(), '9:00 AM;12:00 AM', null],
            [(int) $order->pharmacy_id, (int) $order->medic_id, (int) $order->statuse_id, (int) $order->delivery_time_id, (int) $order->delivery_method_id, number_format((float) $order->copay, 2),
                (int) $order->statuse_copay, (int) $order->count_bags, (int) $order->fridge, (int) $order->id_check, (int) $order->type_driver, $order->special_instructions, $order->delivery_date,
                $order->delivery_time_range, $order->driver_id]);
        $this->assertSame([['1234567-', '2026-12-01'], ['1234568-', '2026-12-01']], DB::table('rxs')->where('order_id', $order->id)->orderBy('id')->get()->map(fn (object $rx): array => [$rx->rx_id, $rx->rx_date])->all());
        $done->assertSee('/orders/2/show/'.$order->id, false)->assertSee('New customer');

        // The second row left the choices empty: it takes the upload page's, and tomorrow for next-day delivery.
        $sam = DB::table('users')->where('phone', '(917) 555-0102')->first();
        $second = DB::table('orders')->where('user_id', $sam->id)->first();
        $this->assertSame(['07030', 1, 1, '0.30', 2, 1, 1, 0, now()->addDay()->toDateString()], [$sam->zip, (int) $second->delivery_time_id, (int) $second->delivery_method_id,
            number_format((float) $second->copay, 2), (int) $second->statuse_copay, (int) $second->count_bags, (int) $second->fridge, (int) $second->id_check, $second->delivery_date]);
        // Each customer is told about the order, as with an order added by hand. Nobody was texted a login: the box was not ticked.
        $this->assertSame([true, true], array_map(fn (array $text): bool => str_contains($text['body'], 'created your order #') && ! str_contains($text['body'], 'Login:'), $this->texts));
        // The checked rows are gone once used; pressing Create again makes nothing.
        $this->assertSame([], Storage::disk('local')->files(OrderSheetImportController::FOLDER));
        $this->create($checked)->assertOk()->assertSee('These rows were already made into orders');
        $this->assertSame($before[0] + 2, DB::table('orders')->count());
    }

    public function test_a_row_with_a_problem_is_left_out_with_its_reason_and_the_others_are_made(): void
    {
        $checked = $this->check($this->csv([
            self::HEADINGS,
            $this->jane(),
            $this->sam(['Phone' => '']),
            $this->sam(['Phone' => '555-0102']),
            $this->sam(['RX numbers' => '']),
            $this->sam(['RX numbers' => '12345678901234567']),
            $this->sam(['Copay' => 'twelve']),
            $this->sam(['Bags' => 11]),
            $this->sam(['Delivery time' => 'Whenever']),
            $this->sam(['Delivery option' => 'Throw it']),
            $this->sam(['Delivery date' => '01/05/2020']),
            $this->sam(['Refrigerated' => 'maybe']),
            $this->sam(['Delivery address' => '77 Nowhere Lane']),
            $this->sam(['Delivery address' => '9 Vague Rd', 'Phone' => '2125550114']),
            $this->sam(['First name' => '', 'Last name' => '']),
            $this->sam(['ZIP' => '1234567']),
            $this->sam(['Delivery address' => '', 'Copay' => '-4']),
        ]))->assertOk();

        $checked->assertSee('16 rows were read.')->assertSee('1 order is ready to create.')->assertSee('15 rows have a problem and are left out.')->assertSee('Create 1 order');
        foreach ([3 => 'Enter the phone number.', 4 => 'does not have ten digits', 5 => 'Enter at least one RX number.', 6 => 'The RX number "12345678901234567" is not readable',
            7 => 'The copay "twelve" is not an amount.', 8 => 'Bags is a number from 1 to 10.', 9 => 'The delivery time "Whenever" is not one of: Next day, Same day, ASAP, Urgent (After Hours).',
            10 => 'The delivery option "Throw it" is not one of:', 11 => 'The delivery date 2020-01-05 has passed.', 12 => 'Refrigerated: write Yes or No, not "maybe".',
            13 => 'The address was not found on the map.', 14 => 'without a ZIP code', 15 => 'Enter the first and the last name.', 16 => 'The ZIP code "1234567" is not five digits.',
            17 => 'Enter the delivery address. The copay "-4" is not an amount.'] as $row => $message) {
            $this->assertMatchesRegularExpression('#<td>Row '.$row.'</td><td>[^<]*</td><td>[^<]*'.preg_quote(e($message), '#').'#', (string) $checked->getContent(), "Row $row");
        }

        $this->create($checked)->assertOk()->assertSee('1 order was created.')->assertSee('15 entries were left out')->assertSee('Enter the phone number.');
        $this->assertSame([1, 1], [DB::table('orders')->count(), DB::table('users')->where('role', 'user')->count()]);
    }

    public function test_a_file_whose_first_row_does_not_name_the_columns_is_refused_with_what_is_missing(): void
    {
        $this->check($this->csv([['Name', 'Location', 'Medication'], ['Jane Doe', '12 Court St', 'Amoxicillin']]))->assertOk()
            ->assertSee('these columns are missing: "Phone", "Delivery address", "RX numbers"')->assertSee('The first row says: Name, Location, Medication.')->assertSee('name="sheet"', false);
        $this->check($this->csv([[' ']]))->assertOk()->assertSee('This file is empty.');
        $this->check(UploadedFile::fake()->createWithContent('orders.xlsx', 'not a workbook'))->assertOk()->assertSee('could not be opened as an Excel workbook');
        $this->check(UploadedFile::fake()->createWithContent('orders.xls', 'old'))->assertOk()->assertSee('older Excel file (.xls)');
        $this->check($this->csv([self::HEADINGS, ...array_fill(0, 301, $this->jane())]))->assertOk()->assertSee('This file has more than 300 rows. Split it into smaller files');
        $this->as(7)->post('/orders/2/import', ['delivery_time' => 1, 'delivery_method' => 1])->assertOk()->assertSee('Choose the spreadsheet to upload.');
        $this->check($this->csv([self::HEADINGS, $this->jane()]), 7, ['delivery_time' => 9])->assertOk()->assertSee('Choose the delivery time and the delivery option');

        $this->assertSame([0, []], [DB::table('orders')->count(), Storage::disk('local')->files(OrderSheetImportController::FOLDER)]);
    }

    public function test_other_headings_a_pharmacy_export_uses_are_recognised(): void
    {
        $checked = $this->check($this->csv([
            ['Patient Name', 'Cell Phone', 'Address', 'City', 'State', 'Zip Code', 'Rx #', 'Refill', 'Fill Date', 'Co-Pay', 'Fridge', 'Service', 'Comments', 'Internal code'],
            ['DOE, JANE', '1-718-555-0101', '12 Court St', 'Brooklyn', 'NY', '11201', 'RX# 1234567; 1234568-02', '1', '12/01/2026', '$1,012.50', 'Y', 'asap', 'Call first', 'zz'],
        ]))->assertOk();

        $checked->assertSee('1 order is ready to create.')->assertSee('Columns that are not used: Internal code.')->assertSee('1234567-1, 1234568-02')->assertSee('$1,012.50')->assertSee('ASAP');
        $this->assertSame(['12 Court St, Brooklyn, NY 11201'], $this->lookedUp);
        $this->create($checked)->assertOk();
        $order = DB::table('orders')->first();
        $patient = DB::table('users')->where('id', $order->user_id)->first();
        $this->assertSame(['JANE', 'DOE', '(718) 555-0101', 3, 1, 'Call first'], [$patient->name, $patient->last_name, $patient->phone, (int) $order->delivery_time_id, (int) $order->fridge, $order->special_instructions]);
        $this->assertSame([['1234567-1', '2026-12-01'], ['1234568-02', '2026-12-01']], DB::table('rxs')->orderBy('id')->get()->map(fn (object $rx): array => [$rx->rx_id, $rx->rx_date])->all());
        // An urgent order tells dispatch once.
        $this->assertSame([2], DB::table('notifications')->where('type_text', 'rush_order')->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_rows_for_the_same_customer_become_one_order_and_a_second_address_is_a_problem(): void
    {
        $checked = $this->check($this->csv([
            self::HEADINGS,
            $this->jane(['Copay' => '5', 'Notes' => 'Ring twice']),
            $this->sam(),
            $this->jane(['RX numbers' => '1234568', 'Copay' => '2.50', 'Bags' => 3, 'Refrigerated' => 'yes', 'Notes' => 'Ring twice']),
            $this->jane(['RX numbers' => '1234567, 1234569', 'First name' => 'John', 'ID check' => 'x']),
            $this->jane(['RX numbers' => '1234570', 'Delivery time' => 'Same day']),
            $this->jane(['RX numbers' => '1234571', 'Delivery address' => '500 Fifth Ave, New York, NY']),
        ]))->assertOk();

        $checked->assertSee('3 orders are ready to create.')->assertSee('1 row has a problem and is left out.')->assertSee('Rows 2, 4, 5')->assertSee('1234567, 1234568, 1234569')
            ->assertSee('$7.50')->assertSee('This row has another address for the phone number of row 2.');
        // One lookup for each address, however many rows share it.
        $this->assertSame(['12 Court St, Brooklyn, NY', '1 Main St, Hoboken, NJ'], $this->lookedUp);

        $this->create($checked)->assertOk()->assertSee('3 orders were created.');
        $jane = DB::table('users')->where('phone', '(718) 555-0101')->sole();
        $orders = DB::table('orders')->where('user_id', $jane->id)->orderBy('id')->get();
        $this->assertCount(2, $orders);
        $this->assertSame(['7.50', 3, 1, 1, 1, 'For John Doe. Ring twice'], [number_format((float) $orders[0]->copay, 2), (int) $orders[0]->count_bags, (int) $orders[0]->fridge, (int) $orders[0]->id_check,
            (int) $orders[0]->delivery_time_id, $orders[0]->special_instructions]);
        $this->assertSame(['1234567-', '1234568-', '1234569-'], DB::table('rxs')->where('order_id', $orders[0]->id)->orderBy('id')->pluck('rx_id')->all());
        $this->assertSame([2, ['1234570-']], [(int) $orders[1]->delivery_time_id, DB::table('rxs')->where('order_id', $orders[1]->id)->pluck('rx_id')->all()]);
        $this->assertSame('12 Court St, Brooklyn, NY 11201, USA', $jane->address);
    }

    public function test_a_phone_the_pharmacy_already_has_puts_the_order_under_that_customer(): void
    {
        // Stored in another spelling, with a second address that deliveries go to.
        $this->row('users', ['id' => 40, 'name' => 'Jane', 'last_name' => 'Doe', 'email' => 'j@example.test', 'phone' => '718-555-0101', 'role' => 'user', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0,
            'primary_address' => 2, 'address' => '1 Old Rd, Queens, NY', 'location' => '40.7,-73.8', 'zip' => '11354', 'address2' => '12 Court St, Brooklyn, NY 11201, USA', 'location2' => '40.69351,-73.99161',
            'apartment2' => '4B', 'zip2' => '11201']);
        // The same number at another pharmacy is another pharmacy's customer.
        $this->row('users', ['id' => 30, 'name' => 'Jane', 'last_name' => 'Elsewhere', 'email' => 'e@example.test', 'phone' => '(718) 555-0101', 'role' => 'user', 'pharmacy_id' => 3, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 42, 'name' => 'Sam', 'last_name' => 'Lee', 'email' => 's@example.test', 'phone' => '(917) 555-0102', 'role' => 'user', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0,
            'address' => '1 Old Rd, Queens, NY', 'location' => '40.7,-73.8', 'zip' => '11354', 'apartment' => '2']);
        // Deliveries to Ann go to her third address.
        $this->row('users', ['id' => 43, 'name' => 'Ann', 'last_name' => 'Poe', 'email' => 'a@example.test', 'phone' => '(212) 555-0103', 'role' => 'user', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0,
            'primary_address' => 3, 'address' => '7 Keep St, Bronx, NY', 'location' => '40.8,-73.9', 'zip' => '10451', 'address3' => '1 Old Rd, Queens, NY', 'location3' => '40.7,-73.8', 'zip3' => '11354']);
        $users = DB::table('users')->count();

        $checked = $this->check($this->csv([
            self::HEADINGS,
            $this->jane(['First name' => 'Robert', 'Notes' => 'Side door']),
            $this->sam(['Apartment' => 'Apt 9C']),
            $this->line(['First name' => 'Ann', 'Last name' => 'Poe', 'Phone' => '212.555.0103', 'Delivery address' => '500 Fifth Ave, New York, NY', 'RX numbers' => '31']),
        ]))->assertOk();

        $checked->assertSee('This phone is Jane Doe\'s. The order is made under Jane Doe, with "For Robert Doe" in its notes.')
            ->assertSee('The customer\'s delivery address changes from "1 Old Rd, Queens, NY Apt 2" to the one in this row.')->assertDontSee('Text the');
        $this->create($checked)->assertOk()->assertSee('3 orders were created.')->assertDontSee('New customer');

        $this->assertSame($users, DB::table('users')->count());
        $order = DB::table('orders')->where('user_id', 40)->sole();
        $this->assertSame('For Robert Doe. Side door', $order->special_instructions);
        // Jane's address was the same place: nothing about her changed.
        $jane = DB::table('users')->where('id', 40)->first();
        $this->assertSame(['Jane', '718-555-0101', 2, '12 Court St, Brooklyn, NY 11201, USA', '40.69351,-73.99161', '4B', '1 Old Rd, Queens, NY'],
            [$jane->name, $jane->phone, (int) $jane->primary_address, $jane->address2, $jane->location2, $jane->apartment2, $jane->address]);
        // Sam moved: the address deliveries go to is the sheet's.
        $sam = DB::table('users')->where('id', 42)->first();
        $this->assertSame(['1 Main St, Hoboken, NJ 07030, USA', '40.7359,-74.0303', '07030', '9C'], [$sam->address, $sam->location, $sam->zip, $sam->apartment]);
        $ann = DB::table('users')->where('id', 43)->first();
        $this->assertSame(['7 Keep St, Bronx, NY', '40.8,-73.9', '10451', '500 5th Ave, New York, NY 10110, USA', '40.754,-73.9808', '10110', 3],
            [$ann->address, $ann->location, $ann->zip, $ann->address3, $ann->location3, $ann->zip3, (int) $ann->primary_address]);
        $this->assertSame(0, DB::table('orders')->where('user_id', 30)->count());
    }

    public function test_a_phone_of_a_staff_account_is_not_a_customer(): void
    {
        DB::table('users')->where('id', 9)->update(['phone' => '(646) 555-0109']);

        $this->check($this->csv([self::HEADINGS, $this->jane(['Phone' => '646-555-0109'])]))->assertOk()
            ->assertSee('The phone number (646) 555-0109 belongs to a staff account of this pharmacy, not to a customer.')->assertSee('0 orders are ready to create.')->assertSee('Upload a corrected file')
            ->assertDontSee('Create 0');
        $this->assertSame([], Storage::disk('local')->files(OrderSheetImportController::FOLDER));
    }

    public function test_a_file_uploaded_twice_does_not_make_the_orders_twice(): void
    {
        $file = fn (): UploadedFile => $this->csv([self::HEADINGS, $this->jane(['RX numbers' => '1234567, 1234568']), $this->sam()]);
        $this->create($this->check($file()))->assertSee('2 orders were created.');

        $again = $this->check($this->csv([self::HEADINGS, $this->jane(['RX numbers' => '1234568']), $this->sam(), $this->sam(['First name' => 'Ann', 'Phone' => '2125550103', 'RX numbers' => '55'])]))->assertOk();
        $janeOrder = DB::table('orders')->orderBy('id')->value('id');
        $again->assertSee('1 order is ready to create.')->assertSee("RX 1234568 is already on order #$janeOrder of this customer, so no second order is made.")->assertSee('2 rows have a problem');
        $this->create($again)->assertSee('1 order was created.');
        $this->assertSame(3, DB::table('orders')->count());

        // Two pages checked before either was created: the second Create still finds the first one's orders.
        $one = $this->check($this->csv([self::HEADINGS, $this->jane(['RX numbers' => '900'])]));
        $two = $this->check($this->csv([self::HEADINGS, $this->jane(['RX numbers' => '900'])]));
        $this->create($one)->assertSee('1 order was created.');
        $this->create($two)->assertSee('0 orders were created.')->assertSee('RX 900 is already on order #')->assertSee('so no second order was made');
        $this->assertSame(4, DB::table('orders')->count());

        // A cancelled order, and one delivered on an earlier day, do not stand in the way of ordering again.
        DB::table('orders')->where('id', $janeOrder)->update(['statuse_id' => 5]);
        DB::table('orders')->where('user_id', DB::table('users')->where('phone', '(917) 555-0102')->value('id'))->update(['statuse_id' => 4, 'delivery_date' => now()->subDays(30)->toDateString()]);
        $this->check($file())->assertSee('2 orders are ready to create.');
        // Delivered today is still today's delivery.
        DB::table('orders')->where('statuse_id', 4)->update(['delivery_date' => now()->toDateString()]);
        $this->check($file())->assertSee('1 order is ready to create.')->assertSee('RX 7654321 is already on order #');
    }

    public function test_new_customers_are_texted_a_login_only_when_asked(): void
    {
        $this->row('users', ['id' => 40, 'name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.test', 'phone' => '(718) 555-0101', 'role' => 'user', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0,
            'address' => '12 Court St, Brooklyn, NY 11201, USA', 'location' => '40.6935,-73.9916', 'zip' => '11201']);

        $checked = $this->check($this->csv([self::HEADINGS, $this->jane(), $this->sam(['Email' => 'jane@example.test', 'Date of birth' => 'soon'])]))->assertOk();
        $checked->assertSee('Text the 1 new customer a login')->assertSee('The date of birth "soon" is not a date and is left out.');
        $this->create($checked, ['text_logins' => 1])->assertSee('2 orders were created.');

        $logins = array_values(array_filter($this->texts, fn (array $text): bool => str_contains($text['body'], 'Login:')));
        $this->assertCount(1, $logins);
        $this->assertSame('+19175550102', $logins[0]['to']);
        $this->assertStringContainsString('Login: (917) 555-0102', $logins[0]['body']);
        // The e-mail was Jane's already, so Sam got a placeholder, not hers.
        $sam = DB::table('users')->where('phone', '(917) 555-0102')->first();
        $this->assertNotSame('jane@example.test', $sam->email);
        $this->assertNull($sam->birth_date);
    }

    public function test_only_the_pharmacys_own_staff_and_managers_may_import(): void
    {
        $file = fn (): UploadedFile => $this->csv([self::HEADINGS, $this->jane()]);

        foreach ([8, 9] as $outsider) {
            $this->as($outsider)->get('/orders/2/import')->assertForbidden();
            $this->as($outsider)->get('/orders/2/import/template')->assertForbidden();
            $this->as($outsider)->post('/orders/2/import', ['sheet' => $file(), 'delivery_time' => 1, 'delivery_method' => 1])->assertForbidden();
        }
        $this->as(7)->get('/orders/99/import')->assertForbidden();
        $this->as(1)->get('/orders/99/import')->assertNotFound();

        // A checked sheet belongs to the person who uploaded it, at the pharmacy it was uploaded for.
        $checked = $this->check($file());
        $this->create($checked, [], 8)->assertForbidden();
        $this->create($checked, [], 1)->assertOk()->assertSee('These rows were already made into orders');
        $this->as(7)->post('/orders/2/import/'.str_repeat('a', 40))->assertOk()->assertSee('These rows were already made into orders');
        $this->as(7)->post('/orders/2/import/..%2F..%2Fsecret')->assertStatus(404);
        $this->assertSame(0, DB::table('orders')->count());
        // Rows checked for one pharmacy are not made into orders of another.
        $forTwo = $this->check($file(), 1);
        preg_match('#/orders/2/import/([A-Za-z0-9]{40})"#', (string) $forTwo->getContent(), $found);
        $this->as(1)->post('/orders/3/import/'.$found[1])->assertOk()->assertSee('These rows were already made into orders');
        $this->assertSame(0, DB::table('orders')->count());
        // A manager imports for any pharmacy.
        $this->create($this->check($file(), 1), [], 1)->assertSee('1 order was created.');
        $this->assertSame([1, 1], [DB::table('orders')->count(), (int) DB::table('orders')->value('medic_id')]);
    }

    public function test_checked_rows_nobody_came_back_to_are_removed_after_a_day(): void
    {
        $this->check($this->csv([self::HEADINGS, $this->jane()]));
        $this->assertCount(1, Storage::disk('local')->files(OrderSheetImportController::FOLDER));

        $this->travel(25)->hours();
        $this->check($this->csv([self::HEADINGS, $this->sam()]));
        $this->assertCount(1, Storage::disk('local')->files(OrderSheetImportController::FOLDER));
    }

    public function test_an_order_is_left_out_with_the_reason_where_the_delivery_asked_for_is_closed(): void
    {
        // The check of new orders against the Service Areas, switched on: as installed Same Day is open in New York and New Jersey, Next Day nowhere.
        config(['service.enforce' => true]);
        $checked = $this->check($this->csv([self::HEADINGS, $this->jane(['Delivery time' => 'Same day']), $this->sam()]))->assertOk();

        $this->create($checked)->assertOk()->assertSee('Next Day delivery is not open in New Jersey yet. No order was made.');

        // Jane's Same Day order is made; Sam's Next Day order is not, and no account is made for him.
        $this->assertSame([1, 2], [DB::table('orders')->count(), (int) DB::table('orders')->value('delivery_time_id')]);
        $this->assertSame(1, DB::table('users')->where('role', 'user')->count());
    }
}
