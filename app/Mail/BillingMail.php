<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * An e-mail about a weekly invoice, from the billing address (config billing.from_address):
 * a heading, a few lines, and a button to the billing page. App\Billing\BillingMailer writes them.
 */
class BillingMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(public string $heading, public array $lines, public ?string $actionUrl = null, public ?string $actionText = null) {}

    /**
     * @return $this
     */
    public function build()
    {
        return $this->from((string) config('billing.from_address'), (string) config('billing.from_name'))->subject($this->heading)->view('emails.billing');
    }
}
