<?php

namespace App\Console\Commands;

use App\Billing\AutoPay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Turns a pharmacy's AutoPay on or off by hand, until the pharmacy's billing page has the switch.
 */
class SetBillingAutoPay extends Command
{
    protected $signature = 'quikmedix:billing-autopay
        {pharmacy : The number of the pharmacy}
        {state : on or off}';

    protected $description = 'Turn AutoPay of weekly invoices on or off for a pharmacy (on needs a saved card)';

    public function handle(): int
    {
        $id = (string) $this->argument('pharmacy');
        $state = strtolower((string) $this->argument('state'));
        $pharmacy = ctype_digit($id) ? DB::table('pharmacys')->where('id', (int) $id)->first() : null;
        if ($pharmacy === null) {
            $this->error('There is no pharmacy #'.$id.'.');

            return self::FAILURE;
        }
        if (! in_array($state, ['on', 'off'], true)) {
            $this->error('Say "on" or "off".');

            return self::FAILURE;
        }
        if ($state === 'off') {
            AutoPay::turnOff((int) $pharmacy->id);
            $this->line('AutoPay is off for '.$pharmacy->name.' (#'.$pharmacy->id.').');

            return self::SUCCESS;
        }
        $refused = AutoPay::turnOn((int) $pharmacy->id, null);
        if ($refused !== null) {
            $this->error($refused);

            return self::FAILURE;
        }
        $this->line('AutoPay is on for '.$pharmacy->name.' (#'.$pharmacy->id.'): its weekly invoices are paid by themselves, prepaid balance first and the saved card for the rest.');

        return self::SUCCESS;
    }
}
