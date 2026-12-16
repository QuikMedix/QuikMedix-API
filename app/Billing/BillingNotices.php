<?php

namespace App\Billing;

use App\Support\Notifications;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * What a pharmacy is told about an unpaid weekly invoice, each thing once for an invoice
 * (billing_events holds what was said and when): that it is unpaid, the reminder, that the
 * account is restricted, and that it is restored.
 *
 * Told as a notification in the portal to the pharmacy's own active accounts, and by e-mail
 * when the billing e-mails are switched on (BillingMailer).
 */
final class BillingNotices
{
    public const string UNPAID = 'unpaid';

    public const string REMINDER = 'reminder';

    public const string RESTRICTED = 'restricted';

    public const string RESTORED = 'restored';

    /**
     * Says it once: writes it down, and tells the pharmacy only when it was not written down before.
     *
     * @param  object  $invoice  the billing_invoices row
     * @param  array{restrict_at?: \DateTimeInterface, still_restricted?: bool}  $about
     * @return bool whether it was said now
     */
    public static function say(string $kind, object $invoice, array $about = []): bool
    {
        try {
            DB::table('billing_events')->insert(['pharmacy_id' => $invoice->pharmacy_id, 'billing_invoice_id' => $invoice->id, 'kind' => $kind, 'created_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        [$title, $body] = self::words($kind, $invoice, $about);
        try {
            $accounts = DB::table('users')->where('pharmacy_id', $invoice->pharmacy_id)->where('role', 'medic')->where('isactive', 1)->where('isblocked', 0)->orderBy('id')->pluck('id')->all();
            if ($accounts !== []) {
                Notifications::send_push_web($accounts, $title, $body, '/billing/'.$invoice->pharmacy_id, 'billing');
            }
        } catch (\Throwable $exception) {
            // It is written down and shown on the billing page either way.
            report($exception);
        }
        // And by e-mail, when the billing e-mails are switched on.
        BillingMailer::notice($kind, $invoice, $about);

        return true;
    }

    /**
     * @param  array{restrict_at?: \DateTimeInterface, still_restricted?: bool}  $about
     * @return array{0: string, 1: string} the title and the text
     */
    public static function words(string $kind, object $invoice, array $about = []): array
    {
        $number = 'Invoice #'.$invoice->id;
        $amount = '$'.number_format((float) $invoice->total, 2);
        $by = isset($about['restrict_at']) ? $about['restrict_at']->format('l, F j, g:i A') : 'its last day to pay';
        $paused = 'new orders, bulk uploads and pickup requests are paused until it is paid';

        return match ($kind) {
            self::UNPAID => ["$number is unpaid", "$number ($amount) is due. Pay it by $by New York time to keep placing orders."],
            self::REMINDER => ["Reminder: $number is still unpaid", "Pay $amount by $by New York time. After that, $paused."],
            self::RESTRICTED => ['Account restricted', "$number ($amount) was not paid by $by New York time: $paused."],
            self::RESTORED => empty($about['still_restricted'])
                ? ['Account restored', "$number is paid. You can place orders again."]
                : ["$number is paid", "$number is paid. Another invoice is still unpaid, so ordering stays paused until it is paid too."],
            default => [$number, $number],
        };
    }
}
