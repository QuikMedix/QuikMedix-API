<?php

return [

    /*
    | When orders are collected from pharmacies. A pharmacy has until the cut-off to enter the
    | orders that go out on that pickup: same day, ASAP and urgent orders by the first, next-day
    | orders by the second. Times are in the app's time zone, as "14:00".
    */
    'pickup_cutoff_today' => env('PICKUP_CUTOFF_TODAY', '14:00'),
    'pickup_cutoff_next_day' => env('PICKUP_CUTOFF_NEXT_DAY', '17:00'),

    /*
    | Whether the system itself adds pharmacy pickups to the routes drivers are running, once a
    | cut-off has passed. Off unless switched on: until then dispatch adds them from Route Offers.
    */
    'auto_pickups' => (bool) env('AUTO_PICKUPS', false),

    /*
    | How many same-day orders a pharmacy must send in a day for them to be charged the same-day
    | price. Below that number they are charged the ASAP price. 0 switches the rule off.
    */
    'same_day_minimum' => (int) env('SAME_DAY_MINIMUM', 5),

    /*
    | How close to a stop, in feet, the driver has to be for Arrived to be accepted.
    */
    'arrive_radius_feet' => (int) env('ARRIVE_RADIUS_FEET', 120),

];
