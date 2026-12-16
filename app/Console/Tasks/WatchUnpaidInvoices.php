<?php

namespace App\Console\Tasks;

use App\Billing\BillingCalendar;
use App\Billing\BillingMailer;
use App\Billing\BillingNotices;
use App\Billing\Restrictions;
use App\Billing\Settings;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every hour, for unpaid weekly invoices (nothing unless config billing.restrictions is switched on):
 *
 * - once an invoice's day to pay has come (Tuesday 10:00 AM New York time for a week invoiced on
 *   Monday) and it is still unpaid, the pharmacy is told;
 * - the business day after (Wednesday, the day of grace), it is reminded;
 * - once its last moment to pay has passed (Thursday 10:00 AM), the pharmacy is told that it is
 *   restricted, unless a Super Admin's override is in force;
 * - once an invoice that restricted a pharmacy is paid, the pharmacy is told that it is restored.
 *
 * Each of these is said once for an invoice, and only the one that fits the hour: an invoice
 * found late is not told the earlier ones as well. Being restricted itself does not depend on this
 * task (App\Billing\Restrictions works it out from the invoices).
 *
 * Scheduled twenty minutes past the hour in routes/console.php, after the hour's AutoPay charges.
 */
class WatchUnpaidInvoices
{
    public function __invoke(): void
    {
        try {
            if (! Restrictions::running() || ! Schema::hasTable('billing_events')) {
                return;
            }
            $now = DateTimeImmutable::createFromInterface(now())->setTimezone(new DateTimeZone(BillingCalendar::TIMEZONE));

            // Paid since it restricted its pharmacy.
            $restored = DB::table('billing_events')->join('billing_invoices', 'billing_invoices.id', '=', 'billing_events.billing_invoice_id')
                ->where('billing_events.kind', BillingNotices::RESTRICTED)->where('billing_invoices.status', 'paid')
                ->orderBy('billing_invoices.id')->select(['billing_invoices.id', 'billing_invoices.pharmacy_id', 'billing_invoices.total'])->get();
            foreach ($restored as $invoice) {
                if (! DB::table('billing_events')->where('billing_invoice_id', $invoice->id)->where('kind', BillingNotices::RESTORED)->exists()) {
                    BillingNotices::say(BillingNotices::RESTORED, $invoice, ['still_restricted' => Restrictions::state((int) $invoice->pharmacy_id, $now)['restricted']]);
                }
            }

            foreach (DB::table('billing_invoices')->where('status', 'open')->where('total', '>', 0)->orderBy('id')->get() as $invoice) {
                $schedule = Settings::schedule(new DateTimeImmutable(substr((string) $invoice->week_from, 0, 10), new DateTimeZone(BillingCalendar::TIMEZONE)));
                $reminderAt = $schedule['reminder_on'] === null ? null : $schedule['reminder_on']->setTime((int) $schedule['charge_at']->format('G'), (int) $schedule['charge_at']->format('i'));
                $kind = match (true) {
                    $now >= $schedule['restrict_at'] => BillingNotices::RESTRICTED,
                    $reminderAt !== null && $now >= $reminderAt => BillingNotices::REMINDER,
                    $now >= $schedule['charge_at'] => BillingNotices::UNPAID,
                    default => null,
                };
                if ($kind === null) {
                    continue;
                }
                // While an override is in force the pharmacy is not restricted, so it is not told that it is.
                if ($kind === BillingNotices::RESTRICTED && Restrictions::state((int) $invoice->pharmacy_id, $now)['override'] !== null) {
                    continue;
                }
                BillingNotices::say($kind, $invoice, ['restrict_at' => $schedule['restrict_at']]);
            }
        } catch (\Throwable $exception) {
            report($exception);
            BillingMailer::alert('Telling pharmacies about unpaid invoices failed', $exception->getMessage());
        }
    }
}
