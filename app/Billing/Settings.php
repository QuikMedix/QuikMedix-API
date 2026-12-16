<?php

namespace App\Billing;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a Super Admin sets for billing: which parts run by themselves, and the times of the weekly
 * schedule. Kept in billing_settings. A switch nobody has set is as config/billing.php has it
 * (off, unless the server's environment says otherwise); a time nobody has set is the owner's
 * schedule (BillingCalendar::DEFAULTS).
 */
final class Settings
{
    /** The parts that run by themselves, and what each one is called on the page. */
    public const array SWITCHES = [
        'weekly_invoices' => 'Make the weekly invoices by themselves',
        'autopay' => 'Charge the pharmacies on AutoPay by themselves',
        'restrictions' => 'Restrict pharmacies with unpaid invoices, and tell them beforehand',
        'emails' => 'Send the billing e-mails: invoices, notices, receipts, and alerts to the Super Admins',
    ];

    /**
     * Every setting as it is in force.
     *
     * @return array{weekly_invoices: bool, autopay: bool, restrictions: bool, emails: bool, invoice_time: string, charge_time: string, grace_days: int, holidays: bool}
     */
    public static function all(): array
    {
        $saved = self::saved();
        $all = [];
        foreach (array_keys(self::SWITCHES) as $switch) {
            $all[$switch] = array_key_exists($switch, $saved) ? $saved[$switch] === '1' : (bool) config('billing.'.$switch);
        }
        $defaults = BillingCalendar::DEFAULTS;
        $all['invoice_time'] = self::time($saved['invoice_time'] ?? null) ?? $defaults['invoice_time'];
        $all['charge_time'] = self::time($saved['charge_time'] ?? null) ?? $defaults['charge_time'];
        $all['grace_days'] = isset($saved['grace_days']) && ctype_digit((string) $saved['grace_days']) ? min(5, (int) $saved['grace_days']) : $defaults['grace_days'];
        $all['holidays'] = array_key_exists('holidays', $saved) ? $saved['holidays'] === '1' : $defaults['holidays'];

        return $all;
    }

    /**
     * What is saved, read once for a request.
     *
     * @return array<string, ?string>
     */
    private static function saved(): array
    {
        $key = self::class.'.saved';
        if (! app()->bound($key)) {
            $saved = [];
            try {
                $saved = Schema::hasTable('billing_settings') ? DB::table('billing_settings')->pluck('value', 'key')->all() : [];
            } catch (\Throwable $exception) {
                report($exception);
            }
            app()->instance($key, $saved);
        }

        return app($key);
    }

    /** Whether a part runs by itself on this server. */
    public static function on(string $switch): bool
    {
        return (bool) (self::all()[$switch] ?? false);
    }

    /**
     * The rules of the weekly schedule, as BillingCalendar::schedule() takes them.
     *
     * @return array{invoice_time: string, charge_time: string, grace_days: int, holidays: bool}
     */
    public static function rules(): array
    {
        $all = self::all();

        return ['invoice_time' => $all['invoice_time'], 'charge_time' => $all['charge_time'], 'grace_days' => $all['grace_days'], 'holidays' => $all['holidays']];
    }

    /**
     * The schedule of a billing week with the settings in force: when it is invoiced, charged, reminded and restricted.
     *
     * @return array<string, mixed> see BillingCalendar::schedule()
     */
    public static function schedule(DateTimeInterface $weekFrom): array
    {
        return BillingCalendar::schedule($weekFrom, self::rules());
    }

    /**
     * Saves what the settings form sent. Everything is checked first; when something is wrong, nothing is saved.
     *
     * @param  array<string, mixed>  $input  the switches that are ticked (absent means off), invoice_time, charge_time, grace_days, holidays
     * @return string|null what is wrong, or null when it is saved
     */
    public static function save(array $input, ?int $by): ?string
    {
        $values = [];
        foreach (array_keys(self::SWITCHES) as $switch) {
            $values[$switch] = empty($input[$switch]) ? '0' : '1';
        }
        $values['holidays'] = empty($input['holidays']) ? '0' : '1';
        foreach (['invoice_time' => 'The time invoices are made', 'charge_time' => 'The time invoices are due'] as $field => $name) {
            $time = self::time($input[$field] ?? null);
            if ($time === null) {
                return $name.' has to be a time of day like 08:00.';
            }
            $values[$field] = $time;
        }
        $grace = (string) ($input['grace_days'] ?? '');
        if (! ctype_digit($grace) || (int) $grace > 5) {
            return 'The days of grace have to be a number from 0 to 5.';
        }
        $values['grace_days'] = (string) (int) $grace;

        DB::transaction(function () use ($values, $by): void {
            foreach ($values as $key => $value) {
                DB::table('billing_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_by' => $by, 'updated_at' => now()]);
            }
        });
        self::forget();

        return null;
    }

    /** Has the settings read again, after they were changed. */
    public static function forget(): void
    {
        app()->forgetInstance(self::class.'.saved');
    }

    /** "8:00" or "08:00" as "08:00"; null for anything that is not a time of day. */
    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($value), $parts) !== 1) {
            return null;
        }

        return sprintf('%02d:%s', (int) $parts[1], $parts[2]);
    }
}
