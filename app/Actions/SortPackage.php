<?php

namespace App\Actions;

use App\Models\PackageTransition;
use App\Support\RouteOffers;
use Illuminate\Support\Facades\DB;

/**
 * Sorting at the hub: staff scan a package and are told which route's bin it belongs in, then
 * scan the bin to confirm it went there. A package scanned into the wrong bin is refused.
 */
class SortPackage
{
    /**
     * @param  string  $code  the package's code, "order_bag"
     * @param  string|null  $bin  the bin's code, "BIN-A01" or "A01"; without it the answer only says where the package goes
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function handle(string $code, ?string $bin = null): array
    {
        $parts = explode('_', trim($code));
        $orderId = (int) $parts[0];
        $bag = max(1, (int) ($parts[1] ?? 1));
        $place = $orderId < 1 ? null : DB::table('route_offer_orders')->join('route_offers', 'route_offers.id', '=', 'route_offer_orders.route_offer_id')
            ->join('orders', 'orders.id', '=', 'route_offer_orders.order_id')
            ->where('route_offer_orders.order_id', $orderId)->where('route_offer_orders.leg', RouteOffers::FROM_HUB)
            ->whereIn('route_offers.status', ['open', 'accepted'])->whereNotNull('route_offers.bin')->orderByDesc('route_offers.id')
            ->first(['route_offer_orders.id', 'route_offers.name', 'route_offers.code', 'route_offers.bin', 'route_offers.hub_office_id', 'orders.count_bags']);
        if ($place === null) {
            return [404, ['message' => $orderId < 1 ? 'That is not a package code.' : "Order #$orderId is not in a route that loads at the hub yet. Put it in a route on Route Offers first."]];
        }
        $answer = ['order_id' => $orderId, 'bag' => $bag, 'bags' => max(1, (int) $place->count_bags), 'route' => $place->name ?: $place->code, 'code' => $place->code, 'bin' => $place->bin, 'sorted' => false];
        $scans = fn () => PackageTransition::query()->where('order_id', $orderId)->where('target', 'bin')->where('location', $place->bin);
        if ($bin !== null && trim($bin) !== '') {
            $scanned = preg_replace('/^BIN[-_ ]?/', '', strtoupper(trim($bin)));
            if ($scanned !== $place->bin) {
                return [422, $answer + ['message' => "Wrong bin. Order #$orderId belongs in bin {$place->bin} (route {$answer['route']}), not in $scanned."]];
            }
            if (! $scans()->where('bag', $bag)->exists()) {
                PackageTransition::query()->insert(['order_id' => $orderId, 'office_id' => $place->hub_office_id, 'bag' => $bag, 'target' => 'bin', 'location' => $place->bin, 'created' => now()]);
            }
            $answer['sorted'] = true;
        }
        $answer['sorted_bags'] = (int) $scans()->distinct()->count('bag');
        DB::table('route_offer_orders')->where('id', $place->id)->update(['sorted_bags' => $answer['sorted_bags']]);

        return [200, $answer + ['message' => $answer['sorted'] ? "Order #$orderId, bag $bag, is in bin {$place->bin}." : "Put order #$orderId in bin {$place->bin} (route {$answer['route']}), then scan the bin."]];
    }
}
