<?php

namespace App\Actions;

use App\Models\DispatchZone;
use App\Models\RouteOffer;
use App\Support\Notifications;
use App\Support\OrderStatus;
use App\Support\PickupSummary;
use App\Support\RouteOffers;
use App\Support\ServiceMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dispatch offers a set of waiting orders to drivers as a route. The route carries the name
 * dispatch gave it, or its zone's name (the borough or county), and a number made from the
 * zone's prefix, the delivery day and its count that day, such as BK-1127-01. It pays the
 * zone's rate for each stop unless another amount is given.
 */
class PublishRouteOffer
{
    /**
     * @param  list<int|string>  $orderIds  the orders chosen; those no longer waiting or in another offer are left out, and so are
     *                                      those of another zone unless the route is put together by hand from any zone
     * @param  array{name?: ?string, any_zone?: bool, hub_office_id?: int|string|null, delivery_date?: ?string, pickup_time?: ?string, pay?: float|string|null, note?: ?string, same_day?: array{pharmacy_id: int, origin: string}, notify?: list<int>}  $details
     *                                                                                                                                                                              same_day: the system's own offer from one pharmacy (OfferSameDayOrder); notify: the only drivers told about it
     * @return RouteOffer|null the offer, or null when none of the orders can be offered
     */
    public function handle(DispatchZone $zone, array $orderIds, array $details = [], ?int $createdBy = null): ?RouteOffer
    {
        $offer = DB::transaction(function () use ($zone, $orderIds, $details, $createdBy): ?RouteOffer {
            $ids = RouteOffers::waitingOrders()->whereIn('orders.id', $orderIds)
                ->when(empty($details['any_zone']), fn ($query) => $query->where('orders.dispatch_zone_id', $zone->id))
                ->lockForUpdate()->pluck('orders.id');
            if ($ids->isEmpty()) {
                return null;
            }
            $day = empty($details['delivery_date']) ? today() : Carbon::parse($details['delivery_date']);
            $prefix = $zone->code.'-'.$day->format('md').'-';
            $number = RouteOffer::query()->where('code', 'like', $prefix.'%')->count();
            do {
                $code = $prefix.str_pad((string) ++$number, 2, '0', STR_PAD_LEFT);
            } while (RouteOffer::query()->where('code', $code)->exists());

            $offer = RouteOffer::query()->create([
                'code' => $code, 'name' => trim((string) ($details['name'] ?? '')) ?: $zone->name,
                'dispatch_zone_id' => $zone->id, 'delivery_date' => $day->toDateString(),
                'pickup_time' => $details['pickup_time'] ?? null, 'note' => $details['note'] ?? null,
                'stops' => 0, 'pay' => 0, 'status' => RouteOffer::OPEN, 'created_by' => $createdBy,
            ]);
            if (! empty($details['same_day'])) {
                // The system's own Same Day offer: drivers are matched by their distance from its pharmacy.
                $offer->update(['same_day' => true, 'pharmacy_id' => $details['same_day']['pharmacy_id'], 'origin' => $details['same_day']['origin']]);
            }
            // The hub the route works from: the one chosen, or the first one when it carries orders that are at a hub already.
            $states = DB::table('orders')->whereIn('id', $ids)->get(['id', 'statuse_id', 'delivery_time_id']);
            $hub = empty($details['hub_office_id']) ? null : DB::table('offices')->where('id', $details['hub_office_id'])->first();
            if ($hub === null && $states->contains(fn (object $order): bool => (int) $order->statuse_id === OrderStatus::HUB)) {
                // The hub that serves the zone's state (Service Areas), or without one the first office, as before.
                $serving = ServiceMap::hubFor($zone->state);
                $hub = ($serving === null ? null : DB::table('offices')->where('id', $serving)->first()) ?? DB::table('offices')->orderBy('id')->first();
            }
            DB::table('route_offer_orders')->insert($states->map(fn (object $order): array => [
                'route_offer_id' => $offer->id, 'order_id' => $order->id, 'leg' => RouteOffers::leg($order, $hub !== null),
            ])->all());

            $orders = RouteOffers::freeOrders($offer->id);
            $stops = RouteOffers::stopCount($orders);
            $pay = isset($details['pay']) && $details['pay'] !== '' ? (float) $details['pay'] : round($stops * (float) $zone->pay_per_stop, 2);
            $offer->update([
                'stops' => $stops, 'miles' => RouteOffers::plan($orders, $hub)['miles'], 'pay' => $pay, 'hub_office_id' => $hub?->id,
                // Packages loaded at the hub are sorted into the route's bin the night before.
                'bin' => $hub !== null && $orders->contains('leg', RouteOffers::FROM_HUB) ? self::freeBin((int) $hub->id) : null,
            ]);
            if (empty($offer->pickup_time)) {
                // Left empty, the pickup time is the earliest of the route's pickups: each one's cut-off, or an hour before its pharmacy closes when that is sooner.
                $earliest = $orders->where('leg', '!=', RouteOffers::FROM_HUB)->groupBy('pharmacy_id')
                    ->map(fn ($group): string => PickupSummary::forStop($group->pluck('id'), $group[0]->pharmacy_schedule, $day)['pickup_by'])
                    ->sortBy(fn (string $time): int => Carbon::parse($time)->secondsSinceMidnight())->first();
                $offer->update(['pickup_time' => $earliest]);
            }

            return $offer;
        });
        if ($offer !== null) {
            // The miles and the time by road, the leg to the hub included. Asked outside the transaction: it can take seconds.
            $estimate = RouteOffers::estimate(RouteOffers::plan(RouteOffers::freeOrders($offer->id), RouteOffers::hub($offer)));
            $offer->update(['miles' => $estimate['miles'], 'minutes' => $estimate['minutes']]);
            $miles = $offer->miles === null ? '' : ', about '.round((float) $offer->miles).' miles';
            $body = "{$offer->stops} ".($offer->stops === 1 ? 'stop' : 'stops')."$miles, pays $".number_format((float) $offer->pay, 2).'. Open Available Routes to take it.';
            $told = DB::table('users')->where('role', 'driver')->where('isactive', 1)->where('isblocked', 0)->whereNotNull('device_token')
                ->when(isset($details['notify']), fn ($query) => $query->whereIn('id', $details['notify']))->get();
            foreach ($told as $driver) {
                Notifications::pushToApp($driver, "New route: {$offer->name}", $body);
            }
        }

        return $offer;
    }

    /**
     * The first bin of the hub that no route holds: A01, A02 and so on.
     */
    public static function freeBin(int $hubId): string
    {
        // Every bin a route holds: being prepared, out with a driver, or not brought back.
        $used = \App\Support\HubBoard::holding()->where('hub_office_id', $hubId)->pluck('bin')->flip();
        if (! \App\Support\HubSetup::tracksBins()) {
            // Until a bin's return is recorded, a bin is kept for a day after its route was last touched.
            $used = $used->union(RouteOffer::query()->where('hub_office_id', $hubId)->where('status', '!=', RouteOffer::WITHDRAWN)->whereNotNull('bin')
                ->where(fn ($query) => $query->where('status', RouteOffer::OPEN)->orWhere('updated_at', '>=', now()->subDay()))->pluck('bin')->flip());
        }
        // The bins a manager set up for the hub come first, in order; without any, bins are named as they go.
        foreach (\App\Support\HubSetup::bins($hubId) as $bin) {
            if (! $used->has($bin)) {
                return $bin;
            }
        }
        for ($number = 1; $number < 2600; $number++) {
            $bin = chr(65 + intdiv($number - 1, 99)).str_pad((string) (($number - 1) % 99 + 1), 2, '0', STR_PAD_LEFT);
            if (! $used->has($bin)) {
                return $bin;
            }
        }

        return 'Z99';
    }
}
