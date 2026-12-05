<?php

namespace App\Http\Controllers;

use App\Actions\HubCheckout;
use App\Actions\SortPackage;
use App\Http\Controllers\Concerns\RendersPages;
use App\Models\RouteOffer;
use App\Models\User;
use App\Support\RouteOffers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The hub: sorting packages into the bins of tomorrow's routes, and checking drivers out at the
 * end of a route.
 */
class HubController extends Controller
{
    use RendersPages;

    public function index(Request $request)
    {
        // Routes that load at the hub and have not left yet, with how far their packages are sorted.
        $routes = DB::table('route_offers')->whereNotNull('route_offers.bin')->whereIn('route_offers.status', [RouteOffer::OPEN, RouteOffer::ACCEPTED])
            ->where(fn ($query) => $query->where('route_offers.status', RouteOffer::OPEN)->orWhere('route_offers.updated_at', '>=', now()->subDay()))
            ->leftJoin('users', 'users.id', '=', 'route_offers.driver_id')->orderBy('route_offers.bin')
            ->get(['route_offers.id', 'route_offers.name', 'route_offers.code', 'route_offers.bin', 'route_offers.status', 'route_offers.delivery_date', 'users.name as driver_name', 'users.last_name as driver_last_name'])
            ->each(function (object $route): void {
                $packages = DB::table('route_offer_orders')->join('orders', 'orders.id', '=', 'route_offer_orders.order_id')
                    ->where('route_offer_orders.route_offer_id', $route->id)->where('route_offer_orders.leg', RouteOffers::FROM_HUB)->get(['orders.count_bags', 'route_offer_orders.sorted_bags']);
                $route->bags = (int) $packages->sum(fn (object $package): int => max(1, (int) $package->count_bags));
                $route->sorted_bags = (int) $packages->sum('sorted_bags');
            });
        // Drivers to check out: on a route that works from a hub, carrying a package for it, or holding co-pays.
        $driverIds = DB::table('route_offers')->where('status', RouteOffer::ACCEPTED)->whereNotNull('hub_office_id')->pluck('driver_id')
            ->merge(DB::table('routes_priority')->where('type', 'office')->pluck('driver_id'))
            ->merge(DB::table('cash_log')->where('return', '0')->pluck('driver_id'))->filter()->unique();
        $drivers = User::query()->whereIn('id', $driverIds)->orderBy('name')->get(['id', 'name', 'last_name'])
            ->each(fn (User $driver) => $driver->checkout = HubCheckout::for((int) $driver->id));
        // Where each of the day's routes stands, in the words dispatch and the driver see.
        $today = DB::table('route_offers')->whereNotNull('hub_office_id')->where('status', '!=', RouteOffer::WITHDRAWN)
            ->where(fn ($query) => $query->whereIn('status', [RouteOffer::OPEN, RouteOffer::ACCEPTED])->orWhere('closed_at', '>=', today()))
            ->leftJoin('users', 'users.id', '=', 'route_offers.driver_id')->orderByDesc('route_offers.id')->limit(100)
            ->get(['route_offers.*', 'users.name as driver_name', 'users.last_name as driver_last_name'])
            ->each(fn (object $route) => $route->standing = RouteOffers::status($route));
        $reviews = DB::table('driver_settlements')->where('driver_settlements.status', 'review')->join('users', 'users.id', '=', 'driver_settlements.driver_id')
            ->orderByDesc('driver_settlements.id')->limit(50)->get(['driver_settlements.*', 'users.name', 'users.last_name']);

        return $this->page($request, view('hub.index', ['routes' => $routes, 'drivers' => $drivers, 'today' => $today, 'reviews' => $reviews, 'title' => 'Hub', 'br1' => 'Hub', 'br2' => 'Overview']));
    }

    /**
     * One scan at the sorting table: a package, or a package with the bin it was put in.
     */
    public function sort(Request $request, SortPackage $sort): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40'], 'bin' => ['nullable', 'string', 'max:20']]);
        [$status, $answer] = $sort->handle($data['code'], $data['bin'] ?? null);

        return response()->json($answer, $status);
    }

    /**
     * The check-out of one driver: the packages expected back by number, each scanned in here,
     * and the cash and checks to hand over.
     */
    public function checkout(Request $request, int $driverId)
    {
        $driver = User::query()->where('role', 'driver')->findOrFail($driverId);
        $history = DB::table('driver_settlements')->where('driver_settlements.driver_id', $driverId)->whereIn('driver_settlements.status', ['settled', 'reconciled'])
            ->leftJoin('users', 'users.id', '=', 'driver_settlements.closed_by')->orderByDesc('driver_settlements.id')->limit(10)
            ->get(['driver_settlements.*', 'users.name as closed_by_name', 'users.last_name as closed_by_last_name']);

        return $this->page($request, view('hub.checkout', [
            'driver' => $driver, 'checkout' => HubCheckout::for($driverId), 'history' => $history, 'canReconcile' => Auth::user()->hasAnyRole('superadmin', 'admin', 'dispadmin'),
            'title' => 'Driver check-out', 'br1' => 'Hub', 'br2' => 'Driver check-out',
        ]));
    }

    /**
     * One package handed over by the driver and scanned by staff.
     */
    public function receive(Request $request, int $driverId): RedirectResponse
    {
        User::query()->where('role', 'driver')->findOrFail($driverId);
        $data = $request->validate(['code' => ['required', 'string', 'max:40']]);
        [$status, $answer] = HubCheckout::scan($driverId, $data['code'], Auth::user());

        return redirect('/hub/checkout/'.$driverId)->with($status === 200 && $answer['result'] !== 'duplicate' ? 'success' : 'error', $answer['message']);
    }

    /**
     * A package scanned by mistake is put aside and no longer held against the check-out.
     */
    public function setAside(Request $request, int $driverId): RedirectResponse
    {
        User::query()->where('role', 'driver')->findOrFail($driverId);
        $data = $request->validate(['order_id' => ['required', 'integer']]);
        HubCheckout::setAside($driverId, (int) $data['order_id'], Auth::user());

        return redirect('/hub/checkout/'.$driverId)->with('success', "Package #{$data['order_id']} was set aside. It is not part of this check-out.");
    }

    /**
     * Staff enter the cash and checks handed over and ask to close the route.
     */
    public function settle(Request $request, int $driverId): RedirectResponse
    {
        $driver = User::query()->where('role', 'driver')->findOrFail($driverId);
        $data = $request->validate([
            'cash_received' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'check_received' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'confirm_zero' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $settlement = HubCheckout::settle($driverId, (float) $data['cash_received'], (float) $data['check_received'], $request->boolean('confirm_zero'), $data['note'] ?? null, Auth::user());
        $name = trim($driver->name.' '.$driver->last_name);
        if ($settlement->status === 'settled') {
            return redirect('/hub/checkout/'.$driverId)->with('success', "$name is checked out and the route is closed. Everything is accounted for.");
        }

        return redirect('/hub/checkout/'.$driverId)->with('error', 'The route stays open: '.implode(' ', json_decode((string) $settlement->discrepancies, true) ?: []));
    }

    /**
     * A manager closes a check-out that does not match, with the reason written down.
     */
    public function reconcile(Request $request, int $driverId): RedirectResponse
    {
        abort_unless(Auth::user()->hasAnyRole('superadmin', 'admin', 'dispadmin'), 403);
        $driver = User::query()->where('role', 'driver')->findOrFail($driverId);
        $data = $request->validate(['reconcile_note' => ['required', 'string', 'min:5', 'max:400']], ['reconcile_note.required' => 'Write how the difference was settled.']);
        $settlement = HubCheckout::reconcile($driverId, $data['reconcile_note'], Auth::user());

        return redirect('/hub/checkout/'.$driverId)->with($settlement === null ? 'error' : 'success', $settlement === null
            ? 'There is no check-out with a difference to reconcile.'
            : trim($driver->name.' '.$driver->last_name).' is checked out and the route is closed. The difference stays on record; nothing was taken from the driver\'s pay.');
    }
}
