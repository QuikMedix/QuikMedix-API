<?php

namespace App\Http\Controllers\Api;

use App\Actions\AcceptRouteOffer;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use App\Models\RouteOffer;
use App\Support\RouteOffers;
use App\Support\SameDayOffers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Route offers in the driver app: the routes a driver can take, the one they took, and taking one.
 */
class RouteOfferController extends Controller
{
    use RespondsWithApiErrors;

    /**
     * The open offers, soonest delivery day first, and the offer this driver took that is still
     * on their route. An open offer whose orders have all gone elsewhere is not listed.
     */
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()->hasAnyRole('driver')) {
            return $this->forbidden();
        }
        $offers = DB::table('route_offers')->join('dispatch_zones', 'dispatch_zones.id', '=', 'route_offers.dispatch_zone_id')
            ->where('route_offers.status', RouteOffer::OPEN)->orderBy('route_offers.delivery_date')->orderBy('route_offers.id')
            ->get(['route_offers.*', 'dispatch_zones.name as zone_name', 'dispatch_zones.state as zone_state']);
        $open = [];
        $position = false;
        foreach ($offers as $offer) {
            // One of the system's own Same Day offers is shown to the drivers near its pharmacy; the radius grows while it waits.
            if (! empty($offer->same_day)) {
                $position = $position === false ? SameDayOffers::driverPosition($request->user()->id) : $position;
                if (! SameDayOffers::visibleTo($offer, $position)) {
                    continue;
                }
            }
            $orders = RouteOffers::freeOrders($offer->id);
            if ($orders->isNotEmpty()) {
                $open[] = RouteOffers::forDriver($offer, $orders);
            }
        }
        // The route this driver took and has not finished: with a hub, until the hub closes it.
        $offer = RouteOffers::current($request->user()->id);
        $mine = $offer === null ? null : [
            'id' => (int) $offer->id, 'code' => $offer->code, 'name' => ($offer->name ?? null) ?: $offer->zone_name, 'zone' => $offer->zone_name, 'stops' => (int) $offer->stops,
            'pay' => (float) $offer->pay, 'pay_text' => '$'.number_format((float) $offer->pay, 2),
            // Where the route stands, in the words dispatch and the hub see.
            'status' => RouteOffers::status($offer),
        ];

        return response()->json(['offers' => $open, 'mine' => $mine, 'can_accept' => $mine === null]);
    }

    public function accept(Request $request, int $offerId, AcceptRouteOffer $accept): JsonResponse
    {
        if (! $request->user()->hasAnyRole('driver')) {
            return $this->forbidden();
        }
        $result = $accept->handle($offerId, (int) $request->user()->id);
        if (! $result['accepted']) {
            return response()->json(['message' => $result['message'], 'errors' => 'Conflict'], 409);
        }

        return response()->json(['message' => $result['message'], 'orders' => $result['orders']]);
    }
}
