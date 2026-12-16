<?php

namespace App\Billing;

use App\Mail\BillingMail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The e-mails of weekly billing, from the billing address: the invoice when it is made, the
 * notices about an unpaid one (unpaid, reminder, restricted, restored), the receipt when it is
 * paid, a failed AutoPay charge, and an alert to the Super Admins when something that runs by
 * itself fails.
 *
 * Off unless switched on (the "emails" switch of App\Billing\Settings): until then nothing is
 * sent to anyone. An e-mail that cannot be sent never stops billing: the failure is reported and
 * the work goes on. The invoice and the receipt are sent once for an invoice (billing_events).
 */
final class BillingMailer
{
    public static function running(): bool
    {
        return Settings::on('emails');
    }

    /** The invoice, when it is made. */
    public static function invoice(int $invoiceId): void
    {
        self::guarded(function () use ($invoiceId): void {
            $invoice = DB::table('billing_invoices')->where('id', $invoiceId)->first();
            if ($invoice === null || ! self::once($invoice, 'email_invoice')) {
                return;
            }
            $schedule = Settings::schedule(self::day($invoice->week_from));
            $lines = ['Your invoice for deliveries from '.self::day($invoice->week_from)->format('l, F j').' to '.self::day($invoice->week_to)->format('l, F j, Y').' is ready.',
                'Delivery charges: '.self::money($invoice->charges).'.'];
            if ((float) $invoice->copay_credit > 0) {
                $lines[] = 'Co-pays collected for you: -'.self::money($invoice->copay_credit).'.';
            }
            $lines[] = 'Invoice total: '.self::money($invoice->total).'.';
            $due = $schedule['charge_at']->format('l, F j, g:i A');
            $lines[] = Settings::on('autopay') && AutoPay::isOn((int) $invoice->pharmacy_id)
                ? "AutoPay is on: it is paid by itself on $due, your prepaid balance first and the card on file for the rest."
                : "Please pay it by $due. Your prepaid balance is used first, and the card on file for the rest.";
            if (Settings::on('restrictions')) {
                $lines[] = 'If it is still unpaid on '.$schedule['restrict_at']->format('l, F j, g:i A').', new orders, bulk uploads and pickup requests are paused until it is paid.';
            }
            self::send(self::pharmacy((int) $invoice->pharmacy_id), 'Invoice #'.$invoice->id.': '.self::money($invoice->total).' for '.self::week($invoice), $lines, self::link($invoice), (float) $invoice->total > 0 ? 'View and pay the invoice' : 'View the invoice');
        });
    }

    /** The receipt, when an invoice is paid. */
    public static function receipt(int $invoiceId): void
    {
        self::guarded(function () use ($invoiceId): void {
            $invoice = DB::table('billing_invoices')->where('id', $invoiceId)->first();
            if ($invoice === null || $invoice->status !== 'paid' || ! self::once($invoice, 'email_receipt')) {
                return;
            }
            $lines = ['Invoice #'.$invoice->id.' ('.self::money($invoice->total).') for '.self::week($invoice).' is paid. Thank you.'];
            $recorded = DB::table('billing_payments')->where('billing_invoice_id', $invoice->id)->where('kind', 'offline')->where('status', 'completed')->orderByDesc('id')->first();
            if ($recorded !== null) {
                $lines[] = 'Paid by '.strtolower(RecordPayment::METHODS[$recorded->method] ?? 'other means').' ('.$recorded->reference.').';
            } else {
                if ((float) $invoice->charged > 0) {
                    $lines[] = self::money($invoice->charged).' charged to the card on file.';
                }
                if ((float) $invoice->balance_applied > 0) {
                    $lines[] = self::money($invoice->balance_applied).' from your prepaid balance.';
                }
            }
            self::send(self::pharmacy((int) $invoice->pharmacy_id), 'Receipt: invoice #'.$invoice->id.' is paid', $lines, self::link($invoice), 'View the invoice');
        });
    }

    /** An AutoPay charge that did not go through. AutoPay does not try the invoice again. */
    public static function autopayFailed(int $invoiceId, string $why): void
    {
        self::guarded(function () use ($invoiceId, $why): void {
            $invoice = DB::table('billing_invoices')->where('id', $invoiceId)->first();
            if ($invoice === null) {
                return;
            }
            $lines = ['We tried to pay invoice #'.$invoice->id.' ('.self::money($invoice->total).') for '.self::week($invoice).' automatically, and the payment did not go through.',
                'What the payment service said: '.mb_substr($why, 0, 300),
                'Please pay it with Pay Now, or update the card on file first. AutoPay does not try this invoice again.'];
            if (Settings::on('restrictions')) {
                $lines[] = 'If it is still unpaid on '.Restrictions::restrictAt($invoice)->format('l, F j, g:i A').', new orders, bulk uploads and pickup requests are paused until it is paid.';
            }
            self::send(self::pharmacy((int) $invoice->pharmacy_id), 'AutoPay could not pay invoice #'.$invoice->id, $lines, self::link($invoice), 'Pay the invoice');
        });
    }

    /**
     * A notice about an unpaid invoice, in the words the portal uses (BillingNotices). Said once by BillingNotices::say().
     *
     * @param  array<string, mixed>  $about
     */
    public static function notice(string $kind, object $invoice, array $about = []): void
    {
        self::guarded(function () use ($kind, $invoice, $about): void {
            [$title, $body] = BillingNotices::words($kind, $invoice, $about);
            self::send(self::pharmacy((int) $invoice->pharmacy_id), $title, [$body], url('/billing/'.$invoice->pharmacy_id), $kind === BillingNotices::RESTORED ? 'Open billing' : 'Pay the invoice');
        });
    }

    /** Tells the Super Admins that something that runs by itself failed. */
    public static function alert(string $what, string $details): void
    {
        self::guarded(function () use ($what, $details): void {
            self::send(self::superAdmins(), 'Billing needs attention: '.$what, [$what.'.', mb_substr($details, 0, 600), 'Nothing is retried by e-mail: look at the Billing page.'], url('/billing-admin'), 'Open the Billing page');
        });
    }

    /** Runs one e-mail's work when e-mails are on; whatever goes wrong in it is reported and goes no further. */
    private static function guarded(callable $work): void
    {
        try {
            if (self::running()) {
                $work();
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  list<string>  $to
     * @param  list<string>  $lines
     */
    private static function send(array $to, string $subject, array $lines, ?string $url, ?string $button): void
    {
        if ($to === []) {
            return;
        }
        Mail::to($to)->send(new BillingMail($subject, $lines, $url, $button));
    }

    /** Whether this is the first time this e-mail is sent for the invoice; written down so that it is the only time. */
    private static function once(object $invoice, string $kind): bool
    {
        try {
            DB::table('billing_events')->insert(['pharmacy_id' => $invoice->pharmacy_id, 'billing_invoice_id' => $invoice->id, 'kind' => $kind, 'created_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Where a pharmacy's billing e-mails go: its own address, or without a usable one the addresses of its active staff accounts.
     *
     * @return list<string>
     */
    public static function pharmacy(int $pharmacyId): array
    {
        $own = trim((string) DB::table('pharmacys')->where('id', $pharmacyId)->value('email'));
        if (filter_var($own, FILTER_VALIDATE_EMAIL) !== false) {
            return [$own];
        }

        return self::valid(DB::table('users')->where('pharmacy_id', $pharmacyId)->where('role', 'medic')->where('isactive', 1)->where('isblocked', 0)->orderBy('id')->pluck('email')->all());
    }

    /**
     * Where alerts go: the addresses in BILLING_ALERT_EMAIL (separated by commas), or without any the active Super Admin accounts.
     *
     * @return list<string>
     */
    public static function superAdmins(): array
    {
        $named = self::valid(explode(',', (string) config('billing.alert_address')));

        return $named !== [] ? $named : self::valid(DB::table('users')->where('role', 'superadmin')->where('isactive', 1)->where('isblocked', 0)->orderBy('id')->pluck('email')->all());
    }

    /**
     * @param  array<int, mixed>  $addresses
     * @return list<string>
     */
    private static function valid(array $addresses): array
    {
        return array_values(array_unique(array_filter(array_map(fn (mixed $address): string => trim((string) $address), $addresses), fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)));
    }

    private static function link(object $invoice): string
    {
        return url('/billing/'.$invoice->pharmacy_id.'/weekly/'.$invoice->id);
    }

    private static function week(object $invoice): string
    {
        return self::day($invoice->week_from)->format('M j').' – '.self::day($invoice->week_to)->format('M j, Y');
    }

    private static function day(mixed $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable(substr((string) $date, 0, 10), new \DateTimeZone(BillingCalendar::TIMEZONE));
    }

    private static function money(mixed $dollars): string
    {
        return '$'.number_format((float) $dollars, 2);
    }
}
