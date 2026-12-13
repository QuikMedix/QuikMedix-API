<?php

namespace App\Http\Controllers\Api;

use App\Actions\NotHome;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Manage your delivery" in the patient app, and the driver's side of it.
 *
 * The patient reads what can be asked for an order; has a code texted and types it in; sends a
 * request to have the order left unattended, with the spot, a signature and the picture the
 * camera took while they signed; withdraws it; asks the pharmacy for a call instead; or confirms
 * a new day. The driver reports a spot that cannot be reached.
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

    /** Texts the code that confirms who is asking. */
    public function code(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        if ($this->ownOrder($request, $orderId) === null) {
            return $this->notFound('Order not found');
        }
        [$status, $answer] = $notHome->sendCode($orderId, $request->user());

        return response()->json($answer, $status);
    }

    /** The code as the patient typed it. */
    public function verify(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        if ($this->ownOrder($request, $orderId) === null) {
            return $this->notFound('Order not found');
        }
        [$status, $answer] = $notHome->verifyCode($orderId, $request->user(), (string) $request->input('code'));

        return response()->json($answer, $status);
    }

    /**
     * The request to have the order left unattended: the spot as typed, the signature drawn for
     * this delivery, the picture the camera took meanwhile, and the patient's word that they
     * understand. It goes to the pharmacy for approval.
     */
    public function leave(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        $order = $this->ownOrder($request, $orderId);
        if ($order === null) {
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
        // Without the picture a request is not made in the app: the pharmacy approves it by phone, or not at all.
        $photo = $request->boolean('photo_consent') ? $this->photo($request) : null;
        if ($photo === null) {
            $pharmacy = DB::table('pharmacys')->where('id', $order->pharmacy_id)->first(['name', 'phone']);

            return response()->json(['message' => $request->boolean('photo_consent') ? 'The picture taken while you signed could not be used. Uncover the camera and sign again.'
                : 'This request needs photo verification. Without it, call your pharmacy to ask for approval by phone.', 'errors' => 'Photo',
                'pharmacy' => ['name' => $pharmacy->name ?? null, 'phone' => empty($pharmacy->phone) ? null : (string) $pharmacy->phone]], 422);
        }
        // The answer decides whether the pictures are kept: a request that is not taken leaves nothing behind.
        $path = '/images/signature/'.Str::random(40).'.png';
        @mkdir(public_path('images/signature'), 0775, true);
        file_put_contents(public_path(ltrim($path, '/')), $picture);
        // The customer's own picture is not put in the public folder.
        $photoPath = NotHome::PHOTOS.'/'.Str::random(40).'.jpg';
        Storage::disk('local')->put($photoPath, $photo);
        [$status, $answer] = $notHome->leave($orderId, $request->user(), $spot, $path, $photoPath, $request->input('copay') === 'approval', $request->boolean('understood'));
        if ($status !== 201) {
            @unlink(public_path(ltrim($path, '/')));
            Storage::disk('local')->delete($photoPath);
        }

        return response()->json($answer, $status);
    }

    /** The patient takes the request back, before the driver arrives. */
    public function withdraw(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        if ($this->ownOrder($request, $orderId) === null) {
            return $this->notFound('Order not found');
        }
        [$status, $answer] = $notHome->withdraw($orderId, $request->user());

        return response()->json($answer, $status);
    }

    /** The patient does not want their picture taken and asks the pharmacy to call them. */
    public function askByPhone(Request $request, int $orderId, NotHome $notHome): JsonResponse
    {
        if ($this->ownOrder($request, $orderId) === null) {
            return $this->notFound('Order not found');
        }
        [$status, $answer] = $notHome->askByPhone($orderId, $request->user(), $request->input('message'));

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
        $image = $this->picture($request, 'signature', 3, 40, 20);
        if ($image === null) {
            return null;
        }
        // Saved again as PNG, so what is kept is a picture and nothing else the upload carried.
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * The picture the camera took while the patient signed, as JPEG bytes no wider or taller
     * than 1280. A frame with nothing on it (a covered lens) is not a picture of anyone.
     */
    private function photo(Request $request): ?string
    {
        $image = $this->picture($request, 'photo', 8, 160, 160);
        if ($image === null) {
            return null;
        }
        $scale = min(1, 1280 / max(imagesx($image), imagesy($image)));
        $kept = imagecreatetruecolor((int) round(imagesx($image) * $scale), (int) round(imagesy($image) * $scale));
        imagecopyresampled($kept, $image, 0, 0, 0, 0, imagesx($kept), imagesy($kept), imagesx($image), imagesy($image));
        // Saved again, so where and with what it was taken is not kept with it.
        ob_start();
        imagejpeg($kept, null, 82);

        return (string) ob_get_clean();
    }

    /**
     * A picture sent as a file or as base64 text, when it is one, is large enough, and shows
     * something: looked at small, there is more than one shade on it.
     */
    private function picture(Request $request, string $field, int $megabytes, int $width, int $height): ?\GdImage
    {
        $bytes = $request->hasFile($field) ? (string) file_get_contents($request->file($field)->getRealPath())
            : (string) base64_decode((string) preg_replace('#^data:image/\w+;base64,#', '', (string) $request->input($field)), true);
        if ($bytes === '' || strlen($bytes) > $megabytes * 1024 * 1024) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false || imagesx($image) < $width || imagesy($image) < $height) {
            return null;
        }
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

        return $lightest - $darkest < 25 ? null : $image;
    }
}
