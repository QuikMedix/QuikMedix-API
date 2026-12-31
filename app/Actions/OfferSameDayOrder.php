<?php

namespace App\Actions;

use App\Models\DispatchZone;
use App\Models\RouteOffer;
use App\Support\OrderStatus;
use App\Support\PatientAddress;
use App\Support\RouteOffers;
use App\Support\SameDayOffers;
use App\Support\ServiceGate;
use App\Support\ServiceMap;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The system offers a Same Day order to drivers the moment it is made: straight from the
 * pharmacy to the patient, with no hub, paid by distance, and shown to the drivers near the
 * pharmacy (SameDayOffers). Orders of one pharmacy that wait at the same time share one offer.
 *
 * Only while the Super Admin has this switched on, only for an order a QuikMedix driver
 * delivers today, and only where Same Day is open in the state of the delivery address. Every other
 * order waits for dispatch on Route Offers, as before. Dispatch sees these offers there too and
 * can withdraw or change them like its own.
 */
class OfferSameDayOrder
{
    public function __construct(private PublishRouteOffer $publish) {}

    /** For the places an order is made: an order must never fail to be made because of its offer. */
    public static function quietly(int|string $orderId): void
    {
        try {
            if (SameDayOffers::on()) {
                app(self::class)->handle((int) $orderId);
            }
        } catch (Throwable $problem) {
            report($problem);
        }
    }

    /** @return RouteOffer|null the offer the order is in now, or null when it is left to dispatch */
    public function handle(int $orderId): ?RouteOffer
    {
        if (! SameDayOffers::on()) {
            return null;
        }
        // Still at its pharmacy, for a QuikMedix driver, with no driver and in no offer.
        $order = RouteOffers::waitingOrders()->where('orders.id', $orderId)->where('orders.statuse_id', OrderStatus::READY_FOR_PICKUP)
            ->first(['orders.id', 'orders.user_id', 'orders.pharmacy_id', 'orders.delivery_time_id', 'orders.dispatch_zone_id', 'orders.delivery_date']);
        if ($order === null || ServiceMap::network($order->delivery_time_id) !== ServiceMap::SAME_DAY) {
            return null;
        }
        // An order asked for a later day is not offered today: it waits for dispatch.
        if (! empty($order->delivery_date) && substr((string) $order->delivery_date, 0, 10) > today()->toDateString()) {
            return null;
        }
        $patient = DB::table('users')->where('id', $order->user_id)->first();
        $pharmacy = DB::table('pharmacys')->where('id', $order->pharmacy_id)->first(['id', 'name', 'location']);
        $state = $patient === null ? null : ServiceGate::stateOfPatient($patient);
        // Not where Same Day is closed, and not without both ends on the map: the distance is what it pays and who sees it.
        if ($patient === null || $pharmacy === null || empty($pharmacy->location) || empty(PatientAddress::primaryLocation($patient)) || ServiceGate::verdict($state, $order->delivery_time_id) !== null) {
            return null;
        }
        $zone = ($order->dispatch_zone_id === null ? null : DispatchZone::query()->find($order->dispatch_zone_id)) ?? SameDayOffers::stateZone((string) $state);
        if ($zone === null) {
            return null;
        }

        // One at a time for a pharmacy, so two orders made at once do not open two offers.
        return Cache::lock('same-day-offer:'.$pharmacy->id, 30)->block(10, function () use ($order, $pharmacy, $zone): ?RouteOffer {
            return $this->join($order, $pharmacy) ?? $this->open($order, $pharmacy, $zone);
        });
    }

    /** Adds the order to the pharmacy's offer of today that nobody took yet, when it has room. */
    private function join(object $order, object $pharmacy): ?RouteOffer
    {
        $offer = RouteOffer::query()->where('same_day', true)->where('pharmacy_id', $pharmacy->id)->where('status', RouteOffer::OPEN)
            ->whereDate('delivery_date', today())->orderByDesc('id')->first();
        if ($offer === null || RouteOffers::freeOrders((int) $offer->id)->count() >= SameDayOffers::settings()['max_stops']) {
            return null;
        }
        $added = DB::transaction(function () use ($offer, $order): bool {
            // Only while it is still open at this instant: a driver may be taking it.
            if (RouteOffer::query()->where('id', $offer->id)->where('status', RouteOffer::OPEN)->lockForUpdate()->doesntExist()) {
                return false;
            }
            DB::table('route_offer_orders')->insert(['route_offer_id' => $offer->id, 'order_id' => $order->id, 'leg' => RouteOffers::DELIVER]);
            $orders = RouteOffers::freeOrders((int) $offer->id);
            $stops = RouteOffers::stopCount($orders);
            $miles = RouteOffers::plan($orders)['miles'];
            $offer->update(['stops' => $stops, 'miles' => $miles, 'pay' => SameDayOffers::pay($miles, $stops)]);

            return true;
        });

        return $added ? $offer : null;
    }

    private function open(object $order, object $pharmacy, DispatchZone $zone): ?RouteOffer
    {
        $orders = RouteOffers::waitingOrders()->where('orders.id', $order->id)->join('users', 'users.id', '=', 'orders.user_id')->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')
            ->get(['orders.id', 'orders.user_id', 'orders.pharmacy_id', 'orders.statuse_id', 'orders.delivery_time_id', 'users.primary_address', 'users.location', 'users.location2', 'users.location3', 'pharmacys.location as pharmacy_location'])
            ->map(function (object $row): object {
                $row->leg = RouteOffers::DELIVER;

                return $row;
            });
        $offer = $this->publish->handle($zone, [$order->id], [
            'any_zone' => true, 'name' => 'Same Day: '.$pharmacy->name, 'pickup_time' => 'Now',
            'pay' => SameDayOffers::pay(RouteOffers::plan($orders)['miles'], 1),
            'same_day' => ['pharmacy_id' => (int) $pharmacy->id, 'origin' => $pharmacy->location],
            // Told at once: the drivers on shift near the pharmacy. The others find it in the app as the radius grows.
            'notify' => SameDayOffers::driversNear($pharmacy->location, SameDayOffers::radius(0)),
        ]);

        return $offer;
    }
}
