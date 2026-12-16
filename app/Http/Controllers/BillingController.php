<?php

namespace App\Http\Controllers;

use App\Actions\RefillPharmacyBalance;
use App\Billing\WeeklyBilling;
use App\Models\Pharmacy;
use App\Http\Controllers\Concerns\RendersPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\AccessMessages;

/**
 * Pharmacy billing: the billing page, adding money to the balance, and the admin's changes to
 * the balance. The weekly invoices on the page are WeeklyBillingController's.
 */
class BillingController extends Controller
{
    use RendersPages;


    /**
     * @param int|string $pharmacy_id
     */
    public function billing2($pharmacy_id) {
        abort_unless((Auth::user()->hasRole('medic') && Auth::user()->pharmacy_id==$pharmacy_id) || ((Auth::user()->can('admin'))) || (Auth::user()->hasRole('driver')) || (Auth::user()->hasRole('user') && Auth::user()->pharmacy_id==$pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        $orders = DB::table('orders')->join('users', 'orders.user_id', '=', 'users.id')->join('statuses', 'orders.statuse_id', '=', 'statuses.id')->join('delivery_methods', 'orders.delivery_method_id', '=', 'delivery_methods.id')->join('delivery_times', 'orders.delivery_time_id', '=', 'delivery_times.id')->join('pharmacys', 'orders.pharmacy_id', '=', 'pharmacys.id')->select('orders.id', 'orders.created' , 'orders.statuse_id', 'orders.pharmacy_id', 'orders.copay', 'users.name as username', 'delivery_methods.name as delivery_method', 'delivery_times.name as delivery_time', 'users.last_name as last_name', DB::raw('case when users.primary_address=2 then users.address2 when users.primary_address=3 then users.address3 else users.address end as useraddress'), DB::raw('case when users.primary_address=2 then users.apartment2 when users.primary_address=3 then users.apartment3 else users.apartment end as userapartment'), DB::raw('case when users.primary_address=2 then users.zip2 when users.primary_address=3 then users.zip3 else users.zip end as userzip'), DB::raw('case when users.primary_address=2 then users.location2 when users.primary_address=3 then users.location3 else users.location end as userlocation'), 'users.phone as userphone', DB::raw('case when orders.tariff is null then pharmacys.tariff else orders.tariff end as tariff'),'pharmacys.name as pharmacyname', 'pharmacys.address as pharmacyaddress','pharmacys.phone as pharmacyphone', 'statuses.name as statusename','statuses.color as statusecolor')->where('orders.pharmacy_id',$pharmacy_id)->where('orders.statuse_id','4')->groupBy('orders.id', 'orders.statuse_id', 'orders.created', 'delivery_methods.name', 'delivery_times.name', 'orders.copay', 'orders.pharmacy_id', 'users.name', DB::raw('case when users.primary_address=2 then users.address2 when users.primary_address=3 then users.address3 else users.address end'), DB::raw('case when users.primary_address=2 then users.apartment2 when users.primary_address=3 then users.apartment3 else users.apartment end'), DB::raw('case when users.primary_address=2 then users.zip2 when users.primary_address=3 then users.zip3 else users.zip end'), DB::raw('case when users.primary_address=2 then users.location2 when users.primary_address=3 then users.location3 else users.location end'), 'users.phone','pharmacys.name', DB::raw('case when orders.tariff is null then pharmacys.tariff else orders.tariff end'), 'pharmacys.address','pharmacys.phone', 'statuses.name','statuses.color','users.last_name')->get();
        $sum_amount = 0;
        foreach($orders as $order) {
            $sum_amount = $sum_amount+$order->tariff;
        }
        return view('billing.list2',['orders'=>$orders,'sum_amount'=>$sum_amount,'pharmacy_id'=>$pharmacy_id,'title'=>'Billing','br1'=>'Billings','br2'=>'List']);
    }

    /**
     * The pharmacy's billing page: its account, payment method and plan, and its weekly invoices.
     *
     * @param int|string $pharmacy_id
     */
    public function billing($pharmacy_id) {
        $pharmacy = DB::table('pharmacys')->where("id",$pharmacy_id)->first();
        if(!empty($pharmacy)) {
            abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
            $payment_account = DB::table('payment_pharmacy_accounts')->where('pharmacy_id',$pharmacy_id)->first();
            $error = session()->get('error');
            $pharmacy_plan = DB::table('plans')->where('id', $pharmacy->plan_id)->first();
            $res_view = view('billing.list',['pharmacy'=>$pharmacy,'pharmacy_plan'=>$pharmacy_plan,'payment_account'=>$payment_account,'error'=>$error,'weekly'=>WeeklyBilling::page((int) $pharmacy_id),'can_override'=>Auth::user()->hasRole('superadmin'),'notice'=>session()->get('billing_notice'),'pharmacy_id'=>$pharmacy_id,'title'=>'Billing','br1'=>'Billings','br2'=>'List']);
            return $this->page(request(), $res_view);
        } else {
            return abort(404, "Not found pharmacy");
        }
    }

    /**
     * What the billing page posts apart from its weekly invoices (those go to WeeklyBillingController):
     * adding money to the balance, and for admin staff setting the balance and lifting its block.
     *
     * @param int|string $pharmacy_id
     */
    public function billingHandler(Request $request,$pharmacy_id) {
        $pharmacy = DB::table('pharmacys')->where("id",$pharmacy_id)->first();
        if(!empty($pharmacy)) {
            abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
            $error='';
            if(!empty($request->input('refill-amount'))) {
                $error = $this->refillBalance($request, $pharmacy, $pharmacy_id, $error);
            }
            if((Auth::user()->can('admin')) && is_numeric($request->input('balance-change'))) {
                if(floatval($request->input('balance-change'))===0){
                    Pharmacy::query()->where("id",$pharmacy_id)->update(["balance_ban"=>"0"]);
                }
                Pharmacy::query()->where("id",$pharmacy_id)->update(['balance'=>floatval($request->input('balance-change'))]);
            }
            if((Auth::user()->can('admin')) && !empty($request->input('unblock'))) {
                if($request->input('unblock')>0){
                    Pharmacy::query()->where("id",$pharmacy_id)->update(["balance_ban"=>"0"]);
                }
            }
            return redirect("/billing/$pharmacy_id")->with([ 'error' => $error ]);
        } else {
            return abort(404, "Not found pharmacy");
        }
    }

    /**
     * Adds money to the pharmacy's balance from its saved card.
     *
     * @param  object  $pharmacy
     * @param  int|string  $pharmacy_id
     * @return string the message for the billing page, unchanged when the refill went through
     */
    private function refillBalance(Request $request, $pharmacy, $pharmacy_id, string $error): string
    {
        return app(RefillPharmacyBalance::class)->handle($pharmacy_id, floatval($request->input('refill-amount'))) ?? $error;
    }
}
