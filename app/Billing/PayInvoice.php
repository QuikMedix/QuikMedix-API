<?php

namespace App\Billing;

use App\Support\SquareCharge;
use App\Support\SquarePayments;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Pays a weekly invoice: the pharmacy's prepaid balance first, its saved card at Square for the rest.
 *
 * What keeps a pharmacy from being charged twice:
 * - One payment of an invoice runs at a time, and a paid invoice is not paid again.
 * - Before Square is asked, the attempt is written down with the key Square is given and the
 *   balance it uses is set aside. If the server stops before Square's answer is kept, the next
 *   call asks Square again with the same key: Square answers with the payment it made and
 *   charges nothing more.
 * - While Square has a payment that it has not finished, no other charge is made; Square is
 *   asked how that one ended.
 * - An invoice is marked paid only on Square's word that the payment completed (or when the
 *   balance covers it whole). A refused charge gives the set-aside balance back.
 *
 * Every attempt is kept in billing_payments, whatever came of it.
 */
final class PayInvoice
{
    public const string PAID = 'paid';

    public const string ALREADY_PAID = 'already_paid';

    /** Square has the payment and has not finished it. */
    public const string PROCESSING = 'processing';

    public const string FAILED = 'failed';

    public const string NO_CARD = 'no_card';

    /** Another payment of this invoice, or of this pharmacy's balance, is under way. */
    public const string BUSY = 'busy';

    /** Square did not answer: whether it charged is not known yet, and is asked again by the next call. */
    public const string UNKNOWN = 'unknown';

    public const string MISSING = 'missing';

    /**
     * @param  string  $kind  "manual" when a person pays, "autopay" when the schedule does
     * @param  int|null  $by  the user who pays; null for the schedule
     * @return array{outcome: string, message: string, balance_applied: float, charged: float}
     */
    public static function handle(int $invoiceId, string $kind = 'manual', ?int $by = null): array
    {
        $lock = Cache::lock('billing-pay:'.$invoiceId, 120);
        if (! $lock->get()) {
            return self::said(self::BUSY, 'This invoice is being paid at this moment. Look again in a minute.');
        }
        try {
            $result = self::pay($invoiceId, $kind, $by);
            // The receipt once it is paid; a charge AutoPay could not make, since nobody was there to see it. (Sent only with the billing e-mails switched on.)
            if ($result['outcome'] === self::PAID) {
                BillingMailer::receipt($invoiceId);
            } elseif ($kind === 'autopay' && in_array($result['outcome'], [self::FAILED, self::NO_CARD], true)) {
                BillingMailer::autopayFailed($invoiceId, $result['message']);
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /** @return array{outcome: string, message: string, balance_applied: float, charged: float} */
    private static function pay(int $invoiceId, string $kind, ?int $by): array
    {
        $invoice = DB::table('billing_invoices')->where('id', $invoiceId)->first();
        if ($invoice === null) {
            return self::said(self::MISSING, 'There is no such invoice.');
        }
        if ($invoice->status === 'paid') {
            return self::said(self::ALREADY_PAID, 'This invoice is paid already.', (float) $invoice->balance_applied, (float) $invoice->charged);
        }
        $payments = app(SquarePayments::class);
        $card = AutoPay::card((int) $invoice->pharmacy_id);

        // An attempt that did not come to an end is finished first; no new charge is made beside it.
        $open = DB::table('billing_payments')->where('billing_invoice_id', $invoiceId)->whereIn('status', ['started', 'pending'])->orderByDesc('id')->first();
        if ($open !== null && $open->status === 'pending') {
            $status = $payments->status((string) $open->square_payment_id);
            if ($status === null || $status === 'PENDING') {
                return self::said(self::PROCESSING, 'The payment is still being processed by the payment service. Nothing more is charged meanwhile.', (float) $open->balance_applied, (float) $open->amount);
            }

            return self::settle($invoice, $open, new SquareCharge((string) $open->square_payment_id, $status));
        }
        if ($open !== null) {
            if ($card === null) {
                // The card was taken off before the answer was known: Square is not asked again, and the balance comes back.
                return self::settle($invoice, $open, new SquareCharge(errors: 'The saved card is no longer on file.'));
            }

            return self::charge($invoice, $open, $card, $payments);
        }

        $total = self::cents($invoice->total);
        $balance = max(0, self::cents(DB::table('pharmacys')->where('id', $invoice->pharmacy_id)->value('balance')));
        $applied = min($balance, $total);
        $toCard = $total - $applied;
        $attempt = ['billing_invoice_id' => $invoiceId, 'pharmacy_id' => $invoice->pharmacy_id, 'kind' => $kind, 'amount' => $toCard / 100, 'created_by' => $by, 'created_at' => now()];
        if ($toCard > 0 && $card === null) {
            $why = 'There is no card on file to charge '.self::money($toCard).'. Add a card as the payment method, then pay.';
            DB::table('billing_payments')->insert($attempt + ['balance_applied' => 0, 'status' => 'failed', 'error' => $why, 'finished_at' => now()]);

            return self::said(self::NO_CARD, $why);
        }

        // Set the balance aside and write the attempt down, before anything is asked of Square.
        $key = 'weekly-'.$invoiceId.'-'.bin2hex(random_bytes(8));
        $paymentId = DB::transaction(function () use ($invoice, $attempt, $applied, $toCard, $key): ?int {
            if ($applied > 0 && DB::table('pharmacys')->where('id', $invoice->pharmacy_id)->where('balance', '>=', $applied / 100 - 0.005)->decrement('balance', $applied / 100) === 0) {
                return null;
            }
            $id = (int) DB::table('billing_payments')->insertGetId($attempt + ['balance_applied' => $applied / 100, 'idempotency_key' => $toCard > 0 ? $key : null,
                'status' => $toCard > 0 ? 'started' : 'completed', 'finished_at' => $toCard > 0 ? null : now()]);
            if ($toCard === 0) {
                DB::table('billing_invoices')->where('id', $invoice->id)->update(['status' => 'paid', 'balance_applied' => $applied / 100, 'charged' => 0, 'paid_at' => now()]);
            }

            return $id;
        });
        if ($paymentId === null) {
            return self::said(self::BUSY, 'The prepaid balance changed at this moment. Nothing was charged; pay again.');
        }
        if ($toCard === 0) {
            return self::said(self::PAID, 'Paid from the prepaid balance. No card was charged.', $applied / 100, 0.0);
        }

        return self::charge($invoice, DB::table('billing_payments')->where('id', $paymentId)->first(), $card, $payments);
    }

    /**
     * Asks Square for the charge of an attempt, by the attempt's own key.
     *
     * @return array{outcome: string, message: string, balance_applied: float, charged: float}
     */
    private static function charge(object $invoice, object $attempt, object $card, SquarePayments $payments): array
    {
        try {
            $charge = $payments->charge((string) $card->payment_profile_id, $card->profile_id, (float) $attempt->amount, 'Weekly invoice #'.$invoice->id, (string) $attempt->idempotency_key);
        } catch (\Throwable $exception) {
            report($exception);

            return self::said(self::UNKNOWN, 'The payment service did not answer. Nothing more is charged until its answer is known; it is asked again shortly.', (float) $attempt->balance_applied, (float) $attempt->amount);
        }

        return self::settle($invoice, $attempt, $charge);
    }

    /**
     * Keeps what Square said of an attempt.
     *
     * @return array{outcome: string, message: string, balance_applied: float, charged: float}
     */
    private static function settle(object $invoice, object $attempt, SquareCharge $charge): array
    {
        $applied = (float) $attempt->balance_applied;
        $amount = (float) $attempt->amount;
        if ($charge->completed()) {
            DB::transaction(function () use ($invoice, $attempt, $charge, $applied, $amount): void {
                DB::table('billing_payments')->where('id', $attempt->id)->update(['status' => 'completed', 'square_payment_id' => $charge->paymentId, 'error' => null, 'finished_at' => now()]);
                DB::table('billing_invoices')->where('id', $invoice->id)->update(['status' => 'paid', 'balance_applied' => $applied, 'charged' => $amount, 'paid_at' => now()]);
            });

            return self::said(self::PAID, 'Paid: '.self::money(self::cents($amount)).' charged to the card'.($applied > 0 ? ' and '.self::money(self::cents($applied)).' from the prepaid balance' : '').'.', $applied, $amount);
        }
        if ($charge->status === 'PENDING') {
            DB::transaction(function () use ($invoice, $attempt, $charge): void {
                DB::table('billing_payments')->where('id', $attempt->id)->update(['status' => 'pending', 'square_payment_id' => $charge->paymentId]);
                DB::table('billing_invoices')->where('id', $invoice->id)->update(['status' => 'processing']);
            });

            return self::said(self::PROCESSING, 'The payment is being processed by the payment service. Nothing more is charged meanwhile.', $applied, $amount);
        }

        $why = $charge->errors === null && $charge->status !== null ? 'The payment did not go through ('.strtolower($charge->status).').' : $charge->failure();
        DB::transaction(function () use ($invoice, $attempt, $charge, $applied, $why): void {
            DB::table('billing_payments')->where('id', $attempt->id)->update(['status' => 'failed', 'square_payment_id' => $charge->paymentId ?? $attempt->square_payment_id, 'error' => $why, 'finished_at' => now()]);
            if ($applied > 0) {
                DB::table('pharmacys')->where('id', $invoice->pharmacy_id)->increment('balance', $applied);
            }
            DB::table('billing_invoices')->where('id', $invoice->id)->update(['status' => 'open']);
        });

        return self::said(self::FAILED, $why);
    }

    /** @return array{outcome: string, message: string, balance_applied: float, charged: float} */
    private static function said(string $outcome, string $message, float $applied = 0.0, float $charged = 0.0): array
    {
        return ['outcome' => $outcome, 'message' => $message, 'balance_applied' => round($applied, 2), 'charged' => round($charged, 2)];
    }

    private static function cents(float|int|string|null $dollars): int
    {
        return (int) round(((float) $dollars) * 100);
    }

    private static function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}
