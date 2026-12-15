<?php

namespace App\Console\Commands;

use App\Billing\AutoPay;
use App\Billing\IssueWeekInvoices;
use App\Billing\PayInvoice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pays one weekly invoice by hand, as the Pay Now button will: prepaid balance first, the saved
 * card at Square for the rest. Without --confirm it only says what it would do.
 * With --confirm it charges the card for real, in whichever Square mode the server is set to.
 */
class PayBillingInvoice extends Command
{
    protected $signature = 'quikmedix:billing-pay
        {invoice : The number of the weekly invoice}
        {--confirm : Pay it; without it nothing is charged or changed}';

    protected $description = 'Pay a weekly invoice: prepaid balance first, the saved card for the rest (charges the card for real with --confirm)';

    public function handle(): int
    {
        $id = (string) $this->argument('invoice');
        if (! IssueWeekInvoices::enabled()) {
            $this->error('Weekly invoices are switched off on this server (BILLING_WEEKLY_INVOICES). Nothing was charged.');

            return self::FAILURE;
        }
        $invoice = ctype_digit($id) ? DB::table('billing_invoices')->where('id', (int) $id)->first() : null;
        if ($invoice === null) {
            $this->error('There is no weekly invoice #'.$id.'.');

            return self::FAILURE;
        }
        $pharmacy = DB::table('pharmacys')->where('id', $invoice->pharmacy_id)->first();
        $this->line('Weekly invoice #'.$invoice->id.' of '.($pharmacy->name ?? 'pharmacy').' (#'.$invoice->pharmacy_id.'), '.substr((string) $invoice->week_from, 0, 10).' to '.substr((string) $invoice->week_to, 0, 10).': '.self::money((float) $invoice->total).', '.$invoice->status.'.');

        if (! $this->option('confirm')) {
            if ($invoice->status === 'paid') {
                $this->line('It is paid already.');

                return self::SUCCESS;
            }
            $balance = max(0.0, (float) ($pharmacy->balance ?? 0));
            $applied = min($balance, (float) $invoice->total);
            $card = AutoPay::card((int) $invoice->pharmacy_id);
            $this->line('  From the prepaid balance ('.self::money($balance).'): '.self::money($applied).'.');
            $this->line('  To the card'.($card === null ? ' (none on file)' : ' ending '.substr((string) $card->card, -4)).': '.self::money((float) $invoice->total - $applied).'.');
            $this->newLine();
            $this->line('Nothing was charged. Run it again with --confirm to pay it; the card is then charged for real.');

            return self::SUCCESS;
        }

        $result = PayInvoice::handle((int) $invoice->id, 'manual');
        $this->line('  '.$result['message']);

        return in_array($result['outcome'], [PayInvoice::PAID, PayInvoice::ALREADY_PAID, PayInvoice::PROCESSING], true) ? self::SUCCESS : self::FAILURE;
    }

    private static function money(float $dollars): string
    {
        return '$'.number_format($dollars, 2);
    }
}
