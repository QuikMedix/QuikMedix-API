<?php

namespace App\Support;

use App\Models\PackageTransition;
use App\Models\RouteOffer;
use App\Models\RouteStop;
use App\Models\RouteStopLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Returns in the Same Day network, which has no hub: a package that was not delivered goes back
 * to the pharmacy it came from, and the pharmacy confirms it has it again.
 *
 * Until that is confirmed the package is in the driver's name and the return stop is on the
 * driver's route, so the route is not finished and the driver takes no other.
 */
final class SameDayReturns
{
    /** Still to be collected or loaded: an order in one of these is at a pickup stop, not coming back. */
    private const array WAITING = [OrderStatus::READY_FOR_PICKUP, 2, OrderStatus::HUB];

    /**
     * The pharmacy an order goes back to when it is not delivered: the one it came from, when the
     * driver has it on a Same Day offer the system made. Null for every other order, which goes
     * back where it did before. Never stops a failed delivery from being recorded: a problem
     * here is reported and the answer is null.
     */
    public static function pharmacyFor(int|string $orderId, int|string|null $driverId): ?int
    {
        if (empty($driverId) || ! SameDayOffers::ready()) {
            return null;
        }
        $pharmacy = rescue(fn () => DB::table('route_offer_orders')->join('route_offers', 'route_offers.id', '=', 'route_offer_orders.route_offer_id')
            ->where('route_offer_orders.order_id', $orderId)->where('route_offers.same_day', true)
            ->where('route_offers.status', RouteOffer::ACCEPTED)->where('route_offers.driver_id', $driverId)
            ->orderByDesc('route_offers.id')->value('route_offers.pharmacy_id'));

        return empty($pharmacy) ? null : (int) $pharmacy;
    }

    /**
     * Whether an order at a pharmacy stop is being brought back there, not collected: it left the
     * pharmacy already and nothing else of it is left on the route. (An order of several bags is
     * on its way after the first scan while its pickup goes on: it still has its patient stop.)
     *
     * @param  Collection<int, object>  $driverStops  every routes_priority row of the driver
     * @param  object  $order  with id and statuse_id
     */
    public static function isReturn(Collection $driverStops, object $order): bool
    {
        return ! in_array((int) $order->statuse_id, self::WAITING, true)
            && ! $driverStops->contains(fn (object $stop): bool => (int) $stop->order_id === (int) $order->id && $stop->type !== 'pharmacy');
    }

    /**
     * The packages on their way back to a pharmacy with a QuikMedix driver, for its orders page.
     *
     * @return list<object> each with order_id, status, patient, driver, driver_phone, bags
     */
    public static function comingBack(int|string|null $pharmacyId): array
    {
        if (empty($pharmacyId) || ! is_numeric($pharmacyId)) {
            return [];
        }

        return DB::table('routes_priority')->where('routes_priority.type', 'pharmacy')->where('routes_priority.type_id', $pharmacyId)
            ->join('orders', 'orders.id', '=', 'routes_priority.order_id')->where('orders.pharmacy_id', $pharmacyId)
            ->whereColumn('orders.driver_id', 'routes_priority.driver_id')->where('orders.type_driver', 1)->whereNotIn('orders.statuse_id', self::WAITING)
            ->whereNotExists(fn ($other) => $other->from('routes_priority as other')->whereColumn('other.order_id', 'routes_priority.order_id')
                ->whereColumn('other.driver_id', 'routes_priority.driver_id')->where('other.type', '!=', 'pharmacy'))
            ->leftJoin('users as patients', 'patients.id', '=', 'orders.user_id')->leftJoin('users as drivers', 'drivers.id', '=', 'routes_priority.driver_id')
            ->leftJoin('statuses', 'statuses.id', '=', 'orders.statuse_id')
            ->orderBy('orders.id')->distinct()
            ->get(['orders.id as order_id', 'orders.statuse_id', 'orders.count_bags as bags', 'statuses.name as status', 'routes_priority.driver_id',
                'patients.name as patient_name', 'patients.last_name as patient_last_name', 'drivers.name as driver_name', 'drivers.last_name as driver_last_name', 'drivers.phone as driver_phone'])
            ->map(function (object $row): object {
                $row->order_id = (int) $row->order_id;
                $row->patient = trim(($row->patient_name ?? '').' '.($row->patient_last_name ?? ''));
                $row->driver = trim(($row->driver_name ?? '').' '.($row->driver_last_name ?? ''));

                return $row;
            })->all();
    }

    /**
     * The pharmacy has the package again: the return stop leaves the driver's route and is kept
     * in the route log, and the hand-over is written down with who confirmed it. A delivery that
     * failed becomes Returned and is closed; why it failed stays with its attempt. A package sent
     * back for another reason (a new delivery day, a delivery dispatch did not confirm) waits at
     * its pharmacy for a driver again.
     *
     * @return string|null why it was not recorded, or null when it was
     */
    public static function receive(int|string $pharmacyId, int|string $orderId, ?int $by): ?string
    {
        return DB::transaction(function () use ($pharmacyId, $orderId, $by): ?string {
            $package = collect(self::comingBack($pharmacyId))->firstWhere('order_id', (int) $orderId);
            if ($package === null) {
                return 'Package #'.(int) $orderId.' is not on its way back to this pharmacy.';
            }
            $stops = RouteStop::query()->where('order_id', $package->order_id)->where('driver_id', $package->driver_id)->where('type', 'pharmacy')->where('type_id', $pharmacyId);
            foreach ((clone $stops)->get() as $stop) {
                RouteStopLog::query()->insert(['id' => $stop->id, 'driver_id' => $stop->driver_id, 'order_id' => $stop->order_id, 'type' => $stop->type, 'type_id' => $stop->type_id, 'type_pay' => $stop->type_pay, 'pay_value' => $stop->pay_value]);
            }
            $stops->delete();
            // Custody: from the driver back to the pharmacy. For a return, user_id is the staff member who confirmed it.
            PackageTransition::query()->insert(['order_id' => $package->order_id, 'pharmacy_id' => (int) $pharmacyId, 'driver_id' => $package->driver_id, 'user_id' => $by, 'target' => 'returned', 'created' => now()]);
            // No longer in the driver's hands, which is what On the way, Unavailable and Refused say of an order with a driver.
            DB::table('orders')->where('id', $package->order_id)->update(in_array((int) $package->statuse_id, [OrderStatus::ON_THE_WAY, OrderStatus::PICKED_UP], true)
                ? ['statuse_id' => OrderStatus::READY_FOR_PICKUP, 'driver_id' => null]
                : ['statuse_id' => OrderStatus::RETURNED]);

            return null;
        });
    }
}
