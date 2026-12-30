<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The check of a new order against the Service Areas: an order for a QuikMedix driver is taken
 * only when its network is open in the state of the delivery address. Same day, ASAP and After
 * Hours orders ask for Same Day; Next day orders ask for Next Day and the state's hub.
 *
 * - Off until a Super Admin switches it on (Service Areas page, or SERVICE_AREAS_ENFORCED): while
 *   it is off nothing is refused.
 * - An order the pharmacy's own driver delivers is not QuikMedix's network and is never refused.
 * - The check never stops an order by failing itself: a problem here is reported and the order is taken.
 */
final class ServiceGate
{
    public const string UNKNOWN = "QuikMedix could not tell which state this delivery address is in. Add the ZIP code to the customer's address.";

    private const string SWITCH = 'enforce';

    /** Whether new orders are checked. A saved choice wins over the server's setting. */
    public static function on(): bool
    {
        if (! ServiceMap::ready()) {
            return false;
        }
        $saved = rescue(fn () => DB::table('service_settings')->where('key', self::SWITCH)->value('value'), null, false);

        return $saved === null ? (bool) config('service.enforce', false) : (string) $saved === '1';
    }

    public static function turn(bool $on, ?int $by): void
    {
        DB::table('service_settings')->updateOrInsert(['key' => self::SWITCH], ['value' => $on ? '1' : '0', 'updated_by' => $by, 'updated_at' => now()]);
    }

    /**
     * The state a patient's deliveries go to: by the ZIP code or the state written in the address
     * deliveries go to, or else by the dispatch zone that address lies in.
     */
    public static function stateOfPatient(?object $patient): ?string
    {
        if ($patient === null) {
            return null;
        }
        $suffix = in_array((int) ($patient->primary_address ?? 1), [2, 3], true) ? (string) (int) $patient->primary_address : '';
        $state = ServiceMap::stateOfAddress($patient->{'address'.$suffix} ?? null, $patient->{'zip'.$suffix} ?? null);
        if ($state !== null) {
            return $state;
        }
        $zone = DispatchZones::zoneIdFor($patient->{'location'.$suffix} ?? null);
        $state = $zone === null ? null : strtoupper((string) DB::table('dispatch_zones')->where('id', $zone)->value('state'));

        return isset(ServiceMap::STATES[$state]) ? $state : null;
    }

    /** Why a delivery of this kind cannot be made in the state, or null when it can. Says the same whether the check is on or off. */
    public static function verdict(?string $state, mixed $deliveryTimeId): ?string
    {
        if ($state === null || ! isset(ServiceMap::STATES[strtoupper($state)])) {
            return self::UNKNOWN;
        }
        $answer = ServiceMap::availability($state, ServiceMap::network(is_scalar($deliveryTimeId) ? (int) $deliveryTimeId : null));

        return $answer['open'] ? null : $answer['why'];
    }

    /**
     * Why this order is not taken, or null when it is: always null while the check is off, and for
     * an order the pharmacy's own driver delivers.
     *
     * What a form sent is taken as it comes: a value that is no number is no delivery time and no patient.
     *
     * @param  object|null  $patient  the users row the order is for
     * @param  mixed  $deliveryTimeId  the delivery time's id
     * @param  mixed  $typeDriver  1 or empty: a QuikMedix driver; 2: the pharmacy's own
     */
    public static function refusal(?object $patient, mixed $deliveryTimeId, mixed $typeDriver = 1): ?string
    {
        return self::checked($typeDriver, fn (): ?string => self::verdict(self::stateOfPatient($patient), $deliveryTimeId));
    }

    /** The same, for a patient known by id. */
    public static function refusalFor(mixed $patientId, mixed $deliveryTimeId, mixed $typeDriver = 1): ?string
    {
        return self::checked($typeDriver, fn (): ?string => self::verdict(
            self::stateOfPatient(empty($patientId) || ! is_scalar($patientId) ? null : DB::table('users')->where('id', $patientId)->first()), $deliveryTimeId));
    }

    /** The same, for an address as it is written, before there is a patient: a row of an uploaded sheet. */
    public static function refusalAt(?string $address, ?string $zip, mixed $deliveryTimeId, mixed $typeDriver = 1): ?string
    {
        return self::checked($typeDriver, fn (): ?string => self::verdict(ServiceMap::stateOfAddress($address, $zip), $deliveryTimeId));
    }

    /**
     * What the check would have said of the orders for QuikMedix drivers made in the last days,
     * whether it is on or off: how many, how many it refuses, and why. For looking before it is switched on.
     *
     * @return array{days: int, orders: int, refused: int, reasons: array<string, int>}
     */
    public static function lookBack(int $days = 7): array
    {
        $orders = DB::table('orders')->join('users', 'users.id', '=', 'orders.user_id')->leftJoin('dispatch_zones', 'dispatch_zones.id', '=', 'orders.dispatch_zone_id')
            ->where('orders.created', '>=', now()->subDays($days))->where('orders.statuse_id', '!=', OrderStatus::CANCELLED)
            ->where(fn ($query) => $query->whereNull('orders.type_driver')->orWhere('orders.type_driver', '!=', 2))
            ->orderByDesc('orders.id')->limit(5000)
            ->get(['orders.id', 'orders.delivery_time_id', 'dispatch_zones.state as zone_state', 'users.primary_address', 'users.address', 'users.address2', 'users.address3', 'users.zip', 'users.zip2', 'users.zip3']);
        $reasons = [];
        foreach ($orders as $order) {
            $suffix = in_array((int) ($order->primary_address ?? 1), [2, 3], true) ? (string) (int) $order->primary_address : '';
            $state = ServiceMap::stateOfAddress($order->{'address'.$suffix} ?? null, $order->{'zip'.$suffix} ?? null) ?? (empty($order->zone_state) ? null : strtoupper($order->zone_state));
            $why = self::verdict($state, $order->delivery_time_id);
            if ($why !== null) {
                $reasons[$why] = ($reasons[$why] ?? 0) + 1;
            }
        }
        arsort($reasons);

        return ['days' => $days, 'orders' => count($orders), 'refused' => array_sum($reasons), 'reasons' => $reasons];
    }

    /** @param  callable(): ?string  $verdict */
    private static function checked(mixed $typeDriver, callable $verdict): ?string
    {
        try {
            return (is_scalar($typeDriver) && (int) $typeDriver === 2) || ! self::on() ? null : $verdict();
        } catch (Throwable $problem) {
            report($problem);

            return null;
        }
    }
}
