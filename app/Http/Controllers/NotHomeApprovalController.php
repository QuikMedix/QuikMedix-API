<?php

namespace App\Http\Controllers;

use App\Actions\NotHome;
use App\Support\AccessMessages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The pharmacy's answer to a customer who will not be home and asks to have the package left
 * with its co-pay unpaid. The pharmacy that placed the order answers; a QuikMedix manager can too.
 */
class NotHomeApprovalController extends Controller
{
    public function __invoke(Request $request, int $pharmacyId, int $orderId, int $requestId, NotHome $notHome): RedirectResponse
    {
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacyId), 403, AccessMessages::NO_PERMISSION);
        $asked = NotHome::ready() ? DB::table('not_home_requests')->join('orders', 'orders.id', '=', 'not_home_requests.order_id')
            ->where('not_home_requests.id', $requestId)->where('orders.id', $orderId)->where('orders.pharmacy_id', $pharmacyId)->exists() : false;
        abort_unless($asked, 404, 'This request was not found on the order.');
        $decision = (string) $request->input('decision');
        abort_unless(in_array($decision, ['approve', 'deny'], true), 422, 'Choose Approve or Deny.');

        [$done, $message] = $notHome->decide($requestId, Auth::user(), $decision === 'approve', $request->input('note'));

        return redirect()->route('orders.show', [$pharmacyId, $orderId])->with($done ? 'success' : 'error', $message);
    }
}
