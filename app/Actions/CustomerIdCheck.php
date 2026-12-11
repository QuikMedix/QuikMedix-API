<?php

namespace App\Actions;

use App\Models\Order;
use App\Models\User;
use App\Support\DriverLicenseBarcode;
use App\Support\OrderStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An order the pharmacy marked "ID check" is handed over only against the customer's ID. At
 * the door the driver scans the barcode on the ID, which has to be a valid ID in the customer's
 * name, and photographs the front of it. Until both are done the delivery cannot be completed.
 *
 * Of the scan only the name on the ID, its expiry date, the time and the driver are kept; the
 * ID's number, the address and the date of birth on it are not. The photo is kept outside the
 * public folder and is shown only to the pharmacy's own staff and to QuikMedix managers.
 */
class CustomerIdCheck
{
    /** Where the photos are kept on the private disk. */
    public const string FOLDER = 'customer-ids';

    public const string NOT_READY = 'ID checks are not set up on the server yet.';

    public const string NOT_YOURS = 'This order is not on your route.';

    public const string NOT_NEEDED = 'This order does not need an ID check.';

    public const string CLOSED = 'This order is already closed.';

    public const string NOT_AN_ID = "That is not the barcode of a driver's license or ID card. Scan the barcode on the back of the customer's ID.";

    /** Delivered, cancelled, returned to the pharmacy: nothing more is checked. */
    private const array FINISHED = [OrderStatus::DELIVERED, 5, 10];

    /** Until the migration has run no order asks for an ID. Looked up once a request. */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasColumn('orders', 'id_check'), false, false));
        }

        return (bool) app($key);
    }

    /**
     * Where the ID check of an order stands.
     *
     * @param  object|null  $order  the orders row
     * @return array{needed: bool, scanned: bool, photo: bool, done: bool}
     */
    public static function state(?object $order): array
    {
        $needed = self::ready() && $order !== null && (int) ($order->id_check ?? 0) === 1;
        $scanned = $needed && ! empty($order->id_check_at);
        $photo = $needed && ! empty($order->id_photo);

        return ['needed' => $needed, 'scanned' => $scanned, 'photo' => $photo, 'done' => ! $needed || ($scanned && $photo)];
    }

    /**
     * Puts the state of the ID check on an order row that goes to the driver's app, and takes
     * off it where the photo is kept: "id_check" stays 1 or 0 for whether the pharmacy asked.
     */
    public static function forDriver(object $order): object
    {
        $state = self::state($order);
        $order->id_check = $state['needed'] ? 1 : 0;
        $order->id_check_scanned = $state['scanned'];
        $order->id_photo_taken = $state['photo'];
        $order->id_check_done = $state['done'];
        unset($order->id_photo, $order->id_check_by);

        return $order;
    }

    /** What still stands between the order and its handover, or null when nothing does. */
    public static function blocker(?object $order): ?string
    {
        $state = self::state($order);

        return match (true) {
            $state['done'] => null,
            ! $state['scanned'] && ! $state['photo'] => "This order needs an ID check. Scan the customer's ID and take a picture of the front of it before handing the order over.",
            ! $state['scanned'] => "This order needs an ID check. Scan the barcode on the customer's ID before handing the order over.",
            default => "This order needs an ID check. Take a picture of the front of the customer's ID before handing the order over.",
        };
    }

    /** The pharmacy asks for the ID check on an order, or takes it back. An order already checked keeps what was recorded. */
    public static function ask(int|string $orderId, bool $needed): void
    {
        if (self::ready()) {
            Order::query()->where('id', $orderId)->update(['id_check' => $needed ? 1 : 0]);
        }
    }

    /**
     * The driver scanned the barcode on the customer's ID.
     *
     * @param  string  $code  the order's number, or a package code such as "15_1"
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public static function scan(User $driver, string $code, string $barcode): array
    {
        [$status, $order] = self::orderFor($driver, $code);
        if ($status !== 200) {
            return [$status, $order];
        }
        $id = DriverLicenseBarcode::read($barcode);
        if ($id === null) {
            return [422, ['message' => self::NOT_AN_ID, 'errors' => 'Unprocessable'] + ['id_check' => self::state($order)]];
        }
        $onId = Str::title(mb_strtolower(trim($id['first'].' '.$id['last'])));
        if ($id['expires'] !== null && $id['expires']->endOfDay()->isPast()) {
            return [422, ['message' => "This ID expired on {$id['expires']->format('M j, Y')}. Ask for a valid ID, or message dispatch.", 'errors' => 'Unprocessable', 'id_check' => self::state($order)]];
        }
        $customer = DB::table('users')->where('id', $order->user_id)->first(['name', 'last_name']);
        $named = trim(($customer->name ?? '').' '.($customer->last_name ?? ''));
        if (! DriverLicenseBarcode::sameName($id['first'], $id['last'], $named)) {
            return [422, ['message' => "This ID is in the name of $onId. The order is for $named. Hand it over only against $named's own ID, or message dispatch.", 'errors' => 'Unprocessable', 'id_check' => self::state($order)]];
        }
        Order::query()->where('id', $order->id)->update(['id_check_at' => now(), 'id_check_by' => $driver->id, 'id_check_name' => mb_substr($onId, 0, 120), 'id_check_expires' => $id['expires']?->toDateString()]);
        $state = self::state(DB::table('orders')->where('id', $order->id)->first());

        return [200, ['message' => "ID verified: $onId.".($state['photo'] ? ' The order can be handed over.' : ' Now take a picture of the front of the ID.'), 'order_id' => (int) $order->id, 'id_check' => $state]];
    }

    /**
     * The driver's picture of the front of the customer's ID. A new one takes the place of the earlier one.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public static function photo(User $driver, string $code, UploadedFile $image): array
    {
        [$status, $order] = self::orderFor($driver, $code);
        if ($status !== 200) {
            return [$status, $order];
        }
        // Kept on the private disk under a name nobody can guess; it is read back only through the page that checks who asks.
        $path = Storage::disk('local')->putFileAs(self::FOLDER, $image, $order->id.'-'.Str::random(32).'.'.strtolower($image->getClientOriginalExtension() ?: 'jpg'));
        if (! empty($order->id_photo)) {
            Storage::disk('local')->delete($order->id_photo);
        }
        Order::query()->where('id', $order->id)->update(['id_photo' => $path, 'id_photo_at' => now()]);
        $state = self::state(DB::table('orders')->where('id', $order->id)->first());

        return [201, ['message' => 'ID photo saved.'.($state['scanned'] ? ' The order can be handed over.' : " Now scan the barcode on the customer's ID."), 'order_id' => (int) $order->id, 'id_check' => $state]];
    }

    /**
     * The ID check of one order for its page.
     *
     * @return object|null null before the migration
     */
    public static function of(int $orderId): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table('orders')->leftJoin('users as checker', 'checker.id', '=', 'orders.id_check_by')->where('orders.id', $orderId)
            ->first(['orders.pharmacy_id', 'orders.id_check', 'orders.id_check_at', 'orders.id_check_name', 'orders.id_check_expires', 'orders.id_photo', 'orders.id_photo_at', 'checker.name as driver_name', 'checker.last_name as driver_last_name']);
    }

    /**
     * The order the driver means, when it is theirs, needs the check and is still open.
     *
     * @return array{0: int, 1: object|array<string, mixed>} 200 and the order, or the status and the answer to give
     */
    private static function orderFor(User $driver, string $code): array
    {
        if (! self::ready()) {
            return [503, ['message' => self::NOT_READY, 'errors' => 'Service Unavailable']];
        }
        $order = DB::table('orders')->where('id', (int) explode('_', $code)[0])->first();
        $onRoute = $order !== null && ((int) $order->driver_id === (int) $driver->id
            || DB::table('routes_priority')->where('driver_id', $driver->id)->where('order_id', $order->id)->exists());
        if (! $onRoute) {
            return [403, ['message' => self::NOT_YOURS, 'errors' => 'Forbidden']];
        }
        if ((int) $order->id_check !== 1) {
            return [409, ['message' => self::NOT_NEEDED, 'errors' => 'Conflict']];
        }
        if (in_array((int) $order->statuse_id, self::FINISHED, true)) {
            return [409, ['message' => self::CLOSED, 'errors' => 'Conflict']];
        }

        return [200, $order];
    }
}
