<?php

namespace App\Console\Tasks;

use App\Billing\AutoPay;
use App\Billing\BillingCalendar;
use App\Billing\BillingMailer;
use App\Billing\PayInvoice;
use App\Billing\Settings;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every hour, for weekly invoices:
 *
 * 1. A payment whose answer from Square is not known yet, or that Square has not finished, is
 *    asked about again, so that it ends as paid or as failed. No new charge is made for it.
 * 2. AutoPay (nothing unless config billing.autopay is switched on): once the charge time of the week that just ended has come
 *    (Tuesday 10:00 AM New York time, a business day later after a bank holiday), the week's
 *    unpaid invoice of each pharmacy that turned AutoPay on is paid, balance first and the card
 *    for the rest. Each invoice is tried once by itself: a failed charge is not repeated.
 *    Only the invoices of that week: an older unpaid invoice is never charged by itself.
 */
class ChargeWeeklyInvoices
{
    public function __invoke(): void
    {
        try {
            if (! Schema::hasTable('billing_payments')) {
                return;
            }
            foreach (DB::table('billing_payments')->whereIn('status', ['started', 'pending'])->orderBy('id')->pluck('billing_invoice_id')->unique() as $invoiceId) {
                PayInvoice::handle((int) $invoiceId);
            }

            if (! Settings::on('autopay')) {
                return;
            }
            $now = DateTimeImmutable::createFromInterface(now())->setTimezone(new DateTimeZone(BillingCalendar::TIMEZONE));
            $week = BillingCalendar::lastClosedWeek($now);
            if ($now < Settings::schedule($week['from'])['charge_at']) {
                return;
            }
            foreach (DB::table('billing_invoices')->where('week_from', $week['from']->format('Y-m-d'))->where('status', 'open')->orderBy('id')->get() as $invoice) {
                if (AutoPay::isOn((int) $invoice->pharmacy_id) && ! DB::table('billing_payments')->where('billing_invoice_id', $invoice->id)->where('kind', 'autopay')->exists()) {
                    $result = PayInvoice::handle((int) $invoice->id, 'autopay');
                    if (in_array($result['outcome'], [PayInvoice::FAILED, PayInvoice::NO_CARD, PayInvoice::UNKNOWN], true)) {
                        BillingMailer::alert('AutoPay could not pay invoice #'.$invoice->id.' of pharmacy #'.$invoice->pharmacy_id, $result['message']);
                    }
                }
            }
        } catch (\Throwable $exception) {
            report($exception);
            BillingMailer::alert('Charging the weekly invoices failed', $exception->getMessage());
        }
    }
}
