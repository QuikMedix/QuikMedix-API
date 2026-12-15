<?php

namespace App\Billing;

/**
 * What a pharmacy's invoice for one billing week comes to, worked out from what happened in it.
 *
 * - Each attempt at the door inside the week is a line with its own charge. An order from before
 *   attempts were written down is one line, on the day it finished, with the order's price.
 * - What was already billed is left out and listed apart with the reason, so nothing is charged twice.
 * - A co-pay QuikMedix collected is taken off the pharmacy's invoice when the pharmacy is set up
 *   that way; the invoice never goes below zero.
 * - The pharmacy's prepaid balance is used first; what is left is what is to be paid.
 *
 * Only arithmetic: nothing is read or written here. Money is counted in cents.
 */
final class InvoiceDraft
{
    /**
     * @param  array{id: int, name: string, copay_bill: bool, balance: float}  $pharmacy
     * @param  list<array{order_id: int, kind: string, number: ?int, outcome: ?string, at: string, service: string, charge: ?float, covered: ?string}>  $charges  kind is "attempt" or "order"; a null charge is one not priced yet; covered says why it is already billed, or is null
     * @param  list<array{order_id: int, amount: float, at: string, covered: ?string}>  $copays  co-pays collected for the pharmacy
     * @return array{pharmacy: array{id: int, name: string, copay_bill: bool, balance: float}, lines: list<array<string, mixed>>, already_billed: list<array<string, mixed>>, unpriced: list<array<string, mixed>>, credits: list<array<string, mixed>>, orders: int, attempts: int, charges: float, already_billed_charges: float, copay_credit: float, total: float, balance_applied: float, due: float}
     */
    public static function build(array $pharmacy, array $charges, array $copays): array
    {
        $lines = $alreadyBilled = $unpriced = [];
        $cents = $alreadyCents = 0;
        foreach ($charges as $charge) {
            if ($charge['covered'] !== null) {
                $alreadyBilled[] = $charge;
                $alreadyCents += self::cents($charge['charge']);

                continue;
            }
            if ($charge['charge'] === null) {
                $unpriced[] = $charge;
            }
            $lines[] = $charge;
            $cents += self::cents($charge['charge']);
        }

        // A co-pay is credited with its order: one whose order is already billed was credited there.
        $credits = [];
        $creditCents = 0;
        foreach ($pharmacy['copay_bill'] ? $copays : [] as $copay) {
            if ($copay['covered'] === null && self::cents($copay['amount']) > 0) {
                $credits[] = $copay;
                $creditCents += self::cents($copay['amount']);
            }
        }

        $totalCents = max(0, $cents - $creditCents);
        $balanceCents = min(max(0, self::cents($pharmacy['balance'])), $totalCents);

        return [
            'pharmacy' => $pharmacy,
            'lines' => $lines,
            'already_billed' => $alreadyBilled,
            'unpriced' => $unpriced,
            'credits' => $credits,
            'orders' => count(array_unique(array_column($lines, 'order_id'))),
            'attempts' => count($lines),
            'charges' => self::dollars($cents),
            'already_billed_charges' => self::dollars($alreadyCents),
            'copay_credit' => self::dollars($creditCents),
            'total' => self::dollars($totalCents),
            'balance_applied' => self::dollars($balanceCents),
            'due' => self::dollars($totalCents - $balanceCents),
        ];
    }

    private static function dollars(int $cents): float
    {
        return round($cents / 100, 2);
    }

    private static function cents(float|int|string|null $dollars): int
    {
        return (int) round(((float) $dollars) * 100);
    }
}
