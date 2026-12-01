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
        // Drivers with something to hand in: packages for the hub, or co-pays collected.
        $driverIds = DB::table('routes_priority')->where('type', 'office')->pluck('driver_id')
            ->merge(DB::table('cash_log')->where('return', '0')->pluck('driver_id'))->unique();
        $drivers = User::query()->whereIn('id', $driverIds)->orderBy('name')->get(['id', 'name', 'last_name'])
            ->each(fn (User $driver) => $driver->checkout = HubCheckout::for((int) $driver->id));
        $reviews = DB::table('driver_settlements')->where('driver_settlements.status', 'review')->join('users', 'users.id', '=', 'driver_settlements.driver_id')
            ->orderByDesc('driver_settlements.id')->limit(50)->get(['driver_settlements.*', 'users.name', 'users.last_name']);

        return $this->page($request, view('hub.index', ['routes' => $routes, 'drivers' => $drivers, 'reviews' => $reviews, 'title' => 'Hub', 'br1' => 'Routes', 'br2' => 'Hub']));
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

    public function checkout(Request $request, int $driverId)
    {
        $driver = User::query()->where('role', 'driver')->findOrFail($driverId);
        $history = DB::table('driver_settlements')->where('driver_id', $driverId)->orderByDesc('id')->limit(10)->get();

        return $this->page($request, view('hub.checkout', ['driver' => $driver, 'checkout' => HubCheckout::for($driverId), 'history' => $history, 'title' => 'Driver check-out', 'br1' => 'Hub', 'br2' => 'Driver check-out']));
    }

    public function settle(Request $request, int $driverId): RedirectResponse
    {
        $driver = User::query()->where('role', 'driver')->findOrFail($driverId);
        $data = $request->validate([
            'cash_received' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'check_received' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $settlement = HubCheckout::settle($driverId, (float) $data['cash_received'], (float) $data['check_received'], $data['note'] ?? null, Auth::user());
        $name = trim($driver->name.' '.$driver->last_name);

        return redirect('/hub/checkout/'.$driverId)->with($settlement->status === 'settled' ? 'success' : 'error', $settlement->status === 'settled'
            ? "$name is checked out. Everything is accounted for."
            : "$name is checked out with something open: it is listed for a manager to review. Nothing was taken from the driver's pay.");
    }
}
