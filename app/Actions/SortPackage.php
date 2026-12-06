<?php

namespace App\Actions;

use App\Models\PackageTransition;
use App\Support\HubSetup;
use App\Support\OrderStatus;
use App\Support\RouteBins;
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
     * @param  int|null  $atHub  the hub the person is sorting at, when they chose one: a package of another hub's route is not sorted here
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function handle(string $code, ?string $bin = null, ?int $atHub = null): array
    {
        $parts = explode('_', trim($code));
        $orderId = (int) $parts[0];
        $bag = max(1, (int) ($parts[1] ?? 1));
        $place = $orderId < 1 ? null : DB::table('route_offer_orders')->join('route_offers', 'route_offers.id', '=', 'route_offer_orders.route_offer_id')
            ->join('orders', 'orders.id', '=', 'route_offer_orders.order_id')
            ->where('route_offer_orders.order_id', $orderId)->where('route_offer_orders.leg', RouteOffers::FROM_HUB)
            ->whereIn('route_offers.status', ['open', 'accepted'])->whereNotNull('route_offers.bin')->orderByDesc('route_offers.id')
            ->first(['route_offer_orders.id', 'route_offers.id as route_id', 'route_offers.name', 'route_offers.code', 'route_offers.bin', 'route_offers.hub_office_id', 'orders.count_bags', 'orders.statuse_id', 'orders.fridge']);
        if ($place === null) {
            // A package with no route has a place of its own while dispatch finds out what it is.
            $aside = $orderId < 1 ? null : HubSetup::storage(null, 'exception');

            return [404, ['storage' => $aside, 'message' => $orderId < 1 ? 'That is not a package code.'
                : "Order #$orderId is not in a route that loads at the hub yet. ".($aside ? "Put it on $aside and tell dispatch." : 'Put it in a route on Route Offers first.')]];
        }
        if ($atHub !== null && (int) $place->hub_office_id !== $atHub) {
            // Two hubs can each have a bin A01: the bin's code alone would not catch this.
            $hub = DB::table('offices')->where('id', $place->hub_office_id)->value('name') ?: 'another hub';

            return [409, ['order_id' => $orderId, 'message' => "Order #$orderId is in route ".($place->name ?: $place->code)." at $hub, not at this hub. It is not sorted here."]];
        }
        if ((int) $place->statuse_id !== OrderStatus::HUB) {
            return [409, ['order_id' => $orderId, 'message' => "Order #$orderId has not been received at the hub, so it cannot be sorted. Receive it first."]];
        }
        $fridge = (int) $place->fridge === 1;
        // The route's bins: one as a rule. A package goes to the last one added, the ones before it being full, and is accepted in any of them.
        $bins = RouteBins::codes((object) ['id' => $place->route_id, 'bin' => $place->bin]);
        $goesTo = end($bins);
        $answer = ['order_id' => $orderId, 'bag' => $bag, 'bags' => max(1, (int) $place->count_bags), 'route' => $place->name ?: $place->code, 'code' => $place->code, 'route_id' => (int) $place->route_id,
            'bin' => $goesTo, 'bins' => $bins,
            // Where the bin stands, and for a refrigerated package where it waits until the driver loads.
            'shelf' => HubSetup::shelf((int) $place->hub_office_id, $goesTo), 'fridge' => $fridge,
            'storage' => $fridge ? HubSetup::storage((int) $place->hub_office_id, 'fridge') : null, 'sorted' => false, 'duplicate' => false];
        $scans = fn () => PackageTransition::query()->where('order_id', $orderId)->where('target', 'bin')->whereIn('location', $bins);
        if ($bin !== null && trim($bin) !== '') {
            $scanned = preg_replace('/^BIN[-_ ]?/', '', strtoupper(trim($bin)));
            if (! in_array($scanned, $bins, true)) {
                $right = count($bins) === 1 ? "bin $goesTo" : 'bin '.collect($bins)->join(', ', ' or ');

                return [422, $answer + ['message' => "Wrong bin. Order #$orderId belongs in $right (route {$answer['route']}), not in $scanned."]];
            }
            $before = $scans()->where('bag', $bag)->value('location');
            if ($before !== null) {
                $answer['duplicate'] = true;
                $scanned = $before;
            } else {
                PackageTransition::query()->insert(['order_id' => $orderId, 'office_id' => $place->hub_office_id, 'bag' => $bag, 'target' => 'bin', 'location' => $scanned, 'created' => now()]);
            }
            $answer['sorted'] = true;
            // The bin it is in, which may be an earlier one that still had room.
            $answer['bin'] = $scanned;
            $answer['shelf'] = HubSetup::shelf((int) $place->hub_office_id, $scanned);
        }
        $answer['sorted_bags'] = (int) $scans()->distinct()->count('bag');
        DB::table('route_offer_orders')->where('id', $place->id)->update(['sorted_bags' => $answer['sorted_bags']]);

        $where = "bin {$answer['bin']}".($answer['shelf'] ? ", {$answer['shelf']}" : '');
        $cold = $fridge ? ' Refrigerated'.($answer['storage'] ? ": the bag waits in {$answer['storage']}" : '').'.' : '';

        return [200, $answer + ['message' => match (true) {
            $answer['duplicate'] => "Order #$orderId, bag $bag, was already in $where. It counts once.",
            $answer['sorted'] => "Order #$orderId, bag $bag, is in $where.$cold",
            default => "Put order #$orderId in $where (route {$answer['route']}), then scan the bin.$cold",
        }]];
    }
}
