<?php

namespace App\Billing;

use Illuminate\Support\Facades\DB;

/**
 * Money that came in for weekly invoices, for the income figures of the dashboard: what was
 * charged to a card and completed, and what a Super Admin wrote down as paid by check, transfer
 * or cash. The part of an invoice that the prepaid balance covered is not counted here: that
 * money came in when the balance was refilled, and is counted then.
 */
final class Income
{
    /**
     * @param  callable(\Illuminate\Database\Query\Builder, string): mixed  $period  narrows the query to a period by the given column
     * @param  int|string|null  $zoneId  only the pharmacies of this zone
     */
    public static function fromWeeklyInvoices(callable $period, int|string|null $zoneId = null): float
    {
        try {
            $query = DB::table('billing_payments')->where('billing_payments.status', 'completed');
            $period($query, 'billing_payments.finished_at');
            if (! empty($zoneId)) {
                $query->join('pharmacys', 'pharmacys.id', '=', 'billing_payments.pharmacy_id')->where('pharmacys.zone_id', $zoneId);
            }

            return (float) $query->sum('billing_payments.amount');
        } catch (\Throwable $exception) {
            // The dashboard is shown without this part rather than not at all.
            report($exception);

            return 0.0;
        }
    }
}
