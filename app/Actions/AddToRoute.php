<?php

namespace App\Actions;

use App\Models\Order;
use App\Models\RouteStop;
use App\Support\DispatchZones;
use App\Support\Notifications;
use App\Support\OrderStatus;
use App\Support\PatientAddress;
use App\Support\PickupSummary;
use App\Support\RouteOffers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Adds orders waiting at pharmacies to a route a driver is already running. The pickup goes
 * between the stops where it costs the least extra distance, never before the stop the driver
 * is heading to; an order for today is delivered at the best place after its pickup; a next-day
 * order rides to the hub with the route's other returns.
 */
class AddToRoute
{
    /**
     * @param  object  $offer  the route_offers row of a route a driver has taken
     * @param  iterable<int|string>  $orderIds  orders still waiting at their pharmacy; any other is left out
     * @return int how many orders were added
     */
    public function handle(object $offer, iterable $orderIds): int
    {
        $driverId = (int) $offer->driver_id;
        $added = DB::transaction(function () use ($offer, $orderIds, $driverId): Collection {
            $orders = RouteOffers::waitingOrders()->whereIn('orders.id', collect($orderIds)->all())->where('orders.statuse_id', OrderStatus::READY_FOR_PICKUP)
                ->join('users', 'users.id', '=', 'orders.user_id')->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')->orderBy('orders.id')->lockForUpdate()
                ->get(['orders.id', 'orders.user_id', 'orders.pharmacy_id', 'orders.statuse_id', 'orders.delivery_time_id', 'users.primary_address', 'users.location', 'users.location2', 'users.location3', 'pharmacys.location as pharmacy_location']);
            if ($orders->isEmpty()) {
                return $orders;
            }
            $hub = RouteOffers::hub($offer);
            $orders->each(fn (object $order) => $order->leg = RouteOffers::leg($order, $hub !== null));
            $sequence = $this->sequence($driverId);
            $base = $sequence === [] ? 1 : min(array_column($sequence, 'priority'));
            $pay = RouteStop::query()->where('driver_id', $driverId)->orderBy('priority')->first(['type_pay', 'pay_value']);

            foreach ($orders->groupBy('pharmacy_id') as $pharmacyId => $group) {
                $pickup = $this->place($sequence, 'pharmacy', (int) $pharmacyId, $group[0]->pharmacy_location ?: null, after: 0);
                array_push($sequence[$pickup]['new'], ...$group->pluck('id')->all());
                foreach ($group->where('leg', RouteOffers::DELIVER)->sortByDesc('delivery_time_id')->groupBy('user_id') as $patientId => $forPatient) {
                    $pickup = $this->find($sequence, 'pharmacy', (int) $pharmacyId);
                    $delivery = $this->place($sequence, 'patient', (int) $patientId, PatientAddress::primaryLocation($forPatient[0]), after: $pickup);
                    array_push($sequence[$delivery]['new'], ...$forPatient->pluck('id')->all());
                }
                $forHub = $group->where('leg', RouteOffers::TO_HUB);
                if ($forHub->isNotEmpty()) {
                    $drop = $this->find($sequence, 'office', (int) $hub->id);
                    if ($drop === null) {
                        $sequence[] = ['type' => 'office', 'id' => (int) $hub->id, 'location' => $hub->location ?: null, 'rows' => [], 'new' => [], 'priority' => 0];
                        $drop = array_key_last($sequence);
                    }
                    array_push($sequence[$drop]['new'], ...$forHub->pluck('id')->all());
                }
            }
            foreach (array_values($sequence) as $position => $stop) {
                RouteStop::query()->whereIn('id', $stop['rows'])->update(['priority' => $base + $position]);
                foreach ($stop['new'] as $orderId) {
                    RouteStop::query()->insert(['driver_id' => $driverId, 'order_id' => $orderId, 'type' => $stop['type'], 'type_id' => $stop['id'], 'priority' => $base + $position,
                        // Pickups and deliveries are paid as the rest of the route is; the hub stop is not paid.
                        ...($stop['type'] === 'office' ? RouteOffers::payFor('office') : ['type_pay' => $pay->type_pay ?? 1, 'pay_value' => $pay->pay_value ?? -1])]);
                }
            }
            Order::query()->whereIn('id', $orders->pluck('id'))->update(['driver_id' => $driverId, 'ready' => '2']);
            DB::table('route_offer_orders')->insert($orders->map(fn (object $order): array => ['route_offer_id' => $offer->id, 'order_id' => $order->id, 'leg' => $order->leg])->all());

            return $orders;
        });
        if ($added->isNotEmpty()) {
            $driver = DB::table('users')->where('id', $driverId)->first();
            $pharmacies = DB::table('pharmacys')->whereIn('id', $added->pluck('pharmacy_id')->unique())->pluck('name')->implode(', ');
            if ($driver !== null) {
                Notifications::pushToApp($driver, 'Pickup added to your route', "$pharmacies: ".PickupSummary::of($added->pluck('id'))['contents'].'. Open your route to see where it fits.');
            }
        }

        return $added->count();
    }

    /**
     * The driver's stops in order, each with where it is.
     *
     * @return list<array{type: string, id: int, location: ?string, rows: list<int>, new: list<int>, priority: int}>
     */
    private function sequence(int $driverId): array
    {
        $rows = RouteStop::query()->where('driver_id', $driverId)->orderBy('priority')->orderBy('id')->get();
        $patients = DB::table('users')->whereIn('id', $rows->where('type', 'patient')->pluck('type_id'))->get(['id', 'primary_address', 'location', 'location2', 'location3'])->keyBy('id');
        $pharmacies = DB::table('pharmacys')->whereIn('id', $rows->where('type', 'pharmacy')->pluck('type_id'))->pluck('location', 'id');
        $offices = DB::table('offices')->whereIn('id', $rows->where('type', 'office')->pluck('type_id'))->pluck('location', 'id');

        return $rows->groupBy(fn (RouteStop $row): string => $row->priority.'|'.$row->type.'|'.$row->type_id)->map(fn (Collection $stop): array => [
            'type' => $stop[0]->type, 'id' => (int) $stop[0]->type_id, 'rows' => $stop->pluck('id')->all(), 'new' => [], 'priority' => (int) $stop[0]->priority,
            'location' => match ($stop[0]->type) {
                'patient' => isset($patients[$stop[0]->type_id]) ? PatientAddress::primaryLocation($patients[$stop[0]->type_id]) : null,
                'pharmacy' => $pharmacies[$stop[0]->type_id] ?? null,
                default => $offices[$stop[0]->type_id] ?? null,
            } ?: null,
        ])->values()->all();
    }

    private function find(array $sequence, string $type, int $id): ?int
    {
        foreach ($sequence as $index => $stop) {
            if ($stop['type'] === $type && $stop['id'] === $id) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The position of the stop at this place: the one already on the route when it comes late
     * enough, or a new one put where it adds the least distance, after the given position and
     * before the hub.
     */
    private function place(array &$sequence, string $type, int $id, ?string $location, int $after): int
    {
        $existing = $this->find($sequence, $type, $id);
        if ($existing !== null && $existing >= $after) {
            return $existing;
        }
        $hub = null;
        foreach ($sequence as $index => $stop) {
            if ($stop['type'] === 'office') {
                $hub = $index;
                break;
            }
        }
        // Not before the stop the driver is heading to, and for a delivery not before its pickup.
        $first = min(count($sequence), $after + 1);
        $last = $hub ?? count($sequence);
        $best = $last;
        if ($location !== null) {
            $between = fn (?string $a, ?string $b): float => $a === null || $b === null ? 0.0 : DispatchZones::milesBetween($a, $b);
            $cost = INF;
            for ($index = $first; $index <= $last; $index++) {
                $before = $sequence[$index - 1]['location'] ?? null;
                $next = $sequence[$index]['location'] ?? null;
                $extra = $between($before, $location) + ($index < count($sequence) ? $between($location, $next) - $between($before, $next) : 0.0);
                if ($extra < $cost) {
                    [$cost, $best] = [$extra, $index];
                }
            }
        }
        array_splice($sequence, max($first, $best), 0, [['type' => $type, 'id' => $id, 'location' => $location, 'rows' => [], 'new' => [], 'priority' => 0]]);

        return max($first, $best);
    }
}
