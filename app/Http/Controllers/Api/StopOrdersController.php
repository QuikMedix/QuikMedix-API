<?php

namespace App\Http\Controllers\Api;

use App\Actions\CustomerIdCheck;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The orders of one stop on a driver's route, with their prescriptions, in one answer.
 *
 * A hub or pharmacy stop can hold a hundred orders. Asked for one by one (orders/show/{id}),
 * that many requests run into the API's limit of 60 a minute and most of them are refused.
 */
class StopOrdersController extends Controller
{
    use RespondsWithApiErrors;

    /** As many orders as one request answers for. The app asks again for the rest. */
    public const int MOST = 300;

    public function __invoke(Request $request): JsonResponse
    {
        $driver = $request->user();
        if (! $driver->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate(['ids' => ['required', 'string', 'max:4000', 'regex:/^\d+(?:\s*,\s*\d+)*$/']]);
        $asked = collect(explode(',', $data['ids']))->map(fn (string $id): int => (int) trim($id))->unique()->values();
        if ($asked->count() > self::MOST) {
            return response()->json(['message' => 'Ask for at most '.self::MOST.' orders at a time.', 'errors' => 'Unprocessable'], 422);
        }
        // A driver reads the orders given to them and those of the stops on their own route, as with one order.
        $onRoute = DB::table('routes_priority')->where('driver_id', $driver->id)->whereIn('order_id', $asked)->pluck('order_id')->map(fn ($id): int => (int) $id);
        $orders = DB::table('orders')->whereIn('id', $asked)
            ->where(fn ($query) => $query->where('driver_id', $driver->id)->orWhereIn('id', $onRoute))->orderBy('id')->get();
        $rxs = DB::table('rxs')->whereIn('order_id', $orders->pluck('id'))->orderBy('id')->get(['id', 'order_id', 'rx_id', 'rx_date'])->groupBy('order_id');
        $times = DB::table('delivery_times')->pluck('name', 'id');

        return response()->json([
            'orders' => $orders->map(fn (object $order): array => [
                'id' => (int) $order->id, 'statuse_id' => (int) $order->statuse_id, 'count_bags' => max(1, (int) $order->count_bags), 'fridge' => (int) $order->fridge,
                'id_check' => CustomerIdCheck::state($order)['needed'] ? 1 : 0, 'delivery_time' => $times[$order->delivery_time_id] ?? '',
                'rxs' => ($rxs[$order->id] ?? collect())->map(fn (object $rx): array => ['id' => (int) $rx->id, 'order_id' => (string) $rx->order_id, 'rx_id' => $rx->rx_id, 'rx_date' => $rx->rx_date])->values()->all(),
            ])->all(),
            // Asked for and not the driver's, or not there at all: the app says so on those rows instead of waiting.
            'not_found' => $asked->diff($orders->pluck('id')->map(fn ($id): int => (int) $id))->values()->all(),
        ]);
    }
}
