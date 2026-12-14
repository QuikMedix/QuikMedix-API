<?php

namespace App\Actions;

use App\Models\Pharmacy;
use App\Models\PharmacyPayment;
use App\Support\SquarePayments;
use Illuminate\Support\Facades\DB;

/**
 * Adds money to a pharmacy's balance by charging its saved card at Square.
 */
final class RefillPharmacyBalance
{
    public function __construct(private SquarePayments $payments) {}

    /**
     * @return string|null what to tell the person when nothing was added, or null when the balance grew
     */
    public function handle(int|string $pharmacyId, float $amount): ?string
    {
        $amount = round($amount, 2);
        if ($amount < 1) {
            return 'Enter a refill amount of at least $1.00.';
        }
        $account = DB::table('payment_pharmacy_accounts')->where('pharmacy_id', $pharmacyId)->first();
        if (! empty($account) && $account->type == 'bank') {
            return 'PAYMENT METHOD BANK ACCOUNT CAN`T REFILL BALANCE.';
        }
        if (empty($account) || $account->type != 'card' || empty($account->payment_profile_id)) {
            return 'PAYMENT METHOD IS EMPTY! PLEASE, ADD YOUR PAYMENT METHOD.';
        }
        $charge = $this->payments->charge($account->payment_profile_id, $account->profile_id, $amount, 'Refill #'.$pharmacyId);
        if (! $charge->completed()) {
            return $charge->failure();
        }
        DB::transaction(function () use ($pharmacyId, $amount, $charge): void {
            PharmacyPayment::query()->insert(['pharmacy_id' => $pharmacyId, 'amount' => $amount, 'transaction_id' => $charge->paymentId, 'type' => 'refill']);
            Pharmacy::query()->where('id', $pharmacyId)->increment('balance', $amount);
        });

        return null;
    }
}
