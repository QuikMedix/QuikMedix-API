<?php

namespace App\Support;

use App\Models\RouteOffer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the Create Routes map is drawn from: the orders of a day with where each is and where it
 * goes, the pharmacies to collect from, and the hubs; and the preview of a route made of a set of
 * them, in the order the driver would be given.
 */
class RouteBuilder
{
    /** Orders that are neither delivered nor cancelled. */
    private const array UNFINISHED = [OrderStatus::READY_FOR_PICKUP, 2, OrderStatus::ON_THE_WAY, OrderStatus::PICKED_UP, OrderStatus::HUB, OrderStatus::PATIENT_UNAVAILABLE, OrderStatus::REFUSED];

    /**
     * The day's orders for the map.
     *
     * @param  array{date: Carbon, zone?: ?int, service?: ?int, assignment?: ?string, admin_zone?: ?int}  $filters
     * @return array{orders: list<array<string, mixed>>, pharmacies: list<array<string, mixed>>, hubs: list<array<string, mixed>>, missing: list<array<string, mixed>>}
     */
    public static function day(array $filters): array
    {
        $day = $filters['date']->copy()->startOfDay();
        $offered = DB::table('route_offer_orders')->join('route_offers', 'route_offers.id', '=', 'route_offer_orders.route_offer_id')
            ->where('route_offers.status', RouteOffer::OPEN)->pluck('route_offers.code', 'route_offer_orders.order_id');
        $rows = DB::table('orders')->whereIn('orders.statuse_id', self::UNFINISHED)->where('orders.type_driver', 1)
            ->join('users', 'users.id', '=', 'orders.user_id')->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')
            ->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')->leftJoin('dispatch_zones', 'dispatch_zones.id', '=', 'orders.dispatch_zone_id')
            ->leftJoin('users as drivers', 'drivers.id', '=', 'orders.driver_id')
            ->when(! empty($filters['admin_zone']), fn ($query) => $query->where('pharmacys.zone_id', $filters['admin_zone']))
            ->when(! empty($filters['zone']), fn ($query) => $query->where('orders.dispatch_zone_id', $filters['zone']))
            ->when(! empty($filters['service']), fn ($query) => $query->where('orders.delivery_time_id', $filters['service']))
            ->orderBy('orders.id')
            ->get(['orders.id', 'orders.pharmacy_id', 'orders.user_id', 'orders.driver_id', 'orders.statuse_id', 'orders.delivery_time_id', 'orders.created', 'orders.delivery_date', 'orders.count_bags', 'orders.fridge',
                'orders.dispatch_zone_id', 'users.name', 'users.last_name', 'users.primary_address', 'users.address', 'users.address2', 'users.address3', 'users.zip', 'users.zip2', 'users.zip3',
                'users.location', 'users.location2', 'users.location3', 'pharmacys.name as pharmacy_name', 'pharmacys.address as pharmacy_address', 'pharmacys.location as pharmacy_location',
                'delivery_times.name as service', 'dispatch_zones.name as zone', 'drivers.name as driver_name', 'drivers.last_name as driver_last_name']);

        $orders = [];
        foreach ($rows as $row) {
            $today = in_array((int) $row->delivery_time_id, PickupSummary::TODAY, true);
            $atHub = (int) $row->statuse_id === OrderStatus::HUB;
            $assignment = $row->driver_id !== null ? 'assigned' : ($offered->has($row->id) ? 'offered' : 'unassigned');
            if ($assignment === 'unassigned' && ! in_array((int) $row->statuse_id, DispatchZones::WAITING, true)) {
                continue;
            }
            if (! self::belongsTo($day, $row, $today, $atHub)) {
                continue;
            }
            if (($filters['assignment'] ?? 'unassigned') !== 'all' && $assignment !== ($filters['assignment'] ?? 'unassigned')) {
                continue;
            }
            $suffix = in_array((int) $row->primary_address, [2, 3], true) ? (string) $row->primary_address : '';
            $due = self::deliveryDay($row);
            $orders[] = [
                'id' => (int) $row->id, 'service_id' => (int) $row->delivery_time_id, 'service' => (string) $row->service, 'today' => $today,
                // Where the package is now, and so how the route gets it: collected at the pharmacy, or loaded at the hub.
                'at' => $atHub ? 'hub' : 'pharmacy',
                'pharmacy' => (int) $row->pharmacy_id, 'patient' => (int) $row->user_id, 'name' => trim($row->name.' '.$row->last_name),
                'address' => trim($row->{'address'.$suffix}.' '.$row->{'zip'.$suffix}), 'location' => PatientAddress::primaryLocation($row),
                'bags' => max(1, (int) $row->count_bags), 'fridge' => (int) $row->fridge === 1,
                'zone_id' => $row->dispatch_zone_id === null ? null : (int) $row->dispatch_zone_id, 'zone' => $row->zone,
                'assignment' => $assignment,
                'held_by' => $assignment === 'assigned' ? trim($row->driver_name.' '.$row->driver_last_name) : ($assignment === 'offered' ? 'Route '.$offered[$row->id] : null),
                'overdue' => $due->lt($day) && $day->isSameDay(today()),
            ];
        }
        $orders = collect($orders);
        $pharmacies = $rows->whereIn('id', $orders->where('at', 'pharmacy')->pluck('id'))->groupBy('pharmacy_id')->map(fn (Collection $group, $id): array => [
            'id' => (int) $id, 'name' => $group[0]->pharmacy_name, 'address' => $group[0]->pharmacy_address, 'location' => $group[0]->pharmacy_location ?: null,
            'packages' => $group->pluck('id')->map(intval(...))->all(),
        ])->values();

        return [
            'orders' => $orders->values()->all(),
            'pharmacies' => $pharmacies->all(),
            'hubs' => DB::table('offices')->orderBy('id')->get(['id', 'name', 'address', 'location'])->map(fn (object $hub): array => ['id' => (int) $hub->id, 'name' => $hub->name, 'address' => $hub->address, 'location' => $hub->location ?: null])->all(),
            // Places the map cannot show until their address is fixed.
            'missing' => $orders->where('assignment', 'unassigned')->filter(fn (array $order): bool => empty($order['location']))
                ->map(fn (array $order): array => ['kind' => 'patient', 'id' => $order['patient'], 'order_id' => $order['id'], 'name' => $order['name'], 'address' => $order['address'], 'fix' => '/patients/'.$order['pharmacy'].'/edit/'.$order['patient']])->values()
                ->concat($pharmacies->filter(fn (array $pharmacy): bool => empty($pharmacy['location']))
                    ->map(fn (array $pharmacy): array => ['kind' => 'pharmacy', 'id' => $pharmacy['id'], 'order_id' => null, 'name' => $pharmacy['name'], 'address' => $pharmacy['address'], 'fix' => '/pharmacys/edit/'.$pharmacy['id']])->values())->all(),
        ];
    }

    /**
     * The route a set of waiting orders would make, in the order the driver gets it, with each
     * stop named and the hub last. Orders that are no longer waiting are left out and named.
     *
     * @param  list<int|string>  $orderIds
     * @return array<string, mixed>
     */
    public static function preview(array $orderIds, ?int $hubId, ?Carbon $day = null): array
    {
        $hub = $hubId === null ? null : DB::table('offices')->where('id', $hubId)->first();
        $orders = RouteOffers::waitingOrders()->whereIn('orders.id', $orderIds)
            ->join('users', 'users.id', '=', 'orders.user_id')->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')
            ->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')->orderBy('orders.id')
            ->get(['orders.id', 'orders.user_id', 'orders.pharmacy_id', 'orders.statuse_id', 'orders.delivery_time_id', 'orders.count_bags', 'orders.fridge', 'orders.dispatch_zone_id',
                'users.name', 'users.last_name', 'users.primary_address', 'users.address', 'users.address2', 'users.address3', 'users.location', 'users.location2', 'users.location3',
                'pharmacys.name as pharmacy_name', 'pharmacys.address as pharmacy_address', 'pharmacys.location as pharmacy_location', 'pharmacys.schedule as pharmacy_schedule', 'delivery_times.name as service'])
            ->each(fn (object $order) => $order->leg = RouteOffers::leg($order, $hub !== null));
        $plan = RouteOffers::plan($orders, $hub);
        $estimate = RouteOffers::estimate($plan);
        $byId = $orders->keyBy('id');
        $stops = [];
        foreach ($plan['stops'] as $position => $stop) {
            $first = $byId[$stop['orders'][0] ?? 0] ?? null;
            $suffix = $first !== null && in_array((int) $first->primary_address, [2, 3], true) ? (string) $first->primary_address : '';
            [$action, $name, $address] = match ($stop['type']) {
                'pharmacy' => ['Pick up', $first->pharmacy_name, $first->pharmacy_address],
                'patient' => ['Deliver', trim($first->name.' '.$first->last_name), $first->{'address'.$suffix}],
                default => ['Return to hub', $hub->name, $hub->address],
            };
            $stops[] = [
                'position' => $position + 1, 'type' => $stop['type'], 'id' => $stop['id'], 'action' => $action, 'name' => $name, 'address' => $address, 'location' => $stop['location'],
                'final' => $stop['type'] === 'office',
                'packages' => array_map(fn (int $id): array => ['order_id' => $id, 'service' => (string) $byId[$id]->service, 'service_id' => (int) $byId[$id]->delivery_time_id, 'bags' => max(1, (int) $byId[$id]->count_bags), 'fridge' => (int) $byId[$id]->fridge === 1], $stop['orders']),
            ] + ($stop['type'] === 'pharmacy' ? array_intersect_key(PickupSummary::forStop($stop['orders'], $first->pharmacy_schedule, $day), ['pickup_by' => 1, 'closes_at' => 1]) : []);
        }
        $pickupTimes = collect($stops)->pluck('pickup_by')->filter()->sortBy(fn (string $time): int => Carbon::parse($time)->secondsSinceMidnight())->values();

        return [
            'stops' => $stops,
            'orders' => $orders->count(),
            // Bags are what gets scanned: an order of two bags is two scans.
            'bags' => (int) $orders->sum(fn (object $order): int => max(1, (int) $order->count_bags)),
            'pickup_stops' => collect($stops)->where('type', 'pharmacy')->count(),
            'delivery_stops' => collect($stops)->where('type', 'patient')->count(),
            'paid_stops' => RouteOffers::stopCount($orders),
            'miles' => $estimate['miles'], 'minutes' => $estimate['minutes'], 'by_road' => $estimate['by_road'],
            'pickup_window' => $pickupTimes->isEmpty() ? null : ($pickupTimes->count() === 1 || $pickupTimes->first() === $pickupTimes->last() ? 'by '.$pickupTimes->first() : $pickupTimes->first().'-'.$pickupTimes->last()),
            'hub' => $hub === null ? null : ['id' => (int) $hub->id, 'name' => $hub->name, 'address' => $hub->address, 'location' => $hub->location ?: null],
            // The zone most of the route's orders are in, to name the service area after.
            'zone_id' => $orders->pluck('dispatch_zone_id')->filter()->countBy()->sortDesc()->keys()->first(),
            'left_out' => array_values(array_diff(array_map(intval(...), $orderIds), $orders->pluck('id')->map(intval(...))->all())),
        ];
    }

    private static function deliveryDay(object $order): Carbon
    {
        return Carbon::parse($order->delivery_date ?: $order->created)->startOfDay();
    }

    /**
     * Whether an order is work for the day: delivered on it, or collected on it. A next-day order
     * still at its pharmacy is collected the day before it is delivered. Anything late is work
     * for today.
     */
    private static function belongsTo(Carbon $day, object $order, bool $today, bool $atHub): bool
    {
        $due = self::deliveryDay($order);
        if (! $atHub && ! $today && (int) $order->statuse_id === OrderStatus::READY_FOR_PICKUP) {
            return $due->lte($day->copy()->addDay()) && Carbon::parse($order->created)->startOfDay()->lte($day);
        }

        return $due->lte($day);
    }
}
