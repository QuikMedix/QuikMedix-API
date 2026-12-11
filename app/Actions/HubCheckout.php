<?php

namespace App\Actions;

use App\Models\CashLog;
use App\Models\DriverPayout;
use App\Models\Order;
use App\Models\PackageTransition;
use App\Models\RouteOffer;
use App\Models\RouteStop;
use App\Models\RouteStopLog;
use App\Support\HubSetup;
use App\Support\OrderStatus;
use App\Support\RouteBins;
use App\Support\RouteOffers;
use Illuminate\Support\Facades\DB;

/**
 * A driver's check-out at the hub at the end of a route. The hub is told exactly which packages
 * the driver still carries and what cash and checks they collected; staff scan each package
 * received and enter the amounts handed over; the route is closed only when all of it matches,
 * or when a manager reconciles what does not.
 */
class HubCheckout
{
    /** A package with one of these statuses, under the driver's name, is in the driver's hands. */
    private const array IN_HAND = [OrderStatus::ON_THE_WAY, OrderStatus::PICKED_UP, OrderStatus::PATIENT_UNAVAILABLE, OrderStatus::REFUSED];

    /** A check-out that is being worked on: begun, or tried and found not to match. */
    private const array WORKING = ['open', 'review'];

    /**
     * What the hub expects from the driver now.
     *
     * @return array{route: ?object, status: ?array{key: string, label: string}, expected: list<array<string, mixed>>, received: list<int>, unexpected: list<array<string, mixed>>,
     *     to_collect: list<int>, bins: list<array{code: string, shelf: ?string, returned: bool}>, cash_expected: float, check_expected: float, discrepancies: list<string>, nothing_expected: bool, working: ?object}
     */
    public static function for(int $driverId): array
    {
        $working = self::working($driverId);
        $scanned = self::decode($working->received ?? null);
        $route = RouteOffers::current($driverId);
        $inHand = DB::table('orders')->where('orders.driver_id', $driverId)->whereIn('orders.statuse_id', self::IN_HAND)
            ->leftJoin('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')->leftJoin('statuses', 'statuses.id', '=', 'orders.statuse_id')
            ->leftJoin('users', 'users.id', '=', 'orders.user_id')->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')->orderBy('orders.id')
            ->get(['orders.id', 'orders.count_bags', 'orders.statuse_id', 'orders.fridge', 'pharmacys.name as pharmacy', 'statuses.name as status', 'users.name', 'users.last_name', 'delivery_times.name as service']);
        $owed = CashLog::query()->where('driver_id', $driverId)->where('return', '0')->get(['copay', 'method']);
        $bins = self::binsDue($route);
        $cash = round((float) $owed->where('method', '!=', 'check')->sum('copay'), 2);
        $checks = round((float) $owed->where('method', 'check')->sum('copay'), 2);

        return [
            'route' => $route,
            'status' => $route === null ? null : RouteOffers::status($route),
            // The packages the driver still carries, by number: each has to be scanned in.
            'expected' => $inHand->map(fn (object $order): array => [
                'order_id' => (int) $order->id, 'bags' => max(1, (int) $order->count_bags), 'scanned_bags' => count($scanned[$order->id] ?? []),
                'service' => (string) $order->service, 'fridge' => (int) $order->fridge === 1, 'pharmacy' => (string) $order->pharmacy, 'patient' => trim($order->name.' '.$order->last_name),
                'reason' => match ((int) $order->statuse_id) {
                    OrderStatus::PICKED_UP => 'Next-day pickup, for sorting',
                    OrderStatus::ON_THE_WAY => 'Not delivered yet',
                    default => 'Undelivered: '.OrderStatus::label($order->statuse_id, $order->status),
                },
            ])->all(),
            // Scanned in during this check-out and no longer with the driver.
            'received' => collect($scanned)->keys()->map(intval(...))->reject(fn (int $id): bool => $inHand->contains('id', $id))->values()->all(),
            'unexpected' => array_values(array_filter(self::decode($working->unexpected ?? null), fn (array $scan): bool => empty($scan['set_aside_at']))),
            // Pickups of the route that were never collected: nothing to hand in, released when the route closes.
            'to_collect' => $route === null ? [] : DB::table('routes_priority')->where('routes_priority.driver_id', $driverId)->where('routes_priority.type', 'pharmacy')
                ->join('orders', 'orders.id', '=', 'routes_priority.order_id')->where('orders.statuse_id', OrderStatus::READY_FOR_PICKUP)->pluck('orders.id')->map(intval(...))->all(),
            'cash_expected' => $cash,
            'check_expected' => $checks,
            'discrepancies' => ($working->status ?? null) === 'review' ? self::decode($working->discrepancies) : [],
            // The route's bins, when they went out with the driver: each scanned back in like a package.
            'bins' => $bins,
            'nothing_expected' => $inHand->isEmpty() && $cash == 0.0 && $checks == 0.0 && $scanned === [] && $bins === [],
            'working' => $working,
        ];
    }

    /**
     * One package scanned at the hub. A package the driver carries is received: when its last bag
     * is scanned the order is at the hub and off the driver's route. A bag scanned twice is one
     * handoff. A package that is not the driver's is flagged and nothing is received.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public static function scan(int $driverId, string $code, object $staff): array
    {
        if (preg_match('/^BIN/i', trim($code)) === 1) {
            return self::returnBin($driverId, $code, $staff);
        }
        $parts = explode('_', preg_replace('/^QM-/i', '', trim($code)));
        $orderId = (int) $parts[0];
        $bag = max(1, (int) ($parts[1] ?? 1));
        if ($orderId < 1) {
            return [422, ['result' => 'unreadable', 'message' => 'That is not a package code.']];
        }

        return DB::transaction(function () use ($driverId, $orderId, $bag, $staff): array {
            $working = self::begin($driverId, $staff);
            $received = self::decode($working->received);
            $order = DB::table('orders')->where('id', $orderId)->first(['id', 'driver_id', 'statuse_id', 'count_bags']);
            $mine = $order !== null && (int) $order->driver_id === $driverId && in_array((int) $order->statuse_id, self::IN_HAND, true);
            if (! $mine) {
                if (isset($received[$orderId])) {
                    return [200, ['result' => 'duplicate', 'order_id' => $orderId, 'message' => "Package #$orderId was already scanned in. It counts once."]];
                }
                $unexpected = self::decode($working->unexpected);
                if (! collect($unexpected)->contains(fn (array $scan): bool => (int) $scan['order_id'] === $orderId && empty($scan['set_aside_at']))) {
                    $unexpected[] = ['order_id' => $orderId, 'bag' => $bag, 'at' => now()->toDateTimeString(), 'by' => (int) $staff->id];
                    DB::table('driver_settlements')->where('id', $working->id)->update(['unexpected' => json_encode($unexpected), 'updated_at' => now()]);
                }

                return [422, ['result' => 'unexpected', 'order_id' => $orderId, 'message' => "Package #$orderId is not one of this driver's packages. Nothing was received. Set it aside."]];
            }
            $bags = max(1, (int) $order->count_bags);
            if (in_array($bag, $received[$orderId] ?? [], true)) {
                return [200, ['result' => 'duplicate', 'order_id' => $orderId, 'bags' => $bags, 'scanned_bags' => count($received[$orderId]), 'message' => "Bag $bag of package #$orderId was already scanned. It counts once."]];
            }
            $received[$orderId][] = $bag;
            PackageTransition::query()->insert(['order_id' => $orderId, 'office_id' => $working->office_id, 'driver_id' => $driverId, 'target' => 'in', 'bag' => $bag, 'created' => now()]);
            DB::table('driver_settlements')->where('id', $working->id)->update(['received' => json_encode($received), 'updated_at' => now()]);
            if (count($received[$orderId]) < $bags) {
                return [200, ['result' => 'bag', 'order_id' => $orderId, 'bags' => $bags, 'scanned_bags' => count($received[$orderId]), 'message' => "Bag $bag of package #$orderId received: ".count($received[$orderId])." of $bags."]];
            }
            self::handIn($driverId, $orderId, $staff);

            return [200, ['result' => 'received', 'order_id' => $orderId, 'bags' => $bags, 'scanned_bags' => $bags, 'message' => "Package #$orderId received at the hub."]];
        });
    }

    /**
     * Staff put a package that was scanned by mistake aside: it is no longer held against the check-out.
     */
    public static function setAside(int $driverId, int $orderId, object $staff): void
    {
        $working = self::working($driverId);
        if ($working === null) {
            return;
        }
        $unexpected = array_map(fn (array $scan): array => (int) $scan['order_id'] === $orderId && empty($scan['set_aside_at'])
            ? $scan + ['set_aside_at' => now()->toDateTimeString(), 'set_aside_by' => (int) $staff->id] : $scan, self::decode($working->unexpected));
        DB::table('driver_settlements')->where('id', $working->id)->update(['unexpected' => json_encode($unexpected), 'updated_at' => now()]);
    }

    /**
     * Staff enter the cash and the checks handed over and ask to close. The route closes when
     * every expected package was scanned in, nothing unexpected is outstanding and both amounts
     * match. Otherwise what does not match is recorded, shown, and the route stays open.
     *
     * @return object the driver_settlements row: status settled when closed, review when not
     */
    public static function settle(int $driverId, float $cash, float $checks, bool $zeroConfirmed, ?string $note, object $staff): object
    {
        // The time of the check-out is written down whether or not everything matches.
        DriverSession::checkedOut($driverId, $staff);

        return DB::transaction(function () use ($driverId, $cash, $checks, $zeroConfirmed, $note, $staff): object {
            $working = self::begin($driverId, $staff);
            $state = self::for($driverId);
            $money = fn (float $amount): string => '$'.number_format($amount, 2);
            $problems = [];
            foreach ($state['expected'] as $package) {
                $problems[] = "Package #{$package['order_id']} ({$package['service']}, {$package['reason']}) was expected and not scanned in".($package['scanned_bags'] > 0 ? ": {$package['scanned_bags']} of {$package['bags']} bags." : '.');
            }
            foreach ($state['unexpected'] as $scan) {
                $problems[] = "Package #{$scan['order_id']} was scanned but is not one of this driver's packages.";
            }
            foreach ($state['bins'] as $bin) {
                if (! $bin['returned']) {
                    $problems[] = "Bin {$bin['code']} went out with the driver and was not scanned back in.";
                }
            }
            if (abs($cash - $state['cash_expected']) > 0.005) {
                $problems[] = "Cash: {$money($state['cash_expected'])} expected, {$money($cash)} handed in.";
            }
            if (abs($checks - $state['check_expected']) > 0.005) {
                $problems[] = "Checks: {$money($state['check_expected'])} expected, {$money($checks)} handed in.";
            }
            if ($state['nothing_expected'] && $problems === [] && ! $zeroConfirmed) {
                $problems[] = 'Confirm that the driver has no packages, no cash and no checks to hand in.';
            }
            DB::table('driver_settlements')->where('id', $working->id)->update([
                'cash_expected' => $state['cash_expected'], 'check_expected' => $state['check_expected'], 'cash_received' => $cash, 'check_received' => $checks,
                'packages_missing' => count($state['expected']), 'note' => $note, 'discrepancies' => json_encode($problems), 'zero_confirmed' => $zeroConfirmed,
                'status' => 'review', 'updated_at' => now(),
            ]);
            if ($problems === []) {
                self::close($working, 'settled', $staff);
            }

            return DB::table('driver_settlements')->where('id', $working->id)->first();
        });
    }

    /**
     * A manager closes a check-out that does not match, with the reason written down. What was
     * missing or short stays on record; nothing is taken from the driver's pay here.
     */
    public static function reconcile(int $driverId, string $note, object $staff): ?object
    {
        return DB::transaction(function () use ($driverId, $note, $staff): ?object {
            $working = self::working($driverId);
            if ($working === null || $working->status !== 'review') {
                return null;
            }
            DB::table('driver_settlements')->where('id', $working->id)->update(['note' => trim(($working->note ? $working->note."\n" : '').'Reconciled: '.$note)]);
            self::close($working, 'reconciled', $staff);

            return DB::table('driver_settlements')->where('id', $working->id)->first();
        });
    }

    /**
     * The bins the driver has to bring back; none when none are due. They are due when the hub
     * hands bins to drivers, the route has one, and the route has begun, so they left the building.
     *
     * @return list<array{code: string, shelf: ?string, returned: bool}>
     */
    public static function binsDue(?object $route): array
    {
        if ($route === null || empty($route->bin) || ! HubSetup::binsReturn()) {
            return [];
        }
        $bins = RouteBins::of($route);
        if ($bins->every(fn (object $bin): bool => empty($bin->returned_at)) && RouteOffers::status($route)['key'] === 'accepted') {
            return [];
        }

        return $bins->map(fn (object $bin): array => ['code' => $bin->code, 'shelf' => HubSetup::shelf((int) $route->hub_office_id, $bin->code), 'returned' => ! empty($bin->returned_at)])->all();
    }

    /**
     * One of the driver's bins scanned back in at the check-out. Another bin is refused.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    private static function returnBin(int $driverId, string $code, object $staff): array
    {
        $scanned = (string) preg_replace('/^BIN[-_ ]?/', '', strtoupper(trim($code)));
        $route = RouteOffers::current($driverId);
        $bins = collect(self::binsDue($route));
        if ($bins->isEmpty()) {
            return [422, ['result' => 'no_bin', 'message' => "No bin is expected back from this driver. Bin $scanned was not taken in here."]];
        }
        $bin = $bins->first(fn (array $due): bool => strtoupper($due['code']) === $scanned);
        if ($bin === null) {
            return [422, ['result' => 'wrong_bin', 'bin' => $bins[0]['code'], 'message' => "That is bin $scanned. This driver's route went out with bin ".$bins->pluck('code')->join(', ', ' and ').'.']];
        }
        if ($bin['returned']) {
            return [200, ['result' => 'duplicate', 'bin' => $bin['code'], 'message' => "Bin {$bin['code']} was already scanned back in. It counts once."]];
        }
        self::begin($driverId, $staff);
        RouteBins::back($route, $bin['code'], $staff);
        $left = $bins->where('returned', false)->where('code', '!=', $bin['code'])->pluck('code');

        return [200, ['result' => 'bin_returned', 'bin' => $bin['code'], 'message' => "Bin {$bin['code']} is back at the hub".($bin['shelf'] ? ": put it on {$bin['shelf']}." : '.')
            .($left->isEmpty() ? '' : ' Still to come: bin '.$left->join(', ', ' and ').'.')]];
    }

    /**
     * A route's bin is in hand at the hub again, found after the check-out. Without a code it is the route's first bin.
     */
    public static function bringBack(int $routeId, object $staff, ?string $code = null): bool
    {
        $route = DB::table('route_offers')->where('id', $routeId)->whereNotNull('bin')->first();

        return $route !== null && RouteBins::back($route, $code ?? (string) $route->bin, $staff);
    }

    /**
     * The check-out being worked on for the driver, or null.
     */
    public static function working(int $driverId): ?object
    {
        // A row from before check-outs listed packages has no list and is left as it was.
        return DB::table('driver_settlements')->where('driver_id', $driverId)->whereIn('status', self::WORKING)->whereNotNull('expected')->orderByDesc('id')->first();
    }

    private static function begin(int $driverId, object $staff): object
    {
        // Hub staff have the driver in front of them: the driver is back.
        DriverSession::returned($driverId);
        $working = self::working($driverId);
        if ($working !== null) {
            return $working;
        }
        $state = self::for($driverId);
        $id = DB::table('driver_settlements')->insertGetId([
            'driver_id' => $driverId, 'route_offer_id' => $state['route']->id ?? null, 'office_id' => $state['route']->hub_office_id ?? ($staff->office_id ?? null),
            'cash_expected' => $state['cash_expected'], 'check_expected' => $state['check_expected'],
            // The packages expected when the check-out began, by number, with their bags.
            'expected' => json_encode(collect($state['expected'])->mapWithKeys(fn (array $package): array => [$package['order_id'] => $package['bags']])->all(), JSON_FORCE_OBJECT),
            'received' => json_encode([], JSON_FORCE_OBJECT), 'unexpected' => json_encode([]), 'status' => 'open', 'created_by' => $staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('driver_settlements')->where('id', $id)->first();
    }

    /**
     * The package is at the hub: off the driver's name and route. The hub stop is logged and paid
     * nothing, because the trip back to the hub is not paid.
     */
    private static function handIn(int $driverId, int $orderId, ?object $staff = null): void
    {
        Order::query()->where('id', $orderId)->where('driver_id', $driverId)->update(['statuse_id' => OrderStatus::HUB, 'driver_id' => null]);
        // A delivery the customer moved while the driver had the package: this scan ends its return.
        NotHome::returnedToHub($orderId, $staff);
        $stops = RouteStop::query()->where('driver_id', $driverId)->where('order_id', $orderId);
        foreach ($stops->get() as $stop) {
            RouteStopLog::query()->insert(['id' => $stop->id, 'driver_id' => $stop->driver_id, 'order_id' => $stop->order_id, 'type' => $stop->type, 'type_id' => $stop->type_id, 'type_pay' => $stop->type_pay, 'pay_value' => $stop->pay_value]);
            if ($stop->type === 'office') {
                DriverPayout::query()->insert(['driver_id' => $driverId, 'order_id' => $orderId, 'amount' => 0]);
            }
        }
        $stops->delete();
    }

    /**
     * Closes the check-out and the route: the co-pays are taken as handed in, who closed it and
     * when is recorded, and pickups that were never collected wait for a driver again.
     */
    private static function close(object $working, string $status, object $staff): void
    {
        CashLog::query()->where('driver_id', $working->driver_id)->where('return', '0')->update(['return' => '1', 'return_at' => now(), 'admin_id' => $staff->id]);
        DB::table('driver_settlements')->where('id', $working->id)->update(['status' => $status, 'closed_by' => $staff->id, 'closed_at' => now(), 'updated_at' => now()]);
        $route = RouteOffers::current($working->driver_id);
        if ($route === null) {
            return;
        }
        foreach (self::binsDue($route) as $bin) {
            if (! $bin['returned']) {
                // Closed by a manager without the bin: it is not given to another route until it turns up.
                RouteBins::missing($route, $bin['code']);
            }
        }
        $orderIds = DB::table('route_offer_orders')->where('route_offer_id', $route->id)->pluck('order_id');
        $left = RouteStop::query()->where('driver_id', $working->driver_id)->whereIn('order_id', $orderIds);
        Order::query()->whereIn('id', (clone $left)->pluck('order_id'))->where('driver_id', $working->driver_id)
            ->whereIn('statuse_id', [OrderStatus::READY_FOR_PICKUP, 2, OrderStatus::HUB])->update(['driver_id' => null]);
        // Stops of packages still missing stay, so the driver's route keeps showing them.
        $left->whereNotIn('order_id', DB::table('orders')->where('driver_id', $working->driver_id)->whereIn('statuse_id', self::IN_HAND)->select('id'))->delete();
        RouteOffer::query()->where('id', $route->id)->where('status', RouteOffer::ACCEPTED)->update(['status' => RouteOffer::CLOSED, 'closed_at' => now(), 'closed_by' => $staff->id]);
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function decode(?string $json): array
    {
        $value = $json === null || $json === '' ? [] : json_decode($json, true);

        return is_array($value) ? $value : [];
    }
}
