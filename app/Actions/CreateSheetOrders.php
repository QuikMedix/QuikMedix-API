<?php

namespace App\Actions;

use App\Models\Order;
use App\Models\Rx;
use App\Models\User;
use App\Support\Branding;
use App\Support\DispatchZones;
use App\Support\Notifications;
use App\Support\OrderStatus;
use App\Support\ServiceGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes the orders of a checked sheet, the way the order form makes one: the customer is found by
 * phone or added, the order is saved with its prescriptions, zoned, priced, and announced.
 *
 * Each order stands alone. One that cannot be made is reported and the others are still made.
 */
class CreateSheetOrders
{
    public function __construct(private ClaimRegisteredPatient $claim, private SendWelcomeSms $welcomeSms, private QuoteDelivery $quote) {}

    /**
     * @param  list<array<string, mixed>>  $orders  what ReadOrderSheet found ready
     * @param  bool  $textLogins  text a new customer their app login, as adding a customer by hand does
     * @return array{created: list<array{order_id: int, who: string, rows: list<int>, new_customer: bool}>, failed: list<array{rows: list<int>, who: string, message: string}>}
     */
    public function handle(int|string $pharmacyId, array $orders, User $by, bool $textLogins): array
    {
        $created = [];
        $failed = [];
        $urgent = [];
        $toAnnounce = [];
        foreach ($orders as $order) {
            $who = trim($order['first_name'].' '.$order['last_name']);
            try {
                // Asked again here: the file may have been sent twice, or by two people at once.
                $patient = $this->onFile($pharmacyId, $order['phone']);
                $already = $patient === null ? null : ReadOrderSheet::alreadyOrdered($pharmacyId, $patient->id, array_column($order['rxs'], 'rx_id'));
                if ($already !== null) {
                    $failed[] = ['rows' => $order['rows'], 'who' => $who, 'message' => 'RX '.rtrim($already->rx_id, '-').' is already on order #'.$already->id.' of this customer, so no second order was made.'];

                    continue;
                }
                // The Service Areas: the delivery asked for has to be open in the state of the address the order goes to (when that check is on).
                $closed = $patient !== null && empty($order['address_changes'])
                    ? ServiceGate::refusal($patient, $order['delivery_time'])
                    : ServiceGate::refusalAt($order['found_address'] ?? null, $order['zip'] ?? null, $order['delivery_time']);
                if ($closed !== null) {
                    $failed[] = ['rows' => $order['rows'], 'who' => $who, 'message' => $closed.' No order was made.'];

                    continue;
                }
                [$patientId, $isNew] = $this->customer($pharmacyId, $patient, $order, $textLogins);
                $orderId = $this->order($pharmacyId, $patientId, $order, $by);
            } catch (Throwable $problem) {
                Log::error('Order sheet import: an order could not be made.', ['pharmacy' => $pharmacyId, 'rows' => $order['rows'], 'problem' => $problem->getMessage()]);
                $failed[] = ['rows' => $order['rows'], 'who' => $who, 'message' => 'This order could not be saved. Nothing was made for it: add it by hand, or upload these rows again.'];

                continue;
            }
            $created[] = ['order_id' => $orderId, 'who' => $who, 'rows' => $order['rows'], 'new_customer' => $isNew];
            if (in_array((int) $order['delivery_time'], [3, 4], true)) {
                $urgent[] = $orderId;
            }
            // The order's zone and its ID check are part of the order; they are set before the next one is made.
            DispatchZones::stampOrder($orderId);
            \App\Actions\OfferSameDayOrder::quietly($orderId);
            CustomerIdCheck::ask($orderId, (bool) $order['id_check']);
            $toAnnounce[] = [$orderId, $patientId, $order];
        }
        // Pricing may ask the map service and telling a customer sends a notification or a text: with hundreds of
        // orders that takes minutes, so it is done once the result page has been sent.
        app()->terminating(function () use ($toAnnounce): void {
            foreach ($toAnnounce as [$orderId, $patientId, $order]) {
                $this->afterSaving($orderId, $patientId, $order);
            }
        });
        if ($urgent !== []) {
            // One notice to dispatch for the file, not one for each order.
            Notifications::send_push_web(array_map('strval', User::where('role', 'admin')->orWhere('role', 'logist')->pluck('id')->toArray()),
                'Attention!',
                count($urgent) === 1 ? 'Urgent order No.'.$urgent[0].' has been created, which needs to be processed promptly.'
                    : count($urgent).' urgent orders have been created from an uploaded sheet (No.'.implode(', ', array_slice($urgent, 0, 10)).(count($urgent) > 10 ? ', …' : '').'), which need to be processed promptly.',
                url('/').'/orders/'.$pharmacyId.'?statuse%5B%5D=1',
                'rush_order'
            );
        }

        return ['created' => $created, 'failed' => $failed];
    }

    /** The pharmacy's customer with this phone, when it has one. */
    private function onFile(int|string $pharmacyId, string $phone): ?object
    {
        return DB::table('users')->where('pharmacy_id', $pharmacyId)->where('role', 'user')
            ->whereIn('phone', ReadOrderSheet::phoneSpellings($phone))->orderBy('id')->first();
    }

    /**
     * The customer an order is for: the pharmacy's customer with this phone, with the address
     * brought up to date, or a new one.
     *
     * @param  array<string, mixed>  $order
     * @return array{0: int, 1: bool} the customer's id, and whether the customer is new to the pharmacy
     */
    private function customer(int|string $pharmacyId, ?object $patient, array $order, bool $textLogins): array
    {
        if ($patient !== null) {
            if (! empty($order['address_changes'])) {
                $suffix = in_array((int) ($patient->primary_address ?? 1), [2, 3], true) ? (string) $patient->primary_address : '';
                DB::table('users')->where('id', $patient->id)->update(array_filter([
                    'address'.$suffix => $order['found_address'], 'location'.$suffix => $order['location'], 'zip'.$suffix => $order['zip'],
                    'apartment'.$suffix => $order['apartment'] === '' ? null : $order['apartment'],
                ], fn ($value): bool => $value !== null));
            }

            return [(int) $patient->id, false];
        }

        $details = [
            'name' => $order['first_name'], 'last_name' => $order['last_name'], 'birth_date' => $order['birth_date'],
            'address' => $order['found_address'], 'location' => $order['location'], 'zip' => $order['zip'],
            'apartment' => $order['apartment'] === '' ? null : $order['apartment'],
        ];
        // An e-mail belongs to one customer of a pharmacy; one already in use is left out.
        $email = $order['email'] !== '' && ! DB::table('users')->where('pharmacy_id', $pharmacyId)->where('email', $order['email'])->exists() ? $order['email'] : null;
        // A number that registered in the app keeps its account; it joins this pharmacy.
        $claimed = $this->claim->handle($order['phone'], $pharmacyId, [...$details, 'email' => $email]);
        if ($claimed !== null) {
            return [$claimed, true];
        }
        $password = bin2hex(random_bytes(4));
        $patientId = (int) DB::table('users')->insertGetId([
            ...$details,
            'phone' => $order['phone'],
            'isactive' => '1',
            'email' => $email ?? 'patients'.User::query()->max('id').'@'.config('branding.account_email_domain'),
            'image' => '',
            'password' => Hash::make($password),
            'pharmacy_id' => $pharmacyId,
        ]);
        if ($textLogins) {
            $this->welcomeSms->handle(DB::table('users')->where('id', $patientId)->first(), $password);
        }

        return [$patientId, true];
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function order(int|string $pharmacyId, int $patientId, array $order, User $by): int
    {
        $notes = trim((empty($order['also_for']) ? '' : 'For '.implode(', ', $order['also_for']).'. ').$order['notes']);
        $copay = (float) $order['copay'];

        return DB::transaction(function () use ($pharmacyId, $patientId, $order, $by, $notes, $copay): int {
            $orderId = (int) Order::query()->insertGetId([
                'statuse_id' => OrderStatus::READY_FOR_PICKUP, 'pharmacy_id' => $pharmacyId, 'medic_id' => $by->id, 'driver_id' => null, 'user_id' => $patientId,
                'copay' => $copay > 0 ? $copay : '0',
                // No copay, a copay to collect, or one already paid at the pharmacy: as the order form sets it.
                'statuse_copay' => $order['copay_paid'] ? '6' : ($copay > 0 ? '2' : '1'),
                'delivery_method_id' => $order['delivery_method'], 'special_instructions' => $notes === '' ? null : mb_substr($notes, 0, 1000),
                'count_bags' => $order['bags'], 'extra_charge_driver' => 0.0, 'type_driver' => '1',
                'delivery_time_id' => $order['delivery_time'], 'delivery_time_range' => '9:00 AM;12:00 AM',
                'delivery_date' => $order['delivery_date'] ?? ((int) $order['delivery_time'] === 1 ? now()->addDay()->toDateString() : now()->toDateString()),
                'fridge' => $order['fridge'] ? '1' : '0',
            ]);
            Rx::query()->insert(array_map(fn (array $rx): array => ['order_id' => $orderId, 'rx_id' => $rx['rx_id'], 'rx_date' => $rx['rx_date'], 'rx_count' => 1, 'rx_recipient' => null], $order['rxs']));

            return $orderId;
        });
    }

    /**
     * What else the order form does once an order is saved: the delivery fee is quoted and kept, and
     * the customer is told. None of it undoes the order when it fails.
     *
     * @param  array<string, mixed>  $order
     */
    private function afterSaving(int $orderId, int $patientId, array $order): void
    {
        try {
            $this->quote->remember($orderId);
            $address = $order['found_address'].($order['apartment'] === '' ? '' : ' Apt '.$order['apartment']);
            Notifications::send_push($patientId, 'QuikMedix', "created your order #$orderId (medicines), which will be delivered to: $address. If the address is wrong, please contact ".Branding::supportContact().' as soon as possible');
        } catch (Throwable $problem) {
            Log::warning('Order sheet import: an order was made, and a step after it failed.', ['order' => $orderId, 'problem' => $problem->getMessage()]);
        }
    }
}
