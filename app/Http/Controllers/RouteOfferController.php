<?php

namespace App\Http\Controllers;

use App\Actions\AddToRoute;
use App\Actions\PublishRouteOffer;
use App\Http\Controllers\Concerns\RendersPages;
use App\Models\DispatchZone;
use App\Models\RouteOffer;
use App\Support\DispatchZones;
use App\Support\PatientAddress;
use App\Support\PickupSummary;
use App\Support\RouteOffers;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Route offers for dispatch: the orders waiting for a driver, grouped by zone or all together,
 * publishing a set of them as a named route that drivers can take in the app, and taking an
 * open offer back.
 */
class RouteOfferController extends Controller
{
    use RendersPages;

    /** How many days of taken and withdrawn offers the page lists under the open ones. */
    private const int DAYS_SHOWN = 7;

    public function index(Request $request)
    {
        // Orders made before the zones were loaded, and patients who moved, are put in their zone first.
        DispatchZones::refreshWaitingOrders();

        $counts = $this->own(RouteOffers::waitingOrders())->groupBy('orders.dispatch_zone_id')->selectRaw('orders.dispatch_zone_id as zone_id, count(*) as orders')->pluck('orders', 'zone_id');
        $zones = DispatchZone::query()->whereIn('id', $counts->keys()->filter())->orderBy('name')->get(['id', 'name', 'code', 'state', 'target_stops', 'pay_per_stop'])
            ->sortByDesc(fn (DispatchZone $zone): int => (int) $counts[$zone->id])->values();
        $zone = $zones->firstWhere('id', (int) $request->query('zone'));
        // "all" lists every waiting order, whatever its zone, to put a route together by hand.
        $all = $request->query('zone') === 'all';
        $orders = collect();
        if ($zone !== null || $all || $request->query('zone') === 'none') {
            $orders = $this->own(RouteOffers::waitingOrders())->join('users', 'users.id', '=', 'orders.user_id')->join('pharmacys', 'pharmacys.id', '=', 'orders.pharmacy_id')
                ->leftJoin('delivery_times', 'delivery_times.id', '=', 'orders.delivery_time_id')
                ->leftJoin('dispatch_zones', 'dispatch_zones.id', '=', 'orders.dispatch_zone_id')
                ->when($zone !== null, fn ($query) => $query->where('orders.dispatch_zone_id', $zone->id))
                ->when($zone === null && ! $all, fn ($query) => $query->whereNull('orders.dispatch_zone_id'))
                ->orderBy('dispatch_zones.name')->orderBy('orders.pharmacy_id')->orderBy('orders.id')
                ->get(['orders.id', 'orders.pharmacy_id', 'orders.user_id', 'orders.statuse_id', 'orders.delivery_time_id', 'orders.created', 'orders.delivery_date', 'orders.count_bags', 'orders.fridge', 'orders.ready',
                    'users.name', 'users.last_name', 'users.primary_address', 'users.address', 'users.address2', 'users.address3', 'users.zip', 'users.zip2', 'users.zip3',
                    'users.location', 'users.location2', 'users.location3',
                    'pharmacys.name as pharmacy_name', 'pharmacys.location as pharmacy_location', 'delivery_times.name as delivery_time', 'dispatch_zones.name as zone_name'])
                ->each(function (object $order): void {
                    // The address deliveries go to: the one the patient marked as primary.
                    $suffix = in_array((int) $order->primary_address, [2, 3], true) ? (string) $order->primary_address : '';
                    $order->delivery_address = trim($order->{'address'.$suffix}.' '.$order->{'zip'.$suffix});
                    $order->delivery_location = PatientAddress::primaryLocation($order);
                });
        }
        $offers = DB::table('route_offers')->join('dispatch_zones', 'dispatch_zones.id', '=', 'route_offers.dispatch_zone_id')
            ->leftJoin('users', 'users.id', '=', 'route_offers.driver_id')
            ->where(fn ($query) => $query->where('route_offers.status', RouteOffer::OPEN)->orWhere('route_offers.updated_at', '>=', now()->subDays(self::DAYS_SHOWN)))
            ->orderByRaw("case when route_offers.status = 'open' then 0 else 1 end")->orderByDesc('route_offers.id')
            ->get(['route_offers.*', 'dispatch_zones.name as zone_name', 'users.name as driver_name', 'users.last_name as driver_last_name'])
            ->each(function (object $offer): void {
                $orderIds = DB::table('route_offer_orders')->where('route_offer_id', $offer->id)->pluck('order_id');
                // Orders cancelled or given to a driver since an offer was published are no longer part of it.
                $offer->orders_gone = $offer->status === RouteOffer::OPEN ? $orderIds->count() - RouteOffers::freeOrders($offer->id)->count() : 0;
                // What the route holds by delivery time, as the driver is told: "5 orders: 1 ASAP, 4 Next day".
                $offer->contents = PickupSummary::of($orderIds)['contents'];
                $offer->standing = RouteOffers::status($offer);
            });

        return $this->page($request, view('routes.offers', [
            'zones' => $zones, 'counts' => $counts, 'zone' => $zone, 'noZone' => $request->query('zone') === 'none', 'orders' => $orders, 'offers' => $offers,
            // A route put together by hand is named after any zone in use: the busiest first, then by name.
            'all' => $all, 'nameZones' => ! $all ? collect() : $zones->concat(
                DispatchZone::query()->where('active', 1)->whereNotIn('id', $zones->pluck('id'))->orderBy('name')->orderBy('state')->get(['id', 'name', 'code', 'state', 'target_stops', 'pay_per_stop'])
            ),
            // The routes drivers are running, to add a pickup to one of them.
            'running' => DB::table('route_offers')->where('route_offers.status', RouteOffer::ACCEPTED)->join('users', 'users.id', '=', 'route_offers.driver_id')
                ->whereExists(fn ($stops) => $stops->from('routes_priority')->join('route_offer_orders', 'route_offer_orders.order_id', '=', 'routes_priority.order_id')
                    ->whereColumn('route_offer_orders.route_offer_id', 'route_offers.id')->whereColumn('routes_priority.driver_id', 'route_offers.driver_id'))
                ->orderByDesc('route_offers.id')->get(['route_offers.id', 'route_offers.name', 'route_offers.code', 'users.name as driver_name', 'users.last_name as driver_last_name']),
            // The hubs a route can work from: orders checked in at one are delivered from it, and next-day orders collected are brought to it.
            'hubs' => DB::table('offices')->orderBy('id')->get(['id', 'name']),
            'title' => 'Routes', 'br1' => 'Routes', 'br2' => 'Routes',
        ]));
    }

    public function store(Request $request, PublishRouteOffer $publish): RedirectResponse
    {
        $data = $request->validate([
            'zone_id' => ['required', 'integer'],
            'any_zone' => ['nullable', 'boolean'],
            'hub_office_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:100'],
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer'],
            'delivery_date' => ['nullable', 'date'],
            'pickup_time' => ['nullable', 'string', 'max:20'],
            'pay' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['order_ids.required' => 'Tick at least one order to put in the route.', 'zone_id.required' => 'Choose the borough or county the route is named after.']);
        $zone = DispatchZone::query()->findOrFail($data['zone_id']);
        $back = '/route-offers?zone='.($request->boolean('any_zone') ? 'all' : $zone->id);
        $orderIds = $this->own(RouteOffers::waitingOrders())->whereIn('orders.id', $data['order_ids'])->pluck('orders.id')->all();
        $offer = $publish->handle($zone, $orderIds, ['any_zone' => $request->boolean('any_zone')] + $data, Auth::id());
        if ($offer === null) {
            return redirect($back)->with('error', 'None of those orders can be offered any more: they were taken, cancelled or moved to another zone. Nothing was published.');
        }

        return redirect($back)->with('success', "Route {$offer->name} ({$offer->code}) is now offered to drivers: {$offer->stops} ".($offer->stops === 1 ? 'stop' : 'stops').', pays $'.number_format((float) $offer->pay, 2).'.');
    }

    /**
     * Adds the ticked orders to a route a driver is already running: the pickup goes between the
     * driver's stops, orders for today are delivered after it, next-day orders ride to the hub.
     */
    public function addToRoute(Request $request, AddToRoute $addToRoute): RedirectResponse
    {
        $data = $request->validate([
            'route_offer_id' => ['required', 'integer'],
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer'],
        ], ['order_ids.required' => 'Tick at least one order to add to the route.', 'route_offer_id.required' => 'Choose the running route to add the orders to.']);
        $route = RouteOffer::query()->where('status', RouteOffer::ACCEPTED)->findOrFail($data['route_offer_id']);
        $orderIds = $this->own(RouteOffers::waitingOrders())->whereIn('orders.id', $data['order_ids'])->pluck('orders.id');
        $added = $addToRoute->handle($route, $orderIds);

        return back()->with($added > 0 ? 'success' : 'error', $added > 0
            ? "$added ".($added === 1 ? 'order was' : 'orders were')." added to route {$route->name} ({$route->code}). The driver was notified."
            : 'None of those orders could be added: only orders still waiting at a pharmacy can join a running route.');
    }

    /**
     * A dispatcher with an admin zone works with the orders of that zone's pharmacies only, as on the other route pages.
     */
    private function own(Builder $orders): Builder
    {
        $adminZone = Auth::user()->zone_id;

        return empty($adminZone) ? $orders : $orders->whereIn('orders.pharmacy_id', DB::table('pharmacys')->where('zone_id', $adminZone)->select('id'));
    }

    /**
     * Takes back an offer no driver has taken; its orders wait for a driver again.
     */
    public function withdraw(int $offerId): RedirectResponse
    {
        $offer = RouteOffer::query()->findOrFail($offerId);
        $withdrawn = RouteOffer::query()->where('id', $offerId)->where('status', RouteOffer::OPEN)->update(['status' => RouteOffer::WITHDRAWN, 'updated_at' => now()]);

        return redirect('/route-offers')->with($withdrawn ? 'success' : 'error', $withdrawn
            ? "Route {$offer->code} was withdrawn. Its orders are waiting for a driver again."
            : "Route {$offer->code} was already taken by a driver, so it was not withdrawn. Change it on the driver's route page.");
    }
}
