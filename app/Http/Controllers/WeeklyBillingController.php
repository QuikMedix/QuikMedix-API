<?php

namespace App\Http\Controllers;

use App\Billing\AutoPay;
use App\Billing\IssueWeekInvoices;
use App\Billing\PayInvoice;
use App\Billing\WeeklyBilling;
use App\Http\Controllers\Concerns\RendersPages;
use App\Support\AccessMessages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A pharmacy's weekly invoices on its billing page: looking at one, paying one, and the AutoPay
 * switch. Open to whoever may open the pharmacy's billing page: its own staff and the managers.
 */
class WeeklyBillingController extends Controller
{
    use RendersPages;

    public const string AUTHORIZE_FIRST = 'To turn AutoPay on, tick the box that authorizes the charges.';

    /**
     * @param  int|string  $pharmacy_id
     * @param  int|string  $invoice_id
     */
    public function show(Request $request, $pharmacy_id, $invoice_id)
    {
        $pharmacy = $this->pharmacy($pharmacy_id);
        $found = ctype_digit((string) $invoice_id) ? WeeklyBilling::invoice((int) $pharmacy->id, (int) $invoice_id) : null;
        abort_if($found === null, 404, 'Not found invoice');

        return $this->page($request, view('billing.weekly_invoice', $found + ['pharmacy' => $pharmacy, 'title' => 'Billing', 'br1' => 'Billings', 'br2' => 'Invoice']));
    }

    /**
     * Pay Now: the prepaid balance first, the saved card for the rest.
     *
     * @param  int|string  $pharmacy_id
     * @param  int|string  $invoice_id
     */
    public function pay($pharmacy_id, $invoice_id)
    {
        $pharmacy = $this->pharmacy($pharmacy_id);
        $invoice = ctype_digit((string) $invoice_id) ? DB::table('billing_invoices')->where('id', (int) $invoice_id)->where('pharmacy_id', $pharmacy->id)->first() : null;
        abort_if($invoice === null, 404, 'Not found invoice');

        $result = PayInvoice::handle((int) $invoice->id, 'manual', (int) Auth::id());
        $went = in_array($result['outcome'], [PayInvoice::PAID, PayInvoice::ALREADY_PAID, PayInvoice::PROCESSING], true);

        return redirect('/billing/'.$pharmacy->id)->with($went ? ['billing_notice' => 'Invoice #'.$invoice->id.': '.$result['message']] : ['error' => 'Invoice #'.$invoice->id.': '.$result['message']]);
    }

    /**
     * The pharmacy's AutoPay switch. Turning it on takes the authorization box and a saved card.
     *
     * @param  int|string  $pharmacy_id
     */
    public function autopay(Request $request, $pharmacy_id)
    {
        $pharmacy = $this->pharmacy($pharmacy_id);
        if ($request->input('autopay') !== 'on') {
            AutoPay::turnOff((int) $pharmacy->id);

            return redirect('/billing/'.$pharmacy->id)->with(['billing_notice' => 'AutoPay is off. Weekly invoices are paid with Pay Now.']);
        }
        $refused = empty($request->input('authorize')) ? self::AUTHORIZE_FIRST : AutoPay::turnOn((int) $pharmacy->id, (int) Auth::id());

        return redirect('/billing/'.$pharmacy->id)->with($refused === null ? ['billing_notice' => 'AutoPay is on. Each weekly invoice is paid by itself: prepaid balance first, the saved card for the rest.'] : ['error' => $refused]);
    }

    /** The pharmacy of the page, for someone who may open its billing page, while weekly invoices are in use. */
    private function pharmacy(int|string $pharmacyId): object
    {
        $pharmacy = DB::table('pharmacys')->where('id', $pharmacyId)->first();
        abort_if(empty($pharmacy), 404, 'Not found pharmacy');
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacyId), 403, AccessMessages::NO_PERMISSION);
        abort_unless(IssueWeekInvoices::enabled(), 404, 'Weekly invoices are not in use.');

        return $pharmacy;
    }
}
