<?php

namespace App\Actions;

use App\Models\Order;
use App\Models\RouteStop;
use App\Support\Branding;
use App\Support\CopayStatus;
use App\Support\Notifications;
use App\Support\OrderStatus;
use App\Support\OrderTimeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "I won't be home": what a patient can ask for an order that is on its way, and what follows.
 *
 * Leave my package — for an order the pharmacy lets be left unattended, the patient names the
 * exact spot and signs for this delivery. A co-pay is paid in the app first, or the pharmacy
 * approves leaving it unpaid. Only then are the signed instructions given to the driver, who
 * photographs the package at the spot, or tells dispatch that the spot cannot be reached.
 *
 * Reschedule — the order moves to a day the patient picked and comes off the driver's stops. A
 * package the driver already carries keeps a return-to-hub stop until the hub scans it in.
 *
 * Neither is taken once the driver has tapped Arrived: the delivery stays as it is and the
 * patient is told to contact dispatch. Every step is written on the order's timeline.
 */
class NotHome
{
    /** Delivered, cancelled, patient unavailable, refused or returned: nothing more is coming. */
    public const array FINISHED = [OrderStatus::DELIVERED, OrderStatus::CANCELLED, OrderStatus::PATIENT_UNAVAILABLE, OrderStatus::REFUSED, OrderStatus::RETURNED];

    /** The delivery options under which an order may be left without anyone receiving it: "Leave at door" and "Leave with front desk". */
    public const array LEAVE_OPTIONS = [3, 4];

    /** How far ahead a delivery can be moved. */
    public const int DAYS_AHEAD = 14;

    /** For how long a driver's "Arrived" stands, as on the driver's own route. */
    private const int ARRIVAL_HOURS = 18;

    public const string ARRIVED = 'Your driver has already arrived, so this delivery stays as it is. Contact dispatch if you need help.';

    public function __construct(private ReturnOrderToOffice $returnToOffice) {}

    /** Whether the database has the tables yet. */
    public static function ready(): bool
    {
        if (! app()->bound(self::class.'.ready')) {
            app()->instance(self::class.'.ready', Schema::hasTable('not_home_requests') && Schema::hasColumn('orders', 'unattended'));
        }

        return app(self::class.'.ready');
    }

    /**
     * Whether the pharmacy lets the order be left unattended: its own yes or no on the order, and
     * otherwise the delivery option it chose. An order handed over against ID never is.
     */
    public static function leaveAllowed(object $order): bool
    {
        if ((int) ($order->id_check ?? 0) === 1) {
            return false;
        }

        return ($order->unattended ?? null) === null ? in_array((int) $order->delivery_method_id, self::LEAVE_OPTIONS, true) : (int) $order->unattended === 1;
    }

    /** The pharmacy's choice on an order: "1" yes, "0" no, anything else leaves it to the delivery option. */
    public static function allow(int|string $orderId, mixed $choice): void
    {
        if (self::ready()) {
            Order::query()->where('id', $orderId)->update(['unattended' => in_array((string) $choice, ['0', '1'], true) ? (int) $choice : null]);
        }
    }

    /** When the order's driver tapped Arrived at this patient's stop, or null. */
    public static function driverArrived(object $order): ?string
    {
        if (empty($order->driver_id)) {
            return null;
        }
        $at = DB::table('stop_arrivals')->where('driver_id', $order->driver_id)->where('type', 'patient')->where('type_id', $order->user_id)
            ->where('created_at', '>=', now()->subHours(self::ARRIVAL_HOURS))->orderByDesc('id')->value('created_at');

        return $at === null ? null : (string) $at;
    }

    /**
     * The days a delivery can be moved to: the next two weeks, on days the pharmacy is open,
     * without the day it is set for now.
     *
     * @return list<string> Y-m-d
     */
    public static function dates(object $order): array
    {
        $schedule = json_decode((string) DB::table('pharmacys')->where('id', $order->pharmacy_id)->value('schedule'), true);
        $open = array_filter(is_array($schedule) ? $schedule : [], fn ($day): bool => is_array($day) && ! empty($day['open']) && ! empty($day['close']));
        $dates = [];
        for ($ahead = 1; $ahead <= self::DAYS_AHEAD; $ahead++) {
            $day = now()->addDays($ahead);
            // The schedule counts Monday as 0. A pharmacy that has not filled its hours in is taken as open every day.
            if ($day->toDateString() !== (string) $order->delivery_date && ($open === [] || isset($open[$day->dayOfWeekIso - 1]))) {
                $dates[] = $day->toDateString();
            }
        }

        return $dates;
    }

    /**
     * What the patient app shows behind "I won't be home".
     *
     * @return array<string, mixed>
     */
    public static function options(object $order): array
    {
        $finished = in_array((int) $order->statuse_id, self::FINISHED, true);
        $arrived = $finished ? null : self::driverArrived($order);
        $due = self::copayDue($order);
        $leave = DB::table('not_home_requests')->where('order_id', $order->id)->where('kind', 'leave')->orderByDesc('id')->first();
        $moved = DB::table('not_home_requests')->where('order_id', $order->id)->where('kind', 'reschedule')->orderByDesc('id')->first();

        return [
            'order_id' => (int) $order->id,
            'available' => ! $finished && $arrived === null,
            'reason' => $finished ? 'This order is no longer on its way.' : ($arrived === null ? null : self::ARRIVED),
            'driver_arrived' => $arrived !== null,
            'dispatch_contact' => Branding::supportContact(),
            'leave' => [
                'allowed' => self::leaveAllowed($order),
                'copay' => ['amount' => round((float) $order->copay, 2), 'due' => $due,
                    // The app takes a card once the pharmacy has started on the order.
                    'can_pay_now' => $due && in_array((int) $order->statuse_id, [2, OrderStatus::ON_THE_WAY, OrderStatus::PICKED_UP, OrderStatus::HUB], true)],
                'request' => $leave === null ? null : ['id' => (int) $leave->id, 'status' => $leave->status, 'spot' => $leave->spot, 'copay' => $leave->copay_state,
                    'note' => $leave->decision_note, 'at' => (string) $leave->created_at],
            ],
            'reschedule' => [
                'current_date' => $order->delivery_date === null ? null : (string) $order->delivery_date,
                'dates' => $finished ? [] : self::dates($order),
                'request' => $moved === null ? null : ['id' => (int) $moved->id, 'status' => $moved->status, 'old_date' => (string) $moved->old_date, 'new_date' => (string) $moved->new_date, 'at' => (string) $moved->created_at],
            ],
        ];
    }

    /**
     * The patient confirms "drop off at this spot".
     *
     * @param  string  $signature  where the picture of the signature drawn in the app was saved
     * @param  bool  $askApproval  the patient asks the pharmacy to approve leaving the co-pay unpaid
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function leave(int $orderId, object $patient, string $spot, string $signature, bool $askApproval): array
    {
        return DB::transaction(function () use ($orderId, $patient, $spot, $signature, $askApproval): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (($refusal = $this->refusal($order, $patient)) !== null) {
                return $refusal;
            }
            if (! self::leaveAllowed($order)) {
                return [403, ['message' => 'Your pharmacy asks that this order is handed to someone. Choose another day instead.', 'errors' => 'Forbidden']];
            }
            $due = self::copayDue($order);
            if ($due && ! $askApproval) {
                return [422, ['message' => 'This order has a co-pay of $'.number_format((float) $order->copay, 2).'. Pay it in the app, or ask your pharmacy to approve leaving it unpaid.', 'errors' => 'Copay', 'copay_due' => true]];
            }

            // One drop-off instruction stands for an order: a new one takes the place of the last.
            DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->whereIn('status', ['awaiting_approval', 'active'])
                ->update(['status' => 'replaced', 'closed_at' => now(), 'updated_at' => now()]);
            $copay = round((float) $order->copay, 2);
            $id = DB::table('not_home_requests')->insertGetId([
                'order_id' => $orderId, 'patient_id' => $patient->id, 'kind' => 'leave', 'status' => $due ? 'awaiting_approval' : 'active',
                'spot' => $spot, 'signature' => $signature, 'copay_amount' => $copay,
                'copay_state' => $due ? 'approval_pending' : ($copay > 0 ? 'paid' : 'none'), 'driver_id' => $order->driver_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            OrderTimeline::add($orderId, 'leave_requested', 'Will not be home. Asked for the package to be left at: "'.$spot.'". Signed for this delivery in the app.', $patient, $signature);
            if ($copay > 0) {
                OrderTimeline::add($orderId, 'copay', $due ? 'Co-pay $'.number_format($copay, 2).' is not paid. Asked the pharmacy to approve leaving the package with it unpaid.'
                    : 'Co-pay $'.number_format($copay, 2).' is paid: '.strtolower((string) DB::table('statuses_copay')->where('id', $order->statuse_copay)->value('name')).'.', $patient);
            }
            if (! $due) {
                $this->send($id, $order);
            }
            DB::afterCommit(function () use ($order, $spot, $due, $copay): void {
                self::alertDispatch($order, 'Customer will not be home', 'Order #'.$order->id.': leave the package at "'.$spot.'".'
                    .($due ? ' Waiting for the pharmacy to approve the unpaid co-pay of $'.number_format($copay, 2).'.' : ' The signed instructions are with the driver.'));
                if ($due) {
                    self::alertPharmacy($order, 'Approval needed', 'Order #'.$order->id.': the customer will not be home and asks to have the package left with the co-pay of $'.number_format($copay, 2).' unpaid. Approve or deny it on the order.');
                }
            });

            return [201, ['message' => $due ? 'Your pharmacy has been asked to approve leaving the co-pay unpaid. The driver gets your instructions once it does.' : 'Confirmed. Your driver has your signed instructions.',
                'status' => $due ? 'awaiting_approval' : 'active', 'request_id' => $id]];
        });
    }

    /**
     * The patient confirms a new day.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function reschedule(int $orderId, object $patient, string $date): array
    {
        return DB::transaction(function () use ($orderId, $patient, $date): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (($refusal = $this->refusal($order, $patient)) !== null) {
                return $refusal;
            }
            if (! in_array($date, self::dates($order), true)) {
                return [422, ['message' => 'That day is not available. Pick one of the days offered.', 'errors' => 'Date', 'dates' => self::dates($order)]];
            }

            $old = $order->delivery_date === null ? null : (string) $order->delivery_date;
            $driver = empty($order->driver_id) ? null : DB::table('users')->where('id', $order->driver_id)->first(['id', 'name', 'last_name']);
            // On the way, or collected and heading for the hub: the package is in the driver's hands.
            $carried = $driver !== null && in_array((int) $order->statuse_id, [OrderStatus::ON_THE_WAY, OrderStatus::PICKED_UP], true);
            Order::query()->where('id', $orderId)->update(['delivery_date' => $date]);
            if ($carried) {
                // The patient's stop becomes a stop at the hub, where the package is scanned back in.
                $this->returnToOffice->handle($order);
            } else {
                RouteStop::query()->where('order_id', $orderId)->where('type', 'patient')->delete();
                if ($driver !== null && ! RouteStop::query()->where('order_id', $orderId)->exists()) {
                    // Nothing of the order is left on the route: it waits for the route of its new day.
                    Order::query()->where('id', $orderId)->update(['driver_id' => null]);
                }
            }
            // An instruction to leave it was for the day that is no longer the delivery's.
            DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->whereIn('status', ['awaiting_approval', 'active'])
                ->update(['status' => 'replaced', 'closed_at' => now(), 'updated_at' => now()]);
            $id = DB::table('not_home_requests')->insertGetId([
                'order_id' => $orderId, 'patient_id' => $patient->id, 'kind' => 'reschedule', 'status' => $carried ? 'returning' : 'done',
                'old_date' => $old, 'new_date' => $date, 'driver_id' => $order->driver_id, 'closed_at' => $carried ? null : now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $words = ($old === null ? 'to ' : 'from '.self::day($old).' to ').self::day($date);
            $driverName = $driver === null ? '' : trim($driver->name.' '.$driver->last_name);
            OrderTimeline::add($orderId, 'rescheduled', 'Will not be home. Moved the delivery '.$words.'.', $patient);
            if ($driver !== null) {
                OrderTimeline::add($orderId, 'off_route', $carried
                    ? 'Taken off the delivery stops of '.$driverName.', who has the package: a return-to-hub stop stays on the route until the hub scans the package in.'
                    : 'Taken off the stops of '.$driverName.'.');
            }
            DB::afterCommit(function () use ($order, $driver, $carried, $words, $date): void {
                self::alertDispatch($order, 'Customer moved a delivery', 'Order #'.$order->id.' was moved '.$words.' by the customer.'.($carried ? ' The driver has the package and brings it back to the hub.' : ''));
                if ($driver !== null) {
                    Notifications::send_push($driver->id, 'QuikMedix', 'Order #'.$order->id.': the customer moved the delivery to '.self::day($date).'. Do not deliver it.'.($carried ? ' Bring it back to the hub.' : ' It is off your route.'));
                }
            });

            return [200, ['message' => 'Your delivery is now set for '.self::day($date).'.', 'status' => $carried ? 'returning' : 'done', 'old_date' => $old, 'new_date' => $date, 'request_id' => $id]];
        });
    }

    /**
     * The pharmacy answers a request to leave the package with its co-pay unpaid.
     *
     * @return array{0: bool, 1: string} whether it was done, and what to tell the person
     */
    public function decide(int $requestId, object $staff, bool $approve, ?string $note): array
    {
        return DB::transaction(function () use ($requestId, $staff, $approve, $note): array {
            $request = DB::table('not_home_requests')->where('id', $requestId)->lockForUpdate()->first();
            if ($request === null || $request->status !== 'awaiting_approval') {
                return [false, 'This request has already been answered.'];
            }
            $order = DB::table('orders')->where('id', $request->order_id)->first();
            $note = trim((string) $note) === '' ? null : mb_substr(trim((string) $note), 0, 500);
            $amount = '$'.number_format((float) $request->copay_amount, 2);
            DB::table('not_home_requests')->where('id', $requestId)->update([
                'status' => $approve ? 'active' : 'denied', 'copay_state' => $approve ? 'approved' : 'denied', 'decided_by' => $staff->id, 'decided_at' => now(),
                'decision_note' => $note, 'closed_at' => $approve ? null : now(), 'updated_at' => now(),
            ]);
            OrderTimeline::add($order->id, $approve ? 'approved' : 'denied', ($approve ? 'Approved' : 'Denied').' leaving the package with the co-pay of '.$amount.' unpaid.'.($note === null ? '' : ' Note: '.$note), $staff);
            if ($approve) {
                $this->send($requestId, $order);
            }
            DB::afterCommit(function () use ($order, $approve, $amount): void {
                Notifications::send_push($order->user_id, 'QuikMedix', $approve
                    ? 'Your pharmacy approved leaving order #'.$order->id.' with the co-pay unpaid. Your driver has your instructions.'
                    : 'Your pharmacy did not approve leaving order #'.$order->id.' with the co-pay of '.$amount.' unpaid. Pay it in the app and confirm the drop-off again, or pick another day.');
                self::alertDispatch($order, $approve ? 'Unpaid drop-off approved' : 'Unpaid drop-off denied', 'Order #'.$order->id.': the pharmacy '.($approve ? 'approved' : 'denied').' leaving the package with the co-pay of '.$amount.' unpaid.');
            });

            return [true, $approve ? 'Approved. The driver has the customer\'s instructions.' : 'Denied. The customer has been told.'];
        });
    }

    /**
     * A co-pay was paid by card in the app. Paying confirms nothing by itself; where a drop-off
     * was waiting only for the pharmacy's approval of the unpaid co-pay, it no longer waits.
     */
    public static function copayPaid(int|string $orderId, ?object $patient): void
    {
        if (! self::ready()) {
            return;
        }
        $order = DB::table('orders')->where('id', $orderId)->first();
        OrderTimeline::add($orderId, 'copay', 'Co-pay $'.number_format((float) $order->copay, 2).' paid by card in the app.', $patient);
        $waiting = DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->where('status', 'awaiting_approval')->orderByDesc('id')->first();
        if ($waiting !== null) {
            DB::table('not_home_requests')->where('id', $waiting->id)->update(['status' => 'active', 'copay_state' => 'paid', 'updated_at' => now()]);
            OrderTimeline::add($orderId, 'approval_not_needed', 'The co-pay is paid, so the pharmacy\'s approval is no longer needed.');
            app(self::class)->send((int) $waiting->id, $order);
        }
    }

    /**
     * Puts the patient's drop-off instructions on an order row that goes to the driver's app.
     * They are there only once confirmed, and approved where approval was needed.
     */
    public static function forDriver(object $order): object
    {
        $request = self::ready() ? DB::table('not_home_requests')->where('order_id', $order->id)->where('kind', 'leave')->where('status', 'active')->orderByDesc('id')->first() : null;
        $order->leave_spot = $request->spot ?? null;
        $order->leave_signature = $request->signature ?? null;
        $order->leave_signed_at = $request === null ? null : (string) $request->created_at;
        $order->leave_copay = $request === null ? null : match ($request->copay_state) {
            'approved' => 'approved_unpaid', 'paid' => 'paid', default => 'none',
        };

        return $order;
    }

    /**
     * The driver cannot get to the spot the patient named. Dispatch is told and takes it from
     * there; the instruction no longer stands.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function noAccess(int $orderId, object $driver, ?string $note): array
    {
        $order = DB::table('orders')->where('id', $orderId)->where('driver_id', $driver->id)->first();
        $request = $order === null ? null : DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->where('status', 'active')->orderByDesc('id')->first();
        if ($request === null) {
            return [404, ['message' => 'This order has no drop-off instructions from the customer.', 'errors' => 'Not Found']];
        }
        $note = trim((string) $note) === '' ? null : mb_substr(trim((string) $note), 0, 300);
        DB::table('not_home_requests')->where('id', $request->id)->update(['status' => 'no_access', 'closed_at' => now(), 'updated_at' => now()]);
        OrderTimeline::add($orderId, 'no_access', 'Could not reach the drop-off spot "'.$request->spot.'". Dispatch was told.'.($note === null ? '' : ' Note: '.$note), $driver);
        self::alertDispatch($order, 'Driver cannot reach the drop-off spot', 'Order #'.$orderId.': '.trim($driver->name.' '.($driver->last_name ?? '')).' cannot get to "'.$request->spot.'".'.($note === null ? '' : ' '.$note));

        return [200, ['message' => 'Dispatch has been told. Keep the package and contact dispatch.', 'dispatch_contact' => Branding::supportContact()]];
    }

    /**
     * Before the driver's photo completes a delivery: an order with drop-off instructions is
     * signed for already, by the patient in the app, and its approved unpaid co-pay is not collected.
     */
    public static function beforeDropOff(object $order): object
    {
        $request = self::ready() ? DB::table('not_home_requests')->where('order_id', $order->id)->where('kind', 'leave')->where('status', 'active')->orderByDesc('id')->first() : null;
        if ($request === null) {
            return $order;
        }
        $changes = empty($order->signature_photo) ? ['signature_photo' => $request->signature, 'signature_type' => 'Patient'] : [];
        if ($request->copay_state === 'approved' && (int) $order->statuse_copay === CopayStatus::DUE) {
            $changes['statuse_copay'] = CopayStatus::NOT_PAID;
        }
        if ($changes !== []) {
            Order::query()->where('id', $order->id)->update($changes);
        }

        return DB::table('orders')->where('id', $order->id)->first();
    }

    /** The driver's photo at the spot completed the delivery. */
    public static function afterDropOff(int|string $orderId, string $photo, object $driver): void
    {
        $request = self::ready() ? DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->where('status', 'active')->orderByDesc('id')->first() : null;
        if ($request === null) {
            return;
        }
        DB::table('not_home_requests')->where('id', $request->id)->update(['status' => 'done', 'closed_at' => now(), 'updated_at' => now()]);
        OrderTimeline::add($orderId, 'delivery_photo', 'Left the package at "'.$request->spot.'" and photographed it there.'
            .($request->copay_state === 'approved' ? ' The co-pay was left unpaid, as the pharmacy approved.' : ''), $driver, $photo);
    }

    /** The hub scanned back in a package whose delivery the patient moved while the driver had it. */
    public static function returnedToHub(int|string $orderId, ?object $staff): void
    {
        $request = self::ready() ? DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'reschedule')->where('status', 'returning')->orderByDesc('id')->first() : null;
        if ($request === null) {
            return;
        }
        DB::table('not_home_requests')->where('id', $request->id)->update(['status' => 'done', 'closed_at' => now(), 'updated_at' => now()]);
        OrderTimeline::add($orderId, 'return_scan', 'Scanned back in at the hub. It waits there for its delivery on '.self::day((string) $request->new_date).'.', $staff);
    }

    /**
     * The request waiting for the pharmacy's answer on an order, for the order's page.
     */
    public static function awaitingApproval(int|string $orderId): ?object
    {
        return self::ready() ? DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->where('status', 'awaiting_approval')->orderByDesc('id')->first() : null;
    }

    /**
     * Why a request is not taken at all, or null: not this patient's order, an order that is
     * over, or a driver who has already arrived.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function refusal(?object $order, object $patient): ?array
    {
        if ($order === null || (int) $order->user_id !== (int) $patient->id) {
            // Another patient's order is answered like one that does not exist.
            return [404, ['message' => 'Order not found', 'errors' => 'Not Found']];
        }
        if (in_array((int) $order->statuse_id, self::FINISHED, true)) {
            return [409, ['message' => 'This order is no longer on its way.', 'errors' => 'Closed']];
        }
        if (self::driverArrived($order) !== null) {
            return [409, ['message' => self::ARRIVED, 'errors' => 'Arrived', 'driver_arrived' => true, 'dispatch_contact' => Branding::supportContact()]];
        }

        return null;
    }

    /** Gives the signed instructions to the driver: from here on the driver's app shows them. */
    private function send(int $requestId, object $order): void
    {
        $request = DB::table('not_home_requests')->where('id', $requestId)->first();
        $driver = empty($order->driver_id) ? null : DB::table('users')->where('id', $order->driver_id)->first(['id', 'name', 'last_name']);
        DB::table('not_home_requests')->where('id', $requestId)->update(['sent_at' => now(), 'driver_id' => $order->driver_id, 'updated_at' => now()]);
        OrderTimeline::add($order->id, 'instructions_sent', $driver === null
            ? 'The signed drop-off instructions are ready for the driver: they show on the stop as soon as a driver has the order.'
            : 'The signed drop-off instructions were sent to the driver, '.trim($driver->name.' '.$driver->last_name).'.', null, $request->signature);
        if ($driver !== null) {
            DB::afterCommit(fn () => Notifications::send_push($driver->id, 'QuikMedix', 'Order #'.$order->id.': the customer will not be home. Leave the package at: '.$request->spot.'. Take a photo of it there.'));
        }
    }

    private static function copayDue(object $order): bool
    {
        return (float) $order->copay > 0 && ! CopayStatus::isSettled($order->statuse_copay);
    }

    /** QuikMedix dispatch and the super admins. */
    private static function alertDispatch(object $order, string $title, string $body): void
    {
        Notifications::send_push_web(array_map('strval', RequestDispatchApproval::reviewerIds()), $title, $body, url(route('orders.show', [$order->pharmacy_id, $order->id], false)), 'not_home');
    }

    /** The staff of the pharmacy that placed the order. */
    private static function alertPharmacy(object $order, string $title, string $body): void
    {
        $staff = DB::table('users')->where('role', 'medic')->where('pharmacy_id', $order->pharmacy_id)->where('isactive', 1)->where('isblocked', 0)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        Notifications::send_push_web($staff, $title, $body, url(route('orders.show', [$order->pharmacy_id, $order->id], false)), 'not_home_approval');
    }

    private static function day(string $date): string
    {
        return date('m/d/Y', (int) strtotime($date));
    }
}
