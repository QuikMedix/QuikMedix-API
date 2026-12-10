<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Which of the five boroughs of New York City an address is in, by the boroughs' outlines.
 *
 * The outlines are the ones the application ships for its dispatch zones
 * (database/data/ny_nj_dispatch_zones.geojson, U.S. Census Bureau county boundaries): each
 * borough is a county. They are read from the file, not from the dispatch zones in the
 * database, so that renaming, redrawing or switching off a dispatch zone does not move a price.
 */
final class NycBoroughs
{
    /** County FIPS codes of the boroughs. */
    public const array BOROUGHS = ['36047' => 'Brooklyn', '36081' => 'Queens', '36061' => 'Manhattan', '36005' => 'the Bronx', '36085' => 'Staten Island'];

    private const string FILE = 'data/ny_nj_dispatch_zones.geojson';

    /**
     * The borough that holds a stored "lat,lng", or null when the place is outside all five or is no place at all.
     */
    public static function of(?string $location): ?string
    {
        [$lat, $lng] = GeoPoint::bindings($location);
        if ($lat === 0.0 && $lng === 0.0) {
            return null;
        }
        foreach (self::outlines() as $borough => $polygons) {
            if (DispatchZones::holds($polygons, $lat, $lng)) {
                return $borough;
            }
        }

        return null;
    }

    /**
     * The outline of each borough as polygons of rings of [longitude, latitude].
     *
     * @return array<string, list<list<list<array{0: float, 1: float}>>>>
     */
    public static function outlines(): array
    {
        return Cache::rememberForever('nyc.boroughs.2024', function (): array {
            $file = json_decode((string) file_get_contents(database_path(self::FILE)), true);
            $outlines = [];
            foreach ($file['features'] ?? [] as $feature) {
                $borough = self::BOROUGHS[$feature['properties']['county_fips'] ?? ''] ?? null;
                if ($borough !== null) {
                    $outlines[$borough] = $feature['geometry']['type'] === 'Polygon' ? [$feature['geometry']['coordinates']] : $feature['geometry']['coordinates'];
                }
            }
            if (count($outlines) !== count(self::BOROUGHS)) {
                throw new \RuntimeException('The outlines of the five boroughs are not all in '.self::FILE.'.');
            }

            return $outlines;
        });
    }
}
