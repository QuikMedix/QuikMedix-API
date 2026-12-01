<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use App\Models\RefillRequest;
use App\Support\Notifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Refills in the patient app: the patient asks their pharmacy to fill an earlier order again,
 * or describes what they need, and sees the pharmacy's answer.
 */
class RefillController extends Controller
{
    use RespondsWithApiErrors;

    /**
     * The patient's requests, newest first, and whether they can ask for another.
     */
    public function index(Request $request): JsonResponse
    {
        $patient = $request->user();
        if (! $patient->hasRole('user')) {
            return $this->forbidden();
        }
        $refills = RefillRequest::query()->where('user_id', $patient->id)->orderByDesc('id')->limit(50)->get();

        return response()->json([
            'refills' => $refills->map(fn (RefillRequest $refill): array => $refill->forPatient())->all(),
            'pharmacy_name' => DB::table('pharmacys')->where('id', $patient->pharmacy_id)->value('name'),
            'can_request' => ! empty($patient->pharmacy_id) && $refills->where('status', RefillRequest::PENDING)->count() < RefillRequest::MOST_PENDING,
        ]);
    }

    /**
     * Asks the pharmacy for a refill: of one of the patient's earlier orders, with a note, or both.
     */
    public function store(Request $request): JsonResponse
    {
        $patient = $request->user();
        if (! $patient->hasRole('user')) {
            return $this->forbidden();
        }
        $orderId = $request->input('order_id');
        $note = trim((string) $request->input('note'));
        if (($orderId === null || $orderId === '') && $note === '') {
            return $this->badRequest('Choose an order to refill or write what you need.');
        }
        if (mb_strlen($note) > 500) {
            return $this->badRequest('The note is too long.');
        }
        $pharmacyId = $patient->pharmacy_id;
        if ($orderId !== null && $orderId !== '') {
            // Only the patient's own orders, and the request goes to the pharmacy that filled it.
            $order = DB::table('orders')->where('id', $orderId)->where('user_id', $patient->id)->first(['id', 'pharmacy_id']);
            if (empty($order)) {
                return $this->badRequest('This order was not found.');
            }
            $orderId = (int) $order->id;
            $pharmacyId = $order->pharmacy_id;
            $waiting = RefillRequest::query()->where('user_id', $patient->id)->where('order_id', $orderId)->where('status', RefillRequest::PENDING)->first();
            if ($waiting !== null) {
                // Asked already and not answered yet: the same request, not a second one.
                return response()->json(['message' => 'Your pharmacy already has this request.', 'refill' => $waiting->forPatient()]);
            }
        } else {
            $orderId = null;
        }
        if (empty($pharmacyId)) {
            return $this->badRequest('Your account has no pharmacy yet.');
        }
        if (RefillRequest::query()->where('user_id', $patient->id)->where('status', RefillRequest::PENDING)->count() >= RefillRequest::MOST_PENDING) {
            return response()->json(['message' => 'Your pharmacy is still answering your earlier requests.', 'errors' => 'Conflict'], 409);
        }
        $refill = RefillRequest::query()->create(['user_id' => $patient->id, 'pharmacy_id' => $pharmacyId, 'order_id' => $orderId, 'note' => $note === '' ? null : $note, 'status' => RefillRequest::PENDING]);
        // The pharmacy's staff see it in the web app; those with it open are told now.
        try {
            $name = trim($patient->name.' '.$patient->last_name);
            $staff = DB::table('users')->where('role', 'medic')->where('pharmacy_id', $pharmacyId)->pluck('id')->map(fn ($id): string => (string) $id)->all();
            if ($staff !== []) {
                Notifications::send_push_web($staff, 'Refill request', "$name asked for a refill.", '/refills', 'refill');
            }
        } catch (\Throwable $problem) {
            report($problem);
        }

        return response()->json(['message' => 'Your pharmacy has your request.', 'refill' => $refill->fresh()->forPatient()], 201);
    }
}
