<?php

return [

    /*
    | Weekly invoices made the new way: by the date of each delivery attempt, as fixed records with
    | their own lines (billing_invoices). Off unless switched on. While it is on, the older weekly
    | job that bills whole orders by their finish date makes no invoices, so that nothing is billed
    | by both.
    */
    'weekly_invoices' => (bool) env('BILLING_WEEKLY_INVOICES', false),

];
