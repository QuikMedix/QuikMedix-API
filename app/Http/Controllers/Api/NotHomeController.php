<?php

namespace App\Http\Controllers\Api;

use App\Actions\NotHome;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "I won't be home" in the patient app, and the driver's side of it.
 *
 * The patient reads what can be asked for an order, confirms a drop-off spot with a signature,
 * or confirms a new day. The driver reports a spot that cannot be reached.
 */
class NotHomeController extends Controller
{
    use RespondsWithApiErrors;

    /** What the patient can ask for this order now. Nothing is changed by reading it. */
    public function show(Request $request, int $orderId): JsonResponse
    {
        $order = $this->ownOrder($request, $orderId);

        return $order === null ? $this->notFound('Order not found') : response()->json(NotHome::options($order));
    }

    /** "Confirm drop-off at this spot": the spot as typed, and the signature drawn for this delivery. */
    public function leave(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        if ($this->ownOrder($request, $orderId) === null) {
            return $this->notFound('Order not found');
        }
        $spot = trim((string) preg_replace('/\s+/', ' ', (string) $request->input('spot')));
        if (mb_strlen($spot) < 5 || mb_strlen($spot) > 300) {
            return response()->json(['message' => 'Describe the exact spot where the package should be left, in 5 to 300 characters.', 'errors' => 'Spot'], 422);
        }
        $picture = $this->signature($request);
        if ($picture === null) {
            return response()->json(['message' => 'Sign for this delivery before you confirm.', 'errors' => 'Signature'], 422);
        }
        // The answer decides whether the picture is kept: a request that is not taken leaves nothing behind.
        $path = '/images/signature/'.Str::random(40).'.png';
        @mkdir(public_path('images/signature'), 0775, true);
        file_put_contents(public_path(ltrim($path, '/')), $picture);
        [$status, $answer] = $notHome->leave($orderId, $request->user(), $spot, $path, $request->input('copay') === 'approval');
        if ($status !== 201) {
            @unlink(public_path(ltrim($path, '/')));
        }

        return response()->json($answer, $status);
    }

    /** "Confirm new date". */
    public function reschedule(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        if ($this->ownOrder($request, $orderId) === null) {
            return $this->notFound('Order not found');
        }
        $date = (string) $request->input('date');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return response()->json(['message' => 'Pick the new day.', 'errors' => 'Date'], 422);
        }
        [$status, $answer] = $notHome->reschedule($orderId, $request->user(), $date);

        return response()->json($answer, $status);
    }

    /** The driver cannot get to the spot the patient named. */
    public function noAccess(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        [$status, $answer] = $notHome->noAccess($orderId, $request->user(), $request->input('note'));

        return response()->json($answer, $status);
    }

    /** The order, when it is the signed-in patient's own and the feature is there. */
    private function ownOrder(Request $request, int $orderId): ?object
    {
        if (! NotHome::ready() || ! $request->user()->hasRole('user')) {
            return null;
        }

        return DB::table('orders')->where('id', $orderId)->where('user_id', $request->user()->id)->first();
    }

    /**
     * The signature as PNG bytes: sent as a file, or as base64 text. A picture with nothing
     * drawn on it is not a signature.
     */
    private function signature(Request $request): ?string
    {
        $bytes = $request->hasFile('signature') ? (string) file_get_contents($request->file('signature')->getRealPath())
            : (string) base64_decode((string) preg_replace('#^data:image/\w+;base64,#', '', (string) $request->input('signature')), true);
        if ($bytes === '' || strlen($bytes) > 3 * 1024 * 1024) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false || imagesx($image) < 40 || imagesy($image) < 20) {
            return null;
        }
        // Looked at small, on white: a drawn line leaves something darker than the ground.
        $small = imagecreatetruecolor(96, 48);
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $image, 0, 0, 0, 0, 96, 48, imagesx($image), imagesy($image));
        [$darkest, $lightest] = [255, 0];
        for ($y = 0; $y < 48; $y++) {
            for ($x = 0; $x < 96; $x++) {
                $colour = imagecolorat($small, $x, $y);
                $light = (int) ((($colour >> 16) & 0xFF) * 0.299 + (($colour >> 8) & 0xFF) * 0.587 + ($colour & 0xFF) * 0.114);
                [$darkest, $lightest] = [min($darkest, $light), max($lightest, $light)];
            }
        }
        if ($lightest - $darkest < 25) {
            return null;
        }
        // Saved again as PNG, so what is kept is a picture and nothing else the upload carried.
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
