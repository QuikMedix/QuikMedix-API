<?php

namespace App\Billing;

use Illuminate\Support\Facades\DB;

/**
 * A pharmacy's choice to have its weekly invoices paid by themselves. It is the pharmacy's to
 * turn on and off; turning it on needs a saved card, and records who did it and when.
 */
final class AutoPay
{
    public const string NEEDS_CARD = 'AutoPay charges a saved card. Add a card as the payment method first.';

    public static function isOn(int $pharmacyId): bool
    {
        return (bool) DB::table('billing_accounts')->where('pharmacy_id', $pharmacyId)->value('autopay');
    }

    /** The pharmacy's saved card, or null when it has none (no payment method, or a bank account). */
    public static function card(int $pharmacyId): ?object
    {
        $account = DB::table('payment_pharmacy_accounts')->where('pharmacy_id', $pharmacyId)->first();

        return $account !== null && $account->type === 'card' && ! empty($account->payment_profile_id) ? $account : null;
    }

    /**
     * @param  int|null  $by  the user who authorized it
     * @return string|null why it was not turned on, or null when it is on
     */
    public static function turnOn(int $pharmacyId, ?int $by): ?string
    {
        if (self::card($pharmacyId) === null) {
            return self::NEEDS_CARD;
        }
        if (! self::isOn($pharmacyId)) {
            DB::table('billing_accounts')->updateOrInsert(['pharmacy_id' => $pharmacyId], ['autopay' => true, 'autopay_since' => now(), 'autopay_by' => $by, 'updated_at' => now()]);
        }

        return null;
    }

    public static function turnOff(int $pharmacyId): void
    {
        if (self::isOn($pharmacyId)) {
            DB::table('billing_accounts')->where('pharmacy_id', $pharmacyId)->update(['autopay' => false, 'autopay_since' => null, 'autopay_by' => null, 'updated_at' => now()]);
        }
    }
}
