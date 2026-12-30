<?php

return [

    /*
    | Whether new orders are checked against the Service Areas: an order for a QuikMedix driver is
    | taken only when its network (Same Day or Next Day) is open in the state of the delivery
    | address. Off unless switched on here or on the Service Areas page; until then orders are
    | taken as before.
    */
    'enforce' => (bool) env('SERVICE_AREAS_ENFORCED', false),

];
