<?php

namespace App\Billing;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * What the Super Admin's billing page shows: the settings in force, this week's schedule, the
 * pharmacies that owe something, the latest invoices, payments and what billing did, and, when a
 * week is asked for, the preview of its invoices. It only reads.
 */
final class AdminOverview
{
    /**
     * @param  string|null  $day  any day of the week to preview ("2026-12-09"); null for no preview
     * @return array<string, mixed>
     */
    public static function page(?string $day = null): array
    {
        $zone = new DateTimeZone(BillingCalendar::TIMEZONE);
        $now = DateTimeImmutable::createFromInterface(now())->setTimezone($zone);
        $closed = BillingCalendar::lastClosedWeek($now);

        $owing = [];
        foreach (DB::table('billing_invoices')->whereIn('status', ['open', 'processing'])->where('total', '>', 0)->orderBy('week_from')->orderBy('id')->get() as $invoice) {
            $row = $owing[(int) $invoice->pharmacy_id] ?? ['id' => (int) $invoice->pharmacy_id, 'outstanding' => 0.0, 'invoices' => 0, 'oldest' => $invoice, 'restrict_at' => Restrictions::restrictAt($invoice)];
            $row['outstanding'] = round($row['outstanding'] + (float) $invoice->total, 2);
            $row['invoices']++;
            $owing[(int) $invoice->pharmacy_id] = $row;
        }
        $names = DB::table('pharmacys')->whereIn('id', array_keys($owing) ?: [0])->pluck('name', 'id')->all();
        $autopay = DB::table('billing_accounts')->where('autopay', 1)->pluck('pharmacy_id')->all();
        foreach ($owing as $id => $row) {
            $state = Restrictions::state($id, $now);
            $owing[$id] += ['name' => (string) ($names[$id] ?? 'Pharmacy #'.$id), 'autopay' => in_array($id, array_map('intval', $autopay), true),
                'restricted' => $state['restricted'], 'override' => $state['override'], 'overdue' => $now >= $row['restrict_at']];
        }
        usort($owing, fn (array $a, array $b): int => [$a['restrict_at'], strtolower($a['name'])] <=> [$b['restrict_at'], strtolower($b['name'])]);

        $named = fn (string $table, int $limit) => DB::table($table)->leftJoin('pharmacys', 'pharmacys.id', '=', $table.'.pharmacy_id')->orderByDesc($table.'.id')->limit($limit)
            ->select([$table.'.*', 'pharmacys.name as pharmacy_name'])->get()->all();

        return [
            'settings' => Settings::all(),
            'now' => $now,
            'week' => $closed,
            'schedule' => Settings::schedule($closed['from']),
            'owing' => array_values($owing),
            'outstanding' => round((float) array_sum(array_column($owing, 'outstanding')), 2),
            'restricted' => count(array_filter($owing, fn (array $row): bool => $row['restricted'])),
            'autopay_count' => count($autopay),
            'invoices' => $named('billing_invoices', 50),
            'payments' => $named('billing_payments', 30),
            'events' => $named('billing_events', 30),
            'preview' => self::preview($day, $now),
        ];
    }

    /**
     * @return array{error: ?string, day: string, week: ?array{from: DateTimeImmutable, to: DateTimeImmutable}, ended: bool, schedule: ?array<string, mixed>, drafts: list<array<string, mixed>>, total: float, due: float}|null
     */
    private static function preview(?string $day, DateTimeImmutable $now): ?array
    {
        if ($day === null || $day === '') {
            return null;
        }
        $at = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone(BillingCalendar::TIMEZONE));
        if ($at === false || $at->format('Y-m-d') !== $day) {
            return ['error' => 'Choose a day of the week to preview.', 'day' => $day, 'week' => null, 'ended' => false, 'schedule' => null, 'drafts' => [], 'total' => 0.0, 'due' => 0.0];
        }
        $week = BillingCalendar::weekOf($at);
        $drafts = BillingPreview::forWeek($week['from'], $week['to']);

        return ['error' => null, 'day' => $day, 'week' => $week, 'ended' => $week['to'] < $now, 'schedule' => Settings::schedule($week['from']), 'drafts' => $drafts,
            'total' => round((float) array_sum(array_column($drafts, 'total')), 2), 'due' => round((float) array_sum(array_column($drafts, 'due')), 2)];
    }
}
