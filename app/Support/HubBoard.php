<?php

namespace App\Support;

use App\Actions\DriverSession;
use App\Models\RouteOffer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the hub pages show: the day's counts for the overview, the routes with their bins, the
 * packages in the building, and the day's driver check-ins.
 */
final class HubBoard
{
    /**
     * The overview's numbers. A count the hub is not set up for is null.
     *
     * @return array<string, int|null>
     */
    public static function counts(?int $hubId = null): array
    {
        $routes = self::routes($hubId);
        $atHub = self::inventory($hubId);
        $sessions = self::sessions(today(), $hubId);
        $standing = fn (array $keys): int => $sessions->filter(fn (object $session): bool => in_array($session->standing['key'], $keys, true))->count();
        // The bins this hub's routes hold, and this hub's bins that were not brought back.
        $held = self::holding($routes)->filter(fn (object $route): bool => $hubId === null || (int) $route->hub_office_id === $hubId);
        $occupied = $held->count();
        $configured = HubSetup::ready() ? DB::table('hub_bins')->where('active', 1)->when($hubId !== null, fn ($query) => $query->where('hub_office_id', $hubId))->get(['hub_office_id', 'code']) : collect();
        $free = $configured->reject(fn (object $bin): bool => $held->has($bin->hub_office_id.':'.$bin->code))->count();
        $reviews = rescue(fn () => DB::table('driver_settlements')->where('status', 'review')->when($hubId !== null, fn ($query) => $query->where('office_id', $hubId))->get(['packages_missing', 'cash_expected', 'cash_received', 'check_expected', 'check_received']), collect(), false);

        return [
            'received' => self::scansToday('in', $hubId),
            'sorted' => self::scansToday('bin', $hubId),
            'awaiting' => (int) $atHub->sum(fn (object $package): int => max(0, $package->bags - $package->sorted_bags)),
            'routes_ready' => $routes->where('stage', 'ready')->where('bags', '>', 0)->count(),
            'bins_available' => $configured->isNotEmpty() ? $free : null,
            'bins_occupied' => $occupied,
            'drivers_checked_in' => $sessions->count(),
            'drivers_on_route' => $standing(['on_route']),
            'pending_checkouts' => $standing(['returned', 'pending']),
            'missing_packages' => (int) $reviews->sum('packages_missing'),
            'copay_discrepancies' => $reviews->filter(fn (object $review): bool => abs($review->cash_expected - $review->cash_received) > 0.005 || abs($review->check_expected - $review->check_received) > 0.005)->count(),
        ];
    }

    /**
     * The routes that work from a hub, each with its bin, where the bin stands, how far it is
     * sorted, its driver and its stage at the hub: preparing, ready, transit or completed.
     *
     * @return Collection<int, object>
     */
    public static function routes(?int $hubId = null): Collection
    {
        return DB::table('route_offers')->whereNotNull('route_offers.hub_office_id')->where('route_offers.status', '!=', RouteOffer::WITHDRAWN)
            ->when($hubId !== null, fn ($query) => $query->where('route_offers.hub_office_id', $hubId))
            ->where(fn ($query) => $query->whereIn('route_offers.status', [RouteOffer::OPEN, RouteOffer::ACCEPTED])->orWhere('route_offers.updated_at', '>=', now()->subDays(7)))
            ->leftJoin('users', 'users.id', '=', 'route_offers.driver_id')->leftJoin('dispatch_zones', 'dispatch_zones.id', '=', 'route_offers.dispatch_zone_id')
            ->orderByDesc('route_offers.id')->limit(300)
            ->get(['route_offers.*', 'users.name as driver_name', 'users.last_name as driver_last_name', 'dispatch_zones.name as area'])
            ->each(function (object $route): void {
                $packages = DB::table('route_offer_orders')->join('orders', 'orders.id', '=', 'route_offer_orders.order_id')
                    ->where('route_offer_orders.route_offer_id', $route->id)->where('route_offer_orders.leg', RouteOffers::FROM_HUB)->get(['orders.count_bags', 'route_offer_orders.sorted_bags']);
                $route->bags = (int) $packages->sum(fn (object $package): int => max(1, (int) $package->count_bags));
                $route->sorted_bags = (int) $packages->sum('sorted_bags');
                // One bin as a rule; more when the first was full. Each with the shelf it stands on.
                $route->bins = RouteBins::of($route)->each(fn (object $bin) => $bin->shelf = HubSetup::shelf((int) $route->hub_office_id, $bin->code));
                $route->shelf = $route->bins->pluck('shelf')->filter()->unique()->implode(', ') ?: null;
                $route->driver = trim($route->driver_name.' '.$route->driver_last_name);
                $route->standing = RouteOffers::status($route);
                $route->stage = match (true) {
                    in_array($route->standing['key'], ['completed', 'closed'], true) => 'completed',
                    in_array($route->standing['key'], ['in_progress', 'returning', 'discrepancy'], true) => 'transit',
                    // Every package it loads is in its bin, checked by the bin's scan: ready for the driver.
                    $route->sorted_bags >= $route->bags => 'ready',
                    default => 'preparing',
                };
            });
    }

    /**
     * Every package in the building: orders at the hub, with the bin of their route if they have
     * one and how many of their bags are in it.
     *
     * @return Collection<int, object>
     */
    public static function inventory(?int $hubId = null): Collection
    {
        return DB::table('orders')->where('orders.statuse_id', OrderStatus::HUB)
            ->leftJoin('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')
            ->orderBy('orders.id')->limit(1000)
            ->get(['orders.id', 'orders.count_bags', 'orders.fridge', 'orders.delivery_date', 'pharmacys.name as pharmacy', 'delivery_times.name as service'])
            ->each(function (object $package) use ($hubId): void {
                $place = DB::table('route_offer_orders')->join('route_offers', 'route_offers.id', '=', 'route_offer_orders.route_offer_id')
                    ->where('route_offer_orders.order_id', $package->id)->where('route_offer_orders.leg', RouteOffers::FROM_HUB)->whereIn('route_offers.status', [RouteOffer::OPEN, RouteOffer::ACCEPTED])
                    ->orderByDesc('route_offers.id')->first(['route_offers.id', 'route_offers.bin', 'route_offers.code', 'route_offers.name', 'route_offers.hub_office_id', 'route_offer_orders.sorted_bags']);
                $package->bags = max(1, (int) $package->count_bags);
                $package->sorted_bags = (int) ($place->sorted_bags ?? 0);
                $package->bin = $place === null ? null : (RouteBins::words($place, 'or') ?: null);
                $package->route = $place === null ? null : ($place->name ?: $place->code);
                $package->shelf = $place === null ? null : (collect(RouteBins::codes($place))->map(fn (string $bin): ?string => HubSetup::shelf((int) $place->hub_office_id, $bin))->filter()->unique()->implode(', ') ?: null);
                $package->state = match (true) {
                    $place === null => 'No route yet',
                    $package->sorted_bags >= $package->bags => 'In its bin',
                    default => 'Awaiting sorting',
                };
                // The hub it is at: the hub of its route, or else the hub it was last scanned in at. Looked up only when a hub is asked for.
                $package->hub_office_id = $place->hub_office_id ?? ($hubId === null ? null
                    : DB::table('packages_transitions')->where('order_id', $package->id)->where('target', 'in')->whereNotNull('office_id')->orderByDesc('id')->value('office_id'));
            })
            // A package nobody scanned in and no route claims could be at any hub: every hub lists it.
            ->filter(fn (object $package): bool => $hubId === null || $package->hub_office_id === null || (int) $package->hub_office_id === $hubId)->values();
    }

    /**
     * Packages that need someone's attention: in the building with no route, refrigerated, or
     * with a delivery report still waiting for dispatch.
     *
     * @return Collection<int, object>
     */
    public static function exceptions(?int $hubId = null): Collection
    {
        $reported = rescue(fn () => DB::table('order_exceptions')->where('status', 'pending')->pluck('order_id')->flip(), collect(), false);
        $fridge = HubSetup::storage($hubId, 'fridge');
        $aside = HubSetup::storage($hubId, 'exception');

        return self::inventory($hubId)->map(function (object $package) use ($reported, $fridge, $aside): object {
            $package->reasons = array_values(array_filter([
                $package->route === null ? 'No route yet'.($aside ? ": keep on $aside" : '') : null,
                (int) $package->fridge === 1 ? 'Refrigerated'.($fridge ? ": keep in $fridge" : ': keep cold') : null,
                $reported->has($package->id) ? 'Delivery report waiting for dispatch' : null,
            ]));

            return $package;
        })->filter(fn (object $package): bool => $package->reasons !== [])->values();
    }

    /**
     * A day's driver check-ins, each with where the driver stands.
     *
     * @return Collection<int, object>
     */
    public static function sessions(Carbon $day, ?int $hubId = null): Collection
    {
        if (! DriverSession::ready()) {
            return collect();
        }

        return DB::table('driver_sessions')->whereBetween('driver_sessions.checked_in_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->when($hubId !== null, fn ($query) => $query->where('driver_sessions.hub_office_id', $hubId))
            ->leftJoin('users as driver', 'driver.id', '=', 'driver_sessions.driver_id')->leftJoin('offices', 'offices.id', '=', 'driver_sessions.hub_office_id')
            ->leftJoin('route_offers', 'route_offers.id', '=', 'driver_sessions.route_offer_id')
            ->leftJoin('users as in_by', 'in_by.id', '=', 'driver_sessions.check_in_by')->leftJoin('users as out_by', 'out_by.id', '=', 'driver_sessions.checked_out_by')
            ->orderBy('driver_sessions.checked_in_at')
            ->get(['driver_sessions.*', 'driver.name as driver_name', 'driver.last_name as driver_last_name', 'offices.name as hub', 'route_offers.code as route_code', 'route_offers.name as route_name',
                'in_by.name as checked_in_by_name', 'out_by.name as checked_out_by_name'])
            ->each(function (object $session): void {
                $session->driver = trim($session->driver_name.' '.$session->driver_last_name);
                $session->route = $session->route_name ?: ($session->route_code ?? '');
                $session->standing = DriverSession::status($session);
                $session->licensed = DriverSession::licensed($session);
                $session->license_line = DriverSession::licenseLine($session);
                // Time at work so far, or until the check-out.
                $session->hours = round(Carbon::parse($session->checked_in_at)->diffInMinutes($session->checked_out_at ? Carbon::parse($session->checked_out_at) : now(), true) / 60, 1);
            });
    }

    /**
     * The routes that hold a bin now, by "hub:bin". A bin is held while its route is prepared
     * (bin_state occupied); where bins go out with the driver, also until it is scanned back in
     * (out), and after a route was closed without it (missing).
     *
     * @param  Collection<int, object>|null  $routes  the routes of the board, when already read
     * @return Collection<string, object>
     */
    public static function holding(?Collection $routes = null): Collection
    {
        $returns = HubSetup::binsReturn();
        $held = collect();
        // Each bin of a route is held on its own: one of two may be back while the other is not.
        $hold = function (object $route, object $bin, string $state) use ($held): void {
            $entry = clone $route;
            $entry->bin = $bin->code;
            $entry->bin_state = $state;
            $held->put($route->hub_office_id.':'.$bin->code, $entry);
        };
        foreach ($routes ?? self::routes() as $route) {
            foreach ($route->bins ?? [] as $bin) {
                if (in_array($route->stage, ['preparing', 'ready'], true)) {
                    $hold($route, $bin, 'occupied');
                } elseif ($returns && $route->stage === 'transit' && empty($bin->returned_at)) {
                    $hold($route, $bin, 'out');
                }
            }
        }
        if (! HubSetup::tracksBins()) {
            return $held;
        }
        // Closed without a bin: it is not given to another route until someone has it in hand again.
        $missing = DB::table('route_offers')->whereNotNull('route_offers.bin')
            ->where(fn ($query) => $query->where(fn ($first) => $first->whereNotNull('route_offers.bin_missing_at')->whereNull('route_offers.bin_returned_at'))
                ->when(RouteBins::ready(), fn ($query) => $query->orWhereExists(fn ($more) => $more->from('route_offer_bins')->whereColumn('route_offer_bins.route_offer_id', 'route_offers.id')
                    ->whereNotNull('route_offer_bins.missing_at')->whereNull('route_offer_bins.returned_at'))))
            ->leftJoin('users', 'users.id', '=', 'route_offers.driver_id')->orderBy('route_offers.id')->limit(300)
            ->get(['route_offers.*', 'users.name as driver_name', 'users.last_name as driver_last_name']);
        foreach ($missing as $route) {
            $route->driver = trim($route->driver_name.' '.$route->driver_last_name);
            $route->bags = $route->sorted_bags = 0;
            foreach (RouteBins::of($route) as $bin) {
                if (! empty($bin->missing_at) && empty($bin->returned_at) && ! $held->has($route->hub_office_id.':'.$bin->code)) {
                    $hold($route, $bin, 'missing');
                }
            }
        }

        return $held;
    }

    /**
     * Every bin of the hubs: the ones a manager set up and any other a route is using, with
     * its shelf and the route in it.
     *
     * @return Collection<int, object>
     */
    public static function bins(?int $hubId = null): Collection
    {
        $inUse = self::holding()->filter(fn (object $route): bool => $hubId === null || (int) $route->hub_office_id === $hubId);
        $hubs = DB::table('offices')->pluck('name', 'id');
        $configured = HubSetup::ready() ? DB::table('hub_bins')->leftJoin('hub_shelves', 'hub_shelves.id', '=', 'hub_bins.shelf_id')->when($hubId !== null, fn ($query) => $query->where('hub_bins.hub_office_id', $hubId))->orderBy('hub_bins.hub_office_id')->orderBy('hub_bins.code')
            ->get(['hub_bins.id', 'hub_bins.hub_office_id', 'hub_bins.code', 'hub_bins.shelf_id', 'hub_bins.active', 'hub_shelves.name as shelf']) : collect();
        $bins = $configured->map(function (object $bin) use ($inUse, $hubs): object {
            $bin->route = $inUse->get($bin->hub_office_id.':'.$bin->code);
            $bin->hub = $hubs[$bin->hub_office_id] ?? '';

            return $bin;
        });
        // A bin named as it went, before any were set up, is listed while a route is in it.
        foreach ($inUse as $key => $route) {
            if (! $configured->contains(fn (object $bin): bool => $bin->hub_office_id.':'.$bin->code === $key)) {
                $bins->push((object) ['id' => null, 'hub_office_id' => $route->hub_office_id, 'code' => $route->bin, 'shelf_id' => null, 'active' => 1, 'shelf' => null, 'route' => $route, 'hub' => $hubs[$route->hub_office_id] ?? '']);
            }
        }

        return $bins->sortBy(fn (object $bin): string => str_pad((string) $bin->hub_office_id, 8, '0', STR_PAD_LEFT).$bin->code)->values();
    }

    /**
     * The scans that were refused today, newest first: a wrong bin, a package that is not the
     * driver's, a package nobody carries. Each says who scanned and what the page answered.
     *
     * @return Collection<int, object>
     */
    public static function refusedScans(?int $hubId = null): Collection
    {
        if (! HubSetup::logsScans()) {
            return collect();
        }

        // A scan made while every hub was shown names no hub, and is listed at each.
        $byHub = $hubId !== null && rescue(fn () => \Illuminate\Support\Facades\Schema::hasColumn('hub_scans', 'hub_office_id'), false, false);

        return DB::table('hub_scans')->where('hub_scans.result', 'refused')->where('hub_scans.created_at', '>=', today())
            ->when($byHub, fn ($query) => $query->where(fn ($at) => $at->where('hub_scans.hub_office_id', $hubId)->orWhereNull('hub_scans.hub_office_id')))
            ->leftJoin('users', 'users.id', '=', 'hub_scans.staff_id')->orderByDesc('hub_scans.id')->limit(100)
            ->get(['hub_scans.*', 'users.name as staff_name', 'users.last_name as staff_last_name']);
    }

    /** Bags scanned in at a hub ("in") or into a bin ("bin") today. */
    private static function scansToday(string $target, ?int $hubId = null): int
    {
        return DB::table('packages_transitions')->where('target', $target)->whereNotNull('office_id')->when($hubId !== null, fn ($query) => $query->where('office_id', $hubId))->where('created', '>=', today())->count();
    }
}
