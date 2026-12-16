<?php

namespace App\Billing;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A pharmacy with an unpaid weekly invoice is restricted once the invoice's last day to pay has
 * passed: Thursday 10:00 AM New York time for a week invoiced on Monday (BillingCalendar), a
 * business day later for each bank holiday in between. Restricted, it cannot make new orders,
 * upload orders in bulk or ask for pickups; everything else stays open, so that it can pay.
 *
 * Nothing is stored about being restricted: it is worked out from the invoices each time, so
 * paying the invoice restores the account in that moment. A Super Admin can lift the restriction
 * for a time, with a reason (billing_overrides).
 *
 * Off unless switched on (config billing.restrictions): until then no pharmacy is restricted.
 */
final class Restrictions
{
    /** Whether unpaid invoices restrict accounts on this server. */
    public static function running(): bool
    {
        return (bool) config('billing.restrictions') && Schema::hasTable('billing_overrides') && Schema::hasTable('billing_invoices');
    }

    /** Whether the pharmacy may not make new orders now. */
    public static function active(int $pharmacyId): bool
    {
        return self::running() && self::state($pharmacyId)['restricted'];
    }

    /**
     * Where a pharmacy stands.
     *
     * @return array{
     *     running: bool, restricted: bool, overdue: bool, invoice: ?object, restrict_at: ?DateTimeImmutable,
     *     unpaid: list<object>, override: ?object
     * }
     *     overdue: an unpaid invoice's last day to pay has passed (restricted, unless an override is in force);
     *     invoice: the unpaid invoice that restricts first, with restrict_at, its last moment to pay;
     *     unpaid: every unpaid invoice, oldest first, each with its restrict_at; override: the one in force
     */
    public static function state(int $pharmacyId, ?DateTimeInterface $at = null): array
    {
        $now = DateTimeImmutable::createFromInterface($at ?? now())->setTimezone(new DateTimeZone(BillingCalendar::TIMEZONE));
        $state = ['running' => self::running(), 'restricted' => false, 'overdue' => false, 'invoice' => null, 'restrict_at' => null, 'unpaid' => [], 'override' => null];
        if (! $state['running']) {
            return $state;
        }

        // Unpaid means open: an invoice whose payment Square has not finished yet is being paid.
        $unpaid = DB::table('billing_invoices')->where('pharmacy_id', $pharmacyId)->where('status', 'open')->where('total', '>', 0)->orderBy('week_from')->orderBy('id')->get()->all();
        foreach ($unpaid as $invoice) {
            $invoice->restrict_at = self::restrictAt($invoice);
        }
        usort($unpaid, fn (object $a, object $b): int => [$a->restrict_at, (int) $a->id] <=> [$b->restrict_at, (int) $b->id]);
        $state['unpaid'] = $unpaid;
        $state['invoice'] = $unpaid[0] ?? null;
        $state['restrict_at'] = $state['invoice']->restrict_at ?? null;
        $state['overdue'] = $state['restrict_at'] !== null && $now >= $state['restrict_at'];
        $state['override'] = self::overrideInForce($pharmacyId, $now);
        $state['restricted'] = $state['overdue'] && $state['override'] === null;

        return $state;
    }

    /** How long is left until a moment, in words for the billing page: "1 day 22 hours", "3 hours 5 minutes", "12 minutes". */
    public static function timeLeft(DateTimeInterface $until, ?DateTimeInterface $at = null): string
    {
        $minutes = max(0, intdiv($until->getTimestamp() - ($at ?? now())->getTimestamp(), 60));
        $counted = fn (int $count, string $unit): string => $count.' '.$unit.($count === 1 ? '' : 's');
        [$days, $hours, $rest] = [intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60];

        return match (true) {
            $days > 0 => $counted($days, 'day').($hours > 0 ? ' '.$counted($hours, 'hour') : ''),
            $hours > 0 => $counted($hours, 'hour').($rest > 0 ? ' '.$counted($rest, 'minute') : ''),
            default => $counted($rest, 'minute'),
        };
    }

    /** The last moment to pay an invoice before its pharmacy is restricted. */
    public static function restrictAt(object $invoice): DateTimeImmutable
    {
        return BillingCalendar::schedule(new DateTimeImmutable(substr((string) $invoice->week_from, 0, 10), new DateTimeZone(BillingCalendar::TIMEZONE)))['restrict_at'];
    }

    /**
     * Lifts a pharmacy's restriction until a moment, for a reason. An override in force is ended first:
     * a pharmacy has one at a time.
     *
     * @return string|null what is wrong with it, or null when it is in force
     */
    public static function override(int $pharmacyId, string $reason, DateTimeInterface $until, ?int $by): ?string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return 'Give the reason for lifting the restriction.';
        }
        if (mb_strlen($reason) > 500) {
            return 'The reason is too long: 500 characters at most.';
        }
        if ($until <= now()) {
            return 'The end of the override has to be in the future.';
        }
        $until = DateTimeImmutable::createFromInterface($until)->setTimezone(new DateTimeZone((string) config('app.timezone')));
        DB::transaction(function () use ($pharmacyId, $reason, $until, $by): void {
            self::endOverride($pharmacyId, $by, false);
            DB::table('billing_overrides')->insert(['pharmacy_id' => $pharmacyId, 'reason' => $reason, 'expires_at' => $until->format('Y-m-d H:i:s'), 'created_by' => $by, 'created_at' => now()]);
            DB::table('billing_events')->insert(['pharmacy_id' => $pharmacyId, 'kind' => 'override', 'note' => mb_substr('Until '.$until->format('Y-m-d H:i').': '.$reason, 0, 500), 'created_by' => $by, 'created_at' => now()]);
        });

        return null;
    }

    /** Ends the override in force, if there is one. */
    public static function endOverride(int $pharmacyId, ?int $by, bool $record = true): bool
    {
        $ended = DB::table('billing_overrides')->where('pharmacy_id', $pharmacyId)->whereNull('ended_at')->where('expires_at', '>', now())->update(['ended_at' => now(), 'ended_by' => $by]);
        if ($ended > 0 && $record) {
            DB::table('billing_events')->insert(['pharmacy_id' => $pharmacyId, 'kind' => 'override_ended', 'created_by' => $by, 'created_at' => now()]);
        }

        return $ended > 0;
    }

    private static function overrideInForce(int $pharmacyId, DateTimeImmutable $now): ?object
    {
        // Compared as moments: what the database holds is in the application's time zone.
        foreach (DB::table('billing_overrides')->where('pharmacy_id', $pharmacyId)->whereNull('ended_at')->orderByDesc('id')->get() as $override) {
            if ($override->expires_at !== null && new DateTimeImmutable((string) $override->expires_at, new DateTimeZone((string) config('app.timezone'))) > $now) {
                return $override;
            }
        }

        return null;
    }
}
