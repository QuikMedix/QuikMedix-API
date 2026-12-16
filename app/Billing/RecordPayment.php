<?php

namespace App\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes down that a weekly invoice was paid without Square: by check, bank transfer or cash.
 * Done by a Super Admin, with what identifies the payment. Nothing is charged and the prepaid
 * balance is not touched; the invoice is paid from that moment, which also ends a restriction
 * it caused.
 *
 * It takes the same lock as a card payment of the invoice, and an invoice whose card payment
 * has not finished is left alone, so that it is not paid twice.
 */
final class RecordPayment
{
    public const array METHODS = ['check' => 'Check', 'bank' => 'Bank transfer', 'cash' => 'Cash', 'other' => 'Other'];

    /**
     * @return string|null what is wrong, or null when it is written down
     */
    public static function handle(int $invoiceId, string $method, string $reference, ?int $by): ?string
    {
        $reference = trim($reference);
        if (! isset(self::METHODS[$method])) {
            return 'Choose how the invoice was paid.';
        }
        if ($reference === '') {
            return 'Give what identifies the payment: the check number, the transfer reference or a note.';
        }
        if (mb_strlen($reference) > 191) {
            return 'The reference is too long: 191 characters at most.';
        }
        $lock = Cache::lock('billing-pay:'.$invoiceId, 120);
        if (! $lock->get()) {
            return 'This invoice is being paid at this moment. Look again in a minute.';
        }
        try {
            $refused = DB::transaction(function () use ($invoiceId, $method, $reference, $by): ?string {
                $invoice = DB::table('billing_invoices')->where('id', $invoiceId)->first();
                if ($invoice === null) {
                    return 'There is no such invoice.';
                }
                if ($invoice->status === 'paid') {
                    return 'This invoice is paid already.';
                }
                if ($invoice->status !== 'open' || DB::table('billing_payments')->where('billing_invoice_id', $invoiceId)->whereIn('status', ['started', 'pending'])->exists()) {
                    return 'A card payment of this invoice has not finished yet. Wait for it to end before writing down another payment.';
                }
                if (DB::table('billing_invoices')->where('id', $invoiceId)->where('status', 'open')->update(['status' => 'paid', 'paid_at' => now(), 'balance_applied' => 0, 'charged' => 0]) !== 1) {
                    return 'This invoice is paid already.';
                }
                DB::table('billing_payments')->insert(['billing_invoice_id' => $invoiceId, 'pharmacy_id' => $invoice->pharmacy_id, 'kind' => 'offline', 'amount' => $invoice->total, 'balance_applied' => 0,
                    'status' => 'completed', 'method' => $method, 'reference' => $reference, 'created_by' => $by, 'created_at' => now(), 'finished_at' => now()]);
                DB::table('billing_events')->insert(['pharmacy_id' => $invoice->pharmacy_id, 'billing_invoice_id' => $invoiceId, 'kind' => 'recorded_payment',
                    'note' => mb_substr(self::METHODS[$method].': '.$reference, 0, 500), 'created_by' => $by, 'created_at' => now()]);

                return null;
            });
            if ($refused === null) {
                BillingMailer::receipt($invoiceId);
            }

            return $refused;
        } finally {
            $lock->release();
        }
    }

    /** How a payment was made, in words for the pages. */
    public static function how(object $payment): string
    {
        return match ($payment->kind) {
            'autopay' => 'AutoPay',
            'offline' => (self::METHODS[$payment->method ?? ''] ?? 'Payment').', recorded by QuikMedix',
            default => 'Pay Now',
        };
    }
}
