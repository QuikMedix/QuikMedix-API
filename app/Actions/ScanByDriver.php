<?php

namespace App\Actions;

use App\Models\DriverPayout;
use App\Models\Order;
use App\Models\PackageTransition;
use App\Models\RouteStop;
use App\Models\RouteStopLog;
use App\Support\Notifications;
use App\Support\OrderStatus;
use App\Support\PatientNotice;
use App\Support\PickupSummary;
use App\Support\RouteOffers;
use Illuminate\Support\Facades\DB;

/**
 * A driver scans a package: at the pharmacy when collecting it, or at the hub when loading it.
 * The scan records who has the package, moves the order along, completes the pharmacy stop once
 * every bag of the order is scanned, and tells the driver what kind of order it is and what to
 * do with it: bring it to the hub, or deliver it today.
 *
 * A package the pharmacy hands over that is not on the driver's list yet joins the route, when
 * it is that pharmacy's order and still waiting for a driver.
 */
class ScanByDriver
{
    /** Scans older than this are another day's and do not count towards a pickup. */
    private const int HOURS_COUNTED = 18;

    /**
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function handle(object $driver, string $code): array
    {
        $parts = explode('_', $code);
        $orderId = (int) $parts[0];
        $bag = max(1, (int) ($parts[1] ?? 1));
        if ($orderId < 1) {
            return [400, ['message' => 'Something is wrong with this field!', 'errors' => 'Bad Request']];
        }
        $order = Order::query()->where('id', $orderId)->where('driver_id', $driver->id)->first() ?? $this->join($driver, $orderId);
        if ($order === null) {
            return [400, ['message' => 'You cannot changed this order', 'errors' => 'Forbidden']];
        }

        $status = (int) $order->statuse_id;
        $toHub = RouteStop::query()->where('driver_id', $driver->id)->where('order_id', $order->id)->where('type', 'office')->exists();
        $offer = $this->offer($driver, $order->id);
        $recent = fn (string $target) => PackageTransition::query()->where('order_id', $order->id)->where('driver_id', $driver->id)->where('target', $target)
            ->where('created', '>=', now()->subHours(self::HOURS_COUNTED));
        // An order of several bags is being loaded or collected until its last bag is scanned, whatever its status became at the first.
        $bags = max(1, (int) $order->count_bags);
        $loading = $recent('load')->count();
        $atHub = $status === OrderStatus::HUB || ($loading > 0 && $loading < $bags);
        $place = $atHub ? ['office_id' => $offer->hub_office_id ?? null, 'target' => 'load'] : ['pharmacy_id' => $order->pharmacy_id, 'target' => 'pickup'];
        $scans = fn () => $recent($place['target']);
        $duplicate = $scans()->where('bag', $bag)->exists();
        $started = $scans()->count();
        $inHand = in_array($status, [OrderStatus::READY_FOR_PICKUP, 2, OrderStatus::PICKED_UP, OrderStatus::HUB], true)
            || (in_array($status, [OrderStatus::ON_THE_WAY, OrderStatus::PICKED_UP], true) && $started > 0 && $started < $bags);

        if ($inHand && ! $duplicate) {
            PackageTransition::query()->insert(['order_id' => $order->id, 'driver_id' => $driver->id, 'bag' => $bag, 'created' => now()] + $place);
        }
        if ($inHand && $toHub) {
            // On its way to the hub, not to the patient: nobody is told yet.
            Order::query()->where('id', $order->id)->update(['statuse_id' => OrderStatus::PICKED_UP]);
        } elseif ($inHand && $status !== OrderStatus::ON_THE_WAY) {
            Order::query()->where('id', $order->id)->update(['statuse_id' => OrderStatus::ON_THE_WAY]);
            if ($offer === null) {
                Notifications::send_push($order->user_id, 'QuikMedix', "Your order #{$order->id} is on its way!");
            } elseif (($driver->route_status ?? null) === 'started') {
                // Collected on a route that is already running: the patient hears now. Otherwise they hear when the route starts.
                PatientNotice::outForDelivery($order->id);
            }
        }
        if (! $atHub && $inHand && $scans()->count() >= $bags) {
            $this->completePharmacyStop($driver, $order);
        }

        $time = DB::table('delivery_times')->where('id', $order->delivery_time_id)->value('name') ?? '';
        $today = in_array((int) $order->delivery_time_id, PickupSummary::TODAY, true);

        return [200, [
            'message' => 'Order was changed',
            'order_id' => (int) $order->id,
            'bag' => $bag,
            'count_bags' => (int) $order->count_bags,
            'count_scanned' => $scans()->count(),
            'duplicate' => $duplicate,
            'delivery_time' => $time,
            'deliver_today' => $today,
            'fridge' => (int) $order->fridge === 1,
            // A fridge order with no photo of it in the portable fridge yet: the app asks for one now.
            'fridge_photo_needed' => FridgePhoto::neededFor((int) $order->id),
            'destination' => $toHub ? 'hub' : 'patient',
            // What to do with the package, and the colour the app shows it in.
            'instruction' => $toHub ? 'Bring to hub' : ((int) $order->delivery_time_id >= 3 ? 'Priority delivery' : ($today ? 'Deliver today' : 'Deliver')),
            'color' => (int) $order->delivery_time_id >= 3 ? 'red' : ($today ? 'orange' : 'blue'),
            'progress' => $atHub ? DriverPackages::load((int) $driver->id) : DriverPackages::pickup((int) $driver->id, (int) $order->pharmacy_id),
        ]];
    }

    /**
     * Puts on the driver's route an order the pharmacy handed over that was not on the list:
     * collected here, then delivered next when it is for today, or brought to the hub.
     */
    private function join(object $driver, int $orderId): ?Order
    {
        $order = Order::query()->where('id', $orderId)->where('statuse_id', OrderStatus::READY_FOR_PICKUP)->whereNull('driver_id')->where('type_driver', 1)->first();
        $pickup = $order === null ? null : RouteStop::query()->where('driver_id', $driver->id)->where('type', 'pharmacy')->where('type_id', $order->pharmacy_id)->first()
            ?? $this->collectedHere($driver, (int) $order->pharmacy_id);
        if ($order === null || $pickup === null) {
            return null;
        }
        $hubStop = RouteStop::query()->where('driver_id', $driver->id)->where('type', 'office')->orderByDesc('priority')->first();
        $offer = $this->offer($driver);
        $hubId = $hubStop->type_id ?? $offer->hub_office_id ?? null;
        $leg = RouteOffers::leg($order, $hubId !== null);
        $stop = ['driver_id' => $driver->id, 'order_id' => $order->id, 'type_pay' => $pickup->type_pay ?? 1, 'pay_value' => $pickup->pay_value ?? -1];
        DB::transaction(function () use ($driver, $order, $pickup, $hubStop, $hubId, $offer, $leg, $stop): void {
            $after = (int) $pickup->priority;
            RouteStop::query()->insert($stop + ['type' => 'pharmacy', 'type_id' => $order->pharmacy_id, 'priority' => $after]);
            if ($leg === RouteOffers::TO_HUB) {
                $last = $hubStop->priority ?? (int) RouteStop::query()->where('driver_id', $driver->id)->max('priority') + 1;
                // The trip back to the hub is not paid.
                RouteStop::query()->insert(RouteOffers::payFor('office') + $stop + ['type' => 'office', 'type_id' => $hubId, 'priority' => $last]);
            } else {
                // The next stop after this pickup: an order for today does not wait behind the rest of the route.
                $existing = RouteStop::query()->where('driver_id', $driver->id)->where('type', 'patient')->where('type_id', $order->user_id)->first();
                if ($existing === null) {
                    RouteStop::query()->where('driver_id', $driver->id)->where('priority', '>', $after)->increment('priority');
                }
                RouteStop::query()->insert($stop + ['type' => 'patient', 'type_id' => $order->user_id, 'priority' => $existing->priority ?? $after + 1]);
            }
            Order::query()->where('id', $order->id)->update(['driver_id' => $driver->id, 'ready' => '2']);
            if ($offer !== null) {
                DB::table('route_offer_orders')->insert(['route_offer_id' => $offer->id, 'order_id' => $order->id, 'leg' => $leg]);
            }
        });

        return $order->refresh();
    }

    /**
     * The route offer the driver took: the one this order is part of, or their latest. Null when
     * there is none, and when offers cannot be read at all: a scan must work without them.
     */
    private function offer(object $driver, int|string|null $orderId = null): ?object
    {
        try {
            return DB::table('route_offers')->where('route_offers.driver_id', $driver->id)->where('route_offers.status', 'accepted')
                ->when($orderId !== null, fn ($query) => $query->join('route_offer_orders', 'route_offer_orders.route_offer_id', '=', 'route_offers.id')->where('route_offer_orders.order_id', $orderId))
                ->orderByDesc('route_offers.id')->first(['route_offers.id', 'route_offers.hub_office_id']);
        } catch (\Throwable $problem) {
            report($problem);

            return null;
        }
    }

    /**
     * The driver's pickup at this pharmacy when its stop is already completed: they collected
     * here within the last hours, so a package handed over late still joins.
     */
    private function collectedHere(object $driver, int $pharmacyId): ?object
    {
        $scanned = PackageTransition::query()->where('driver_id', $driver->id)->where('pharmacy_id', $pharmacyId)->where('target', 'pickup')
            ->where('created', '>=', now()->subHours(self::HOURS_COUNTED))->exists();
        if (! $scanned) {
            return null;
        }

        return (object) ['priority' => (int) RouteStop::query()->where('driver_id', $driver->id)->min('priority') - 1, 'type_pay' => 1, 'pay_value' => -1];
    }

    /**
     * The order has left the pharmacy: its pickup stop is logged, counted for pay and removed, as
     * when pharmacy staff scan the bags out.
     */
    private function completePharmacyStop(object $driver, object $order): void
    {
        $stops = RouteStop::query()->where('driver_id', $driver->id)->where('order_id', $order->id)->where('type', 'pharmacy');
        foreach ($stops->get() as $stop) {
            RouteStopLog::query()->insert(['id' => $stop->id, 'driver_id' => $stop->driver_id, 'order_id' => $stop->order_id, 'type' => $stop->type, 'type_id' => $stop->type_id, 'type_pay' => $stop->type_pay, 'pay_value' => $stop->pay_value]);
            DriverPayout::query()->insert(['driver_id' => $stop->driver_id, 'order_id' => $stop->order_id, 'amount' => (int) $stop->type_pay === 3 ? $stop->pay_value * (int) $order->count_bags : $stop->pay_value]);
        }
        $stops->delete();
    }
}
