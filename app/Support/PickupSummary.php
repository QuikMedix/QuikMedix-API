<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a driver collects at a pharmacy: how many orders, how many of them are for today (same
 * day, ASAP or urgent) and so must go on to the patient and not wait at the hub, and by when to
 * be there: the cut-off for the kind of orders it holds, and never later than an hour before
 * the pharmacy closes.
 */
class PickupSummary
{
    /** Delivery times that mean today: Same day, ASAP and Urgent. Next day is 1. */
    public const array TODAY = [2, 3, 4];

    /** A pickup happens this long before the pharmacy closes. */
    public const int MINUTES_BEFORE_CLOSING = 60;

    /**
     * @param  iterable<int|string>  $orderIds
     * @return array{orders: int, deliver_today: int, by_time: list<array{id: int, name: string, orders: int}>, contents: string}
     */
    public static function of(iterable $orderIds): array
    {
        $ids = collect($orderIds)->filter()->values();
        $counts = $ids->isEmpty() ? collect() : DB::table('orders')->whereIn('id', $ids)
            ->groupBy('delivery_time_id')->selectRaw('delivery_time_id, count(*) as orders')->pluck('orders', 'delivery_time_id');
        $names = DB::table('delivery_times')->whereIn('id', $counts->keys())->pluck('name', 'id');
        // The most pressing first: Urgent, ASAP, Same day, then Next day.
        $byTime = $counts->sortKeysDesc()->map(fn ($orders, $id): array => [
            'id' => (int) $id, 'name' => (string) ($names[$id] ?? 'Other'), 'orders' => (int) $orders,
        ])->values();
        $total = (int) $byTime->sum('orders');

        return [
            'orders' => $total,
            'deliver_today' => (int) $byTime->whereIn('id', self::TODAY)->sum('orders'),
            'by_time' => $byTime->all(),
            'contents' => $total === 0 ? '' : $total.' '.($total === 1 ? 'order' : 'orders').': '.$byTime->map(fn (array $time): string => $time['orders'].' '.$time['name'])->implode(', '),
        ];
    }

    /**
     * When the pharmacy closes on that day and the latest time to collect from it, as "7:00 PM",
     * or nulls when its hours for that day are not filled in. Hours are stored for Monday (0) to
     * Sunday (6) as {"open": "09:00", "close": "19:00"}.
     *
     * @return array{closes_at: ?string, pickup_by: ?string}
     */
    public static function hours(?string $schedule, ?Carbon $day = null): array
    {
        $days = json_decode((string) $schedule, true);
        $close = is_array($days) ? ($days[($day ?? today())->dayOfWeekIso - 1]['close'] ?? null) : null;
        if (! is_string($close) || ! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)/', $close, $parts)) {
            return ['closes_at' => null, 'pickup_by' => null];
        }
        $closing = today()->setTime((int) $parts[1], (int) $parts[2]);

        return ['closes_at' => $closing->format('g:i A'), 'pickup_by' => $closing->copy()->subMinutes(self::MINUTES_BEFORE_CLOSING)->format('g:i A')];
    }

    /**
     * The cut-off for a pickup: the earlier one when it holds orders for today, the later one
     * when it holds next-day orders only.
     */
    public static function cutoff(bool $holdsToday): Carbon
    {
        $time = (string) config($holdsToday ? 'dispatch.pickup_cutoff_today' : 'dispatch.pickup_cutoff_next_day');
        preg_match('/^([01]?\d|2[0-3]):([0-5]\d)/', $time, $parts) || $parts = [null, $holdsToday ? 14 : 17, 0];

        return today()->setTime((int) $parts[1], (int) $parts[2]);
    }

    /**
     * Everything about one pickup, for the driver's stop at a pharmacy.
     *
     * @param  iterable<int|string>  $orderIds
     * @return array<string, mixed>
     */
    public static function forStop(iterable $orderIds, ?string $schedule, ?Carbon $day = null): array
    {
        $contents = self::of($orderIds);
        $hours = self::hours($schedule, $day);
        $cutoff = self::cutoff($contents['deliver_today'] > 0);
        $beforeClosing = $hours['pickup_by'] === null ? null : Carbon::parse($hours['pickup_by']);

        return $contents + ['closes_at' => $hours['closes_at'], 'pickup_by' => ($beforeClosing !== null && $beforeClosing->lt($cutoff) ? $beforeClosing : $cutoff)->format('g:i A')];
    }
}
