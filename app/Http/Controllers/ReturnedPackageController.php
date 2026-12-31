<?php

namespace App\Http\Controllers;

use App\Support\AccessMessages;
use App\Support\SameDayReturns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * The pharmacy confirms that a package a driver could not deliver is back with it. Same Day has
 * no hub, so the pharmacy the order came from is where it returns (SameDayReturns).
 */
class ReturnedPackageController extends Controller
{
    /**
     * @param  int|string  $pharmacy_id
     * @param  int|string  $order_id
     */
    public function store($pharmacy_id, $order_id): RedirectResponse
    {
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        $refused = SameDayReturns::receive((int) $pharmacy_id, (int) $order_id, (int) Auth::id());

        return redirect("orders/$pharmacy_id")->with($refused === null
            ? ['returned_notice' => "Package #$order_id is recorded as back at the pharmacy."]
            : ['service_error' => $refused]);
    }
}
