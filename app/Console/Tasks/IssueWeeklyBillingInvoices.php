<?php

namespace App\Console\Tasks;

use App\Billing\BillingCalendar;
use App\Billing\BillingMailer;
use App\Billing\IssueWeekInvoices;
use App\Billing\Settings;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Makes the weekly invoices of the billing week that just ended, once its invoice time has come:
 * Monday 8:00 AM New York time, or the next business day when the banks are closed that Monday.
 * Does nothing unless that is switched on (config billing.weekly_invoices): until then they are
 * made by hand with "php artisan quikmedix:billing-issue".
 *
 * Scheduled every hour in routes/console.php: an hour the server missed is made up by the next
 * one, and an invoice that is there already is not made again.
 */
class IssueWeeklyBillingInvoices
{
    public function __invoke(): void
    {
        if (! IssueWeekInvoices::automatic()) {
            return;
        }
        try {
            $now = DateTimeImmutable::createFromInterface(now())->setTimezone(new DateTimeZone(BillingCalendar::TIMEZONE));
            $week = BillingCalendar::lastClosedWeek($now);
            if ($now >= Settings::schedule($week['from'])['invoice_at']) {
                IssueWeekInvoices::handle($week['from'], $week['to']);
            }
        } catch (\Throwable $exception) {
            report($exception);
            BillingMailer::alert('Making the weekly invoices failed', $exception->getMessage());
        }
    }
}
