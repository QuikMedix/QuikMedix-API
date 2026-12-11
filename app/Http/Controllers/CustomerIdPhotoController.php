<?php

namespace App\Http\Controllers;

use App\Actions\CustomerIdCheck;
use App\Support\AccessMessages;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The picture of a customer's ID taken at the door. It is not in the public folder: it is read
 * here, for the staff of the order's own pharmacy and for QuikMedix managers, and for nobody else.
 */
class CustomerIdPhotoController extends Controller
{
    public const array MANAGERS = ['superadmin', 'admin', 'dispadmin'];

    /** Whether the person may see the ID photos of this pharmacy's orders. */
    public static function maySee(?object $user, int|string $pharmacyId): bool
    {
        return $user !== null && ($user->hasAnyRole(...self::MANAGERS) || ($user->hasRole('medic') && (int) $user->pharmacy_id === (int) $pharmacyId));
    }

    public function __invoke(int $pharmacyId, int $orderId): Response
    {
        abort_unless(self::maySee(Auth::user(), $pharmacyId), 403, AccessMessages::NO_PERMISSION);
        $path = CustomerIdCheck::ready() ? DB::table('orders')->where('id', $orderId)->where('pharmacy_id', $pharmacyId)->value('id_photo') : null;
        abort_if(empty($path) || ! Storage::disk('local')->exists($path), 404, 'There is no ID photo for this order.');

        return response(Storage::disk('local')->get($path), 200, [
            'Content-Type' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg',
            // A picture of an ID is not left in a browser's or a proxy's cache.
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
