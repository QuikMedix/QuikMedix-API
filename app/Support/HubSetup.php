<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a hub is set up: its shelves and storage places, its bins, and the operating settings a
 * manager changes from Hub Settings. Everything here answers "nothing set up" until the
 * migration has run, and the hub then works as it did: bins named A01, A02 and so on, with no
 * shelf, and the settings of the configuration files.
 */
final class HubSetup
{
    /** The settings a manager can change, with the configuration key each one stands for. */
    public const array SETTINGS = [
        'hub_check_in' => ['label' => 'A route that loads at the hub starts only after the hub steps', 'type' => 'bool'],
        'hub_radius_feet' => ['label' => 'A driver checks in within this many feet of the hub', 'type' => 'int', 'min' => 50, 'max' => 30000000],
        'arrive_radius_feet' => ['label' => 'Arrived is accepted within this many feet of a stop', 'type' => 'int', 'min' => 30, 'max' => 30000000],
        'license_warning_days' => ['label' => "Managers are told when a driver's license expires within this many days", 'type' => 'int', 'min' => 0, 'max' => 365],
    ];

    public const array KINDS = ['regular' => 'Route bins', 'fridge' => 'Refrigerated storage', 'exception' => 'Exceptions'];

    private const string CACHE = 'hub.settings';

    /** The tables exist. Looked up once a request. */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasTable('hub_bins') && Schema::hasTable('hub_settings'), false, false));
        }

        return (bool) app($key);
    }

    /**
     * What a manager saved, by setting. Kept in the cache so that a request reads no table for it.
     *
     * @return array<string, string>
     */
    public static function saved(): array
    {
        // Nothing here may stop a request: with no table, or no cache to keep it in, nothing was saved.
        return (array) rescue(fn () => Cache::rememberForever(self::CACHE, fn (): array => (array) rescue(
            fn () => DB::table('hub_settings')->whereIn('key', array_keys(self::SETTINGS))->pluck('value', 'key')->all(), [], false)), [], false);
    }

    /** Puts what a manager saved over the configuration files, for this request. */
    public static function apply(): void
    {
        foreach (self::saved() as $key => $value) {
            if (isset(self::SETTINGS[$key])) {
                config(["dispatch.$key" => self::SETTINGS[$key]['type'] === 'bool' ? $value === '1' : (int) $value]);
            }
        }
    }

    /**
     * @param  array<string, bool|int>  $values
     */
    public static function save(array $values, int $by): void
    {
        foreach ($values as $key => $value) {
            DB::table('hub_settings')->updateOrInsert(['key' => $key], ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'updated_by' => $by, 'updated_at' => now(), 'created_at' => now()]);
        }
        rescue(fn () => Cache::forget(self::CACHE), null, false);
        self::apply();
    }

    /**
     * The bins a manager set up for a hub that are in use, in order. Empty when none are set up.
     *
     * @return list<string>
     */
    public static function bins(int $hubId): array
    {
        return self::ready() ? DB::table('hub_bins')->where('hub_office_id', $hubId)->where('active', 1)->orderBy('code')->pluck('code')->all() : [];
    }

    /** The shelf a bin stands on, if the bin was given one. */
    public static function shelf(?int $hubId, ?string $bin): ?string
    {
        if (! self::ready() || $hubId === null || $bin === null) {
            return null;
        }

        return DB::table('hub_bins')->join('hub_shelves', 'hub_shelves.id', '=', 'hub_bins.shelf_id')
            ->where('hub_bins.hub_office_id', $hubId)->where('hub_bins.code', $bin)->value('hub_shelves.name');
    }

    /** Where refrigerated packages ("fridge") or packages with a problem ("exception") are put at a hub, if a place was set up. */
    public static function storage(?int $hubId, string $kind): ?string
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table('hub_shelves')->where('kind', $kind)->when($hubId !== null, fn ($query) => $query->orderByRaw('hub_office_id = ? desc', [$hubId]))->orderBy('id')->value('name');
    }
}
