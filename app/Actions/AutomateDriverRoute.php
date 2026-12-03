<?php

namespace App\Actions;

use App\Models\RouteStop;
use App\Support\DispatchZones;
use App\Support\PatientAddress;
use App\Support\RouteOffers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Automate route on a driver's route page: puts the driver's stops in order, each time the
 * nearest stop not yet visited, starting from the driver's last shared location.
 *
 * Distances come by road from openrouteservice. When that service fails, refuses or answers
 * with anything but a full table, straight-line distances are used instead, so the button
 * always gives a route. Three things hold whatever the distances say:
 *  - a delivery never comes before the pharmacy stop on this route that holds its order;
 *  - the hub of the route the driver took from the offers stays the last stop;
 *  - stops with no position on the map keep their order, after the placed stops.
 */
class AutomateDriverRoute
{
    public const string BUILT = 'Successfully the route is automatically built.';

    public const string BUILT_STRAIGHT = 'The route is automatically built from straight-line distances: the road distance service did not answer.';

    public const string NO_LOCATION = 'The driver does not have a valid current location.';

    public const string NO_STOPS = 'This driver has no stops to put in order.';

    public const string NOTHING_PLACED = 'None of the stops has a position on the map, so the route was left as it is.';

    private const string MATRIX_URL = 'https://api.openrouteservice.org/v2/matrix/';

    private const string BICYCLE = '2';

    private const float METERS_PER_MILE = 1609.344;

    /** Roads are longer than the straight line; the same factor the route offers use. */
    private const float ROAD_FACTOR = 1.3;

    public function __construct(private readonly RecalculateDriverEta $arrivalTimes) {}

    /**
     * @param  bool  $keepFirstStop  "First point" on the page: the stop that is first now stays first
     * @return array{ok: bool, message: string}
     */
    public function handle(int|string $driverId, bool $keepFirstStop = false): array
    {
        $driver = DB::table('users')->where('id', $driverId)->first();
        if ($driver === null) {
            return ['ok' => false, 'message' => 'Driver not found.'];
        }
        $from = self::point(DB::table('locations')->where('user_id', $driverId)->orderByDesc('id')->value('location'));
        if ($from === null) {
            return ['ok' => false, 'message' => self::NO_LOCATION];
        }
        $stops = $this->stops($driverId);
        if ($stops === []) {
            return ['ok' => false, 'message' => self::NO_STOPS];
        }

        $hubId = rescue(fn () => RouteOffers::current($driverId)?->hub_office_id, null, false);
        $isHub = fn (array $stop): bool => $hubId !== null && $stop['type'] === 'office' && (int) $stop['type_id'] === (int) $hubId;
        $hub = array_values(array_filter($stops, $isHub));
        $placed = array_values(array_filter($stops, fn (array $stop): bool => ! $isHub($stop) && $stop['point'] !== null));
        $unplaced = array_values(array_filter($stops, fn (array $stop): bool => ! $isHub($stop) && $stop['point'] === null));
        if ($placed === []) {
            return ['ok' => false, 'message' => self::NOTHING_PLACED];
        }

        [$distances, $byRoad] = $this->distances([$from, ...array_column($placed, 'point')], $driver->transport == self::BICYCLE ? 'cycling-regular' : 'driving-car');
        $route = [...$this->nearestFirst($placed, $distances, $keepFirstStop), ...$unplaced, ...$hub];
        DB::transaction(function () use ($route): void {
            foreach ($route as $position => $stop) {
                RouteStop::query()->whereIn('id', $stop['rows'])->update(['priority' => $position]);
            }
        });
        $this->arrivalTimes->attempt($driverId, true);

        return ['ok' => true, 'message' => $byRoad ? self::BUILT : self::BUILT_STRAIGHT];
    }

    /**
     * The driver's stops in the order they have now. Orders sharing a pharmacy or a patient are
     * one stop; every visit to an office is its own stop.
     *
     * @return list<array{type: string, type_id: int|string, rows: list<int>, orders: list<int>, point: array{0: float, 1: float}|null}>
     */
    private function stops(int|string $driverId): array
    {
        $stops = [];
        foreach (RouteStop::query()->where('driver_id', $driverId)->orderBy('priority')->orderBy('id')->get(['id', 'order_id', 'type', 'type_id', 'priority']) as $row) {
            $key = $row->type === 'office' ? "office:{$row->type_id}:{$row->priority}" : "{$row->type}:{$row->type_id}";
            $stops[$key] ??= ['type' => (string) $row->type, 'type_id' => $row->type_id, 'rows' => [], 'orders' => [], 'point' => self::point($this->location((string) $row->type, $row->type_id))];
            $stops[$key]['rows'][] = (int) $row->id;
            $stops[$key]['orders'][] = (int) $row->order_id;
        }

        return array_values($stops);
    }

    /**
     * Where a stop is: a patient's primary address, or the pharmacy's or office's own location.
     */
    private function location(string $type, int|string|null $id): ?string
    {
        if ($type === 'patient') {
            $patient = DB::table('users')->where('id', $id)->first();

            return $patient ? PatientAddress::primaryLocation($patient) : null;
        }
        $tables = ['pharmacy' => 'pharmacys', 'office' => 'offices'];

        return isset($tables[$type]) ? DB::table($tables[$type])->where('id', $id)->value('location') : null;
    }

    /**
     * A stored "lat,lng" as two numbers, or null when it is not a position.
     *
     * @return array{0: float, 1: float}|null
     */
    private static function point(mixed $location): ?array
    {
        $parts = array_map(trim(...), explode(',', (string) $location));
        if (count($parts) !== 2 || ! is_numeric($parts[0]) || ! is_numeric($parts[1]) || abs((float) $parts[0]) > 90 || abs((float) $parts[1]) > 180) {
            return null;
        }

        return [(float) $parts[0], (float) $parts[1]];
    }

    /**
     * The distance from every point to every other, in metres: by road when openrouteservice
     * gives a full table, otherwise in a straight line. A pair the service cannot route gets its
     * straight-line distance.
     *
     * @param  list<array{0: float, 1: float}>  $points  the driver first, then the stops
     * @return array{0: list<list<float>>, 1: bool} the table, and whether it came by road
     */
    private function distances(array $points, string $profile): array
    {
        $straight = [];
        foreach ($points as $a => $from) {
            foreach ($points as $b => $to) {
                $straight[$a][$b] = $a === $b ? 0.0 : DispatchZones::milesBetween(implode(',', $from), implode(',', $to)) * self::METERS_PER_MILE * self::ROAD_FACTOR;
            }
        }
        $key = (string) config('services.openrouteservice.key');
        if ($key === '') {
            return [$straight, false];
        }
        try {
            $response = Http::timeout(30)->withHeaders(['Authorization' => $key])->post(self::MATRIX_URL.$profile, [
                // The service takes longitude first.
                'locations' => array_map(fn (array $point): array => [$point[1], $point[0]], $points),
                'metrics' => ['distance'],
            ]);
            $road = $response->json('distances');
        } catch (Throwable $problem) {
            report($problem);

            return [$straight, false];
        }
        $count = count($points);
        $full = is_array($road) && count($road) === $count && array_all($road, fn (mixed $row): bool => is_array($row) && count($row) === $count);
        if (! $full) {
            Log::warning('Automate route: openrouteservice gave no distance table; straight-line distances were used.', ['status' => $response->status(), 'answer' => Str::limit($response->body(), 300)]);

            return [$straight, false];
        }
        foreach ($road as $a => $row) {
            foreach (array_values($row) as $b => $metres) {
                $straight[$a][$b] = is_numeric($metres) ? (float) $metres : $straight[$a][$b];
            }
        }

        return [$straight, true];
    }

    /**
     * Each time the nearest stop not yet visited. A delivery waits until the pharmacy stops
     * that hold its orders have been visited.
     *
     * @param  list<array{type: string, orders: list<int>}>  $stops  in the order they have now; stop n is point n + 1 of the table
     * @param  list<list<float>>  $distances
     * @return list<array>
     */
    private function nearestFirst(array $stops, array $distances, bool $keepFirstStop): array
    {
        $left = array_keys($stops);
        $route = [];
        $at = 0;
        while ($left !== []) {
            $pickupsLeft = array_merge([], ...array_map(fn (int $index): array => $stops[$index]['type'] === 'pharmacy' ? $stops[$index]['orders'] : [], $left));
            $free = array_filter($left, fn (int $index): bool => $stops[$index]['type'] !== 'patient' || array_intersect($stops[$index]['orders'], $pickupsLeft) === []);
            $next = null;
            foreach ($free ?: $left as $index) {
                if ($next === null || $distances[$at][$index + 1] < $distances[$at][$next + 1]) {
                    $next = $index;
                }
            }
            if ($keepFirstStop && $route === []) {
                $next = 0;
            }
            $route[] = $stops[$next];
            $left = array_values(array_diff($left, [$next]));
            $at = $next + 1;
        }

        return $route;
    }
}
