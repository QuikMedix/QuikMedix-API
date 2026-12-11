<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use App\Support\DeliverySlips;
use App\Support\PdfStamper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\InsertsRows;
use Tests\Support\MakesPdf;
use Tests\Support\SpeaksMySql;
use Tests\TestCase;
use ZipArchive;

/**
 * The delivery slip a pharmacy's system prints, uploaded as a PDF: it is read into an order, kept
 * with the order, and given back after delivery with the receiver's signature on it.
 *
 * Reported from QA Test Pharmacy 2 on 2026-12-11 with the pharmacy's own slip: the upload answered
 * "This PDF could not be read as a delivery slip". tests/Fixtures/delivery-slip-qa.pdf is that file.
 */
class SignedDeliverySlipTest extends TestCase
{
    use InsertsRows;
    use MakesPdf;
    use SpeaksMySql;

    private string $signature = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->speakMySql();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        Storage::fake('local');
        $this->row('pharmacys', ['id' => 2, 'name' => 'QA Test Pharmacy 2', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('pharmacys', ['id' => 3, 'name' => 'Other Pharmacy', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 1, 'name' => 'Root', 'email' => 'root@example.test', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 7, 'name' => 'Mia', 'email' => 'mia@example.test', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 8, 'name' => 'Noor', 'email' => 'noor@example.test', 'role' => 'medic', 'pharmacy_id' => 3, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 9, 'name' => 'Max', 'email' => 'max@example.test', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 20, 'name' => 'Dee', 'last_name' => 'Driver', 'email' => 'dee@example.test', 'role' => 'driver', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 40, 'name' => 'Avery', 'last_name' => 'Example', 'email' => 'avery@example.test', 'phone' => '(718) 555-0148', 'role' => 'user', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('delivery_methods', ['id' => 1, 'name' => 'Hand to patient']);
        foreach ([1 => 'Next day', 2 => 'Same day', 3 => 'ASAP', 4 => 'Urgent'] as $id => $name) {
            $this->row('delivery_times', ['id' => $id, 'name' => $name]);
        }
        foreach (range(1, 10) as $id) {
            $this->row('statuses', ['id' => $id, 'name' => "Status $id"]);
        }
        foreach (range(1, 6) as $id) {
            $this->row('statuses_copay', ['id' => $id, 'name' => "Copay $id"]);
        }
        // The signature the driver's app saved at the door.
        $this->signature = '/images/signature/test-'.bin2hex(random_bytes(6)).'.png';
        @mkdir(public_path('images/signature'), 0777, true);
        copy(base_path('tests/Fixtures/signature.png'), public_path(ltrim($this->signature, '/')));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        @unlink(public_path(ltrim($this->signature, '/')));
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    private function as(int $userId): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($userId))->withSession(['user_2fa' => $userId]);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/'.$name));
    }

    /** Uploads a slip on the Orders page, which answers with the review screen. */
    private function uploadSlip(string $fixture, string $as = 'QuikMedix-QA-Slip-1211.pdf', int $user = 7): TestResponse
    {
        return $this->as($user)->post('/import/2/order', ['step2' => 1, 'import' => $this->upload($this->fixture($fixture), $as)]);
    }

    /**
     * An order of pharmacy 2 made from an uploaded slip.
     *
     * @param  array<string, mixed>  $more
     */
    private function orderWithSlip(int $id, string $fixture = 'delivery-slip-qa.pdf', array $more = []): void
    {
        $this->row('orders', $more + ['id' => $id, 'pharmacy_id' => 2, 'user_id' => 40, 'driver_id' => null, 'statuse_id' => 1, 'delivery_time_id' => 1, 'delivery_method_id' => 1, 'type_driver' => 1, 'count_bags' => 1]);
        Storage::disk('local')->put(DeliverySlips::FOLDER."/$id-kept.pdf", $this->fixture($fixture));
        DB::table('orders')->where('id', $id)->update(['slip_file' => DeliverySlips::FOLDER."/$id-kept.pdf", 'slip_name' => 'QuikMedix-QA-Slip-1211.pdf']);
    }

    /** The driver delivered the order and the customer signed. */
    private function deliver(int $id, ?string $signer = 'Patient', string $at = '2026-12-11 14:41:00'): void
    {
        DB::table('orders')->where('id', $id)->update(['statuse_id' => 4, 'driver_id' => 20, 'finish' => $at, 'signature_photo' => $signer === null ? null : $this->signature, 'signature_type' => $signer]);
    }

    /**
     * What is written on a PDF's first page, and where.
     *
     * @return array<string, array{x: float, y: float}> by text
     */
    private function written(string $pdf): array
    {
        $runs = [];
        foreach ((new PdfStamper)->layout($pdf)['runs'] as $run) {
            $runs[$run['text']] = ['x' => $run['x'], 'y' => $run['y']];
        }

        return $runs;
    }

    /** Another program opens the file without complaint, where that program is installed. */
    private function assertSoundPdf(string $pdf): void
    {
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        if (is_executable('/usr/bin/qpdf')) {
            $path = tempnam(sys_get_temp_dir(), 'pdf');
            file_put_contents($path, $pdf);
            exec('/usr/bin/qpdf --check '.escapeshellarg($path).' 2>&1', $said, $status);
            unlink($path);
            $this->assertSame(0, $status, implode("\n", $said));
        }
    }

    public function test_the_slip_the_pharmacy_system_prints_is_read(): void
    {
        $page = $this->uploadSlip('delivery-slip-qa.pdf')->assertOk();

        $page->assertDontSee('could not be read as a delivery slip');
        foreach (['name="name" value="AVERY"', 'name="last_name" value="EXAMPLE"', 'name="phone" id="phone" value="(718) 555-0148"', 'name="address" value="44 EXAMPLE WAY #2A, BROOKLYN, NY 11201"',
            'name="apartment" value="2A"', 'name="zip" value="11201"', 'value="5" name="copay"', 'name="rx_id[]" value="9812041-0"', 'name="rx_date[]" value="2026-12-10"',
            'name="slip_name" value="QuikMedix-QA-Slip-1211.pdf"'] as $field) {
            $page->assertSee($field, false);
        }
        // The file waits, outside the public folder, for its order to be saved.
        $this->assertCount(1, Storage::disk('local')->files(DeliverySlips::FOLDER.'/waiting'));
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_the_same_slip_written_by_other_programs_is_read(): void
    {
        // Saved again with its parts packed another way.
        $this->uploadSlip('delivery-slip-object-streams.pdf')->assertOk()->assertSee('name="last_name" value="EXAMPLE"', false)->assertSee('name="rx_id[]" value="9812041-0"', false);
        // Printed by a browser: the page is drawn upside down and scaled, words come in pieces, and two prescriptions.
        $page = $this->uploadSlip('delivery-slip-chrome.pdf')->assertOk()->assertDontSee('could not be read as a delivery slip');
        foreach (['name="name" value="JORDAN"', 'name="last_name" value="ROE"', 'value="(718) 555-0177"', 'name="address" value="7 OAK ST APT 5C, FLUSHING, NY 11354"', 'name="apartment" value="5C"',
            'value="12.5" name="copay"', 'name="rx_id[]" value="7700123-2"', 'name="rx_id[]" value="7700124-0"', 'name="rx_date[]" value="2026-12-09"'] as $field) {
            $page->assertSee($field, false);
        }
        // A PDF that is not a slip keeps nothing.
        $before = count(Storage::disk('local')->allFiles());
        $this->uploadSlip('delivery-slip-qa.pdf', 'x.pdf');
        $this->as(7)->post('/import/2/order', ['step2' => 1, 'import' => $this->upload($this->pdfBytes([[72, 720, 'Not a slip']]), 'other.pdf')])->assertOk()
            ->assertSee('could not be read as a delivery slip')->assertDontSee('name="slip_word"', false);
        $this->assertSame($before + 1, count(Storage::disk('local')->allFiles()));
    }

    public function test_saving_the_order_keeps_the_slip_with_it(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [['formatted_address' => '44 Example Way, Brooklyn, NY 11201, USA', 'geometry' => ['location' => ['lat' => 40.69, 'lng' => -73.99]]]]])]);
        $review = $this->uploadSlip('delivery-slip-qa.pdf')->assertOk();
        $this->assertSame(1, preg_match('/name="slip_word" value="([A-Za-z0-9]{40})"/', (string) $review->getContent(), $found));
        $form = ['save' => 1, 'name' => 'AVERY', 'last_name' => 'EXAMPLE', 'phone' => '(718) 555-0148', 'address' => '44 EXAMPLE WAY #2A, BROOKLYN, NY 11201', 'apartment' => '2A', 'zip' => '11201',
            'copay' => '5', 'delivery_method' => 1, 'delivery_time' => 1, 'count_bags' => 1, 'type_driver' => 1, 'rx_id' => ['9812041-0'], 'rx_date' => ['2026-12-10'], 'slip_name' => '../QuikMedix QA <Slip>.pdf'];

        // Sent back with a gap, the review screen still carries the slip.
        $this->as(7)->post('/import/2/order', ['zip' => '', 'slip_word' => $found[1]] + $form)->assertOk()->assertSee('enter the ZIP code')->assertSee('name="slip_word" value="'.$found[1].'"', false);
        // Someone else cannot take the slip for an order of theirs, and a made-up word takes nothing.
        $this->as(9)->post('/import/2/order', ['slip_word' => $found[1]] + $form)->assertRedirect();
        $this->as(7)->post('/import/2/order', ['slip_word' => '../../etc/passwd', 'rx_id' => ['777-0']] + $form)->assertRedirect();
        $this->assertSame([null, null], DB::table('orders')->orderBy('id')->pluck('slip_file')->all());

        $this->as(7)->post('/import/2/order', ['slip_word' => $found[1], 'rx_id' => ['888-0']] + $form)->assertRedirect();
        $order = DB::table('orders')->orderByDesc('id')->first();
        $this->assertSame(1, preg_match('#^delivery-slips/'.$order->id.'-[A-Za-z0-9]{32}\.pdf$#', (string) $order->slip_file));
        $this->assertSame('QuikMedix QA _Slip_.pdf', $order->slip_name);
        $this->assertSame($this->fixture('delivery-slip-qa.pdf'), Storage::disk('local')->get($order->slip_file));
        $this->assertSame([], Storage::disk('local')->files(DeliverySlips::FOLDER.'/waiting'));
    }

    public function test_the_slip_is_given_back_as_uploaded_until_delivery_and_signed_after(): void
    {
        $this->orderWithSlip(50);
        $original = $this->fixture('delivery-slip-qa.pdf');

        $before = $this->as(7)->get('/orders/2/slip/50')->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'attachment; filename="QuikMedix-QA-Slip-1211.pdf"');
        $this->assertSame($original, $before->getContent());

        $this->deliver(50);
        $signed = $this->as(7)->get('/orders/2/slip/50')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="QuikMedix-QA-Slip-1211-signed.pdf"')->getContent();

        // The file the pharmacy uploaded is all still there, byte for byte; the delivery is added after it.
        $this->assertStringStartsWith(rtrim($original, "\r\n"), $signed);
        $this->assertSoundPdf($signed);
        $written = $this->written($signed);
        // Each value is on its own line of the slip, after its label, over the ruled line.
        foreach (['Avery Example' => ["Receiver's Name:", 111, 278], '12/11/2026' => ['Date:', 353, 442], '2:41 PM' => ['Time:', 482, 562], 'Dee Driver' => ['Delivered By:', 389, 562]] as $value => [$label, $from, $to]) {
            $this->assertArrayHasKey($value, $written);
            $this->assertEqualsWithDelta($written[$label]['y'], $written[$value]['y'], 1.0, $value);
            $this->assertGreaterThan($from, $written[$value]['x'], $value);
            $this->assertLessThan($to, $written[$value]['x'] + PdfStamper::width($value, 10), $value);
        }
        // The signature is a picture beside "Receiver's Signature:", standing on its line and no taller than the room above it.
        $this->assertSame(1, preg_match('/\/Subtype \/Image \/Width (\d+) \/Height (\d+)/', $signed, $picture));
        // The white of the picture is left clear, so the slip's line shows through it.
        $this->assertStringContainsString('/Mask [ 244 255 244 255 244 255 ]', $signed);
        $this->assertSame(1, preg_match('/q ([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm \/QMI0 Do Q/', $signed, $placed));
        $this->assertEqualsWithDelta(126, (float) $placed[3], 1.0);
        $this->assertEqualsWithDelta(411, (float) $placed[4], 1.5);
        $this->assertLessThanOrEqual(253, (float) $placed[3] + (float) $placed[1]);
        $this->assertLessThan(446 - 411 - 2, (float) $placed[2]);
        $this->assertEqualsWithDelta((int) $picture[1] / (int) $picture[2], (float) $placed[1] / (float) $placed[2], 0.05, 'the signature keeps its shape');
        // What the slip printed is all still read from the signed file.
        foreach (['EXAMPLE, AVERY', '44 EXAMPLE WAY #2A, BROOKLYN, NY 11201', '9812041', 'TEST ITEM A', "Receiver's Signature:"] as $printed) {
            $this->assertArrayHasKey($printed, $written);
        }

        // The file as uploaded can still be had, and signing again gives the same file.
        $this->assertSame($original, $this->as(7)->get('/orders/2/slip/50?original=1')->assertHeader('Content-Disposition', 'attachment; filename="QuikMedix-QA-Slip-1211.pdf"')->getContent());
        $this->assertSame($signed, $this->as(1)->get('/orders/2/slip/50')->getContent());
        $this->assertSame($original, Storage::disk('local')->get(DeliverySlips::FOLDER.'/50-kept.pdf'));
    }

    public function test_who_signed_and_a_delivery_without_a_signature(): void
    {
        $this->orderWithSlip(50);
        $this->orderWithSlip(51);
        $this->orderWithSlip(52);
        // The driver recorded that the patient's mother signed.
        $this->deliver(50, 'Mother');
        // Left as instructed: nobody signed.
        $this->deliver(51, null, '2026-12-11 09:05:00');
        $this->deliver(52);

        $mother = $this->written($this->as(7)->get('/orders/2/slip/50')->getContent());
        $this->assertArrayHasKey('Mother', $mother);
        $this->assertArrayNotHasKey('Avery Example', $mother);

        $unsigned = $this->as(7)->get('/orders/2/slip/51')->assertOk()->getContent();
        $this->assertSoundPdf($unsigned);
        $this->assertStringNotContainsString('/Subtype /Image', $unsigned);
        $written = $this->written($unsigned);
        $this->assertSame([true, true, true, false], [isset($written['12/11/2026']), isset($written['9:05 AM']), isset($written['Dee Driver']), isset($written['Avery Example'])]);

        // A name with accented letters and brackets, too long for its line.
        DB::table('users')->where('id', 20)->update(['name' => 'José (Pepe)', 'last_name' => 'Núñez-Fernández de la Santísima Trinidad y Todos los Santos Apellido Larguísimo']);
        $long = $this->as(7)->get('/orders/2/slip/52')->getContent();
        $this->assertSoundPdf($long);
        $this->assertSame(1, preg_match('/BT \/QMF ([\d.]+) Tf 1 0 0 1 ([\d.]+) [\d.]+ Tm \(Jos\xE9 \\\\\(Pepe\\\\\) N\xFA\xF1ez-Fern\xE1ndez[^)]*\) Tj/', $long, $driver));
        // Written smaller, so that it ends before its line does.
        $this->assertLessThan(10, (float) $driver[1]);
        $this->assertGreaterThanOrEqual(5, (float) $driver[1]);
    }

    public function test_slips_written_by_other_programs_are_signed_in_the_right_place(): void
    {
        // A browser's PDF draws its page upside down and at three quarters of the size: the values still land beside their labels.
        $this->orderWithSlip(50, 'delivery-slip-chrome.pdf');
        $this->deliver(50);
        $signed = $this->as(7)->get('/orders/2/slip/50')->assertOk()->getContent();
        $this->assertSoundPdf($signed);
        $written = $this->written($signed);
        foreach (['Avery Example' => "Receiver's Name:", '12/11/2026' => 'Date:', '2:41 PM' => 'Time:', 'Dee Driver' => 'Delivered By:'] as $value => $label) {
            $this->assertEqualsWithDelta($written[$label]['y'], $written[$value]['y'], 2.0, $value);
            $this->assertGreaterThan($written[$label]['x'], $written[$value]['x'], $value);
            $this->assertLessThan(170, $written[$value]['x'] - $written[$label]['x'], $value);
        }
        $this->assertGreaterThan(300, $written['Avery Example']['y']);

        // A file whose index is an object of its own gets its new index in the same form.
        $this->orderWithSlip(51, 'delivery-slip-object-streams.pdf');
        $this->deliver(51);
        $packed = $this->as(7)->get('/orders/2/slip/51')->assertOk()->getContent();
        $this->assertSoundPdf($packed);
        $this->assertSame(2, preg_match_all('/\/Type ?\/XRef/', $packed));
        $this->assertStringNotContainsString("\ntrailer\n", $packed);
        // Written in the open at the end of the file, beside the label as in the file it was saved from.
        $this->assertStringContainsString('BT /QMF 10 Tf 1 0 0 1 113 446 Tm (Avery Example) Tj ET', $packed);

        // A slip without the labels gets the delivery in the widest empty band of its page, in one block.
        $this->orderWithSlip(52, 'delivery-slip-no-labels.pdf');
        $this->deliver(52);
        $block = $this->as(7)->get('/orders/2/slip/52')->assertOk()->getContent();
        $this->assertSoundPdf($block);
        $layout = (new PdfStamper)->layout($this->fixture('delivery-slip-no-labels.pdf'));
        $written = $this->written($block);
        $line = 'Received by: Avery Example Date: 12/11/2026 Time: 2:41 PM Delivered by: Dee Driver';
        $this->assertArrayHasKey($line, $written);
        $this->assertArrayHasKey('Signature:', $written);
        foreach ($layout['runs'] as $run) {
            $this->assertFalse($run['y'] < $written[$line]['y'] + 9 && $run['y'] > $written['Signature:']['y'] - 16, 'the block is clear of "'.$run['text'].'"');
        }
    }

    public function test_a_file_that_cannot_be_written_on_is_said_so_on_the_order_page(): void
    {
        $this->orderWithSlip(50);
        $this->deliver(50);
        Storage::disk('local')->put(DeliverySlips::FOLDER.'/50-kept.pdf', '%PDF-1.4 this is not a file a reader can open');

        $this->as(7)->get('/orders/2/slip/50')->assertRedirect('/orders/2/show/50')->assertSessionHas('slip_error');
        // As uploaded, it is still given back.
        $this->as(7)->get('/orders/2/slip/50?original=1')->assertOk();
    }

    public function test_only_the_orders_pharmacy_and_managers_get_a_slip(): void
    {
        $this->orderWithSlip(50);
        $this->row('orders', ['id' => 51, 'pharmacy_id' => 2, 'user_id' => 40, 'statuse_id' => 1, 'delivery_time_id' => 1, 'delivery_method_id' => 1]);
        $this->row('orders', ['id' => 60, 'pharmacy_id' => 3, 'user_id' => 40, 'statuse_id' => 1, 'delivery_time_id' => 1, 'delivery_method_id' => 1]);

        $this->as(8)->get('/orders/2/slip/50')->assertForbidden();
        $this->as(20)->get('/orders/2/slip/50')->assertForbidden();
        $this->as(40)->get('/orders/2/slip/50')->assertForbidden();
        $this->as(8)->get('/orders/2/slips?date=2026-12-11')->assertForbidden();
        // Asked through another pharmacy's address, an order's slip is not there.
        $this->as(8)->get('/orders/3/slip/50')->assertNotFound();
        $this->as(1)->get('/orders/3/slip/50')->assertNotFound();
        // An order made by hand has none.
        $this->as(7)->get('/orders/2/slip/51')->assertNotFound();
        $this->as(7)->get('/orders/2/slip/999')->assertNotFound();
        $this->as(7)->get('/orders/2/slip/50')->assertOk();
        $this->as(1)->get('/orders/2/slip/50')->assertOk();
        // The file is not in the public folder.
        $this->assertFileDoesNotExist(public_path(DeliverySlips::FOLDER));
    }

    public function test_the_signed_slips_of_a_day_come_in_one_file(): void
    {
        foreach ([50, 51, 52, 53] as $id) {
            $this->orderWithSlip($id);
        }
        $this->deliver(50, 'Patient', '2026-12-11 00:00:10');
        $this->deliver(51, 'Mother', '2026-12-11 23:59:50');
        $this->deliver(52, 'Patient', '2026-12-10 23:59:59');
        // Order 53 is not delivered. Another pharmacy's delivery of the day is not this pharmacy's.
        $this->row('orders', ['id' => 60, 'pharmacy_id' => 3, 'user_id' => 40, 'driver_id' => 20, 'statuse_id' => 4, 'finish' => '2026-12-11 12:00:00', 'delivery_time_id' => 1, 'delivery_method_id' => 1,
            'slip_file' => DeliverySlips::FOLDER.'/50-kept.pdf', 'slip_name' => 'other.pdf']);

        $answer = $this->as(7)->get('/orders/2/slips?date=2026-12-11')->assertOk()->assertHeader('Content-Type', 'application/zip')
            ->assertHeader('Content-Disposition', 'attachment; filename="signed-delivery-slips-2026-12-11.zip"');
        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $answer->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = $zip->getNameIndex($index);
        }
        $this->assertSame(['order-50-QuikMedix-QA-Slip-1211-signed.pdf', 'order-51-QuikMedix-QA-Slip-1211-signed.pdf'], $names);
        $this->assertArrayHasKey('Mother', $this->written((string) $zip->getFromName($names[1])));
        $this->assertSoundPdf((string) $zip->getFromName($names[0]));
        $zip->close();
        unlink($path);

        $this->as(7)->get('/orders/2/slips?date=2026-12-09')->assertRedirect('/orders/2')->assertSessionHas('slip_error', 'No order made from an uploaded delivery slip was delivered on 12/09/2026.');
        $this->as(7)->get('/orders/2/slips?date=yesterday')->assertRedirect('/orders/2')->assertSessionHas('slip_error');
    }

    public function test_the_order_page_and_the_orders_page_offer_the_slip(): void
    {
        $this->orderWithSlip(50);
        $this->row('orders', ['id' => 51, 'pharmacy_id' => 2, 'user_id' => 40, 'statuse_id' => 1, 'delivery_time_id' => 1, 'delivery_method_id' => 1]);

        $this->as(7)->get('/orders/2/show/50')->assertOk()->assertSee('id="delivery-slip"', false)->assertSee('href="http://localhost/orders/2/slip/50?original=1"', false)
            ->assertSee('The signed copy can be downloaded here once the order is delivered.')->assertDontSee('id="slip-signed"', false);
        $this->as(7)->get('/orders/2/show/51')->assertOk()->assertDontSee('id="delivery-slip"', false);
        $this->deliver(50);
        $this->as(7)->get('/orders/2/show/50')->assertOk()->assertSee('id="slip-signed" href="http://localhost/orders/2/slip/50"', false)->assertSee('Upload it to your pharmacy system.');
        $this->as(7)->get('/orders/2')->assertOk()->assertSee('id="signed-slips"', false)->assertSee('action="http://localhost/orders/2/slips"', false);
    }

    public function test_before_the_migration_has_run_slips_make_orders_as_before_and_none_is_kept(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['slip_file', 'slip_name']));
        $this->app->forgetInstance(DeliverySlips::class.'.ready');

        $this->uploadSlip('delivery-slip-qa.pdf')->assertOk()->assertSee('name="last_name" value="EXAMPLE"', false)->assertDontSee('name="slip_word"', false);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->row('orders', ['id' => 50, 'pharmacy_id' => 2, 'user_id' => 40, 'statuse_id' => 1, 'delivery_time_id' => 1, 'delivery_method_id' => 1]);
        $this->as(7)->get('/orders/2/slip/50')->assertNotFound();
        $this->as(7)->get('/orders/2/show/50')->assertOk()->assertDontSee('id="delivery-slip"', false);
    }

    public function test_a_slip_whose_lines_are_typed_with_underscores_and_one_stamped_before(): void
    {
        // "Receiver's Signature: ______" as one piece of text, no ruled line: the values go over the underscores.
        // A column headed "Date" comes first in the file: it is not the receiver's "Date:".
        $slip = $this->pdfBytes([[40, 700, 'DOE, JANE'], [300, 650, 'Date'], [400, 650, 'Time'], [40, 300, "Receiver's Name: ____________________"], [330, 300, 'Date: __________'], [470, 300, 'Time: ________'],
            [40, 260, "Receiver's Signature: ____________________"], [330, 260, 'Delivered By: ______________']]);
        $stamper = new PdfStamper;
        $layout = $stamper->layout($slip);
        $this->assertSame(["Receiver's Name: ____________________", 40.0, 300.0], [$layout['runs'][3]['text'], $layout['runs'][3]['x'], $layout['runs'][3]['y']]);

        $this->row('orders', ['id' => 50, 'pharmacy_id' => 2, 'user_id' => 40, 'statuse_id' => 1, 'delivery_time_id' => 1, 'delivery_method_id' => 1]);
        Storage::disk('local')->put(DeliverySlips::FOLDER.'/50-kept.pdf', $slip);
        DB::table('orders')->where('id', 50)->update(['slip_file' => DeliverySlips::FOLDER.'/50-kept.pdf']);
        $this->deliver(50);
        $signed = $this->as(7)->get('/orders/2/slip/50')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="delivery-slip-order-50-signed.pdf"')->getContent();
        $this->assertSoundPdf($signed);
        $written = $this->written($signed);
        // After the colon of its label, on the label's own line.
        $this->assertEqualsWithDelta(300, $written['Avery Example']['y'], 2.0);
        $this->assertGreaterThan(40 + PdfStamper::width("Receiver's Name:", 10) * 0.9, $written['Avery Example']['x']);
        $this->assertLessThan(150, $written['Avery Example']['x'], 'over the underscores, not after them');
        $this->assertEqualsWithDelta(260, $written['Dee Driver']['y'], 2.0);
        $this->assertEqualsWithDelta(300, $written['12/11/2026']['y'], 2.0);
        $this->assertEqualsWithDelta(300, $written['2:41 PM']['y'], 2.0);
        $this->assertGreaterThan(330, $written['12/11/2026']['x']);

        // A file this application has written on can be written on again.
        $twice = $stamper->stamp($signed, [['text' => 'Filed 12/12/2026', 'x' => 40.0, 'y' => 100.0, 'size' => 9.0]]);
        $this->assertSoundPdf($twice);
        $again = $this->written($twice);
        $this->assertSame([true, true, true], [isset($again['Filed 12/12/2026']), isset($again['Avery Example']), isset($again['DOE, JANE'])]);
        $this->assertStringContainsString('/QMF ', $twice);
        $this->assertStringContainsString('/QMFx2 ', $twice);
    }
}
