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

];
