<?php

return [

    /*
    | Whether new orders are checked against the Service Areas: an order for a QuikMedix driver is
    | taken only when its network (Same Day or Next Day) is open in the state of the delivery
    | address. Off unless switched on here or on the Service Areas page; until then orders are
    | taken as before.
    */
    'enforce' => (bool) env('SERVICE_AREAS_ENFORCED', false),

    /*
    | Whether the system itself offers a Same Day order to drivers the moment it is made: straight
    | from the pharmacy to the patient, paid by distance, shown to the drivers near the pharmacy.
    | Off unless switched on here or on the Service Areas page; until then dispatch offers every
    | order from Route Offers, as before.
    */
    'same_day_offers' => (bool) env('SAME_DAY_OFFERS', false),

];
