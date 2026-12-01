<?php

namespace App\Actions;

use App\Models\RouteStop;
use App\Support\OrderStatus;
use App\Support\PatientNotice;
use App\Support\RouteOffers;
use Illuminate\Support\Facades\DB;

/**
 * What happens when a driver starts a route they took from the offers: the stops are put in
 * order from where the driver is, and every patient whose package is on board is told it is
 * out for delivery, once.
 *
 * A route dispatch built by hand on the driver's page keeps the order dispatch gave it.
 */
class StartRoute
{
    /**
     * @return array{reordered: bool, notified: int}
     */
    public function handle(int $driverId): array
    {
        $result = ['reordered' => false, 'notified' => 0];
        if (! AcceptRouteOffer::holdsUnfinishedOffer($driverId)) {
            return $result;
        }
        $result['reordered'] = $this->reorder($driverId);
        $onBoard = DB::table('routes_priority')->join('orders', 'orders.id', '=', 'routes_priority.order_id')
            ->where('routes_priority.driver_id', $driverId)->where('routes_priority.type', 'patient')->where('orders.statuse_id', OrderStatus::ON_THE_WAY)
            ->orderBy('routes_priority.priority')->pluck('orders.id');
        foreach ($onBoard as $orderId) {
            $result['notified'] += PatientNotice::outForDelivery($orderId) ? 1 : 0;
        }

        return $result;
    }

    /**
     * Rewrites the order of the driver's stops: patients whose packages are on board first, the
     * nearest each time from where the driver is; then the pharmacies; then the patients whose
     * orders are still to collect, the most pressing first; then the hub.
     */
    private function reorder(int $driverId): bool
    {
        $stops = RouteStop::query()->where('driver_id', $driverId)->get();
        if ($stops->isEmpty()) {
            return false;
        }
        $toHub = $stops->where('type', 'office')->pluck('order_id')->all();
        $toCollect = $stops->where('type', 'pharmacy')->pluck('order_id')->all();
        $orders = DB::table('orders')->whereIn('orders.id', $stops->pluck('order_id')->unique())
            ->join('users', 'users.id', '=', 'orders.user_id')->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')
            ->get(['orders.id', 'orders.user_id', 'orders.pharmacy_id', 'orders.delivery_time_id', 'users.primary_address', 'users.location', 'users.location2', 'users.location3', 'pharmacys.location as pharmacy_location'])
            ->each(function (object $order) use ($toHub, $toCollect): void {
                // Collected or loaded already: nothing to fetch for it, so it is delivered like a package from the hub.
                $order->leg = in_array($order->id, $toHub) ? RouteOffers::TO_HUB : (in_array($order->id, $toCollect) ? RouteOffers::DELIVER : RouteOffers::FROM_HUB);
            });
        $hubStop = $stops->firstWhere('type', 'office');
        $hub = $hubStop === null ? null : DB::table('offices')->where('id', $hubStop->type_id)->first();
        $here = DB::table('locations')->where('user_id', $driverId)->orderByDesc('id')->value('location');
        $base = (int) $stops->min('priority');

        // An order that goes to the hub and is already collected has only its hub stop left; the plan places that stop last either way.
        foreach (RouteOffers::plan($orders, $hub, $here ?: null)['stops'] as $position => $stop) {
            RouteStop::query()->where('driver_id', $driverId)->where('type', $stop['type'])->where('type_id', $stop['id'])->whereIn('order_id', $stop['orders'])
                ->update(['priority' => $base + $position]);
        }

        return true;
    }
}
