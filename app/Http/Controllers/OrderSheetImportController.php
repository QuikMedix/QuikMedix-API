<?php

namespace App\Http\Controllers;

use App\Actions\CreateSheetOrders;
use App\Actions\ReadOrderSheet;
use App\Exceptions\UnreadableSheet;
use App\Http\Controllers\Concerns\RendersPages;
use App\Support\AccessMessages;
use App\Support\SheetReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Many orders from one spreadsheet, on a pharmacy's Orders page.
 *
 * Three steps: the file is uploaded; every row is checked and shown, with nothing saved; and the
 * orders are made when the person presses Create. Between the last two the checked rows wait in
 * private storage, under a name only that person's check page knows.
 */
class OrderSheetImportController extends Controller
{
    use RendersPages;

    /** Where checked sheets wait to be created. They hold customers' details, so they are removed once used, or after a day. */
    public const string FOLDER = 'order-imports';

    public function form(Request $request, string $pharmacy_id): View|array|RedirectResponse
    {
        if ($blocked = $this->blocked($pharmacy_id)) {
            return $blocked;
        }

        return $this->page($request, $this->uploadPage($pharmacy_id, ''));
    }

    /** The empty workbook with the headings, the choices as drop-downs, and a sheet on how to fill it. */
    public function template(string $pharmacy_id): Response
    {
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);

        return response((string) file_get_contents(resource_path('templates/order-import.xlsx')), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="QuikMedix-order-import.xlsx"',
        ]);
    }

    /** Reads the uploaded file and shows every row checked. Nothing is saved to the pharmacy's records. */
    public function check(Request $request, string $pharmacy_id, SheetReader $reader, ReadOrderSheet $read): View|RedirectResponse
    {
        if ($blocked = $this->blocked($pharmacy_id)) {
            return $blocked;
        }
        $file = $request->file('sheet');
        $times = DB::table('delivery_times')->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $methods = DB::table('delivery_methods')->pluck('id')->map(fn ($id): string => (string) $id)->all();
        if ($file === null || ! $file->isValid()) {
            return $this->uploadPage($pharmacy_id, 'Choose the spreadsheet to upload. It can be up to 5 MB.');
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            return $this->uploadPage($pharmacy_id, 'This file is larger than 5 MB. Keep only the order rows in it and upload it again.');
        }
        if (! in_array((string) $request->input('delivery_time'), $times, true) || ! in_array((string) $request->input('delivery_method'), $methods, true)) {
            return $this->uploadPage($pharmacy_id, 'Choose the delivery time and the delivery option for rows that leave them empty.');
        }

        // Each address is looked up on the map; a full file takes longer than a page usually may.
        set_time_limit(300);
        try {
            $rows = $reader->rows($file->getRealPath(), (string) $file->getClientOriginalExtension(), ReadOrderSheet::MOST_ROWS + 1);
            $checked = $read->handle($pharmacy_id, $rows, ['delivery_time' => (int) $request->input('delivery_time'), 'delivery_method' => (int) $request->input('delivery_method')]);
        } catch (UnreadableSheet $problem) {
            return $this->uploadPage($pharmacy_id, $problem->getMessage());
        }

        $this->forgetOld();
        $batch = null;
        if ($checked['orders'] !== []) {
            $batch = Str::random(40);
            Storage::disk('local')->put(self::FOLDER.'/'.$batch.'.json', json_encode([
                'pharmacy_id' => (int) $pharmacy_id, 'user_id' => Auth::id(), 'orders' => $checked['orders'], 'problems' => $checked['problems'],
            ]));
        }

        return view('import.sheet_check', [
            'pharmacy_id' => $pharmacy_id, 'batch' => $batch, 'file' => $file->getClientOriginalName(), 'checked' => $checked,
            'times' => DB::table('delivery_times')->pluck('name', 'id')->all(), 'methods' => DB::table('delivery_methods')->pluck('name', 'id')->all(),
            'newCustomers' => count(array_filter($checked['orders'], fn (array $order): bool => $order['patient_id'] === null)),
            'title' => 'Import Orders', 'br1' => 'Orders', 'br2' => 'Import Orders', 'alert' => '',
        ]);
    }

    /** Makes the orders of a checked sheet. A sheet is made into orders once. */
    public function create(Request $request, string $pharmacy_id, string $batch, CreateSheetOrders $create): View|RedirectResponse
    {
        if ($blocked = $this->blocked($pharmacy_id)) {
            return $blocked;
        }
        $path = self::FOLDER.'/'.$batch.'.json';
        $waiting = preg_match('/^[A-Za-z0-9]{40}$/', $batch) && Storage::disk('local')->exists($path) ? json_decode((string) Storage::disk('local')->get($path), true) : null;
        // Taken away before the orders are made, so a second press of the button finds nothing to make. Of two presses at
        // the same moment only one can rename the file.
        $mine = $path.'.'.Str::random(8);
        if (! is_array($waiting) || (int) $waiting['pharmacy_id'] !== (int) $pharmacy_id || (int) $waiting['user_id'] !== (int) Auth::id()
            || ! @rename(Storage::disk('local')->path($path), Storage::disk('local')->path($mine))) {
            return $this->uploadPage($pharmacy_id, 'These rows were already made into orders, or the page was open for more than a day. Look at the Orders page before uploading the file again; a prescription that is already on an open order is not ordered twice.');
        }
        Storage::disk('local')->delete($mine);

        set_time_limit(300);
        $made = $create->handle($pharmacy_id, $waiting['orders'], Auth::user(), $request->boolean('text_logins'));

        return view('import.sheet_done', [
            'pharmacy_id' => $pharmacy_id, 'created' => $made['created'], 'leftOut' => [...$waiting['problems'], ...$made['failed']],
            'title' => 'Import Orders', 'br1' => 'Orders', 'br2' => 'Import Orders', 'alert' => '',
        ]);
    }

    /** A pharmacy with an unpaid balance is sent to billing, as on the order form; anyone else's pharmacy is refused. */
    private function blocked(string $pharmacy_id): ?RedirectResponse
    {
        if (Auth::user()->pharmacy_balance_ban()) {
            return redirect('billing/'.Auth::user()->pharmacy_id);
        }
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        abort_unless(DB::table('pharmacys')->where('id', $pharmacy_id)->exists(), 404, 'Pharmacy not found.');

        return null;
    }

    private function uploadPage(string $pharmacy_id, string $alert): View
    {
        return view('import.sheet', [
            'pharmacy_id' => $pharmacy_id, 'alert' => $alert, 'most' => ReadOrderSheet::MOST_ROWS,
            'delivery_times' => DB::table('delivery_times')->orderBy('id')->get(), 'delivery_methods' => DB::table('delivery_methods')->orderBy('id')->get(),
            'columns' => ReadOrderSheet::COLUMNS,
            'title' => 'Import Orders', 'br1' => 'Orders', 'br2' => 'Import Orders',
        ]);
    }

    /** Checked sheets nobody came back to are removed after a day. */
    private function forgetOld(): void
    {
        foreach (Storage::disk('local')->files(self::FOLDER) as $path) {
            if (Storage::disk('local')->lastModified($path) < now()->subDay()->getTimestamp()) {
                Storage::disk('local')->delete($path);
            }
        }
    }
}
