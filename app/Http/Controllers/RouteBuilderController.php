<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RendersPages;
use App\Models\DispatchZone;
use App\Support\DispatchZones;
use App\Support\RouteBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Create Routes: the map of a day's orders that dispatch draws a route on, and the preview of
 * the route before it is published. Publishing itself is the route offers' own.
 */
class RouteBuilderController extends Controller
{
    use RendersPages;

    public function create(Request $request)
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date'], 'zone' => ['nullable', 'integer'], 'service' => ['nullable', 'integer'],
            'assignment' => ['nullable', 'in:unassigned,offered,assigned,all'],
        ]);
        // Orders made before the zones were loaded, and patients who moved, are put in their zone first.
        DispatchZones::refreshWaitingOrders();
        $day = empty($filters['date']) ? today() : Carbon::parse($filters['date']);
        $assignment = $filters['assignment'] ?? 'unassigned';
        $data = RouteBuilder::day(['date' => $day, 'zone' => $filters['zone'] ?? null, 'service' => $filters['service'] ?? null, 'assignment' => $assignment, 'admin_zone' => Auth::user()->zone_id]);

        return $this->page($request, view('routes.create', [
            'data' => $data, 'day' => $day, 'assignment' => $assignment, 'zoneId' => $filters['zone'] ?? null, 'serviceId' => $filters['service'] ?? null,
            'zones' => DispatchZone::query()->where('active', 1)->orderBy('name')->orderBy('state')->get(['id', 'name', 'state', 'pay_per_stop']),
            'services' => DB::table('delivery_times')->orderBy('id')->get(['id', 'name']),
            'title' => 'Create Routes', 'br1' => 'Routes', 'br2' => 'Create Routes',
        ]));
    }

    /**
     * The route the chosen orders would make: the stops in order with the hub last, the packages
     * of each, the miles and the time.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:500'], 'order_ids.*' => ['integer'],
            'hub_office_id' => ['nullable', 'integer'], 'date' => ['nullable', 'date'],
        ]);
        $adminZone = Auth::user()->zone_id;
        $orderIds = empty($adminZone) ? $data['order_ids']
            : DB::table('orders')->whereIn('id', $data['order_ids'])->whereIn('pharmacy_id', DB::table('pharmacys')->where('zone_id', $adminZone)->select('id'))->pluck('id')->all();

        return response()->json(RouteBuilder::preview($orderIds, empty($data['hub_office_id']) ? null : (int) $data['hub_office_id'], empty($data['date']) ? null : Carbon::parse($data['date'])));
    }
}
