<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * What a patient is told when their delivery leaves for them: once for each order, with where to
 * get the app that shows the driver on the map and the arrival time.
 */
class PatientNotice
{
    /**
     * @return bool whether the patient was told now; false when they had been told already
     */
    public static function outForDelivery(int|string $orderId): bool
    {
        $claimed = DB::table('orders')->where('id', $orderId)->whereNull('start_notice_at')->update(['start_notice_at' => now()]);
        if ($claimed === 0) {
            return false;
        }
        $patientId = DB::table('orders')->where('id', $orderId)->value('user_id');
        Notifications::send_push($patientId, 'QuikMedix', "Your order #$orderId is out for delivery today. Follow the driver live and see the arrival time in the QuikMedix app, where you can also ask for refills. ".Branding::appAccessMessage());

        return true;
    }
}
