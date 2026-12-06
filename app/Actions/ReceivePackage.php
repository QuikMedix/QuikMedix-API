<?php

namespace App\Actions;

use App\Support\HubSetup;
use App\Support\OrderStatus;
use App\Support\RouteBins;
use App\Support\RouteOffers;
use Illuminate\Support\Facades\DB;

/**
 * Receive Packages at the hub: staff scan each package as it comes in. The package is taken
 * from the driver who carries it and counted in that driver's check-out, so the driver's
 * evening count and this scan are one record and never two.
 *
 * A package that no driver carries cannot be received here: nothing says how it got to the
 * hub. Staff put it aside and tell dispatch.
 */
class ReceivePackage
{
    /** With a driver, on the way somewhere. */
    private const array CARRIED = [OrderStatus::ON_THE_WAY, OrderStatus::PICKED_UP, OrderStatus::PATIENT_UNAVAILABLE, OrderStatus::REFUSED];

    /**
     * @param  string  $code  the package's code, "order_bag"
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function handle(string $code, object $staff): array
    {
        $parts = explode('_', (string) preg_replace('/^QM-/i', '', trim($code)));
        $orderId = (int) $parts[0];
        $order = $orderId < 1 ? null : DB::table('orders')->where('id', $orderId)->first(['id', 'driver_id', 'statuse_id', 'fridge']);
        if ($order === null) {
            return [404, ['result' => 'unknown', 'message' => $orderId < 1 ? 'That is not a package code.' : "There is no order #$orderId."]];
        }
        $aside = HubSetup::storage(null, 'exception');
        if ((int) $order->statuse_id === OrderStatus::HUB) {
            return [200, ['result' => 'duplicate', 'order_id' => $orderId] + $this->next($order) + ['message' => "Order #$orderId is already at the hub. It counts once."]];
        }
        if (empty($order->driver_id) || ! in_array((int) $order->statuse_id, self::CARRIED, true)) {
            return [409, ['result' => 'not_carried', 'order_id' => $orderId, 'storage' => $aside,
                'message' => "Order #$orderId is not with a driver, so it cannot be received here. ".($aside ? "Put it on $aside and tell dispatch." : 'Put it aside and tell dispatch.')]];
        }
        $driver = DB::table('users')->where('id', $order->driver_id)->first(['name', 'last_name']);
        [$status, $answer] = HubCheckout::scan((int) $order->driver_id, $code, $staff);
        $from = trim(($driver->name ?? '').' '.($driver->last_name ?? '')) ?: 'the driver';

        return [$status, $answer + $this->next($order) + ['driver' => $from, 'from' => "From $from."]];
    }

    /**
     * Where the package goes once it is in: the bin of its route, the refrigerated storage, or
     * nowhere yet.
     *
     * @return array{bin: ?string, shelf: ?string, storage: ?string, next: string}
     */
    private function next(object $order): array
    {
        $route = DB::table('route_offer_orders')->join('route_offers', 'route_offers.id', '=', 'route_offer_orders.route_offer_id')
            ->where('route_offer_orders.order_id', $order->id)->where('route_offer_orders.leg', RouteOffers::FROM_HUB)->whereIn('route_offers.status', ['open', 'accepted'])
            ->whereNotNull('route_offers.bin')->orderByDesc('route_offers.id')->first(['route_offers.id', 'route_offers.bin', 'route_offers.hub_office_id']);
        if ($route !== null) {
            // The bin the route is filling now.
            $route->bin = RouteBins::current($route);
        }
        $cold = (int) $order->fridge === 1 ? HubSetup::storage($route->hub_office_id ?? null, 'fridge') : null;
        $shelf = $route === null ? null : HubSetup::shelf((int) $route->hub_office_id, $route->bin);

        return [
            'bin' => $route->bin ?? null, 'shelf' => $shelf, 'storage' => $cold,
            'next' => match (true) {
                $route !== null => "Sort it into bin {$route->bin}".($shelf ? ", $shelf" : '').'.',
                $cold !== null => "Refrigerated: put it in $cold until it has a route.",
                (int) $order->fridge === 1 => 'Refrigerated: keep it cold until it has a route.',
                default => 'It waits for a route.',
            },
        ];
    }
}
