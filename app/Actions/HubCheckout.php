<?php

namespace App\Actions;

use App\Models\CashLog;
use App\Support\OrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * A driver's check-out at the hub at the end of a route: which packages they still have to hand
 * in, which stops are not done, and the co-pay cash and checks they collected and owe.
 */
class HubCheckout
{
    /** A scan-in counts for this check-out when it is this recent. */
    private const int HOURS_COUNTED = 18;

    /**
     * @return array<string, mixed>
     */
    public static function for(int $driverId): array
    {
        $stops = DB::table('routes_priority')->where('routes_priority.driver_id', $driverId)->join('orders', 'orders.id', '=', 'routes_priority.order_id')
            ->leftJoin('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')->leftJoin('statuses', 'statuses.id', '=', 'orders.statuse_id')
            ->leftJoin('users', 'users.id', '=', 'orders.user_id')->orderBy('orders.id')
            ->get(['routes_priority.type', 'orders.id', 'orders.count_bags', 'orders.statuse_id', 'pharmacys.name as pharmacy', 'statuses.name as status', 'users.name', 'users.last_name']);
        $describe = fn (object $row): array => [
            'order_id' => (int) $row->id, 'bags' => max(1, (int) $row->count_bags), 'pharmacy' => (string) $row->pharmacy, 'patient' => trim($row->name.' '.$row->last_name), 'status' => (string) $row->status,
            // Why it comes back: collected for the hub, or a delivery that did not happen.
            'reason' => (int) $row->statuse_id === OrderStatus::PICKED_UP || (int) $row->statuse_id === OrderStatus::READY_FOR_PICKUP ? 'Next-day pickup' : 'Not delivered',
        ];
        $returned = DB::table('packages_transitions')->where('driver_id', $driverId)->where('target', 'in')->whereNotNull('office_id')
            ->where('created', '>=', now()->subHours(self::HOURS_COUNTED))->distinct()->count('order_id');
        $owed = CashLog::query()->where('driver_id', $driverId)->where('return', '0')->get(['copay', 'method']);

        return [
            // Expected at the hub and not scanned in yet: these are the missing packages.
            'to_return' => $stops->where('type', 'office')->map($describe)->values()->all(),
            'to_deliver' => $stops->where('type', 'patient')->map($describe)->unique('order_id')->values()->all(),
            'to_collect' => $stops->where('type', 'pharmacy')->map($describe)->values()->all(),
            'returned' => $returned,
            'delivered' => DB::table('orders')->where('driver_id', $driverId)->where('statuse_id', OrderStatus::DELIVERED)->where('finish', '>=', today())->count(),
            'cash_expected' => round((float) $owed->where('method', '!=', 'check')->sum('copay'), 2),
            'check_expected' => round((float) $owed->where('method', 'check')->sum('copay'), 2),
        ];
    }

    /**
     * Records what the driver handed in. The cash and checks are taken as returned; a shortage in
     * either, or a package still missing, sends the check-out to a manager and is never taken
     * from the driver's pay here.
     *
     * @return object the driver_settlements row
     */
    public static function settle(int $driverId, float $cash, float $checks, ?string $note, object $staff): object
    {
        return DB::transaction(function () use ($driverId, $cash, $checks, $note, $staff): object {
            $state = self::for($driverId);
            $short = $cash + 0.005 < $state['cash_expected'] || $checks + 0.005 < $state['check_expected'];
            $id = DB::table('driver_settlements')->insertGetId([
                'driver_id' => $driverId, 'office_id' => $staff->office_id ?? null,
                'cash_expected' => $state['cash_expected'], 'check_expected' => $state['check_expected'], 'cash_received' => $cash, 'check_received' => $checks,
                'packages_missing' => count($state['to_return']), 'note' => $note,
                'status' => $short || $state['to_return'] !== [] ? 'review' : 'settled',
                'created_by' => $staff->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            CashLog::query()->where('driver_id', $driverId)->where('return', '0')->update(['return' => '1', 'return_at' => now(), 'admin_id' => $staff->id]);

            return DB::table('driver_settlements')->where('id', $id)->first();
        });
    }
}
