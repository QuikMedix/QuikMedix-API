<?php

namespace App\Http\Controllers;

use App\Actions\NotHome;
use App\Actions\RefillPharmacyBalance;
use App\Actions\RemoveCardOnFile;
use App\Actions\SaveCardOnFile;
use App\Billing\AutoPay;
use App\Http\Controllers\Concerns\RendersPages;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\Pharmacy;
use App\Models\PharmacyPaymentAccount;
use App\Support\AccessMessages;
use App\Support\CopayStatus;
use App\Support\SquareCharge;
use App\Support\SquarePayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Card payments on the staff pages: a staff member's own card, a pharmacy's payment method and
 * balance refill, and charging an order's co-pay to the customer's saved card.
 *
 * Every card is typed into Square's own form and every charge is made at Square: the card number
 * reaches neither these pages nor the database, which keeps the last four digits only.
 */
class PaymentController extends Controller
{
    use RendersPages;

    public const string INCOMPLETE = 'All card input is required.';

    public const string REMOVED = 'Card removed. It can no longer be charged.';

    public function cardAdd() {
        return $this->ownCardPage();
    }

    public function cardAddHandler(Request $request, SaveCardOnFile $saveCard, RemoveCardOnFile $removeCard) {
        $user = Auth::user();
        if (! empty($request->input('remove'))) {
            $error = $removeCard->handle(PaymentAccount::query()->where('user_id', $user->id)->first());

            return $this->ownCardPage($error === null ? self::REMOVED : '', (string) $error);
        }
        [$success, $error] = $this->saveCard($request, $saveCard, PaymentAccount::query()->firstOrNew(['user_id' => $user->id]), $user);

        return $this->ownCardPage($success, $error);
    }

    private function ownCardPage(string $success = '', string $error = '') {
        $payment_account = PaymentAccount::query()->where('user_id',Auth::user()->id)->first();
        return view('card.add',['payment_account'=>$payment_account,'holder'=>Auth::user(),'squareScript'=>SquarePayments::script(),'success'=>$success,'error'=>$error,'title'=>'Cards','br1'=>'Cards','br2'=>'Card','br3'=>'Cards','alert'=>'']);
    }

    /**
     * Saves the card Square's form made a token for, for a user.
     *
     * @param  object  $owner  the users row the card belongs to
     * @return array{string, string} what went well and what did not, for the page
     */
    private function saveCard(Request $request, SaveCardOnFile $saveCard, PaymentAccount $account, object $owner): array
    {
        $holder = ['name' => trim((string) $request->input('name')), 'address' => trim((string) $request->input('address')), 'zip' => trim((string) $request->input('zip'))];
        if (in_array('', $holder, true) || empty($request->input('card'))) {
            return ['', self::INCOMPLETE];
        }
        $error = $saveCard->handle(
            account: $account,
            type: 'card',
            owner: ['email' => $owner->email, 'phone' => $owner->phone, 'reference' => (string) $owner->id, 'note' => 'User #'.$owner->id],
            holder: $holder,
            cardToken: (string) $request->input('card'),
        );
        if ($error === null) {
            return ['Card successfully added!', ''];
        }

        // When only the refund of the confirming dollar failed, the card is on file all the same.
        return [str_starts_with($error, 'Payment Method successfully added') ? 'Card successfully added!' : '', $error];
    }

    /**
     * @param int|string $pharmacy_id
     */
    public function cardPharmacyAdd($pharmacy_id) {
        $pharmacy = Pharmacy::query()->where("id",$pharmacy_id)->first();
        if(!empty($pharmacy)) {
            abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
            $payment_account = PharmacyPaymentAccount::query()->where('pharmacy_id',$pharmacy_id)->first();
            $success='';
            $error='';
            return view('card_pharmacy.add',['payment_account'=>$payment_account,'success'=>$success,'error'=>$error,'title'=>'Cards','br1'=>'Cards','br2'=>'Card','br3'=>'Cards','alert'=>'']);
        } else {
            return abort(404, "Not found pharmacy");
        }
    }

    /**
     * @param int|string $pharmacy_id
     */
    public function cardPharmacyAddHandler($pharmacy_id, Request $request, SaveCardOnFile $saveCard, RemoveCardOnFile $removeCard) {
        $pharmacy = Pharmacy::query()->where("id",$pharmacy_id)->first();
        abort_if(empty($pharmacy), 404, "Not found pharmacy");
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        $success = '';
        $type = (string) $request->input('type');
        if (! empty($request->input('remove'))) {
            $error = (string) $removeCard->handle(PharmacyPaymentAccount::query()->where('pharmacy_id', $pharmacy->id)->first());
            if ($error === '') {
                // AutoPay pays from the card on file: without one it is switched off, and the pharmacy is told.
                $autopay = AutoPay::isOn((int) $pharmacy->id);
                AutoPay::turnOff((int) $pharmacy->id);
                $success = 'Payment method removed. It can no longer be charged.'.($autopay ? ' AutoPay was switched off, since it needs a card on file.' : '');
            }
        } elseif ($type === '' || empty($request->input('name')) || empty($request->input('address')) || empty($request->input('zip')) || ($type === 'card' && empty($request->input('card')))) {
            $error = 'All Payment Method input is required.';
        } else {
            $error = (string) $saveCard->handle(
                account: PharmacyPaymentAccount::query()->firstOrNew(['pharmacy_id' => $pharmacy->id]),
                type: $type,
                owner: ['email' => $pharmacy->email, 'phone' => $pharmacy->phone, 'reference' => (string) $pharmacy->id, 'note' => 'Pharmacy #'.$pharmacy->id],
                holder: ['name' => (string) $request->input('name'), 'address' => (string) $request->input('address'), 'zip' => (string) $request->input('zip')],
                cardToken: (string) $request->input('card'),
            );
            if ($error === '' && $type === 'card') {
                $success = 'Payment Method successfully added!';
            }
        }
        $payment_account = PharmacyPaymentAccount::query()->where('pharmacy_id',$pharmacy_id)->first();
        return view('card_pharmacy.add',['payment_account'=>$payment_account,'success'=>$success,'error'=>$error,'title'=>'Cards','br1'=>'Cards','br2'=>'Card','br3'=>'Cards','alert'=>'']);
    }

    /**
     * @param int|string $pharmacy_id
     */
    public function refillPharmacyBalance($pharmacy_id) {
        $pharmacy = Pharmacy::query()->where("id",$pharmacy_id)->first();
        abort_unless(!empty($pharmacy), 403, AccessMessages::NO_PERMISSION);
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        $payment_account = PharmacyPaymentAccount::query()->where('pharmacy_id',$pharmacy_id)->first();
        $success='';
        $error='';
        return view('card_pharmacy.pay',['payment_account'=>$payment_account,'pharmacy'=>$pharmacy,'success'=>$success,'error'=>$error,'title'=>'Cards','br1'=>'Cards','br2'=>'Card','br3'=>'Cards','alert'=>'']);
    }

    /**
     * Adds money to the pharmacy's balance from its saved card, as the Refill box of the billing page does.
     *
     * @param int|string $pharmacy_id
     */
    public function refillPharmacyBalanceHandler(Request $request, $pharmacy_id, RefillPharmacyBalance $refill) {
        $pharmacy = Pharmacy::query()->where("id",$pharmacy_id)->first();
        abort_unless(!empty($pharmacy), 403, AccessMessages::NO_PERMISSION);
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        $payment_account = PharmacyPaymentAccount::query()->where('pharmacy_id',$pharmacy_id)->first();
        $success='';
        $error='';
        $amount = round(floatval($request->input('amount')),2);
        if(!empty($request->input('pay')) && !empty($payment_account) && $amount>0) {
            $error = (string) $refill->handle($pharmacy_id, $amount);
            if ($error === '') {
                return response('<script>window.close();</script><a href="/billing/'.$pharmacy_id.'">Go Back</a> OR Close Window');
            }
        }
        return view('card_pharmacy.pay',['payment_account'=>$payment_account,'pharmacy'=>$pharmacy,'success'=>$success,'error'=>$error,'title'=>'Billing','br1'=>'Billings','br2'=>'List']);
    }

    /**
     * @param int|string $order_id
     */
    public function payCopay($order_id) {
        $order = Order::query()->where('id',$order_id)->first();
        abort_unless(!empty($order), 403, AccessMessages::NO_PERMISSION);
        abort_unless(!in_array($order->statuse_id,[1,5,8,9,10]) && ((Auth::user()->can('admin')) || Auth::user()->hasRole('logist')) && $order->copay>0, 403, AccessMessages::NO_PERMISSION);

        return $this->page(request(), $this->copayPage($order));
    }

    /**
     * Charges the co-pay to the customer's saved card, or saves a card for the customer.
     *
     * @param int|string $order_id
     */
    public function payCopayHandler(Request $request, $order_id, SquarePayments $payments, SaveCardOnFile $saveCard) {
        $order = Order::query()->where('id',$order_id)->first();
        abort_unless(!empty($order), 403, AccessMessages::NO_PERMISSION);
        abort_unless(!in_array($order->statuse_id,[1,5,8,9,10]) && ((Auth::user()->can('admin')) || Auth::user()->hasRole('logist')) && !CopayStatus::isSettled($order->statuse_copay) && $order->copay>0, 403, AccessMessages::NO_PERMISSION);
        $success='';
        $error='';
        if(!empty($request->input('pay'))) {
            // One attempt per order at a time, shared with the customer's app, so the card is not charged twice.
            $refused = Cache::lock('pay-copay:'.$order_id, 120)->get(fn () => $this->chargeCopay($order_id, $payments) ?? true);
            if ($refused === true) {
                return response("<script>window.close();</script>");
            }
            $error = $refused === false ? 'This copay is already being paid.' : $refused;
        } elseif ($request->has('card') || $request->has('name')) {
            $patient = DB::table('users')->where('id',$order->user_id)->first();
            abort_unless(!empty($patient), 403, AccessMessages::NO_PERMISSION);
            [$success, $error] = $this->saveCard($request, $saveCard, PaymentAccount::query()->firstOrNew(['user_id' => $patient->id]), $patient);
        }

        return $this->copayPage($order, $success, $error);
    }

    /**
     * The amount the co-pay page charges: the co-pay and the 4% this page has always added to it.
     */
    public static function copayCharge(float|int|string $copay): float
    {
        return round(floatval($copay) * 1.04, 2);
    }

    /**
     * @return string|null why nothing was charged, or null when the co-pay is paid
     */
    private function chargeCopay(int|string $orderId, SquarePayments $payments): ?string
    {
        // Read again inside the lock: the customer may have paid in the app a moment ago.
        $order = Order::query()->where('id', $orderId)->first();
        if (empty($order) || CopayStatus::isSettled($order->statuse_copay)) {
            return 'This co-pay is already settled.';
        }
        $account = PaymentAccount::query()->where('user_id', $order->user_id)->first();
        if (empty($account) || $account->type != 'card' || empty($account->payment_profile_id)) {
            return 'The customer has no card on file. Add the card below, then pay.';
        }
        $amount = self::copayCharge($order->copay);
        $charge = $payments->charge($account->payment_profile_id, $account->profile_id, $amount, 'Pay Copay #'.$order->id);
        if (! $charge->completed()) {
            return $charge->cardUnknown() ? SquareCharge::CARD_UNKNOWN : ($charge->errors === null ? 'Payment not completed!' : 'Transaction Failed: '.$charge->errors);
        }
        Order::query()->where('id', $orderId)->update(['statuse_copay' => 3]);
        DB::table('payments')->insert(['order_id' => $orderId, 'transaction_id' => $charge->paymentId, 'type' => 'copay']);
        NotHome::copayPaid($orderId, Auth::user(), 'Co-pay charged to the customer\'s saved card from the order page: $'.number_format($amount, 2).'.');

        return null;
    }

    private function copayPage(Order $order, string $success = '', string $error = '') {
        return view('card.pay-copay',[
            'payment_account'=>PaymentAccount::query()->where('user_id',$order->user_id)->first(),
            'holder'=>DB::table('users')->where('id',$order->user_id)->first(),
            'amount'=>self::copayCharge($order->copay),
            'squareScript'=>SquarePayments::script(),
            'order'=>$order,'success'=>$success,'error'=>$error,'title'=>'Billing','br1'=>'Billings','br2'=>'List',
        ]);
    }
}
