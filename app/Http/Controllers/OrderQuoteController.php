<?php

namespace App\Http\Controllers;

use App\Actions\QuoteDelivery;
use App\Support\AccessMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The delivery fee of the order being typed on an order form, from the same calculation that
 * prices the saved order. When it cannot be worked out the answer says what is missing; it is
 * never $0 in place of a price.
 */
class OrderQuoteController extends Controller
{
    public function __invoke(Request $request, int $pharmacyId, QuoteDelivery $quote): JsonResponse
    {
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacyId), 403, AccessMessages::NO_PERMISSION);
        $data = $request->validate([
            'user' => ['nullable', 'integer'], 'delivery_time' => ['nullable', 'integer'], 'fridge' => ['nullable', 'boolean'],
            'type_driver' => ['nullable', 'integer'], 'extra_charge_driver' => ['nullable', 'numeric', 'min:-9999', 'max:9999'], 'order_id' => ['nullable', 'integer'],
        ]);
        if (empty($data['user'])) {
            return response()->json(['ok' => false, 'missing' => ['a customer: choose one to see the delivery fee']], 422);
        }
        // The saved order, when one is being edited: a price already quoted for it stands while nothing it depends on changes.
        $saved = empty($data['order_id']) ? null : DB::table('orders')->where('id', $data['order_id'])->where('pharmacy_id', $pharmacyId)->first();
        $order = (object) ([
            'pharmacy_id' => $pharmacyId, 'user_id' => (int) $data['user'], 'delivery_time_id' => (int) ($data['delivery_time'] ?? 0), 'fridge' => empty($data['fridge']) ? 0 : 1,
            'type_driver' => (int) ($data['type_driver'] ?? 1), 'extra_charge_driver' => (float) ($data['extra_charge_driver'] ?? 0),
        ] + ($saved === null ? ['id' => null, 'created' => now()->toDateTimeString()] : (array) $saved));
        if (! DB::table('users')->where('id', $order->user_id)->where('pharmacy_id', $pharmacyId)->exists()) {
            return response()->json(['ok' => false, 'missing' => ['a customer of this pharmacy']], 422);
        }
        $answer = $quote->quote($order);
        if (! $answer['ok']) {
            return response()->json(['ok' => false, 'missing' => $answer['missing']], 422);
        }

        return response()->json(['ok' => true, 'fee' => $answer['fee'], 'lines' => $answer['lines'], 'source' => $answer['source'], 'pricing' => $answer['pricing']]);
    }
}
