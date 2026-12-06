<?php

namespace App\Actions;

use App\Models\User;
use App\Support\DispatchZones;
use App\Support\DriverLicenseBarcode;
use App\Support\Notifications;
use App\Support\RouteBins;
use App\Support\RouteOffers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A driver's day at the hub, step by step: check in at the hub, have the driver's license
 * verified, scan the route's bin, scan every package out of it, start the route, come back,
 * and be checked out by hub staff. Each step is written down with its time: the attendance
 * record.
 *
 * A route that loads at the hub does not start until the steps before it are done. A manager
 * can accept a license or a missing package by hand, with the reason written down. A route
 * that loads nothing at the hub starts as before; its driver can still check in.
 */
class DriverSession
{
    public const string NOT_READY = 'Hub check-in is not set up on the server yet.';

    public const string CHECK_IN_FIRST = 'Check in at the hub first.';

    /** A check-in that was never checked out stops counting after this long. */
    private const int HOURS_OPEN = 20;

    /** The table exists. Looked up once a request. */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasTable('driver_sessions'), false, false));
        }

        return (bool) app($key);
    }

    /** The driver's check-in that is still running, if any. */
    public static function open(int|string $driverId): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table('driver_sessions')->where('driver_id', $driverId)->whereNull('checked_out_at')
            ->where('checked_in_at', '>=', now()->subHours(self::HOURS_OPEN))->orderByDesc('id')->first();
    }

    /**
     * Everything the app's Hub check-in screen shows: each step with whether it is done, the
     * bin's contents once it is scanned, and what still stops the route from starting.
     *
     * @return array<string, mixed>
     */
    public static function state(int|string $driverId): array
    {
        $route = RouteOffers::current($driverId);
        $session = self::open($driverId);
        $load = DriverPackages::load((int) $driverId);
        $loads = self::loadsAtHub($route, $load);
        $hub = $session !== null && $session->hub_office_id ? DB::table('offices')->where('id', $session->hub_office_id)->first()
            : ($route === null ? null : RouteOffers::hub($route));
        $licensed = $session !== null && self::licensed($session);
        $time = fn (?string $at): ?string => $at === null ? null : Carbon::parse($at)->format('g:i A');
        $blockers = self::blockers($driverId);

        $bins = RouteBins::codes($route);

        return [
            'ready' => self::ready(),
            // Whether this route waits for the steps below before it starts.
            'required' => self::required($route, $load),
            'status' => $session === null ? ['key' => 'not_checked_in', 'label' => 'Not checked in'] : self::status($session),
            'hub' => $hub === null ? null : ['id' => (int) $hub->id, 'name' => (string) $hub->name, 'address' => (string) $hub->address, 'location' => $hub->location ?: null],
            'hub_radius_feet' => (int) config('dispatch.hub_radius_feet'),
            // "bin" names every bin of the route in one line, "A01" or "A01, A03"; "bins" lists them.
            'route' => $route === null ? null : ['id' => (int) $route->id, 'code' => $route->code, 'name' => ($route->name ?? null) ?: $route->zone_name,
                'bin' => empty($route->bin) ? $route->bin : implode(', ', RouteBins::codes($route)), 'bins' => RouteBins::codes($route)],
            'checked_in_at' => $session?->checked_in_at === null ? null : Carbon::parse($session->checked_in_at)->toIso8601String(),
            'steps' => [
                ['key' => 'check_in', 'title' => 'Check in at the hub', 'needed' => true, 'done' => $session !== null,
                    'detail' => $session === null ? 'Your arrival time and place are recorded.' : 'Checked in at '.$time($session->checked_in_at).($hub ? ', '.$hub->name : '')],
                ['key' => 'license', 'title' => "Scan your driver's license", 'needed' => true, 'done' => $licensed,
                    'detail' => $session === null ? 'The barcode on the back of the card.' : self::licenseLine($session)],
                ['key' => 'bin', 'title' => count($bins) > 1 ? 'Scan your route bins' : 'Scan your route bin', 'needed' => $loads && ! empty($route->bin), 'done' => $session !== null && $session->bin_scanned_at !== null,
                    'detail' => empty($route->bin) ? 'This route has no bin.' : match (true) {
                        $session?->bin_scanned_at !== null => (count($bins) > 1 ? 'Bins ' : 'Bin ').RouteBins::words($route).', scanned at '.$time($session->bin_scanned_at),
                        count($bins) > 1 => 'Bins '.RouteBins::words($route).': '.count(self::scannedBins($session, $bins)).' of '.count($bins).' scanned',
                        default => "Bin {$route->bin}",
                    }],
                ['key' => 'packages', 'title' => 'Scan every package', 'needed' => $loads, 'done' => $loads && ($load['scanned_bags'] >= $load['expected_bags'] || ! empty($session->load_accepted_by)),
                    'detail' => ! $loads ? 'Nothing to load at the hub.' : "{$load['scanned_bags']} of {$load['expected_bags']} scanned".(! empty($session->load_accepted_by) ? ', accepted by a manager' : '')],
                ['key' => 'start', 'title' => 'Start route', 'needed' => true, 'done' => $session !== null && $session->started_at !== null,
                    'detail' => $session?->started_at ? 'Started at '.$time($session->started_at) : ($blockers === [] ? 'Ready.' : 'Locked until the steps above are done.')],
            ],
            'bin' => $session?->bin_scanned_at && $route !== null ? self::binContents($route, $driverId) : null,
            'load' => $load,
            'can_start' => $blockers === [],
            'blockers' => $blockers,
        ];
    }

    /**
     * What stops the driver's route from starting. Empty when it can start.
     *
     * @return list<string>
     */
    public static function blockers(int|string $driverId): array
    {
        $route = RouteOffers::current($driverId);
        $load = DriverPackages::load((int) $driverId);
        if (! self::required($route, $load)) {
            return [];
        }
        $session = self::open($driverId);
        if ($session === null) {
            return [self::CHECK_IN_FIRST];
        }
        if ($session->started_at !== null) {
            return [];
        }
        $blockers = [];
        if (! self::licensed($session)) {
            $blockers[] = $session->license_result === null ? "Scan your driver's license." : self::licenseLine($session);
        }
        if (! empty($route->bin) && $session->bin_scanned_at === null) {
            $left = array_values(array_diff(RouteBins::codes($route), self::scannedBins($session, RouteBins::codes($route))));
            $blockers[] = count(RouteBins::codes($route)) > 1 ? 'Scan your route\'s bins: '.collect($left)->join(', ', ' and ').' still to scan.' : "Scan your route's bin, {$route->bin}.";
        }
        if ($load['scanned_bags'] < $load['expected_bags'] && empty($session->load_accepted_by)) {
            $blockers[] = "Scan every package: {$load['scanned_bags']} of {$load['expected_bags']} scanned.";
        }

        return $blockers;
    }

    /**
     * The driver checks in at the hub, or hub staff check the driver in by hand with a reason.
     *
     * @param  string|null  $location  the phone's "lat,lng"
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public static function checkIn(int|string $driverId, ?string $location, ?object $staff = null, ?string $note = null): array
    {
        if (! self::ready()) {
            return [503, ['message' => self::NOT_READY, 'errors' => 'Service Unavailable']];
        }
        if (self::open($driverId) !== null) {
            return [200, ['message' => 'You are already checked in.'] + self::state($driverId)];
        }
        $route = RouteOffers::current($driverId);
        $radius = (int) config('dispatch.hub_radius_feet');
        $feet = fn (object $office): ?int => empty($location) || empty($office->location) ? null : (int) round(DispatchZones::milesBetween($location, $office->location) * 5280);
        // The route's own hub; a driver without a route checks in at the hub they are standing at.
        $hub = $route !== null && RouteOffers::hub($route) ? RouteOffers::hub($route)
            : DB::table('offices')->get()->sortBy(fn (object $office): int => $feet($office) ?? PHP_INT_MAX)->first();
        if ($hub === null) {
            return [409, ['message' => 'There is no hub to check in at.', 'errors' => 'Conflict']];
        }
        $distance = $feet($hub);
        if ($staff === null && ! empty($hub->location)) {
            if (empty($location)) {
                return [422, ['message' => 'Turn on location to check in.', 'radius_feet' => $radius]];
            }
            if ($distance > $radius) {
                $far = $distance > 5280 ? round($distance / 5280, 1).' miles' : "$distance feet";

                return [422, ['message' => "You are about $far from {$hub->name}. Check in when you are there, or ask hub staff to check you in.", 'distance_feet' => $distance, 'radius_feet' => $radius]];
            }
        }
        DB::table('driver_sessions')->insert([
            'driver_id' => $driverId, 'hub_office_id' => $hub->id, 'route_offer_id' => $route->id ?? null, 'checked_in_at' => now(),
            'check_in_location' => $location, 'check_in_distance_feet' => $distance, 'check_in_by' => $staff->id ?? null, 'check_in_note' => $note,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [201, ['message' => "Checked in at {$hub->name} at ".now()->format('g:i A').'.'] + self::state($driverId)];
    }

    /**
     * The driver scans the barcode on the back of their license. The name must be the account's
     * and the license must not have expired. Only the outcome and the expiry date are kept.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function verifyLicense(int|string $driverId, string $barcode): array
    {
        $session = self::open($driverId);
        if ($session === null) {
            return [409, ['message' => self::ready() ? self::CHECK_IN_FIRST : self::NOT_READY, 'errors' => 'Conflict']];
        }
        $driver = DB::table('users')->where('id', $driverId)->first();
        $license = DriverLicenseBarcode::read($barcode);
        $result = match (true) {
            $license === null || $license['expires'] === null => 'unreadable',
            ! DriverLicenseBarcode::sameName($license['first'], $license['last'], trim($driver->name.' '.$driver->last_name)) => 'name_mismatch',
            $license['expires']->lt(today()) => 'expired',
            default => 'verified',
        };
        DB::table('driver_sessions')->where('id', $session->id)->update([
            'license_result' => $result, 'license_checked_at' => now(), 'license_verified_at' => $result === 'verified' ? now() : null,
            'license_expires_on' => $license['expires'] ?? null, 'updated_at' => now(),
        ]);
        $session = self::open($driverId);
        if ($result !== 'verified') {
            return [422, ['message' => self::licenseLine($session), 'license' => $result] + self::state($driverId)];
        }
        if ($license['expires']->lte(today()->addDays((int) config('dispatch.license_warning_days')))) {
            self::tellManagement($driver, "Driver's license expiring", trim($driver->name.' '.$driver->last_name)."'s driver's license expires on ".$license['expires']->format('m/d/Y').'.');
        }

        return [200, ['message' => 'License verified. It expires '.$license['expires']->format('m/d/Y').'.', 'license' => $result] + self::state($driverId)];
    }

    /**
     * The driver scans the QR code of a bin: it must be the bin of the route the driver took.
     * Scanning the bin shows what is in it; each package is still scanned on its own.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function scanBin(int|string $driverId, string $code): array
    {
        $session = self::open($driverId);
        if ($session === null) {
            return [409, ['message' => self::ready() ? self::CHECK_IN_FIRST : self::NOT_READY, 'errors' => 'Conflict']];
        }
        $route = RouteOffers::current($driverId);
        if ($route === null || empty($route->bin)) {
            return [409, ['message' => $route === null ? 'You have no route to load. Take a route first.' : 'Your route does not load from a bin.', 'errors' => 'Conflict']];
        }
        $scanned = preg_replace('/^BIN[-_ ]?/', '', strtoupper(trim($code)));
        $name = ($route->name ?? null) ?: $route->code;
        $bins = RouteBins::codes($route);
        if (! in_array($scanned, $bins, true)) {
            return [422, ['message' => "Wrong bin. Your route $name loads from bin ".RouteBins::words($route).", not from $scanned."] + self::state($driverId)];
        }
        // A route with more than one bin starts when each of them was scanned.
        $done = array_values(array_unique([...self::scannedBins($session, $bins), $scanned]));
        $left = array_values(array_diff($bins, $done));
        DB::table('driver_sessions')->where('id', $session->id)->update(['bin' => mb_substr(implode(',', $done), 0, 20), 'route_offer_id' => $route->id, 'updated_at' => now(),
            'bin_scanned_at' => $left === [] ? ($session->bin_scanned_at ?? now()) : $session->bin_scanned_at]);

        return [200, ['message' => match (true) {
            $left !== [] => "Bin $scanned is yours. Now scan bin ".collect($left)->join(', ', ' and ').'.',
            count($bins) > 1 => 'Bins '.RouteBins::words($route).' are yours. Scan every package in them.',
            default => "Bin {$route->bin} is yours. Scan every package in it.",
        }] + self::state($driverId)];
    }

    /**
     * The route's bins the driver has scanned this morning.
     *
     * @param  list<string>  $bins  the route's bins
     * @return list<string>
     */
    private static function scannedBins(?object $session, array $bins): array
    {
        return array_values(array_intersect($bins, explode(',', (string) ($session->bin ?? ''))));
    }

    /** A manager accepts the license by hand, with the reason. */
    public static function acceptLicense(int $sessionId, object $staff, string $note): void
    {
        DB::table('driver_sessions')->where('id', $sessionId)->update(['license_accepted_by' => $staff->id, 'license_note' => $note, 'updated_at' => now()]);
    }

    /** A manager lets the route leave with a package not scanned, with the reason. */
    public static function acceptLoad(int $sessionId, object $staff, string $note): void
    {
        DB::table('driver_sessions')->where('id', $sessionId)->update(['load_accepted_by' => $staff->id, 'load_note' => $note, 'updated_at' => now()]);
    }

    /** The route started. */
    public static function started(int|string $driverId): void
    {
        self::stamp(self::open($driverId), ['started_at' => now()], onlyEmpty: true);
    }

    /** The driver is back at the hub. */
    public static function returned(int|string $driverId): void
    {
        self::stamp(self::open($driverId), ['returned_at' => now()], onlyEmpty: true);
    }

    /**
     * Hub staff checked the driver out. The time is written down whether or not everything
     * matched; a difference stays open for a manager.
     */
    public static function checkedOut(int|string $driverId, object $staff): void
    {
        if (! self::ready()) {
            return;
        }
        $session = DB::table('driver_sessions')->where('driver_id', $driverId)->where('checked_in_at', '>=', now()->subHours(self::HOURS_OPEN))->orderByDesc('id')->first();
        if ($session !== null) {
            DB::table('driver_sessions')->where('id', $session->id)->update([
                'returned_at' => $session->returned_at ?? now(), 'checked_out_at' => now(), 'checked_out_by' => $staff->id, 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Where a check-in stands, for the attendance page and the app.
     *
     * @return array{key: string, label: string}
     */
    public static function status(object $session): array
    {
        return match (true) {
            $session->checked_out_at !== null => self::inReview($session) ? ['key' => 'pending', 'label' => 'Pending reconciliation'] : ['key' => 'checked_out', 'label' => 'Checked out'],
            $session->returned_at !== null => ['key' => 'returned', 'label' => 'Returned to hub'],
            $session->started_at !== null => ['key' => 'on_route', 'label' => 'On route'],
            $session->bin_scanned_at !== null => ['key' => 'loading', 'label' => 'Scanning packages'],
            self::licensed($session) => ['key' => 'verified', 'label' => 'License verified'],
            default => ['key' => 'checked_in', 'label' => 'Checked in'],
        };
    }

    public static function licensed(object $session): bool
    {
        return $session->license_verified_at !== null || $session->license_accepted_by !== null;
    }

    /** The license check in words. */
    public static function licenseLine(object $session): string
    {
        $expires = $session->license_expires_on ? Carbon::parse($session->license_expires_on)->format('m/d/Y') : null;

        return match (true) {
            $session->license_accepted_by !== null => 'Accepted by a manager.',
            $session->license_result === 'verified' => "Verified. Expires $expires.",
            $session->license_result === 'expired' => "This license expired on $expires. See hub staff.",
            $session->license_result === 'name_mismatch' => 'The license is in another name than your account. See hub staff.',
            $session->license_result === 'unreadable' => "That is not the barcode on the back of a driver's license. Scan the wide barcode on the back of the card.",
            default => 'Not scanned yet.',
        };
    }

    /**
     * What the route's bin holds and what else the route asks of the driver.
     *
     * @return array<string, mixed>
     */
    private static function binContents(object $route, int|string $driverId): array
    {
        $orders = DB::table('route_offer_orders')->join('orders', 'orders.id', '=', 'route_offer_orders.order_id')->where('route_offer_orders.route_offer_id', $route->id)
            ->get(['orders.id', 'orders.delivery_time_id', 'orders.count_bags', 'orders.copay', 'orders.statuse_copay', 'route_offer_orders.leg']);
        $loaded = $orders->where('leg', RouteOffers::FROM_HUB);
        $hub = RouteOffers::hub($route);

        return [
            'bin' => implode(', ', RouteBins::codes($route)),
            'route' => $route->code,
            'area' => $route->zone_name,
            'next_day' => $loaded->where('delivery_time_id', 1)->count(),
            'same_day' => $loaded->where('delivery_time_id', 2)->count(),
            'asap' => $loaded->filter(fn (object $order): bool => (int) $order->delivery_time_id >= 3)->count(),
            'packages' => (int) $loaded->sum(fn (object $order): int => max(1, (int) $order->count_bags)),
            'pharmacy_pickups' => DB::table('routes_priority')->where('driver_id', $driverId)->where('type', 'pharmacy')->distinct()->count('type_id'),
            // Co-pays still to collect on this route.
            'copays_expected' => round((float) $orders->where('statuse_copay', 2)->sum('copay'), 2),
            'final_stop' => $hub->name ?? null,
        ];
    }

    /** The route has packages waiting at the hub, or a bin to load from. */
    private static function loadsAtHub(?object $route, array $load): bool
    {
        return $route !== null && ! empty($route->hub_office_id) && ($load['expected_bags'] > 0 || ! empty($route->bin));
    }

    private static function required(?object $route, array $load): bool
    {
        return (bool) config('dispatch.hub_check_in') && self::ready() && self::loadsAtHub($route, $load);
    }

    /** The hub's count for this driver did not match and waits for a manager. */
    private static function inReview(object $session): bool
    {
        return (bool) rescue(fn () => DB::table('driver_settlements')->where('driver_id', $session->driver_id)->where('status', 'review')
            ->where('created_at', '>=', $session->checked_in_at)->exists(), false, false);
    }

    private static function stamp(?object $session, array $values, bool $onlyEmpty): void
    {
        if ($session === null) {
            return;
        }
        $values = array_filter($values, fn (string $column): bool => ! $onlyEmpty || $session->{$column} === null, ARRAY_FILTER_USE_KEY);
        if ($values !== []) {
            DB::table('driver_sessions')->where('id', $session->id)->update($values + ['updated_at' => now()]);
        }
    }

    private static function tellManagement(object $driver, string $title, string $text): void
    {
        try {
            $managers = User::query()->whereIn('role', ['superadmin', 'admin', 'dispadmin'])->where('isactive', 1)->where('isblocked', 0)->pluck('id')->map(fn ($id): string => (string) $id)->all();
            if ($managers !== []) {
                Notifications::send_push_web($managers, $title, $text, '/hub/attendance', 'license');
            }
        } catch (Throwable $problem) {
            report($problem);
        }
    }
}
