<?php

namespace App\Actions;

use App\Models\Order;
use App\Models\User;
use App\Support\Notifications;
use App\Support\OrderStatus;
use App\Support\PublicUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A fridge order travels in the driver's portable fridge. Once the driver has collected it,
 * the driver photographs the medication inside the fridge, and the pharmacy sees the photo on
 * the order's page.
 *
 * The photo is asked for and not enforced: an order can still be delivered without it, and
 * the order's page then says that no photo was taken.
 */
class FridgePhoto
{
    public const string FOLDER = '/images/fridge/';

    public const string SAVED = 'Fridge photo saved. The pharmacy can see it.';

    public const string NOT_FRIDGE = 'This order is not a fridge order.';

    public const string NOT_YOURS = 'This order is not on your route.';

    public const string CLOSED = 'This order is already closed.';

    public const string NOT_READY = 'Fridge photos are not set up on the server yet.';

    /** With the driver: collected, or on the way to the patient. */
    private const array CARRIED = [OrderStatus::PICKED_UP, OrderStatus::ON_THE_WAY];

    /** Delivered, cancelled, returned to the pharmacy: nothing more is photographed. */
    private const array FINISHED = [OrderStatus::DELIVERED, 5, 10];

    /** Until the migration has run there is nowhere to keep a photo, and none is asked for. Looked up once a request. */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasColumn('orders', 'fridge_photo'), false, false));
        }

        return (bool) app($key);
    }

    /**
     * The fridge orders the driver is carrying that have no photo yet.
     *
     * @return list<int>
     */
    public static function needed(int $driverId): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table('orders')->where('driver_id', $driverId)->where('fridge', 1)->whereIn('statuse_id', self::CARRIED)->whereNull('fridge_photo')
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The photo of one order for its page: where it is, when it was taken and by whom.
     *
     * @return object{fridge_photo: ?string, fridge_photo_at: ?string, driver_name: ?string, driver_last_name: ?string}|null null before the migration
     */
    public static function of(int $orderId): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table('orders')->leftJoin('users as taker', 'taker.id', '=', 'orders.fridge_photo_by')->where('orders.id', $orderId)
            ->first(['orders.fridge_photo', 'orders.fridge_photo_at', 'taker.name as driver_name', 'taker.last_name as driver_last_name']);
    }

    /** Whether the scan of this order should ask the driver for the photo. */
    public static function neededFor(int $orderId): bool
    {
        return self::ready() && DB::table('orders')->where('id', $orderId)->where('fridge', 1)->whereNull('fridge_photo')->exists();
    }

    /**
     * Saves the driver's photo of the order in the portable fridge and tells the pharmacy.
     * A new photo of the same order takes the place of the earlier one.
     *
     * @param  string  $code  the order's number, or a package code such as "15_1"
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public static function store(User $driver, string $code, UploadedFile $image): array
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
        if ((int) $order->fridge !== 1) {
            return [409, ['message' => self::NOT_FRIDGE, 'errors' => 'Conflict']];
        }
        if (in_array((int) $order->statuse_id, self::FINISHED, true)) {
            return [409, ['message' => self::CLOSED, 'errors' => 'Conflict']];
        }

        $name = PublicUpload::name($image);
        $image->move(public_path().self::FOLDER, $name);
        Order::query()->where('id', $order->id)->update(['fridge_photo' => self::FOLDER.$name, 'fridge_photo_at' => now(), 'fridge_photo_by' => $driver->id]);
        self::tellPharmacy($order);

        return [201, [
            'message' => self::SAVED,
            'order_id' => (int) $order->id,
            'fridge_photo' => url(self::FOLDER.$name),
            'fridge_photos_needed' => self::needed((int) $driver->id),
        ]];
    }

    /** The pharmacy's staff get a notice that leads to the order's page. */
    private static function tellPharmacy(object $order): void
    {
        try {
            $staff = DB::table('users')->where('role', 'medic')->where('pharmacy_id', $order->pharmacy_id)->pluck('id')->map(fn ($id): string => (string) $id)->all();
            if ($staff !== []) {
                Notifications::send_push_web($staff, 'Fridge photo', "Order #{$order->id}: the driver sent a photo of the medication in the portable fridge.",
                    "/orders/{$order->pharmacy_id}/show/{$order->id}", 'fridge');
            }
        } catch (Throwable $problem) {
            // The photo is saved and shows on the order's page.
            report($problem);
        }
    }
}
