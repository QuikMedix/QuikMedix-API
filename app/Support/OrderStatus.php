<?php

namespace App\Support;

use Illuminate\Support\Carbon;

class OrderStatus
{
    public const int READY_FOR_PICKUP = 1;

    public const int ON_THE_WAY = 3;

    public const int DELIVERED = 4;

    public const int CANCELLED = 5;

    /** Collected from the pharmacy and on its way to the hub, not to the patient. */
    public const int PICKED_UP = 6;

    public const int HUB = 7;

    public const int PATIENT_UNAVAILABLE = 8;

    public const int REFUSED = 9;

    /** Brought back to the pharmacy without being delivered. */
    public const int RETURNED = 10;

    /**
     * Statuses a driver may report only with dispatcher approval.
     */
    public const array NEEDS_DISPATCH_APPROVAL = [self::PATIENT_UNAVAILABLE, self::REFUSED];

    public static function label(int|string|null $id, ?string $name = null): string
    {
        return match ((int) $id) {
            self::READY_FOR_PICKUP => 'Ready for pickup',
            self::ON_THE_WAY => 'On the way',
            self::HUB => 'Hub',
            default => trim((string) $name) !== '' ? $name : 'Unknown status',
        };
    }

    /**
     * When a delivered order was handed over, with its UTC offset, for the mobile apps to show in the
     * phone's own time. `orders.finish` is written in the application's time zone without one.
     */
    public static function deliveredAt(int|string|null $id, ?string $finish): ?string
    {
        if ((int) $id !== self::DELIVERED || trim((string) $finish) === '') {
            return null;
        }

        return Carbon::parse($finish, config('app.timezone'))->toIso8601String();
    }
}
