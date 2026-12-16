<?php

return [

    /*
    | Weekly invoices made the new way: by the date of each delivery attempt, as fixed records with
    | their own lines (billing_invoices). Off unless switched on. While it is on, the older weekly
    | job that bills whole orders by their finish date makes no invoices, so that nothing is billed
    | by both.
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
