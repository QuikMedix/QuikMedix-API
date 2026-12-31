<?php

namespace App\Actions;

use App\Models\CashLog;
use App\Support\CopayStatus;
use App\Support\DispatchZones;
use App\Support\OrderStatus;
use App\Support\PatientAddress;
use App\Support\PickupSummary;
use App\Support\RouteOffers;
use App\Support\SameDayReturns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The driver's route as a list of stops with one thing to do at each: Pick up at a pharmacy,
 * Deliver to a patient, Return to hub. Each package is listed by number with its service level.
 * A route that works from a hub always ends with the hub, where everything still in the driver's
 * hands and the co-pays collected are handed in.
 */
class DriverManifest
{
    private const array ACTIONS = ['pharmacy' => ['pick_up', 'Pick up'], 'patient' => ['deliver', 'Deliver'], 'office' => ['return_to_hub', 'Return to hub']];

    /** An arrival older than this belongs to another day's visit. */
    private const int HOURS_COUNTED = 18;

    /**
     * @return array<string, mixed>
     */
    public static function for(int $driverId): array
    {
        $route = RouteOffers::current($driverId);
        $hub = $route === null ? null : RouteOffers::hub($route);
        $rows = DB::table('routes_priority')->where('driver_id', $driverId)->orderBy('priority')->orderBy('id')->get(['id', 'order_id', 'type', 'type_id', 'priority']);
        $orders = DB::table('orders')->whereIn('orders.id', $rows->pluck('order_id'))->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')
            ->leftJoin('delivery_methods', 'delivery_methods.id', '=', 'orders.delivery_method_id')
            ->get(['orders.id', 'orders.user_id', 'orders.pharmacy_id', 'orders.statuse_id', 'orders.delivery_time_id', 'orders.count_bags', 'orders.fridge', 'orders.signature', 'orders.copay', 'orders.statuse_copay',
                'orders.copay_method', 'orders.special_instructions', 'delivery_times.name as service', 'delivery_methods.name as delivery_method'])->keyBy('id');
        $scans = DB::table('packages_transitions')->where('driver_id', $driverId)->whereIn('target', ['pickup', 'load'])->where('created', '>=', now()->subHours(self::HOURS_COUNTED))
            ->whereIn('order_id', $orders->keys())->get(['order_id', 'bag'])->groupBy('order_id')->map(fn (Collection $bags): int => $bags->pluck('bag')->unique()->count());
        $toHub = $rows->where('type', 'office')->pluck('order_id')->flip();
        $package = fn (object $order): array => [
            'order_id' => (int) $order->id, 'bags' => max(1, (int) $order->count_bags), 'scanned_bags' => (int) ($scans[$order->id] ?? 0),
            'service' => (string) $order->service, 'deliver_today' => in_array((int) $order->delivery_time_id, PickupSummary::TODAY, true),
            'color' => (int) $order->delivery_time_id >= 3 ? 'red' : (in_array((int) $order->delivery_time_id, PickupSummary::TODAY, true) ? 'orange' : 'blue'),
            'fridge' => (int) $order->fridge === 1,
            // Where the package goes once the driver has it.
            'destination' => $toHub->has($order->id) ? 'hub' : 'patient',
        ];
        $arrivals = DB::table('stop_arrivals')->where('driver_id', $driverId)->where('created_at', '>=', now()->subHours(self::HOURS_COUNTED))->orderBy('id')->get()
            ->keyBy(fn (object $arrival): string => $arrival->type.':'.$arrival->type_id);
        $stop = function (string $type, int $id, array $details) use ($arrivals): array {
            // A stop says itself what is done there when that is not what its type usually means.
            return ['type' => $type, 'id' => $id, 'action' => $details['action'] ?? self::ACTIONS[$type][0], 'action_label' => $details['action_label'] ?? self::ACTIONS[$type][1]] + $details
                + ['arrived_at' => isset($arrivals["$type:$id"]) ? (string) $arrivals["$type:$id"]->created_at : null];
        };

        $stops = [];
        foreach ($rows->whereIn('type', ['pharmacy', 'patient'])->groupBy(fn (object $row): string => $row->priority.':'.$row->type.':'.$row->type_id) as $group) {
            $type = $group[0]->type;
            $packages = $group->map(fn (object $row): ?object => $orders[$row->order_id] ?? null)->filter()->values();
            if ($type === 'pharmacy') {
                $pharmacy = DB::table('pharmacys')->where('id', $group[0]->type_id)->first(['id', 'name', 'address', 'location', 'phone', 'schedule']);
                if ($packages->isNotEmpty() && $packages->every(fn (object $order): bool => SameDayReturns::isReturn($rows, $order))) {
                    // Nothing to collect here: packages that were not delivered are brought back to the pharmacy they came from.
                    $stops[] = $stop('pharmacy', (int) $group[0]->type_id, [
                        'action' => 'return_to_pharmacy', 'action_label' => 'Return to pharmacy',
                        'name' => $pharmacy->name ?? 'Pharmacy', 'address' => $pharmacy->address ?? '', 'location' => $pharmacy->location ?? null, 'phone' => $pharmacy->phone ?? null,
                        'packages' => $packages->map($package)->all(),
                        'instructions' => ['Hand every package listed here back to the pharmacy staff. They confirm on their orders page that they have it; your route is finished once they did.'],
                        'returning' => true,
                    ]);

                    continue;
                }
                $stops[] = $stop('pharmacy', (int) $group[0]->type_id, [
                    'name' => $pharmacy->name ?? 'Pharmacy', 'address' => $pharmacy->address ?? '', 'location' => $pharmacy->location ?? null, 'phone' => $pharmacy->phone ?? null,
                    'packages' => $packages->map($package)->all(),
                    'instructions' => ['Scan every package the pharmacy hands you: one visit, one scan for each package.'],
                ] + array_intersect_key(PickupSummary::forStop($packages->pluck('id'), $pharmacy->schedule ?? null), ['pickup_by' => 1, 'closes_at' => 1]));

                continue;
            }
            $patient = DB::table('users')->where('id', $group[0]->type_id)->first();
            $suffix = in_array((int) ($patient->primary_address ?? 1), [2, 3], true) ? (string) $patient->primary_address : '';
            $due = round((float) $packages->reject(fn (object $order): bool => CopayStatus::isSettled($order->statuse_copay))->sum('copay'), 2);
            $collected = CashLog::query()->where('driver_id', $driverId)->whereIn('order_id', $packages->pluck('id'))->get(['copay', 'method']);
            $instructions = ['Take a photo at the door.'];
            if ($packages->contains(fn (object $order): bool => (int) $order->signature === 1)) {
                $instructions[] = 'Get a signature.';
            }
            foreach ($packages->pluck('delivery_method')->filter()->unique() as $method) {
                $instructions[] = "Delivery: $method.";
            }
            if ($packages->contains(fn (object $order): bool => (int) $order->fridge === 1)) {
                $instructions[] = 'Refrigerated package: keep it cold and hand it to a person.';
            }
            $stops[] = $stop('patient', (int) $group[0]->type_id, [
                'name' => trim(($patient->name ?? '').' '.($patient->last_name ?? '')), 'address' => trim(($patient->{'address'.$suffix} ?? '').' '.($patient->{'zip'.$suffix} ?? '')),
                'apartment' => $patient->{'apartment'.$suffix} ?? null, 'location' => $patient === null ? null : PatientAddress::primaryLocation($patient), 'phone' => $patient->phone ?? null,
                'packages' => $packages->map($package)->all(),
                'instructions' => $instructions,
                'notes' => $packages->pluck('special_instructions')->filter()->values()->all(),
                // What is still to collect at the door after anything paid in the app, and what was taken there, cash and checks apart.
                'copay' => ['due' => $due, 'cash_collected' => round((float) $collected->where('method', '!=', 'check')->sum('copay'), 2), 'check_collected' => round((float) $collected->where('method', 'check')->sum('copay'), 2)],
            ]);
        }
        $handIn = HubCheckout::for($driverId);
        $toHandIn = ['packages' => array_column($handIn['expected'], 'order_id'), 'cash' => $handIn['cash_expected'], 'checks' => $handIn['check_expected']];
        // The hub of the route, or the office the legacy return stops point at: always the last stop.
        $office = $hub ?? ($rows->contains('type', 'office') ? DB::table('offices')->where('id', $rows->firstWhere('type', 'office')->type_id)->first() : null);
        if ($office !== null) {
            $stops[] = $stop('office', (int) $office->id, [
                'name' => $office->name ?? 'Hub', 'address' => $office->address ?? '', 'location' => $office->location ?? null, 'phone' => $office->phone ?? null,
                // Everything still in the driver's hands, each to be scanned in by hub staff.
                'packages' => collect($handIn['expected'])->map(fn (array $expected): array => array_intersect_key($expected, ['order_id' => 1, 'bags' => 1, 'service' => 1, 'fridge' => 1, 'reason' => 1]))->all(),
                'instructions' => ['Hand every package you still carry to hub staff, who scan each one in.', 'Hand in the cash and the checks you collected. The route is closed when it all matches.'],
                'hand_in' => $toHandIn,
                'final' => true,
            ]);
        }
        foreach ($stops as $position => $one) {
            $stops[$position] = ['position' => $position + 1] + $one;
        }

        return [
            'route' => $route === null ? null : [
                'id' => (int) $route->id, 'code' => $route->code, 'name' => $route->name ?: $route->zone_name, 'status' => RouteOffers::status($route),
                'delivery_date' => $route->delivery_date === null ? null : substr((string) $route->delivery_date, 0, 10),
                'miles' => $route->miles === null ? null : (float) $route->miles, 'minutes' => $route->minutes === null ? null : (int) $route->minutes,
                'pay' => (float) $route->pay,
                'hub' => $hub === null ? null : ['id' => (int) $hub->id, 'name' => $hub->name, 'address' => $hub->address, 'location' => $hub->location],
            ],
            'arrive_radius_feet' => (int) config('dispatch.arrive_radius_feet'),
            'stops' => $stops,
            'hand_in' => $toHandIn,
        ];
    }

    /**
     * The driver says they are at a stop. Accepted within the configured distance of it; the
     * first arrival at a stop is the one kept.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public static function arrive(int $driverId, string $type, int $id, ?string $location): array
    {
        $manifest = self::for($driverId);
        $stop = collect($manifest['stops'])->first(fn (array $stop): bool => $stop['type'] === $type && $stop['id'] === $id);
        if ($stop === null) {
            return [404, ['arrived' => false, 'message' => 'This stop is not on your route.']];
        }
        if ($stop['arrived_at'] !== null) {
            return [200, ['arrived' => true, 'arrived_at' => $stop['arrived_at'], 'message' => 'You already arrived at this stop.']];
        }
        $radius = (int) config('dispatch.arrive_radius_feet');
        $feet = null;
        // A stop without a map position cannot be measured against: the driver's word is taken.
        if (! empty($stop['location'])) {
            if (empty($location)) {
                return [422, ['arrived' => false, 'radius_feet' => $radius, 'message' => 'Turn on location to mark that you arrived.']];
            }
            $feet = (int) round(DispatchZones::milesBetween($location, $stop['location']) * 5280);
            if ($feet > $radius) {
                return [422, ['arrived' => false, 'distance_feet' => $feet, 'radius_feet' => $radius, 'message' => "You are about $feet feet from this stop. Arrived works within $radius feet."]];
            }
        }
        DB::table('stop_arrivals')->insert(['driver_id' => $driverId, 'type' => $type, 'type_id' => $id, 'location' => $location, 'distance_feet' => $feet, 'created_at' => now()]);
        if ($type === 'office') {
            // Back at the hub: the attendance record says so.
            DriverSession::returned($driverId);
        }

        return [200, ['arrived' => true, 'arrived_at' => now()->toDateTimeString(), 'distance_feet' => $feet, 'radius_feet' => $radius, 'message' => 'Arrival recorded.']];
    }
}
