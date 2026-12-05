<?php

namespace App\Support;

use App\Models\RouteOffer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What route offers are made of: the orders that can still go into one, the orders of an offer
 * that are still free to hand over, and the order of its stops with the miles between them.
 */
class RouteOffers
{
    /** Roads are longer than straight lines; this turns one into roughly the other. */
    private const float ROAD_FACTOR = 1.3;

    /**
     * Orders waiting for a QuikMedix driver: ready for pickup or at the hub, with no driver, and
     * not the pharmacy's own delivery. Leaves out orders in a route that is on offer unless asked
     * not to. An order that came back to the hub from a route a driver took waits again: brought
     * in for the next day, or returned undelivered.
     */
    public static function waitingOrders(bool $notOffered = true): Builder
    {
        return DB::table('orders')->whereIn('orders.statuse_id', DispatchZones::WAITING)->whereNull('orders.driver_id')->where('orders.type_driver', 1)
            ->when($notOffered, fn (Builder $query) => $query->whereNotIn('orders.id', DB::table('route_offer_orders')
                ->join('route_offers', 'route_offers.id', '=', 'route_offer_orders.route_offer_id')
                ->where('route_offers.status', RouteOffer::OPEN)->select('route_offer_orders.order_id')));
    }

    /**
     * The orders of an offer that can still be handed to a driver, with where they are picked up
     * and delivered. An order that was cancelled or given to a driver since is left out.
     *
     * @return Collection<int, object>
     */
    public static function freeOrders(int $offerId): Collection
    {
        return self::waitingOrders(notOffered: false)
            ->join('route_offer_orders', 'route_offer_orders.order_id', '=', 'orders.id')->where('route_offer_orders.route_offer_id', $offerId)
            ->join('users', 'users.id', '=', 'orders.user_id')->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')
            ->orderBy('orders.id')
            ->get(['orders.id', 'orders.user_id', 'orders.pharmacy_id', 'orders.statuse_id', 'orders.delivery_time_id', 'orders.count_bags', 'route_offer_orders.leg',
                'users.primary_address', 'users.location', 'users.location2', 'users.location3',
                'pharmacys.name as pharmacy_name', 'pharmacys.address as pharmacy_address', 'pharmacys.location as pharmacy_location', 'pharmacys.schedule as pharmacy_schedule']);
    }

    public const string DELIVER = 'deliver';

    public const string TO_HUB = 'to_hub';

    public const string FROM_HUB = 'from_hub';

    /**
     * Where an order of a route goes. An order checked in at the hub is delivered from there. An
     * order still at its pharmacy is delivered by the route that collects it, unless it is a
     * next-day order and the route works from a hub: then it is brought to the hub.
     */
    public static function leg(object $order, bool $hasHub): string
    {
        if ((int) $order->statuse_id === OrderStatus::HUB) {
            return self::FROM_HUB;
        }

        return $hasHub && ! in_array((int) $order->delivery_time_id, PickupSummary::TODAY, true) ? self::TO_HUB : self::DELIVER;
    }

    /**
     * The stops of a route in the order the driver makes them, and about how many miles they are
     * by road:
     *   1. the patients whose packages are loaded at the hub, nearest first;
     *   2. the pharmacies to collect from, the busiest first;
     *   3. the patients whose orders were just collected, the most pressing first (urgent, ASAP,
     *      same day, next day) and the nearest first among equals;
     *   4. the hub, always last when the route has one: the next-day orders collected are handed
     *      in there, with anything undelivered and the co-pays, and the route is closed.
     * A patient with both a package from the hub and an order to collect is visited once, after
     * the pharmacies. A pharmacy therefore always comes before the deliveries of what it hands over.
     *
     * @param  Collection<int, object>  $orders  rows as freeOrders() returns them
     * @param  object|null  $hub  the offices row of the route's hub
     * @param  string|null  $from  where the driver is, as "lat,lng"; without it the route starts at the hub when it loads there
     * @return array{stops: list<array{type: string, id: int, orders: list<int>, location: ?string}>, miles: float|null, start: ?string}
     */
    public static function plan(Collection $orders, ?object $hub = null, ?string $from = null): array
    {
        $miles = 0.0;
        $measured = 0;
        $at = $from;
        $stops = [];
        $go = function (string $type, int $id, ?string $location, array $orderIds) use (&$miles, &$measured, &$at, &$stops): void {
            if (! empty($location)) {
                if ($at !== null) {
                    $miles += DispatchZones::milesBetween($at, $location);
                    $measured++;
                }
                $at = $location;
            }
            $stops[] = ['type' => $type, 'id' => $id, 'orders' => array_map(intval(...), $orderIds), 'location' => $location ?: null];
        };
        // Each time the nearest place not yet visited; places without a map position come last.
        $nearestFirst = function (string $type, Collection $groups, callable $locate) use (&$at, $go): void {
            $left = $groups->map(fn (Collection $group, $id): array => ['id' => (int) $id, 'location' => $locate($group), 'orders' => $group->pluck('id')->all()])->values()->all();
            while ($left !== []) {
                $next = 0;
                if ($at !== null) {
                    $distance = fn (array $place): float => empty($place['location']) ? INF : DispatchZones::milesBetween($at, $place['location']);
                    foreach ($left as $index => $place) {
                        if ($distance($place) < $distance($left[$next])) {
                            $next = $index;
                        }
                    }
                }
                $go($type, $left[$next]['id'], $left[$next]['location'], $left[$next]['orders']);
                array_splice($left, $next, 1);
            }
        };
        $patientLocation = fn (Collection $group): ?string => PatientAddress::primaryLocation($group->first());

        $collected = $orders->where('leg', '!=', self::FROM_HUB);
        $afterPharmacies = $collected->where('leg', self::DELIVER)->pluck('user_id')->unique();
        $fromHub = $orders->where('leg', self::FROM_HUB);
        if ($at === null && $fromHub->isNotEmpty() && $hub !== null && ! empty($hub->location)) {
            $at = $hub->location;
        }
        $start = $at;
        $nearestFirst('patient', $orders->whereNotIn('user_id', $afterPharmacies)->where('leg', self::FROM_HUB)->groupBy('user_id'), $patientLocation);
        foreach ($collected->groupBy('pharmacy_id')->sortByDesc(fn (Collection $group): int => $group->count()) as $pharmacyId => $group) {
            $go('pharmacy', (int) $pharmacyId, $group->first()->pharmacy_location ?: null, $group->pluck('id')->all());
        }
        $delivered = $orders->whereIn('user_id', $afterPharmacies)->where('leg', '!=', self::TO_HUB)->groupBy('user_id');
        foreach ($delivered->groupBy(fn (Collection $group): int => (int) $group->max('delivery_time_id'), preserveKeys: true)->sortKeysDesc() as $sameUrgency) {
            $nearestFirst('patient', $sameUrgency, $patientLocation);
        }
        if ($hub !== null) {
            $go('office', (int) $hub->id, $hub->location ?: null, $orders->where('leg', self::TO_HUB)->pluck('id')->all());
        }

        return ['stops' => $stops, 'miles' => $measured === 0 ? null : round($miles * self::ROAD_FACTOR, 1), 'start' => $start];
    }

    /** Minutes allowed at each stop, as the arrival times already count. */
    private const int MINUTES_PER_STOP = 4;

    /** Miles an hour assumed when the roads cannot be asked. */
    private const float ASSUMED_MPH = 18.0;

    /**
     * Miles and minutes for a planned route, the leg to the hub at the end included. Asked from
     * HERE by road when it is set up; otherwise worked out from straight lines at an assumed
     * speed. The minutes include the time at each stop.
     *
     * @param  array{stops: list<array{location: ?string}>, miles: float|null, start: ?string}  $plan  as plan() returns it
     * @return array{miles: float|null, minutes: int|null, by_road: bool}
     */
    public static function estimate(array $plan): array
    {
        $places = array_values(array_filter(array_map(fn (array $stop): ?string => $stop['location'] ?? null, $plan['stops'])));
        if (! empty($plan['start']) && ($places === [] || $places[0] !== $plan['start'])) {
            array_unshift($places, $plan['start']);
        }
        $atStops = count($plan['stops']) * self::MINUTES_PER_STOP;
        if (count($places) < 2) {
            return ['miles' => $plan['miles'], 'minutes' => $plan['stops'] === [] ? null : $atStops, 'by_road' => false];
        }
        if (! empty(config('app.hereAccessId'))) {
            try {
                $metres = 0;
                $seconds = 0;
                $from = HereMaps::roundLocation($places[0]);
                // HERE takes a limited number of stops in one request: the route is asked in pieces that join up.
                foreach (array_chunk(array_slice($places, 1), 50) as $chunk) {
                    $chunk = array_map(HereMaps::roundLocation(...), $chunk);
                    $to = array_pop($chunk);
                    $legs = HereMaps::route('car', $from, $to, $chunk);
                    if ($legs === null) {
                        throw new \RuntimeException('HERE found no route.');
                    }
                    foreach ($legs as $leg) {
                        $metres += $leg->summary->length;
                        $seconds += $leg->summary->duration;
                    }
                    $from = $to;
                }

                return ['miles' => round($metres / 1609.344, 1), 'minutes' => (int) ceil($seconds / 60) + $atStops, 'by_road' => true];
            } catch (\Throwable $problem) {
                // The route is published either way, with the straight-line estimate.
                report($problem);
            }
        }

        return ['miles' => $plan['miles'], 'minutes' => $plan['miles'] === null ? null : (int) ceil($plan['miles'] / self::ASSUMED_MPH * 60) + $atStops, 'by_road' => false];
    }

    /**
     * How many stops a route is paid for: each patient delivered to, and each pharmacy collected
     * from for the hub. Two orders for one patient are one stop.
     *
     * @param  Collection<int, object>  $orders  rows as freeOrders() returns them
     */
    public static function stopCount(Collection $orders): int
    {
        return $orders->where('leg', '!=', self::TO_HUB)->unique('user_id')->count() + $orders->where('leg', self::TO_HUB)->unique('pharmacy_id')->count();
    }

    /**
     * The offer a driver took that dispatch has not paid yet: its orders are still on the
     * driver's route, or delivered and waiting for the route to be closed. Null when there is
     * none, and when the offers cannot be read at all, so the route page opens regardless.
     */
    public static function awaitingPay(int|string $driverId): ?object
    {
        try {
            return DB::table('route_offers')->where('route_offers.driver_id', $driverId)->whereIn('route_offers.status', [RouteOffer::ACCEPTED, RouteOffer::CLOSED])
                ->where(function (Builder $query) use ($driverId): void {
                    $query->whereExists(fn (Builder $stops) => $stops->from('routes_priority')->join('route_offer_orders', 'route_offer_orders.order_id', '=', 'routes_priority.order_id')
                        ->whereColumn('route_offer_orders.route_offer_id', 'route_offers.id')->where('routes_priority.driver_id', $driverId))
                        ->orWhereExists(fn (Builder $payouts) => $payouts->from('payouts_driver')->join('route_offer_orders', 'route_offer_orders.order_id', '=', 'payouts_driver.order_id')
                            ->whereColumn('route_offer_orders.route_offer_id', 'route_offers.id')->where('payouts_driver.driver_id', $driverId)->where('payouts_driver.amount', -1));
                })->orderByDesc('route_offers.accepted_at')->first(['route_offers.id', 'route_offers.code', 'route_offers.stops', 'route_offers.pay', 'route_offers.accepted_at']);
        } catch (\Throwable $problem) {
            report($problem);

            return null;
        }
    }

    /**
     * How a stop of a route taken from the offers is paid. Pickups and deliveries share the
     * route's amount when dispatch pays it (flat rate, amount to come). The hub stop is paid
     * nothing: the driver's trip to the hub and the trip back to it are not paid.
     *
     * @return array{type_pay: int, pay_value: int}
     */
    public static function payFor(string $stopType): array
    {
        return $stopType === 'office' ? ['type_pay' => 2, 'pay_value' => 0] : ['type_pay' => 1, 'pay_value' => -1];
    }

    /**
     * The route a driver is on: taken from the offers and not closed. A route that works from a
     * hub stays the driver's until the hub checks it in and closes it; one without a hub, for as
     * long as its orders are on the driver's route.
     */
    public static function current(int|string $driverId): ?object
    {
        return DB::table('route_offers')->where('route_offers.driver_id', $driverId)->where('route_offers.status', RouteOffer::ACCEPTED)
            ->leftJoin('dispatch_zones', 'dispatch_zones.id', '=', 'route_offers.dispatch_zone_id')
            ->where(fn (Builder $query) => $query->whereNotNull('route_offers.hub_office_id')
                ->orWhereExists(fn (Builder $stops) => $stops->from('routes_priority')->join('route_offer_orders', 'route_offer_orders.order_id', '=', 'routes_priority.order_id')
                    ->whereColumn('route_offer_orders.route_offer_id', 'route_offers.id')->where('routes_priority.driver_id', $driverId)))
            ->orderByDesc('route_offers.id')->first(['route_offers.*', 'dispatch_zones.name as zone_name', 'dispatch_zones.state as zone_state']);
    }

    /**
     * Where a route stands, in the same words for dispatch, the driver and the hub.
     *
     * @return array{key: string, label: string}
     */
    public static function status(object $offer): array
    {
        if ($offer->status !== RouteOffer::ACCEPTED) {
            return match ($offer->status) {
                RouteOffer::OPEN => ['key' => 'published', 'label' => 'Published'],
                RouteOffer::CLOSED => ['key' => 'closed', 'label' => 'Closed'],
                default => ['key' => 'withdrawn', 'label' => 'Withdrawn'],
            };
        }
        try {
            $review = DB::table('driver_settlements')->where('route_offer_id', $offer->id)->orderByDesc('id')->value('status');
        } catch (\Throwable $problem) {
            // Before the migration has run there are no check-ins to read; the driver's offers and the Routes page still open.
            report($problem);
            $review = null;
        }
        if ($review === 'review') {
            return ['key' => 'discrepancy', 'label' => 'Hub check-out: discrepancy'];
        }
        $orderIds = DB::table('route_offer_orders')->where('route_offer_id', $offer->id)->pluck('order_id');
        $toDo = DB::table('routes_priority')->where('driver_id', $offer->driver_id)->whereIn('order_id', $orderIds)->whereIn('type', ['pharmacy', 'patient'])->count();
        if ($toDo === 0) {
            return empty($offer->hub_office_id) ? ['key' => 'completed', 'label' => 'Completed'] : ['key' => 'returning', 'label' => 'Returning to hub'];
        }
        $begun = DB::table('packages_transitions')->where('driver_id', $offer->driver_id)->whereIn('order_id', $orderIds)->whereIn('target', ['pickup', 'load'])->exists()
            || DB::table('users')->where('id', $offer->driver_id)->value('route_status') === 'started';

        return $begun ? ['key' => 'in_progress', 'label' => 'In progress'] : ['key' => 'accepted', 'label' => 'Accepted'];
    }

    /**
     * The offices row of the hub a route works from, or null when it has none.
     */
    public static function hub(object $offer): ?object
    {
        return empty($offer->hub_office_id) ? null : DB::table('offices')->where('id', $offer->hub_office_id)->first();
    }

    /**
     * An offer as the driver app is told about it. Patients' names and addresses are not part
     * of it: a driver sees those once the route is theirs.
     *
     * @param  Collection<int, object>  $orders  the offer's orders, as freeOrders() returns them
     * @return array<string, mixed>
     */
    public static function forDriver(object $offer, Collection $orders): array
    {
        $hub = self::hub($offer);

        return [
            'id' => (int) $offer->id,
            'code' => $offer->code,
            // What dispatch called the route; an offer made before routes had names goes by its zone.
            'name' => ($offer->name ?? null) ?: $offer->zone_name,
            'status' => $offer->status,
            'zone' => $offer->zone_name,
            'state' => $offer->zone_state,
            'delivery_date' => $offer->delivery_date === null ? null : substr((string) $offer->delivery_date, 0, 10),
            'pickup_time' => $offer->pickup_time,
            // Counted from the orders still in the offer: two orders for one patient are one stop.
            'stops' => self::stopCount($orders),
            'orders' => $orders->count(),
            'miles' => $offer->miles === null ? null : (float) $offer->miles,
            // About how long the route takes, the time at each stop and the leg to the hub included.
            'minutes' => ($offer->minutes ?? null) === null ? null : (int) $offer->minutes,
            'pay' => (float) $offer->pay,
            'pay_text' => '$'.number_format((float) $offer->pay, 2),
            'note' => $offer->note,
            // What the route holds by delivery time, and how much of it is for today.
            ...array_diff_key(PickupSummary::of($orders->pluck('id')), ['orders' => 0]),
            // The hub the route works from, how many orders are loaded there and how many are brought back to it.
            'hub' => $hub === null ? null : ['id' => (int) $hub->id, 'name' => $hub->name, 'address' => $hub->address, 'location' => $hub->location],
            'bin' => $offer->bin ?? null,
            'load_at_hub' => $orders->where('leg', self::FROM_HUB)->count(),
            'bring_to_hub' => $orders->where('leg', self::TO_HUB)->count(),
            // Each pharmacy with what is collected there and by when: an hour before it closes that day.
            'pickups' => $orders->where('leg', '!=', self::FROM_HUB)->groupBy('pharmacy_id')->map(fn (Collection $group): array => [
                'id' => (int) $group[0]->pharmacy_id, 'name' => $group[0]->pharmacy_name, 'address' => $group[0]->pharmacy_address, 'location' => $group[0]->pharmacy_location,
            ] + PickupSummary::forStop($group->pluck('id'), $group[0]->pharmacy_schedule ?? null, $offer->delivery_date === null ? null : Carbon::parse($offer->delivery_date)))->values()->all(),
        ];
    }
}
