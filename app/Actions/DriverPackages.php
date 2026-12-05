<?php

namespace App\Actions;

use App\Support\OrderStatus;
use App\Support\PickupSummary;
use Illuminate\Support\Facades\DB;

/**
 * What a driver has to load, has to collect and is carrying, counted by bag from the scans.
 */
class DriverPackages
{
    private const int HOURS_COUNTED = 18;

    /**
     * Loading at the hub: the orders of the driver's route that are checked in at the hub or were
     * scanned out of it today.
     *
     * @return array{orders: int, expected_bags: int, scanned_bags: int, deliver_today: int, waiting: list<array<string, mixed>>}
     */
    public static function load(int $driverId): array
    {
        $loaded = self::scans($driverId, 'load');
        $orders = DB::table('orders')->where('driver_id', $driverId)
            ->where(fn ($query) => $query->where('statuse_id', OrderStatus::HUB)->orWhereIn('id', $loaded->keys()))->orderBy('id')
            ->get(['id', 'count_bags', 'delivery_time_id', 'statuse_id']);

        return self::tally($orders, $loaded);
    }

    /**
     * A pickup at one pharmacy: the orders still to collect there and those collected today.
     *
     * @return array{orders: int, expected_bags: int, scanned_bags: int, deliver_today: int, waiting: list<array<string, mixed>>}
     */
    public static function pickup(int $driverId, int $pharmacyId): array
    {
        $collected = self::scans($driverId, 'pickup', $pharmacyId);
        $toCollect = DB::table('routes_priority')->where('driver_id', $driverId)->where('type', 'pharmacy')->where('type_id', $pharmacyId)->pluck('order_id');
        $orders = DB::table('orders')->whereIn('id', $toCollect->merge($collected->keys())->unique())->orderBy('id')->get(['id', 'count_bags', 'delivery_time_id', 'statuse_id']);

        return self::tally($orders, $collected);
    }

    /**
     * Everything for the driver's "My packages": the load at the hub, each pickup, and what is in the vehicle.
     *
     * @return array<string, mixed>
     */
    public static function all(int $driverId): array
    {
        $pharmacies = DB::table('routes_priority')->where('driver_id', $driverId)->where('type', 'pharmacy')->orderBy('priority')->pluck('type_id')
            ->merge(DB::table('packages_transitions')->where('driver_id', $driverId)->where('target', 'pickup')->where('created', '>=', now()->subHours(self::HOURS_COUNTED))->pluck('pharmacy_id'))
            ->unique()->values();
        $names = DB::table('pharmacys')->whereIn('id', $pharmacies)->get(['id', 'name', 'address'])->keyBy('id');
        $forHub = DB::table('routes_priority')->where('driver_id', $driverId)->where('type', 'office')->pluck('order_id');
        $carried = DB::table('orders')->where('driver_id', $driverId)->get(['id', 'statuse_id', 'delivery_time_id']);
        $onTheWay = $carried->where('statuse_id', OrderStatus::ON_THE_WAY);

        return [
            'load' => self::load($driverId),
            'pickups' => $pharmacies->map(fn ($id): array => ['pharmacy_id' => (int) $id, 'name' => $names[$id]->name ?? '', 'address' => $names[$id]->address ?? ''] + self::pickup($driverId, (int) $id))->all(),
            'in_vehicle' => [
                'deliveries' => $onTheWay->count(),
                'deliver_today' => $onTheWay->whereIn('delivery_time_id', PickupSummary::TODAY)->count(),
                'for_hub' => $carried->where('statuse_id', OrderStatus::PICKED_UP)->whereIn('id', $forHub)->count(),
                'unsuccessful' => $carried->whereIn('statuse_id', [OrderStatus::PATIENT_UNAVAILABLE, 9])->whereIn('id', $forHub)->count(),
            ],
            // Fridge orders in the vehicle with no photo of them in the portable fridge yet.
            'fridge_photos_needed' => FridgePhoto::needed($driverId),
        ];
    }

    /**
     * Bags scanned by the driver in the last hours, by order.
     *
     * @return \Illuminate\Support\Collection<int|string, int>
     */
    private static function scans(int $driverId, string $target, ?int $pharmacyId = null): \Illuminate\Support\Collection
    {
        return DB::table('packages_transitions')->where('driver_id', $driverId)->where('target', $target)->where('created', '>=', now()->subHours(self::HOURS_COUNTED))
            ->when($pharmacyId !== null, fn ($query) => $query->where('pharmacy_id', $pharmacyId))
            ->groupBy('order_id')->selectRaw('order_id, count(distinct bag) as bags')->pluck('bags', 'order_id')->map(fn ($bags): int => (int) $bags);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $orders
     * @param  \Illuminate\Support\Collection<int|string, int>  $scans
     * @return array{orders: int, expected_bags: int, scanned_bags: int, deliver_today: int, waiting: list<array<string, mixed>>}
     */
    private static function tally(\Illuminate\Support\Collection $orders, \Illuminate\Support\Collection $scans): array
    {
        $names = DB::table('delivery_times')->pluck('name', 'id');
        $bags = fn (object $order): int => max(1, (int) $order->count_bags);

        return [
            'orders' => $orders->count(),
            'expected_bags' => (int) $orders->sum($bags),
            'scanned_bags' => (int) $orders->sum(fn (object $order): int => min($bags($order), $scans[$order->id] ?? 0)),
            'deliver_today' => $orders->whereIn('delivery_time_id', PickupSummary::TODAY)->count(),
            // The orders with a bag still to scan, so the driver can see which package is missing.
            'waiting' => $orders->filter(fn (object $order): bool => ($scans[$order->id] ?? 0) < $bags($order))->map(fn (object $order): array => [
                'order_id' => (int) $order->id, 'bags' => $bags($order), 'scanned_bags' => $scans[$order->id] ?? 0, 'delivery_time' => (string) ($names[$order->delivery_time_id] ?? ''),
            ])->values()->all(),
        ];
    }
}
