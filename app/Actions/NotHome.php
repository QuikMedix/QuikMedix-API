<?php

namespace App\Actions;

use App\Models\Order;
use App\Models\RouteStop;
use App\Support\Branding;
use App\Support\CopayStatus;
use App\Support\Notifications;
use App\Support\OrderStatus;
use App\Support\OrderTimeline;
use App\Support\Sms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * "Manage your delivery": what a patient can ask for an order that is on its way, and what follows.
 *
 * I won't be home — for an order the pharmacy lets be left unattended, the patient names the
 * exact spot, confirms who they are with a code texted to their phone, lets the app's camera
 * take their picture while they sign, and says they understand what they ask for. A co-pay is
 * paid in the app first, or the pharmacy is asked to leave it unpaid. Every such request waits
 * for the pharmacy's approval; only an approved one is given to the driver, who photographs the
 * package at the spot or tells dispatch that the spot cannot be reached. The patient can
 * withdraw it until the driver arrives. A note for the driver is never such an instruction.
 *
 * Reschedule — the order moves to a day the patient picked and comes off the driver's stops. A
 * package the driver already carries keeps a return-to-hub stop until the hub scans it in.
 *
 * Nothing is taken once the driver has tapped Arrived: the delivery stays as it is and the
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

    public const string HANDED_OVER = 'Your pharmacy asks that this order is handed to someone. Choose another day instead.';

    public const string ARRIVED = 'Your driver has already arrived, so this delivery stays as it is. Contact dispatch if you need help.';

    /** For how long a texted code can be typed in, how many wrong tries it stands, and how many are texted for an order in a quarter of an hour. */
    public const int CODE_MINUTES = 10;

    public const int CODE_TRIES = 5;

    public const int CODES_PER_QUARTER_HOUR = 3;

    /** For how long a confirmed code lets the request be sent. */
    public const int VERIFIED_MINUTES = 30;

    /** Where the pictures taken while signing are kept on the private disk. */
    public const string PHOTOS = 'not-home/photos';

    public function __construct(private ReturnOrderToOffice $returnToOffice) {}

    /** Whether the database has the tables yet. */
    public static function ready(): bool
    {
        if (! app()->bound(self::class.'.ready')) {
            app()->instance(self::class.'.ready', Schema::hasTable('not_home_requests') && Schema::hasColumn('orders', 'unattended') && Schema::hasTable('not_home_codes'));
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
        $pharmacy = DB::table('pharmacys')->where('id', $order->pharmacy_id)->first(['name', 'phone']);
        $patient = DB::table('users')->where('id', $order->user_id)->first(['id', 'phone']);

        return [
            'order_id' => (int) $order->id,
            'available' => ! $finished && $arrived === null,
            'reason' => $finished ? 'This order is no longer on its way.' : ($arrived === null ? null : self::ARRIVED),
            'driver_arrived' => $arrived !== null,
            'dispatch_contact' => Branding::supportContact(),
            // Who approves a request, and who is called when it cannot be made in the app.
            'pharmacy' => ['name' => $pharmacy->name ?? null, 'phone' => empty($pharmacy->phone) ? null : (string) $pharmacy->phone],
            // What the order's screen shows in place of the two buttons, or null when they are shown.
            'card' => $finished ? null : self::card($order, $leave, $moved, $arrived !== null),
            'leave' => [
                'allowed' => self::leaveAllowed($order),
                // What a request takes besides the spot and the signature.
                'needs' => ['text_code' => true, 'photo' => true, 'pharmacy_approval' => true],
                'identity' => ['phone' => self::lastFour($patient->phone ?? null) === null ? null : 'ending in '.self::lastFour($patient->phone),
                    'verified' => self::verifiedCode($order->id, $order->user_id) !== null],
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
     * Texts the patient a code to confirm that it is them who asks.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function sendCode(int $orderId, object $patient): array
    {
        $order = DB::table('orders')->where('id', $orderId)->first();
        if (($refusal = $this->refusal($order, $patient)) !== null) {
            return $refusal;
        }
        if (! self::leaveAllowed($order)) {
            return [403, ['message' => self::HANDED_OVER, 'errors' => 'Forbidden']];
        }
        $lastFour = self::lastFour($patient->phone ?? null);
        if ($lastFour === null || ! app(Sms::class)->isConfigured()) {
            return [422, ['message' => 'A code cannot be texted to you'.($lastFour === null ? ': there is no mobile number on your account' : ' right now').'. Call your pharmacy to ask for this by phone.', 'errors' => 'Phone']
                + self::pharmacyContact($order)];
        }
        if (DB::table('not_home_codes')->where('order_id', $orderId)->where('patient_id', $patient->id)->where('created_at', '>=', now()->subMinutes(15))->count() >= self::CODES_PER_QUARTER_HOUR) {
            return [429, ['message' => 'Too many codes were asked for. Wait a few minutes and try again.', 'errors' => 'Too Many Requests']];
        }
        $code = (string) random_int(100000, 999999);
        $id = DB::table('not_home_codes')->insertGetId(['order_id' => $orderId, 'patient_id' => $patient->id, 'code_hash' => self::codeHash($orderId, $code), 'phone' => $lastFour,
            'expires_at' => now()->addMinutes(self::CODE_MINUTES), 'created_at' => now()]);
        if (! app(Sms::class)->send($patient->phone, "QuikMedix: $code is your code to confirm a delivery request for order #$orderId. It expires in ".self::CODE_MINUTES.' minutes. If you did not ask for it, ignore this text.')) {
            DB::table('not_home_codes')->where('id', $id)->delete();

            return [503, ['message' => 'The code could not be texted right now. Try again, or call your pharmacy.', 'errors' => 'Sms'] + self::pharmacyContact($order)];
        }

        return [200, ['message' => "We texted a code to your number ending in $lastFour.", 'phone' => "ending in $lastFour", 'expires_in' => self::CODE_MINUTES * 60]];
    }

    /**
     * The patient types the code in. A wrong code counts; after a few the code is void.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function verifyCode(int $orderId, object $patient, string $code): array
    {
        return DB::transaction(function () use ($orderId, $patient, $code): array {
            $sent = DB::table('not_home_codes')->where('order_id', $orderId)->where('patient_id', $patient->id)->whereNull('verified_at')->whereNull('used_at')->orderByDesc('id')->lockForUpdate()->first();
            if ($sent === null || now()->gte($sent->expires_at)) {
                return [422, ['message' => 'That code has expired. Ask for a new one.', 'errors' => 'Code', 'verified' => false]];
            }
            if ((int) $sent->attempts >= self::CODE_TRIES) {
                return [422, ['message' => 'Too many wrong tries. Ask for a new code.', 'errors' => 'Code', 'verified' => false]];
            }
            if (! hash_equals($sent->code_hash, self::codeHash($orderId, preg_replace('/\D/', '', $code) ?? ''))) {
                DB::table('not_home_codes')->where('id', $sent->id)->increment('attempts');
                $left = self::CODE_TRIES - (int) $sent->attempts - 1;

                return [422, ['message' => $left > 0 ? 'That code is not right. You have '.$left.($left === 1 ? ' try' : ' tries').' left.' : 'That code is not right. Ask for a new code.', 'errors' => 'Code', 'verified' => false]];
            }
            DB::table('not_home_codes')->where('id', $sent->id)->update(['verified_at' => now()]);

            return [200, ['message' => 'Your identity is confirmed.', 'verified' => true]];
        });
    }

    /**
     * The patient submits the request to have the order left unattended. It always waits for
     * the pharmacy's approval: the driver has nothing until then.
     *
     * @param  string  $signature  where the picture of the signature drawn in the app was saved
     * @param  string  $photo  where the picture the camera took while signing was saved, on the private disk
     * @param  bool  $askUnpaid  the patient asks the pharmacy to leave the co-pay unpaid too
     * @param  bool  $understood  the patient ticked "I understand and confirm this request"
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function leave(int $orderId, object $patient, string $spot, string $signature, string $photo, bool $askUnpaid, bool $understood): array
    {
        return DB::transaction(function () use ($orderId, $patient, $spot, $signature, $photo, $askUnpaid, $understood): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (($refusal = $this->refusal($order, $patient)) !== null) {
                return $refusal;
            }
            if (! self::leaveAllowed($order)) {
                return [403, ['message' => self::HANDED_OVER, 'errors' => 'Forbidden']];
            }
            $code = self::verifiedCode($orderId, $patient->id);
            if ($code === null) {
                return [422, ['message' => 'Confirm who you are with the code we text you before you send this request.', 'errors' => 'Identity']];
            }
            if (! $understood) {
                return [422, ['message' => 'Tick "I understand and confirm this request" to send it.', 'errors' => 'Confirm']];
            }
            $due = self::copayDue($order);
            if ($due && ! $askUnpaid) {
                return [422, ['message' => 'This order has a co-pay of $'.number_format((float) $order->copay, 2).'. Pay it in the app, or ask your pharmacy to approve leaving it unpaid.', 'errors' => 'Copay', 'copay_due' => true]];
            }

            // One request stands for an order: a new one takes the place of the last.
            DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->whereIn('status', ['awaiting_approval', 'active'])
                ->update(['status' => 'replaced', 'closed_at' => now(), 'updated_at' => now()]);
            DB::table('not_home_codes')->where('id', $code->id)->update(['used_at' => now()]);
            $copay = round((float) $order->copay, 2);
            $id = DB::table('not_home_requests')->insertGetId([
                'order_id' => $orderId, 'patient_id' => $patient->id, 'kind' => 'leave', 'status' => 'awaiting_approval',
                'spot' => $spot, 'signature' => $signature, 'photo' => $photo, 'verified_at' => $code->verified_at, 'verified_phone' => $code->phone, 'copay_amount' => $copay,
                'copay_state' => $due ? 'approval_pending' : ($copay > 0 ? 'paid' : 'none'), 'driver_id' => $order->driver_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            OrderTimeline::add($orderId, 'leave_requested', 'Will not be home. Asked for the medication to be left unattended at: "'.$spot.'", and confirmed understanding that it needs the pharmacy\'s approval. Signed in the app.', $patient, $signature);
            OrderTimeline::add($orderId, 'identity', 'Identity confirmed with a code texted to the number ending in '.$code->phone.'.', $patient);
            OrderTimeline::add($orderId, 'photo', 'Agreed to photo verification: the app\'s camera took a picture while they signed. The pharmacy sees it with the request.', $patient);
            if ($copay > 0) {
                OrderTimeline::add($orderId, 'copay', $due ? 'Co-pay $'.number_format($copay, 2).' is not paid. Asked the pharmacy to approve leaving it unpaid too.'
                    : 'Co-pay $'.number_format($copay, 2).' is paid: '.strtolower((string) DB::table('statuses_copay')->where('id', $order->statuse_copay)->value('name')).'.', $patient);
            }
            DB::afterCommit(function () use ($order, $spot, $due, $copay): void {
                $unpaid = $due ? ' The co-pay of $'.number_format($copay, 2).' is unpaid and they ask to leave it so.' : '';
                self::alertDispatch($order, 'Customer will not be home', 'Order #'.$order->id.': the customer asks to have it left unattended at "'.$spot.'". Waiting for the pharmacy\'s approval.'.$unpaid);
                self::alertPharmacy($order, 'Approval needed', 'Order #'.$order->id.': the customer will not be home and asks to have the medication left unattended at "'.$spot.'".'.$unpaid.' Approve or decline it on the order.');
            });

            return [201, ['message' => 'Sent. Your pharmacy has been asked to approve leaving your medication unattended. Your driver gets your instructions only once it does.',
                'status' => 'awaiting_approval', 'request_id' => $id]];
        });
    }

    /**
     * The patient takes the request back: the delivery goes ahead as an ordinary one.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function withdraw(int $orderId, object $patient): array
    {
        return DB::transaction(function () use ($orderId, $patient): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (($refusal = $this->refusal($order, $patient)) !== null) {
                return $refusal;
            }
            $request = DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->whereIn('status', ['awaiting_approval', 'active'])->orderByDesc('id')->first();
            if ($request === null) {
                return [409, ['message' => 'There is no request to withdraw.', 'errors' => 'Nothing']];
            }
            $approved = $request->status === 'active';
            DB::table('not_home_requests')->where('id', $request->id)->update(['status' => 'withdrawn', 'closed_at' => now(), 'updated_at' => now()]);
            OrderTimeline::add($orderId, 'withdrawn', 'Withdrew the request to have the medication left at "'.$request->spot.'"'.($approved ? ', which the pharmacy had approved' : ', before the pharmacy answered').'. The delivery goes ahead as usual.', $patient);
            DB::afterCommit(function () use ($order, $request, $approved): void {
                self::alertDispatch($order, 'Customer withdrew a request', 'Order #'.$order->id.': the customer withdrew the request to have it left at "'.$request->spot.'". It is delivered as usual.');
                self::alertPharmacy($order, 'Request withdrawn', 'Order #'.$order->id.': the customer withdrew the request to have it left unattended. Nothing is left to approve.');
                if ($approved && ! empty($order->driver_id)) {
                    Notifications::send_push($order->driver_id, 'QuikMedix', 'Order #'.$order->id.': the customer withdrew the drop-off instructions. Do not leave it unattended: hand it over as usual.');
                }
            });

            return [200, ['message' => 'Your request is withdrawn. Your delivery goes ahead as usual: someone needs to be there to receive it.', 'status' => 'withdrawn']];
        });
    }

    /**
     * The patient does not want their picture taken and asks the pharmacy to approve it by
     * phone instead. Nothing is approved here: the pharmacy is told to call them.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function askByPhone(int $orderId, object $patient, ?string $note): array
    {
        $order = DB::table('orders')->where('id', $orderId)->first();
        if (($refusal = $this->refusal($order, $patient)) !== null) {
            return $refusal;
        }
        if (! self::leaveAllowed($order)) {
            return [403, ['message' => self::HANDED_OVER, 'errors' => 'Forbidden']];
        }
        if (OrderTimeline::of($orderId)->where('kind', 'asked_by_phone')->where('created_at', '>=', now()->subMinutes(15)->toDateTimeString())->isNotEmpty()) {
            return [429, ['message' => 'Your pharmacy already has your message. Call them if it is urgent.', 'errors' => 'Too Many Requests'] + self::pharmacyContact($order)];
        }
        $note = trim((string) $note) === '' ? null : mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $note)), 0, 300);
        OrderTimeline::add($orderId, 'asked_by_phone', 'Will not be home, did not agree to photo verification, and asked the pharmacy to call about leaving the medication unattended.'.($note === null ? '' : ' Message: '.$note), $patient);
        $phone = trim((string) ($patient->phone ?? ''));
        self::alertPharmacy($order, 'Customer asks for a call', 'Order #'.$orderId.': the customer will not be home and asks you to call'.($phone === '' ? '' : ' '.$phone).' about leaving the medication unattended. Nothing was approved in the app.'.($note === null ? '' : ' Message: '.$note));
        self::alertDispatch($order, 'Customer asks the pharmacy for a call', 'Order #'.$orderId.': the customer will not be home and asked the pharmacy to call about leaving it unattended. Nothing was approved in the app.');

        return [200, ['message' => 'Your pharmacy has your message and will call you. Nothing changes for your delivery until they do.', 'sent' => true] + self::pharmacyContact($order)];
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
                self::alertPharmacy($order, 'Customer moved a delivery', 'Order #'.$order->id.' was moved '.$words.' by the customer.', 'not_home');
                if ($driver !== null) {
                    Notifications::send_push($driver->id, 'QuikMedix', 'Order #'.$order->id.': the customer moved the delivery to '.self::day($date).'. Do not deliver it.'.($carried ? ' Bring it back to the hub.' : ' It is off your route.'));
                }
            });

            return [200, ['message' => 'Your delivery is now set for '.self::day($date).'.', 'status' => $carried ? 'returning' : 'done', 'old_date' => $old, 'new_date' => $date, 'request_id' => $id]];
        });
    }

    /**
     * The pharmacy answers a request to leave the medication unattended, and with it a request
     * to leave the co-pay unpaid.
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
            $unpaid = $request->copay_state === 'approval_pending';
            $withCopay = $unpaid ? ', with the co-pay of $'.number_format((float) $request->copay_amount, 2).' unpaid' : '';
            DB::table('not_home_requests')->where('id', $requestId)->update([
                'status' => $approve ? 'active' : 'denied', 'copay_state' => $unpaid ? ($approve ? 'approved' : 'denied') : $request->copay_state, 'decided_by' => $staff->id, 'decided_at' => now(),
                'decision_note' => $note, 'closed_at' => $approve ? null : now(), 'updated_at' => now(),
            ]);
            OrderTimeline::add($order->id, $approve ? 'approved' : 'denied', ($approve ? 'Approved' : 'Declined').' leaving the medication unattended at "'.$request->spot.'"'.$withCopay.'.'.($note === null ? '' : ' Note: '.$note), $staff);
            if ($approve) {
                $this->send($requestId, $order);
            }
            DB::afterCommit(function () use ($order, $approve, $withCopay): void {
                Notifications::send_push($order->user_id, 'QuikMedix', $approve
                    ? 'Your pharmacy approved leaving order #'.$order->id.' unattended'.$withCopay.'. Your driver has your instructions.'
                    : 'Your pharmacy did not approve leaving order #'.$order->id.' unattended'.$withCopay.'. Please contact your pharmacy, or pick another day in the app.');
                self::alertDispatch($order, $approve ? 'Unattended delivery approved' : 'Unattended delivery declined', 'Order #'.$order->id.': the pharmacy '.($approve ? 'approved' : 'declined').' leaving it unattended'.$withCopay.'.');
            });

            return [true, $approve ? 'Approved. The driver has the customer\'s instructions.' : 'Declined. The customer has been told.'];
        });
    }

    /**
     * A co-pay was paid by card: in the app, or charged by staff from the order page. Paying confirms
     * and approves nothing: a request that waits for the pharmacy still waits, now with only the
     * unattended delivery to be approved.
     *
     * @param  object|null  $payer  the users row of who paid or charged
     * @param  string|null  $said  the timeline's words when it was not the customer in the app
     */
    public static function copayPaid(int|string $orderId, ?object $payer, ?string $said = null): void
    {
        if (! self::ready()) {
            return;
        }
        $order = DB::table('orders')->where('id', $orderId)->first();
        OrderTimeline::add($orderId, 'copay', $said ?? 'Co-pay $'.number_format((float) $order->copay, 2).' paid by card in the app.', $payer);
        DB::table('not_home_requests')->where('order_id', $orderId)->where('kind', 'leave')->where('status', 'awaiting_approval')->where('copay_state', 'approval_pending')
            ->update(['copay_state' => 'paid', 'updated_at' => now()]);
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
     * What the order's screen in the patient app shows in place of the two buttons: what was
     * asked and where it stands. Null when nothing stands and the buttons are shown.
     *
     * "actions" are what the card offers: withdraw, reschedule, call_pharmacy, contact_dispatch.
     *
     * @return array{state: string, title: string, text: string, actions: list<string>}|null
     */
    public static function card(object $order, ?object $leave, ?object $moved, bool $arrived): ?array
    {
        $standing = $leave !== null && in_array($leave->status, ['awaiting_approval', 'active'], true) ? $leave : null;
        if ($arrived) {
            return ['state' => 'arrived', 'title' => 'Driver arrived', 'text' => 'Changes are no longer available.'.match ($standing->status ?? null) {
                'active' => ' Your driver has your approved instructions: leave it at "'.$standing->spot.'".',
                'awaiting_approval' => ' Your pharmacy has not answered your request, so someone needs to receive the delivery.',
                default => '',
            }, 'actions' => ['contact_dispatch']];
        }
        if ($standing !== null) {
            return $standing->status === 'active'
                ? ['state' => 'approved', 'title' => 'Unattended delivery approved', 'text' => 'Your driver will leave your medication at "'.$standing->spot.'" and take a photo of it there.', 'actions' => ['withdraw']]
                : ['state' => 'pending', 'title' => 'Waiting for pharmacy approval', 'text' => 'You asked to have your medication left at "'.$standing->spot.'". Your driver gets these instructions only if your pharmacy approves.', 'actions' => ['withdraw']];
        }
        // Nothing stands: the last thing that was asked, when it is still what the patient needs to know.
        $last = collect([$leave, $moved])->filter()->sortByDesc(fn (object $request): string => (string) $request->created_at.sprintf('%012d', $request->id))->first();
        if ($last === null) {
            return null;
        }
        if ($last->kind === 'reschedule') {
            // Until the new day comes; from then on the delivery is managed like any other.
            return now()->toDateString() >= (string) $last->new_date ? null
                : ['state' => 'rescheduled', 'title' => 'New delivery date confirmed', 'text' => 'Your delivery is set for '.date('l, F j', (int) strtotime((string) $last->new_date)).'.', 'actions' => ['reschedule']];
        }

        return match ($last->status) {
            'denied' => ['state' => 'declined', 'title' => 'Request declined', 'text' => 'Please contact your pharmacy.'.(empty($last->decision_note) ? '' : ' Their note: '.$last->decision_note).' Someone needs to receive this delivery, or pick another day.',
                'actions' => ['call_pharmacy', 'reschedule']],
            'no_access' => ['state' => 'declined', 'title' => 'The driver could not reach the spot', 'text' => 'Dispatch has been told and will contact you. Your medication was not left.', 'actions' => ['contact_dispatch', 'reschedule']],
            default => null,
        };
    }

    /** The picture taken while the customer signed, for the pharmacy's page: who may see it, and its bytes. */
    public static function photoOf(int $requestId, int $orderId, int $pharmacyId): ?string
    {
        if (! self::ready()) {
            return null;
        }
        $path = DB::table('not_home_requests')->join('orders', 'orders.id', '=', 'not_home_requests.order_id')->where('not_home_requests.id', $requestId)
            ->where('orders.id', $orderId)->where('orders.pharmacy_id', $pharmacyId)->value('not_home_requests.photo');

        return empty($path) || ! Storage::disk('local')->exists($path) ? null : $path;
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

    /** The code the patient confirmed for this order a short while ago and has not used yet, or null. */
    private static function verifiedCode(int|string $orderId, int|string $patientId): ?object
    {
        return DB::table('not_home_codes')->where('order_id', $orderId)->where('patient_id', $patientId)->whereNull('used_at')
            ->where('verified_at', '>=', now()->subMinutes(self::VERIFIED_MINUTES))->orderByDesc('id')->first();
    }

    /** What is kept of a code: a hash that cannot be made without the application's key. */
    private static function codeHash(int|string $orderId, string $code): string
    {
        return hash_hmac('sha256', $orderId.':'.$code, (string) config('app.key'));
    }

    /** The last four digits of a number a text can go to, or null. */
    private static function lastFour(?string $phone): ?string
    {
        $number = Sms::e164($phone);

        return $number === null ? null : substr($number, -4);
    }

    /**
     * The pharmacy to call, for an answer that sends the patient there.
     *
     * @return array{pharmacy: array{name: ?string, phone: ?string}}
     */
    private static function pharmacyContact(object $order): array
    {
        $pharmacy = DB::table('pharmacys')->where('id', $order->pharmacy_id)->first(['name', 'phone']);

        return ['pharmacy' => ['name' => $pharmacy->name ?? null, 'phone' => empty($pharmacy->phone) ? null : (string) $pharmacy->phone]];
    }

    /** QuikMedix dispatch and the super admins. */
    private static function alertDispatch(object $order, string $title, string $body): void
    {
        Notifications::send_push_web(array_map('strval', RequestDispatchApproval::reviewerIds()), $title, $body, url(route('orders.show', [$order->pharmacy_id, $order->id], false)), 'not_home');
    }

    /** The staff of the pharmacy that placed the order: asked for an answer, or only told. */
    private static function alertPharmacy(object $order, string $title, string $body, string $kind = 'not_home_approval'): void
    {
        $staff = DB::table('users')->where('role', 'medic')->where('pharmacy_id', $order->pharmacy_id)->where('isactive', 1)->where('isblocked', 0)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        Notifications::send_push_web($staff, $title, $body, url(route('orders.show', [$order->pharmacy_id, $order->id], false)), $kind);
    }

    private static function day(string $date): string
    {
        return date('m/d/Y', (int) strtotime($date));
    }
}
