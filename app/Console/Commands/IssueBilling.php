<?php

namespace App\Console\Commands;

use App\Billing\BillingCalendar;
use App\Billing\BillingPreview;
use App\Billing\IssueWeekInvoices;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;

/**
 * Makes the weekly invoices of a billing week by hand: the same invoices the schedule makes on
 * Monday morning, for a week it missed or for one pharmacy.
 *
 * Without --confirm it only says what it would make. Making an invoice charges nothing, sends
 * nothing and changes no balance; an invoice that is there already is not made again.
 */
class IssueBilling extends Command
{
    protected $signature = 'quikmedix:billing-issue
        {--week= : A date (YYYY-MM-DD) inside the Monday-to-Sunday week to invoice; the week that just ended when left out}
        {--pharmacy= : Only this pharmacy, by its id}
        {--confirm : Make the invoices; without it nothing is written}';

    protected $description = 'Make the weekly invoices of a billing week that has ended (charges and sends nothing)';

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
        $pharmacy = $pharmacy === null ? null : (int) $pharmacy;
        if (! IssueWeekInvoices::enabled()) {
            $this->error('Weekly invoices are switched off on this server (BILLING_WEEKLY_INVOICES), so the older weekly job is the one that bills. Nothing was made. "php artisan quikmedix:billing-preview" shows what they would be.');

            return self::FAILURE;
        }
        $week = $day === null ? BillingCalendar::lastClosedWeek($now) : BillingCalendar::weekOf($day);
        $this->line('Weekly invoices for '.$week['from']->format('l, F j').' to '.$week['to']->format('l, F j, Y').' (New York time).');
        if ($week['to'] >= $now) {
            $this->error('This week is not over yet. A week is invoiced after its Sunday.');

            return self::FAILURE;
        }

        if (! $this->option('confirm')) {
            $would = 0;
            foreach (BillingPreview::forWeek($week['from'], $week['to'], $pharmacy) as $draft) {
                $priced = count($draft['lines']) - count($draft['unpriced']);
                $would += $priced > 0 ? 1 : 0;
                $this->line('  '.self::named($draft['pharmacy']).': '.($priced > 0 ? 'would be invoiced '.self::counted($priced, 'line').', '.self::money($draft['total']) : 'nothing to bill').self::unbilled(count($draft['unpriced'])).'.');
            }
            $this->newLine();
            $this->line($would === 0 ? 'Nothing to invoice.' : 'Nothing was written. Run it again with --confirm to make '.($would === 1 ? 'this invoice' : 'these invoices').'; one that is there already is not made again.');

            return self::SUCCESS;
        }

        $made = 0;
        foreach (IssueWeekInvoices::handle($week['from'], $week['to'], $pharmacy) as $result) {
            $made += $result['outcome'] === IssueWeekInvoices::MADE ? 1 : 0;
            $this->line('  '.self::named($result['pharmacy']).': '.match ($result['outcome']) {
                IssueWeekInvoices::MADE => 'invoice #'.$result['invoice_id'].' made, '.self::counted($result['lines'], 'line').', '.self::money($result['total']),
                IssueWeekInvoices::EXISTS => 'already invoiced for this week (invoice #'.$result['invoice_id'].')'.($result['lines'] > 0 ? '; '.self::counted($result['lines'], 'line').' of the week '.($result['lines'] === 1 ? 'is' : 'are').' not on it' : ''),
                IssueWeekInvoices::CONFLICT => 'not invoiced: something of this week is on another invoice already, so nothing was made for it',
                default => 'nothing to bill',
            }.self::unbilled($result['unpriced']).'.');
        }
        $this->newLine();
        $this->line(self::counted($made, 'invoice').' made. Nothing was charged or sent, and no balance was changed.');

        return self::SUCCESS;
    }

    /** @param  array{id: int, name: string}  $pharmacy */
    private static function named(array $pharmacy): string
    {
        return $pharmacy['name'].' (#'.$pharmacy['id'].')';
    }

    private static function unbilled(int $unpriced): string
    {
        return $unpriced === 0 ? '' : '; '.self::counted($unpriced, 'line').' without a price '.($unpriced === 1 ? 'is' : 'are').' left unbilled';
    }

    private static function money(float $dollars): string
    {
        return '$'.number_format($dollars, 2);
    }

    private static function counted(int $count, string $one): string
    {
        return $count.' '.$one.($count === 1 ? '' : 's');
    }
}
