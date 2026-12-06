<?php

namespace App\Http\Controllers;

use App\Actions\HubCheckout;
use Illuminate\Support\Carbon;
use App\Support\HubBoard;
use App\Support\HubFilter;
use App\Support\HubSetup;
use App\Support\RouteBins;
use App\Actions\ReceivePackage;
use App\Actions\DriverSession;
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

    private const array MANAGERS = ['superadmin', 'admin', 'dispadmin'];

    /** Overview: the day's numbers and the four things staff do most. */
    public function index(Request $request)
    {
        return $this->page($request, view('hub.overview', ['counts' => HubBoard::counts(HubFilter::current()), 'title' => 'Hub', 'br1' => 'Hub', 'br2' => 'Overview']));
    }

    /** The overview's numbers again, for the page to refresh itself. */
    public function counts(): JsonResponse
    {
        return response()->json(HubBoard::counts(HubFilter::current()));
    }

    /** How far each route's bin is sorted, for the sorting page to follow what everyone at the table scans. */
    public function progress(): JsonResponse
    {
        $routes = HubBoard::routes(HubFilter::current())->whereIn('stage', ['preparing', 'ready'])->whereNotNull('bin')->values();

        return response()->json([
            'sorted' => (int) $routes->sum('sorted_bags'), 'bags' => (int) $routes->sum('bags'),
            'routes' => $routes->map(fn (object $route): array => ['id' => (int) $route->id, 'bin' => $route->bin, 'bins' => $route->bins->pluck('code')->all(), 'sorted' => (int) $route->sorted_bags, 'bags' => (int) $route->bags])->all(),
        ]);
    }

    /** Packages & Sorting: receive, sort, what is in the building, and what needs attention. */
    public function packages(Request $request)
    {
        $tab = $this->tab($request, ['receive', 'sort', 'inventory', 'exceptions']);
        $hub = HubFilter::current();
        $routes = HubBoard::routes($hub)->whereIn('stage', ['preparing', 'ready'])->whereNotNull('bin')->sortBy('bin')->values();
        $search = trim((string) $request->query('q', ''));
        $inventory = HubBoard::inventory($hub)->when($search !== '', fn ($packages) => $packages->filter(
            fn (object $package): bool => str_contains(strtolower($package->id.' '.$package->bin.' '.$package->route.' '.$package->pharmacy.' '.$package->service.' '.$package->state), strtolower($search))))->values();

        return $this->page($request, view('hub.packages', [
            'tab' => $tab, 'routes' => $routes, 'inventory' => $inventory, 'exceptions' => HubBoard::exceptions($hub), 'refused' => $tab === 'exceptions' ? HubBoard::refusedScans($hub) : collect(), 'search' => $search,
            'bags' => (int) $routes->sum('bags'), 'sorted' => (int) $routes->sum('sorted_bags'), 'moreBins' => RouteBins::ready(),
            'title' => 'Packages & Sorting', 'br1' => 'Hub', 'br2' => 'Packages & Sorting',
        ]));
    }

    /** One scan at the receiving table. */
    public function receiveScan(Request $request, ReceivePackage $receive): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40']]);
        [$status, $answer] = $receive->handle($data['code'], Auth::user());
        HubSetup::log('receive', $data['code'], $status, $answer, Auth::user());

        return response()->json($answer, $status);
    }

    /** Routes & Bins: each route's bin and how far it is prepared. Routes themselves are made in Dispatch. */
    public function routes(Request $request)
    {
        $tab = $this->tab($request, ['preparing', 'ready', 'transit', 'completed', 'bins']);
        $hub = HubFilter::current();
        $routes = HubBoard::routes($hub);
        $search = strtolower(trim((string) $request->query('q', '')));

        return $this->page($request, view('hub.routes', [
            'tab' => $tab, 'search' => $search, 'bins' => HubBoard::bins($hub), 'moreBins' => RouteBins::ready(),
            'counts' => ['preparing' => $routes->where('stage', 'preparing')->count(), 'ready' => $routes->where('stage', 'ready')->count(), 'transit' => $routes->where('stage', 'transit')->count(), 'completed' => $routes->where('stage', 'completed')->count()],
            'routes' => $routes->where('stage', $tab)->when($search !== '', fn ($list) => $list->filter(
                fn (object $route): bool => str_contains(strtolower($route->code.' '.$route->name.' '.$route->area.' '.$route->bins->pluck('code')->implode(' ').' '.$route->shelf.' '.$route->driver), $search)))->values(),
            'title' => 'Routes & Bins', 'br1' => 'Hub', 'br2' => 'Routes & Bins',
        ]));
    }

    /** Driver Check-In / Out: the morning's check-ins, the evening's check-outs, what waits for a manager, and the history. */
    public function drivers(Request $request)
    {
        $tab = $this->tab($request, ['check-in', 'check-out', 'review', 'history']);
        $asked = (string) $request->query('date', '');
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked) === 1 ? Carbon::parse($asked)->startOfDay() : today();
        // Drivers to check out: on a route that works from a hub, carrying a package for it, or holding co-pays.
        // With a hub chosen: on a route of that hub, or carrying a package for it. A driver who only holds co-pays is on no hub's route and is listed at each.
        $hub = HubFilter::current();
        $onRoute = DB::table('route_offers')->where('status', RouteOffer::ACCEPTED)->whereNotNull('hub_office_id')->pluck('hub_office_id', 'driver_id');
        $driverIds = $onRoute->filter(fn ($at): bool => $hub === null || (int) $at === $hub)->keys()
            ->merge(DB::table('routes_priority')->where('type', 'office')->when($hub !== null, fn ($query) => $query->where('type_id', $hub))->pluck('driver_id'))
            ->merge(DB::table('cash_log')->where('return', '0')->pluck('driver_id')->reject(fn ($id): bool => $hub !== null && $onRoute->has($id) && (int) $onRoute[$id] !== $hub))->filter()->unique();
        $reviews = DB::table('driver_settlements')->where('driver_settlements.status', 'review')->join('users', 'users.id', '=', 'driver_settlements.driver_id')
            ->when($hub !== null, fn ($query) => $query->where(fn ($at) => $at->where('driver_settlements.office_id', $hub)->orWhereNull('driver_settlements.office_id')))
            ->orderByDesc('driver_settlements.id')->limit(50)->get(['driver_settlements.*', 'users.name', 'users.last_name']);

        return $this->page($request, view('hub.drivers', [
            'tab' => $tab, 'day' => $day, 'ready' => DriverSession::ready(), 'manager' => Auth::user()->hasAnyRole(...self::MANAGERS),
            'sessions' => HubBoard::sessions($tab === 'history' ? $day : today(), $hub),
            'checkouts' => User::query()->whereIn('id', $driverIds)->orderBy('name')->get(['id', 'name', 'last_name'])->each(fn (User $driver) => $driver->checkout = HubCheckout::for((int) $driver->id)),
            'reviews' => $reviews,
            'drivers' => User::query()->where('role', 'driver')->where('isactive', 1)->where('isblocked', 0)->orderBy('name')->get(['id', 'name', 'last_name']),
            'title' => 'Driver Check-In / Out', 'br1' => 'Hub', 'br2' => 'Driver Check-In / Out',
        ]));
    }

    /** A bin that is out with a driver, or was not brought back, is in hand at the hub again. */
    public function returnBin(Request $request): RedirectResponse
    {
        $data = $request->validate(['route_offer_id' => ['required', 'integer'], 'bin' => ['nullable', 'string', 'max:20']]);
        $route = DB::table('route_offers')->where('id', $data['route_offer_id'])->whereNotNull('bin')->first(['id', 'bin', 'code']);
        abort_if($route === null, 404, 'Route not found');
        $bin = strtoupper($data['bin'] ?? $route->bin);
        $done = HubCheckout::bringBack((int) $route->id, Auth::user(), $bin);
        HubSetup::log('bin_return', 'BIN-'.$bin, $done ? 200 : 409, ['message' => $done ? "Bin $bin marked as back, route {$route->code}." : "Bin $bin was already back."], Auth::user());

        return redirect('/hub/routes?tab=bins')->with($done ? 'success' : 'error', $done ? "Bin $bin is back at the hub and free for the next route." : "Bin $bin was already back.");
    }

    /**
     * The route's bin is full: the route gets the hub's next free bin as well. Only while the
     * route is still being prepared at the hub.
     */
    public function addBin(Request $request, int $routeId): RedirectResponse
    {
        $route = HubBoard::routes()->firstWhere('id', $routeId);
        abort_if($route === null || empty($route->bin), 404, 'Route not found');
        $back = $request->input('from') === 'routes' ? '/hub/routes?tab='.$route->stage : '/hub/packages?tab=sort';
        if (! in_array($route->stage, ['preparing', 'ready'], true)) {
            return redirect($back)->with('error', "Route {$route->code} has left the hub. A bin cannot be added to it now.");
        }
        $bin = RouteBins::add($route, Auth::user());
        if ($bin === null) {
            return redirect($back)->with('error', 'A route cannot be given another bin yet: the database migration has not run.');
        }
        $shelf = HubSetup::shelf((int) $route->hub_office_id, $bin);

        return redirect($back)->with('success', "Route {$route->code} now also has bin $bin".($shelf ? ", $shelf" : '').'. Its next packages go there.');
    }

    /** A bin added by mistake is taken off the route, as long as nothing was scanned into it. */
    public function removeBin(Request $request, int $routeId, int $rowId): RedirectResponse
    {
        $route = DB::table('route_offers')->where('id', $routeId)->first(['id', 'code']);
        abort_if($route === null, 404, 'Route not found');
        $back = $request->input('from') === 'routes' ? '/hub/routes' : '/hub/packages?tab=sort';

        return RouteBins::remove($route, $rowId)
            ? redirect($back)->with('success', "The extra bin was taken off route {$route->code}.")
            : redirect($back)->with('error', 'That bin has packages scanned into it, or is not on this route. It stays.');
    }

    /**
     * @param  list<string>  $tabs  the first is shown when none is asked for
     */
    private function tab(Request $request, array $tabs): string
    {
        $asked = (string) $request->query('tab', '');

        return in_array($asked, $tabs, true) ? $asked : $tabs[0];
    }

    /**
     * One scan at the sorting table: a package, or a package with the bin it was put in.
     */
    public function sort(Request $request, SortPackage $sort): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40'], 'bin' => ['nullable', 'string', 'max:20']]);
        [$status, $answer] = $sort->handle($data['code'], $data['bin'] ?? null, HubFilter::current());
        // Asking where a package goes is not a movement; putting it in a bin is, and so is a scan that was refused.
        if (! empty($data['bin']) || $status >= 400) {
            HubSetup::log('sort', trim($data['code'].' '.($data['bin'] ?? '')), $status, $answer, Auth::user());
        }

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
            'driver' => $driver, 'checkout' => HubCheckout::for($driverId), 'history' => $history, 'canReconcile' => Auth::user()->hasAnyRole(...self::MANAGERS),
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
        HubSetup::log(str_starts_with((string) ($answer['result'] ?? ''), 'bin') || in_array($answer['result'] ?? '', ['no_bin', 'wrong_bin'], true) ? 'bin_return' : 'checkout', $data['code'], $status, $answer, Auth::user());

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
