<?php

return [

    /*
    | Whether the schedule makes the weekly invoices by itself: on Monday 8:00 AM New York time (the
    | next business day after a bank holiday), for the week that just ended, by the date of each
    | delivery attempt. Off unless switched on. Until then nothing is invoiced by itself, and
    | "php artisan quikmedix:billing-issue" makes a week's invoices by hand.
    */
    'weekly_invoices' => (bool) env('BILLING_WEEKLY_INVOICES', false),

    /*
    | AutoPay: once the charge time of a billing week has come (Tuesday 10:00 AM New York time, a
    | business day later after a bank holiday), the week's invoice of each pharmacy that turned
    | AutoPay on is paid by itself, prepaid balance first and the saved card for the rest. Off
    | unless switched on; paying an invoice by hand does not depend on it.
    */
    'autopay' => (bool) env('BILLING_AUTOPAY', false),

    /*
    | Restrictions: a pharmacy whose weekly invoice is still unpaid once its last day to pay has
    | passed (Thursday 10:00 AM New York time for a week invoiced on Monday) cannot make new orders,
    | upload orders in bulk or ask for pickups until it is paid, unless a Super Admin lifts that for
    | a time. With it go the notices: unpaid on Tuesday, a reminder on Wednesday, restricted on
    | Thursday, restored when paid. Off unless switched on: until then nobody is restricted or told.
    */
    'restrictions' => (bool) env('BILLING_RESTRICTIONS', false),

    /*
    | E-mails: the invoice when it is made, the notices about an unpaid one, the receipt, a failed
    | AutoPay charge, and alerts to the Super Admins when something that runs by itself fails. Off
    | unless switched on: until then nothing is sent to anyone. They are sent from the billing
    | address through the server's mail settings (MAIL_*). Alerts go to BILLING_ALERT_EMAIL (several
    | addresses separated by commas), or without it to the active Super Admin accounts.
    */
    'emails' => (bool) env('BILLING_EMAILS', false),
    'from_address' => env('BILLING_FROM_ADDRESS', 'billing@quikmedix.com'),
    'from_name' => env('BILLING_FROM_NAME', 'QuikMedix Billing'),
    'alert_address' => env('BILLING_ALERT_EMAIL'),

];
