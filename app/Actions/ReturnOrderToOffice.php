<?php

namespace App\Actions;

use App\Models\RouteStopLog;
use App\Models\RouteStop;
use App\Support\SameDayReturns;
use Illuminate\Support\Facades\DB;

/**
 * Takes an order off its driver's delivery stops and puts it on a return to the office: the
 * patient stop is kept in the route log, and the order joins the office stop already on the
 * route or, when there is none, a new last stop at the first office.
 *
 * An order on a Same Day offer the system made has no hub behind it: it goes back to the pharmacy
 * it came from, on a pharmacy stop, where the pharmacy confirms it has the package again.
 *
 * Used when a dispatcher marks a delivery as not confirmed or gives it a new date.
 */
class ReturnOrderToOffice
{
    private const FIRST_OFFICE = 1;

    /**
     * @param  object  $order  the orders row; its driver is the one whose route changes
     */
    public function handle(object $order): void
    {
        $patientStops = DB::table('routes_priority')->where('order_id', $order->id)->where('driver_id', $order->driver_id)->where('type', 'patient');
        $stops = (clone $patientStops)->get();
        $firstStop = (clone $patientStops)->first();

        foreach ($stops as $stop) {
            RouteStopLog::query()->insert([
                'id' => $stop->id, 'driver_id' => $stop->driver_id, 'order_id' => $stop->order_id,
                'type' => $stop->type, 'type_id' => $stop->type_id, 'type_pay' => $stop->type_pay, 'pay_value' => $stop->pay_value,
            ]);
        }

        $pharmacyId = SameDayReturns::pharmacyFor($order->id, $order->driver_id);
        $type = $pharmacyId === null ? 'office' : 'pharmacy';
        $office = RouteStop::query()->where('driver_id', $order->driver_id)->where('type', $type)->when($pharmacyId !== null, fn ($query) => $query->where('type_id', $pharmacyId))->first();
        if (! empty($office)) {
            RouteStop::query()->insert([
                'driver_id' => $order->driver_id, 'order_id' => $order->id, 'type' => $type, 'type_id' => $office->type_id,
                'type_pay' => $office->type_pay, 'pay_value' => $office->pay_value, 'priority' => $office->priority,
            ]);
        } elseif (! empty($firstStop)) {
            // Without a patient stop to take the pay from, no return stop is added.
            $lastPriority = RouteStop::query()->where('driver_id', $order->driver_id)->max('priority');
            RouteStop::query()->insert([
                'driver_id' => $order->driver_id, 'order_id' => $order->id, 'type' => $type, 'type_id' => $pharmacyId ?? self::FIRST_OFFICE,
                'type_pay' => $firstStop->type_pay, 'pay_value' => $firstStop->pay_value, 'priority' => intval($lastPriority) + 1,
            ]);
        }

        (clone $patientStops)->delete();
    }
}
