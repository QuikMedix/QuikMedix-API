<?php

namespace App\Console\Commands;

use App\Billing\BillingCalendar;
use App\Billing\BillingPreview;
use App\Support\OrderAttempts;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;

/**
 * Shows the invoices a billing week would make under the weekly billing rules, and when each
 * step of that week would happen, so they can be checked before any automation is turned on.
 *
 * It only reads. No invoice is made, no balance is changed, nothing is charged and nothing is sent.
 */
class PreviewBilling extends Command
{
    protected $signature = 'quikmedix:billing-preview
        {--week= : A date (YYYY-MM-DD) inside the Monday-to-Sunday week to look at; the week that just ended when left out}
        {--pharmacy= : Only this pharmacy, by its id}
        {--details : List every line of every invoice}';

    protected $description = 'Preview the weekly invoices of a billing week (reads only; makes, charges and sends nothing)';

    public function handle(): int
    {
        $zone = new DateTimeZone(BillingCalendar::TIMEZONE);
        $now = DateTimeImmutable::createFromInterface(now())->setTimezone($zone);
        $asked = $this->option('week');
        $day = $asked === null ? null : DateTimeImmutable::createFromFormat('!Y-m-d', (string) $asked, $zone);
        if ($day === false || ($day !== null && $day->format('Y-m-d') !== $asked)) {
            $this->error('--week takes a date like 2026-12-07.');

            return self::FAILURE;
        }
        $pharmacy = $this->option('pharmacy');
        if ($pharmacy !== null && ! ctype_digit((string) $pharmacy)) {
            $this->error('--pharmacy takes the number of a pharmacy.');

            return self::FAILURE;
        }

        $week = $day === null ? BillingCalendar::lastClosedWeek($now) : BillingCalendar::weekOf($day);
        $schedule = \App\Billing\Settings::schedule($week['from']);
        $this->line('Billing preview for '.$week['from']->format('l, F j').' to '.$week['to']->format('l, F j, Y').' (New York time). Nothing is written, charged or sent.');
        if ($week['to'] >= $now) {
            $this->warn('  This week is not over yet: more attempts may still be added to it.');
        }
        $this->line('  Invoices would be made: '.$schedule['invoice_at']->format('l, F j, Y \a\t g:i A').'.');
        $this->line('  Cards on AutoPay would be charged: '.$schedule['charge_at']->format('l, F j, Y \a\t g:i A').'.');
        $this->line('  Accounts still unpaid would be restricted: '.$schedule['restrict_at']->format('l, F j, Y \a\t g:i A').'.');
        foreach ($schedule['moved'] as $note) {
            $this->line("  $note");
        }

        $drafts = BillingPreview::forWeek($week['from'], $week['to'], $pharmacy === null ? null : (int) $pharmacy);
        if ($drafts === []) {
            $this->newLine();
            $this->line('Nothing to bill in this week'.($pharmacy === null ? '' : ' for pharmacy #'.$pharmacy).'.');

            return self::SUCCESS;
        }

        $total = $due = 0.0;
        foreach ($drafts as $draft) {
            $total += $draft['total'];
            $due += $draft['due'];
            $this->newLine();
            $this->line('<options=bold>'.$draft['pharmacy']['name'].' (#'.$draft['pharmacy']['id'].')</>');
            $this->line('  '.self::counted($draft['attempts'], 'line').' on '.self::counted($draft['orders'], 'order').': '.self::money($draft['charges']));
            if ($draft['copay_credit'] > 0) {
                $this->line('  Co-pays collected for the pharmacy ('.count($draft['credits']).'): -'.self::money($draft['copay_credit']));
            }
            $this->line('  Invoice total: '.self::money($draft['total']));
            if ($draft['balance_applied'] > 0) {
                $this->line('  Prepaid balance used first: -'.self::money($draft['balance_applied']));
            }
            $this->line('  To pay: '.self::money($draft['due']));
            if ($draft['already_billed'] !== []) {
                $this->line('  Left out, already billed: '.self::counted(count($draft['already_billed']), 'line').', '.self::money($draft['already_billed_charges']).'.');
            }
            if ($draft['unpriced'] !== []) {
                $this->warn('  Not priced yet (counted as $0.00): '.implode(', ', array_map(fn (array $line): string => self::what($line), $draft['unpriced'])).'.');
            }
            if ($this->option('details')) {
                foreach ($draft['lines'] as $line) {
                    $this->line('    '.self::described($line));
                }
                foreach ($draft['credits'] as $credit) {
                    $this->line('    '.substr($credit['at'], 0, 10).'  order #'.$credit['order_id'].'  co-pay collected  -'.self::money($credit['amount']));
                }
                foreach ($draft['already_billed'] as $line) {
                    $this->line('    left out: '.self::described($line).'  '.$line['covered']);
                }
            }
        }

        $this->newLine();
        $this->line(self::counted(count($drafts), 'pharmacy', 'pharmacies').': invoices '.self::money($total).', to pay after prepaid balances '.self::money($due).'.');

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $line */
    private static function described(array $line): string
    {
        return substr((string) $line['at'], 0, 10).'  '.self::what($line).($line['service'] === '' ? '' : '  '.$line['service']).'  '.($line['charge'] === null ? 'not priced yet' : self::money($line['charge']));
    }

    /** @param  array<string, mixed>  $line */
    private static function what(array $line): string
    {
        if ($line['kind'] !== 'attempt') {
            return 'order #'.$line['order_id'];
        }

        return 'order #'.$line['order_id'].' '.OrderAttempts::ordinal((int) $line['number']).' attempt ('.strtolower(OrderAttempts::OUTCOMES[$line['outcome']] ?? (string) $line['outcome']).')';
    }

    private static function money(float $dollars): string
    {
        return '$'.number_format($dollars, 2);
    }

    private static function counted(int $count, string $one, ?string $many = null): string
    {
        return $count.' '.($count === 1 ? $one : ($many ?? $one.'s'));
    }
}
