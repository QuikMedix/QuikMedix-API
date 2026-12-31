<?php

namespace App\Support;

use App\Models\DispatchZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Same Day network without hubs: what the system's own offers pay, which drivers they are
 * shown to, and the settings a Super Admin keeps for both (Service Areas page).
 *
 * An offer starts at one pharmacy. A driver sees it when their last known position is within
 * the offer's radius of that pharmacy; the radius grows while the offer waits, up to a limit,
 * so the nearest drivers get it first and drivers farther away only when nobody took it.
 */
final class SameDayOffers
{
    /**
     * What a setting is when nothing was saved. Money in dollars, distances in miles.
     *
     * @var array<string, float|int>
     */
    public const array DEFAULTS = [
        'pay_base' => 5.00,            // for taking the route
        'pay_per_mile' => 1.00,        // for each mile from the pharmacy through the stops
        'pay_extra_stop' => 3.00,      // for each stop after the first
        'pay_minimum' => 7.00,         // an offer never pays less
        'radius_miles' => 10,          // who sees a new offer
        'radius_step_miles' => 5,      // added each time the offer has waited radius_step_minutes
        'radius_step_minutes' => 5,
        'radius_max_miles' => 50,      // nobody farther than this ever sees it
        'max_stops' => 6,              // orders of one pharmacy that wait join its open offer up to this many
    ];

    private const string SWITCH = 'same_day_offers';

    private const string MEMO = 'same-day-offers.saved';

    /** Whether the route_offers columns of the system's own offers are there. */
    public static function ready(): bool
    {
        if (! app()->bound('same-day-offers.ready')) {
            app()->instance('same-day-offers.ready', ServiceMap::ready() && (bool) rescue(fn () => Schema::hasColumn('route_offers', 'same_day') && Schema::hasTable('service_settings'), false, false));
        }

        return app('same-day-offers.ready');
    }

    /** Whether the system offers Same Day orders itself. A saved choice wins over the server's setting. */
    public static function on(): bool
    {
        if (! self::ready()) {
            return false;
        }
        $saved = self::saved()[self::SWITCH] ?? null;

        return $saved === null ? (bool) config('service.same_day_offers', false) : $saved === '1';
    }

    /**
     * The settings in use: what was saved, and the default for the rest.
     *
     * @return array<string, float|int>
     */
    public static function settings(): array
    {
        $saved = self::ready() ? self::saved() : [];
        $settings = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = isset($saved[$key]) && is_numeric($saved[$key]) ? $saved[$key] + 0 : $default;
            $settings[$key] = is_int($default) ? (int) $value : (float) $value;
        }

        return $settings;
    }

    /**
     * Saves the switch and the settings the form sent. All or nothing.
     *
     * @param  array<string, mixed>  $input  the settings by name, and "on" for the switch
     * @return string|null what is wrong with the first setting that cannot be saved, or null when all were
     */
    public static function save(array $input, ?int $by): ?string
    {
        $labels = ['pay_base' => 'The base pay', 'pay_per_mile' => 'The pay for a mile', 'pay_extra_stop' => 'The pay for another stop', 'pay_minimum' => 'The least an offer pays',
            'radius_miles' => 'The first radius', 'radius_step_miles' => 'The miles the radius grows by', 'radius_step_minutes' => 'The minutes between two widenings',
            'radius_max_miles' => 'The widest radius', 'max_stops' => 'The most stops of an offer'];
        $values = self::settings();
        foreach (self::DEFAULTS as $key => $default) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $value = is_string($input[$key]) ? trim($input[$key]) : $input[$key];
            if (! is_numeric($value) || $value < 0 || $value > 1000 || (is_int($default) && (float) $value !== floor((float) $value))) {
                return $labels[$key].' is '.(is_int($default) ? 'a whole number' : 'an amount').' from 0 to 1000.';
            }
            $values[$key] = is_int($default) ? (int) $value : round((float) $value, 2);
        }
        if ($values['radius_miles'] < 1 || $values['radius_step_minutes'] < 1 || $values['max_stops'] < 1) {
            return 'The first radius, the minutes between two widenings and the most stops are at least 1.';
        }
        if ($values['radius_max_miles'] < $values['radius_miles']) {
            return 'The widest radius cannot be smaller than the first radius.';
        }
        $values[self::SWITCH] = empty($input['on']) ? '0' : '1';
        DB::transaction(function () use ($values, $by): void {
            foreach ($values as $key => $value) {
                DB::table('service_settings')->updateOrInsert(['key' => $key], ['value' => (string) $value, 'updated_by' => $by, 'updated_at' => now()]);
            }
        });
        app()->forgetInstance(self::MEMO);

        return null;
    }

    /**
     * What an offer pays its driver: the base, the miles and the stops after the first, and never
     * less than the minimum. Miles that could not be measured count as none.
     */
    public static function pay(?float $miles, int $stops): float
    {
        $settings = self::settings();
        $pay = $settings['pay_base'] + $settings['pay_per_mile'] * max(0.0, (float) $miles) + $settings['pay_extra_stop'] * max(0, $stops - 1);

        return round(max($pay, $settings['pay_minimum']), 2);
    }

    /** How far from its pharmacy an offer is shown once it has waited this many minutes. */
    public static function radius(int|float $minutesWaited): float
    {
        $settings = self::settings();
        $steps = (int) floor(max(0, $minutesWaited) / max(1, $settings['radius_step_minutes']));

        return (float) min($settings['radius_max_miles'], $settings['radius_miles'] + $steps * $settings['radius_step_miles']);
    }

    /**
     * Whether a driver at this position is shown the offer. An offer dispatch made is shown to
     * everyone, as before. One of the system's own needs the driver's position: without it the
     * driver cannot be matched and is not shown the offer.
     *
     * @param  object  $offer  a route_offers row
     * @param  string|null  $position  the driver's last known "lat,lng"
     */
    public static function visibleTo(object $offer, ?string $position): bool
    {
        if (empty($offer->same_day)) {
            return true;
        }
        if (empty($offer->origin) || empty($position) || GeoPoint::bindings($position) === [0.0, 0.0]) {
            return false;
        }
        $waited = empty($offer->created_at) ? 0 : Carbon::parse($offer->created_at)->diffInMinutes(now(), false);

        return DispatchZones::milesBetween($position, $offer->origin) <= self::radius($waited);
    }

    /** A driver's last known position, as the app reported it. */
    public static function driverPosition(int|string $driverId): ?string
    {
        return DB::table('locations')->where('user_id', $driverId)->orderByDesc('id')->value('location') ?: null;
    }

    /**
     * The drivers to tell about a new offer: on shift, with the app able to be told, and last
     * seen within the radius of the pharmacy.
     *
     * @return list<int>
     */
    public static function driversNear(string $origin, float $radius): array
    {
        $drivers = DB::table('users')->where('role', 'driver')->where('work_now', '1')->where('isactive', 1)->where('isblocked', 0)->whereNotNull('device_token')->pluck('id');
        if ($drivers->isEmpty()) {
            return [];
        }
        $last = DB::table('locations')->whereIn('user_id', $drivers)->groupBy('user_id')->selectRaw('max(id) as id')->pluck('id');
        $near = [];
        foreach (DB::table('locations')->whereIn('id', $last)->get(['user_id', 'location']) as $seen) {
            if (GeoPoint::bindings($seen->location) !== [0.0, 0.0] && DispatchZones::milesBetween($seen->location, $origin) <= $radius) {
                $near[] = (int) $seen->user_id;
            }
        }
        sort($near);

        return $near;
    }

    /**
     * The zone an offer is made in when the delivery address lies in no county zone: one zone
     * for the rest of the state, made the first time it is needed. It has no outline, so no
     * address is ever placed in it by the map; its code is the route prefix, such as OHSD.
     */
    public static function stateZone(string $state): ?DispatchZone
    {
        $state = strtoupper($state);
        if (! isset(ServiceMap::STATES[$state])) {
            return null;
        }

        return DispatchZone::query()->firstOrCreate(['code' => $state.'SD'], [
            'name' => ServiceMap::STATES[$state], 'state' => $state, 'county' => null, 'active' => true, 'pay_per_stop' => 0,
            'min_lat' => 0, 'max_lat' => 0, 'min_lng' => 0, 'max_lng' => 0, 'size' => 0, 'boundary' => '[]',
        ]);
    }

    /** @return array<string, string> what was saved, by key; read once for a request */
    private static function saved(): array
    {
        if (! app()->bound(self::MEMO)) {
            app()->instance(self::MEMO, rescue(fn (): array => DB::table('service_settings')->pluck('value', 'key')->map(fn ($value): string => (string) $value)->all(), [], false));
        }

        return app(self::MEMO);
    }
}
