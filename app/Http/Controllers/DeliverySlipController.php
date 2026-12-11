<?php

namespace App\Http\Controllers;

use App\Actions\SignDeliverySlip;
use App\Exceptions\CannotStampPdf;
use App\Support\AccessMessages;
use App\Support\DeliverySlips;
use App\Support\OrderStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * The delivery slip a pharmacy uploaded to make an order, given back: as it was uploaded until
 * the order is delivered, and after that with the receiver's name, the date and time, the
 * signature and the driver written on it, for the pharmacy to file in its own system.
 *
 * Slips are in private storage. They are read here, for the staff of the order's own pharmacy and
 * for QuikMedix managers, and for nobody else.
 */
class DeliverySlipController extends Controller
{
    /** The most slips one day's download holds. */
    private const int MOST = 500;

    /** One order's slip. `?original=1` gives the file as it was uploaded, whatever the order's status. */
    public function show(Request $request, int $pharmacyId, int $orderId, SignDeliverySlip $sign): Response|RedirectResponse
    {
        abort_unless(CustomerIdPhotoController::maySee(Auth::user(), $pharmacyId), 403, AccessMessages::NO_PERMISSION);
        $slip = DeliverySlips::of($orderId);
        abort_if($slip === null || (int) $slip->pharmacy_id !== $pharmacyId, 404, 'There is no delivery slip for this order.');

        $pdf = (string) Storage::disk('local')->get($slip->slip_file);
        $signed = (int) $slip->statuse_id === OrderStatus::DELIVERED && ! $request->boolean('original');
        if ($signed) {
            try {
                $pdf = $sign->handle(DB::table('orders')->where('id', $orderId)->first(), $pdf);
            } catch (CannotStampPdf $problem) {
                Log::warning('Delivery slip: the signature could not be put on the uploaded PDF.', ['order' => $orderId, 'why' => $problem->getMessage()]);

                return redirect()->route('orders.show', [$pharmacyId, $orderId])
                    ->with('slip_error', 'The signature could not be written onto this PDF, because of the way the file is made. Download the slip as it was uploaded, and print the signed "Delivery Slip" from this page.');
            }
        }

        return $this->pdf($pdf, DeliverySlips::downloadName($slip, $signed));
    }

    /** The signed slips of every order of the pharmacy delivered on one day, in one zip file. */
    public function day(Request $request, int $pharmacyId, SignDeliverySlip $sign): Response|RedirectResponse
    {
        abort_unless(CustomerIdPhotoController::maySee(Auth::user(), $pharmacyId), 403, AccessMessages::NO_PERMISSION);
        $date = (string) $request->query('date', now()->toDateString());
        $back = fn (string $message): RedirectResponse => redirect('orders/'.$pharmacyId)->with('slip_error', $message);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            return $back('Choose the day whose signed slips you want.');
        }
        if (! DeliverySlips::ready() || ! class_exists(ZipArchive::class)) {
            return $back('Signed slips cannot be packed into one file on this server. Download each from its order.');
        }
        $orders = DB::table('orders')->where('pharmacy_id', $pharmacyId)->where('statuse_id', OrderStatus::DELIVERED)->whereNotNull('slip_file')
            ->where('finish', '>=', $date.' 00:00:00')->where('finish', '<=', $date.' 23:59:59')->orderBy('id')->limit(self::MOST)->get();

        $path = tempnam(sys_get_temp_dir(), 'slips');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $packed = 0;
        foreach ($orders as $order) {
            if (! Storage::disk('local')->exists($order->slip_file)) {
                continue;
            }
            try {
                $zip->addFromString('order-'.$order->id.'-'.DeliverySlips::downloadName($order, true), $sign->handle($order, (string) Storage::disk('local')->get($order->slip_file)));
                $packed++;
            } catch (CannotStampPdf $problem) {
                Log::warning('Delivery slip: the signature could not be put on the uploaded PDF.', ['order' => $order->id, 'why' => $problem->getMessage()]);
            }
        }
        $zip->close();
        $bytes = $packed === 0 ? '' : (string) file_get_contents($path);
        @unlink($path);
        if ($packed === 0) {
            return $back('No order made from an uploaded delivery slip was delivered on '.date('m/d/Y', strtotime($date)).'.');
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="signed-delivery-slips-'.$date.'.zip"',
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.str_replace('"', '', $name).'"',
            // A slip names a patient and their prescriptions: it is not left in a browser's or a proxy's cache.
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
