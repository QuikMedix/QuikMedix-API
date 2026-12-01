<?php

namespace App\Console\Commands;

use App\Actions\AcceptRouteOffer;
use App\Actions\AddToRoute;
use App\Models\RouteOffer;
use App\Support\DispatchZones;
use App\Support\OrderStatus;
use App\Support\PickupSummary;
use App\Support\RouteOffers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Adds the pharmacy pickups that are due to the routes drivers are running: urgent and ASAP
 * orders at once, same-day orders once their cut-off has passed, next-day orders once theirs
 * has. Each pickup goes to the running route of its zone, or else to the driver who is nearest.
 * Orders stay waiting when no route is running. Does nothing unless switched on (AUTO_PICKUPS).
 */
class AddPickupsToRoutes extends Command
{
    protected $signature = 'quikmedix:add-pickups';

    protected $description = 'Add the pharmacy pickups that are due to the routes drivers are running';

    public function handle(AddToRoute $addToRoute): int
    {
        if (! config('dispatch.auto_pickups')) {
            $this->info('Automatic pickups are off. Dispatch adds pickups from Route Offers.');

            return self::SUCCESS;
        }
        $routes = RouteOffer::query()->where('status', RouteOffer::ACCEPTED)->get()
            ->filter(fn (RouteOffer $route): bool => AcceptRouteOffer::holdsUnfinishedOffer((int) $route->driver_id, (int) $route->id))
            ->each(fn (RouteOffer $route) => $route->driver_location = DB::table('locations')->where('user_id', $route->driver_id)->orderByDesc('id')->value('location'));
        $due = RouteOffers::waitingOrders()->where('orders.statuse_id', OrderStatus::READY_FOR_PICKUP)
            ->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')->get(['orders.id', 'orders.pharmacy_id', 'orders.delivery_time_id', 'pharmacys.location'])
            ->filter(fn (object $order): bool => (int) $order->delivery_time_id >= 3 || now()->gte(PickupSummary::cutoff(in_array((int) $order->delivery_time_id, PickupSummary::TODAY, true))));
        $added = 0;
        foreach ($due->groupBy('pharmacy_id') as $orders) {
            $zoneId = DispatchZones::zoneIdFor($orders[0]->location);
            $inZone = $routes->where('dispatch_zone_id', $zoneId);
            $route = ($inZone->isNotEmpty() ? $inZone : $routes)->sortBy(fn (RouteOffer $route): float => empty($route->driver_location) || empty($orders[0]->location)
                ? PHP_FLOAT_MAX : DispatchZones::milesBetween($route->driver_location, $orders[0]->location))->first();
            if ($route !== null) {
                $added += $addToRoute->handle($route, $orders->pluck('id'));
            }
        }
        $this->info("Orders added to running routes: $added. Still waiting for a route: ".($due->count() - $added).'.');

        return self::SUCCESS;
    }
}
