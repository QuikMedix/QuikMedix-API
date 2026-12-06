<?php

namespace App\Support;

use App\Actions\PublishRouteOffer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The bins of one route. A route that loads at the hub gets one bin when it is made
 * (route_offers.bin). When that bin is full, hub staff give the route another: those are the
 * rows of route_offer_bins. Everything that asks "which bins" asks here, so a route with one
 * bin and a route with three are handled alike.
 */
final class RouteBins
{
    /** A route can be given more bins. Looked up once a request. */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasTable('route_offer_bins'), false, false));
        }

        return (bool) app($key);
    }

    /**
     * Every bin of the route, the first one first, then in the order they were added. Each has
     * its code, the row it is kept in (null for the first), and when it came back or went missing.
     *
     * @return Collection<int, object>
     */
    public static function of(?object $route): Collection
    {
        if ($route === null || empty($route->bin)) {
            return collect();
        }
        $bins = collect([(object) ['code' => (string) $route->bin, 'id' => null, 'returned_at' => $route->bin_returned_at ?? null, 'missing_at' => $route->bin_missing_at ?? null]]);
        if (! self::ready()) {
            return $bins;
        }

        return $bins->concat(DB::table('route_offer_bins')->where('route_offer_id', $route->id)->orderBy('id')
            ->get(['id', 'bin as code', 'returned_at', 'missing_at']))->values();
    }

    /**
     * @return list<string>
     */
    public static function codes(?object $route): array
    {
        return self::of($route)->pluck('code')->all();
    }

    /** The bin the next package goes to: the one added last, since the ones before it are full. */
    public static function current(?object $route): ?string
    {
        return self::of($route)->last()->code ?? null;
    }

    /** "A01", "A01 and A03", "A01, A03 and A05". */
    public static function words(?object $route, string $last = 'and'): string
    {
        return collect(self::codes($route))->join(', ', " $last ");
    }

    /**
     * The route's bin is full: the route is given the hub's next free bin as well.
     *
     * @return string|null the new bin, or null when the route has no bin to add to
     */
    public static function add(object $route, ?object $staff): ?string
    {
        if (! self::ready() || empty($route->bin) || empty($route->hub_office_id)) {
            return null;
        }

        return DB::transaction(function () use ($route, $staff): string {
            $bin = PublishRouteOffer::freeBin((int) $route->hub_office_id);
            DB::table('route_offer_bins')->insert(['route_offer_id' => $route->id, 'hub_office_id' => $route->hub_office_id, 'bin' => $bin, 'added_by' => $staff->id ?? null, 'created_at' => now(), 'updated_at' => now()]);

            return $bin;
        });
    }

    /** A bin added by mistake is taken off the route again, as long as nothing was scanned into it. */
    public static function remove(object $route, int $rowId): bool
    {
        $row = self::ready() ? DB::table('route_offer_bins')->where('id', $rowId)->where('route_offer_id', $route->id)->first() : null;
        if ($row === null || DB::table('packages_transitions')->where('target', 'bin')->where('location', $row->bin)
            ->whereIn('order_id', DB::table('route_offer_orders')->where('route_offer_id', $route->id)->select('order_id'))->exists()) {
            return false;
        }

        return DB::table('route_offer_bins')->where('id', $rowId)->delete() === 1;
    }

    /** One of the route's bins is in hand at the hub again. Answers false when it already was, or is not the route's. */
    public static function back(object $route, string $code, object $staff): bool
    {
        if (! HubSetup::tracksBins()) {
            return false;
        }
        if (strtoupper($code) === strtoupper((string) $route->bin)) {
            return DB::table('route_offers')->where('id', $route->id)->whereNull('bin_returned_at')->update(['bin_returned_at' => now(), 'bin_returned_by' => $staff->id]) === 1;
        }

        return self::ready() && DB::table('route_offer_bins')->where('route_offer_id', $route->id)->where('bin', strtoupper($code))->whereNull('returned_at')
            ->update(['returned_at' => now(), 'returned_by' => $staff->id, 'updated_at' => now()]) === 1;
    }

    /** The route was closed without this bin. */
    public static function missing(object $route, string $code): void
    {
        if (strtoupper($code) === strtoupper((string) $route->bin)) {
            DB::table('route_offers')->where('id', $route->id)->update(['bin_missing_at' => now()]);
        } elseif (self::ready()) {
            DB::table('route_offer_bins')->where('route_offer_id', $route->id)->where('bin', strtoupper($code))->update(['missing_at' => now(), 'updated_at' => now()]);
        }
    }
}
