<?php

namespace App\Http\Controllers;

use App\Actions\RepeatOrder;
use App\Http\Controllers\Concerns\RendersPages;
use App\Models\RefillRequest;
use App\Support\Notifications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Refill requests for the pharmacy: what patients asked for in the app, and the answer to each.
 */
class RefillController extends Controller
{
    use RendersPages;

    /**
     * The requests waiting for an answer first, then the latest answered ones. Pharmacy staff see
     * their own pharmacy's; administrators see every pharmacy's.
     */
    public function index(Request $request)
    {
        $refills = DB::table('refill_requests')->join('users', 'users.id', '=', 'refill_requests.user_id')->leftJoin('pharmacys', 'pharmacys.id', '=', 'refill_requests.pharmacy_id')
            ->when(! Auth::user()->isAdmin(), fn ($query) => $query->where('refill_requests.pharmacy_id', Auth::user()->pharmacy_id))
            ->orderByRaw("case when refill_requests.status = 'pending' then 0 else 1 end")->orderByDesc('refill_requests.id')->limit(200)
            ->get(['refill_requests.*', 'users.name', 'users.last_name', 'users.phone', 'pharmacys.name as pharmacy_name']);
        $rxs = DB::table('rxs')->whereIn('order_id', $refills->pluck('order_id')->filter()->unique())->get(['order_id', 'rx_id'])->groupBy('order_id');
        foreach ($refills as $refill) {
            $refill->rx_numbers = $refill->order_id === null ? '' : ($rxs[$refill->order_id] ?? collect())->pluck('rx_id')->filter()->implode(', ');
        }

        return $this->page($request, view('refills.list', ['refills' => $refills, 'showsPharmacy' => Auth::user()->isAdmin(), 'title' => 'Refill requests', 'br1' => 'Orders', 'br2' => 'Refill requests']));
    }

    /**
     * Approves or declines a request and tells the patient. Approving a request for an earlier
     * order can also make the new order from it, which then opens to be checked.
     */
    public function answer(Request $request, int $refillId, RepeatOrder $repeat): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,decline'], 'answer' => ['nullable', 'string', 'max:500'], 'make_order' => ['nullable', 'boolean']]);
        $refill = RefillRequest::query()->findOrFail($refillId);
        Gate::authorize('manage-pharmacy', $refill->pharmacy_id);
        $approved = $data['decision'] === 'approve';
        // An answer is given once: two people answering at the same time do not both tell the patient.
        $answered = RefillRequest::query()->where('id', $refill->id)->where('status', RefillRequest::PENDING)->update([
            'status' => $approved ? RefillRequest::APPROVED : RefillRequest::DECLINED, 'answer' => $data['answer'] ?? null, 'answered_by' => Auth::id(), 'answered_at' => now(), 'updated_at' => now(),
        ]);
        if ($answered === 0) {
            return redirect('/refills')->with('error', 'This request was answered already.');
        }
        $newOrderId = null;
        if ($approved && ! empty($data['make_order']) && $refill->order_id !== null && DB::table('orders')->where('id', $refill->order_id)->where('pharmacy_id', $refill->pharmacy_id)->exists()) {
            [, $newOrderId] = $repeat->handle($refill->order_id);
            RefillRequest::query()->where('id', $refill->id)->update(['new_order_id' => $newOrderId]);
        }
        try {
            $words = $approved
                ? 'Your pharmacy approved your refill request. You will be told when your order is on the way.'
                : 'Your pharmacy could not approve your refill request. Please call the pharmacy if you have questions.';
            Notifications::send_push($refill->user_id, 'QuikMedix', trim($words.' '.($data['answer'] ?? '')));
        } catch (\Throwable $problem) {
            report($problem);
        }
        if ($newOrderId !== null) {
            return redirect("orders/{$refill->pharmacy_id}/edit/$newOrderId")->with('success', 'The refill was approved and the patient was told. This is the new order: check it and save.');
        }

        return redirect('/refills')->with('success', $approved ? 'The refill was approved and the patient was told.' : 'The refill was declined and the patient was told.');
    }
}
