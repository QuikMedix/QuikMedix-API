<?php

namespace App\Support;

use App\Actions\QuoteDelivery;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each time a driver went to the door with an order, how it ended, and what the pharmacy is
 * charged for it (order_attempts).
 *
 * The first attempt costs the order's delivery fee: the price of its service and destination,
 * with the fridge surcharge and the order's own extra charge. Each time the driver has to go
 * back, the destination's repeat-attempt price is added once, whatever the service: the 2nd
 * attempt its own, the 3rd and any later one the 3rd's. What an order costs is the sum of its
 * attempts, and its page shows them one by one.
 *
 * An attempt is written when it ends: the order was delivered, or dispatch confirmed with the
 * pharmacy that the customer was unavailable or refused it. Going back to the hub, a new date
 * and a return to the pharmacy are not attempts.
 */
final class OrderAttempts
{
    public const string DELIVERED = 'delivered';

    public const string UNAVAILABLE = 'unavailable';

    public const string REFUSED = 'refused';

    public const array OUTCOMES = [self::DELIVERED => 'Delivered', self::UNAVAILABLE => 'Customer unavailable', self::REFUSED => 'Refused'];

    /** Whether the database has the table yet. Looked up once a request. */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasTable('order_attempts'), false, false));
        }

        return (bool) app($key);
    }

    /**
     * Writes down that an attempt ended. Its charge is worked out with the order's price (charge()).
     *
     * An order is delivered once: when its last attempt already says delivered (its status was
     * put back by hand and it was completed again), that attempt is kept and no new one is added.
     *
     * @param  object  $order  the orders row
     * @param  int|string|null  $driverId  who went to the door, when known
     * @param  int|string|null  $recordedBy  the member of staff who set the status by hand; null when the driver's app or dispatch's review did
     */
    public static function record(object $order, string $outcome, int|string|null $driverId, int|string|null $recordedBy = null): void
    {
        if (! self::ready() || empty($order->id) || ! isset(self::OUTCOMES[$outcome])) {
            return;
        }
        $last = DB::table('order_attempts')->where('order_id', $order->id)->orderByDesc('number')->first();
        if ($last !== null && $last->outcome === self::DELIVERED && $outcome === self::DELIVERED) {
            return;
        }
        try {
            DB::table('order_attempts')->insert(['order_id' => $order->id, 'number' => ((int) ($last->number ?? 0)) + 1, 'outcome' => $outcome,
                'driver_id' => empty($driverId) ? null : $driverId, 'recorded_by' => empty($recordedBy) ? null : $recordedBy, 'created_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // The same attempt arrived twice at once (a photo sent twice): it is written once.
        }
    }

    /**
     * What the order costs with its attempts: the delivery fee for the first, and the repeat
     * price for each one after it. The charge of each attempt is written on it. A repeat
     * attempt's charge, once written, is not worked out again: a later change of the price
     * table does not move it.
     *
     * @param  object  $order  the orders row
     * @param  array<string, mixed>  $quote  the order's delivery fee as QuoteDelivery worked it out
     */
    public static function charge(object $order, array $quote): float
    {
        $total = round((float) $quote['fee'], 2);
        if (! self::ready() || empty($order->id)) {
            return $total;
        }
        foreach (DB::table('order_attempts')->where('order_id', $order->id)->orderBy('number')->get() as $attempt) {
            if ((int) $attempt->number === 1) {
                $first = ['charge' => $total, 'basis' => mb_substr((string) ($quote['basis'] ?? ''), 0, 255)];
                if ($attempt->charge === null || (float) $attempt->charge !== $first['charge'] || $attempt->basis !== $first['basis']) {
                    DB::table('order_attempts')->where('id', $attempt->id)->update($first);
                }

                continue;
            }
            if ($attempt->charge === null) {
                [$charge, $basis] = self::repeatPrice($order, $quote, (int) $attempt->number);
                DB::table('order_attempts')->where('id', $attempt->id)->update(['charge' => $charge, 'basis' => mb_substr($basis, 0, 255)]);
                $attempt->charge = $charge;
            }
            $total += (float) $attempt->charge;
        }

        return round($total, 2);
    }

    /**
     * What going back costs for this order, and where that comes from.
     *
     * Only an order priced by its plan's table has a repeat price. Inside the city the row is
     * the one the delivery address is in; outside it, the row of the miles measured for the order.
     *
     * @param  array<string, mixed>  $quote
     * @return array{0: float, 1: string}
     */
    private static function repeatPrice(object $order, array $quote, int $number): array
    {
        $name = self::ordinal($number).' attempt';
        if (($quote['pricing'] ?? null) !== 'table' || ! isset(PriceTable::ROWS[$quote['zone'] ?? ''])) {
            return [0.0, "$name: no repeat-attempt price. ".($quote['source'] ?? 'This order is not priced by a price table').'.'];
        }
        $pharmacy = DB::table('pharmacys')->where('id', $order->pharmacy_id)->first();
        $plan = DB::table('plans')->where('id', $pharmacy->plan_id ?? 0)->first();
        $table = PriceTable::of($plan);
        $row = $quote['zone'];
        if (in_array($row, ['manh', 'nyc'], true)) {
            $borough = NycBoroughs::of(QuoteDelivery::addressOf(DB::table('users')->where('id', $order->user_id)->first()));
            $row = $borough === null ? $row : PriceTable::cityRow($borough);
        }
        if ($table === null) {
            return [0.0, "$name: no repeat-attempt price. Plan ".($plan->name ?? '').' has no price table now.'];
        }
        $cell = PriceTable::attemptCell($number);
        $priced = $number > 3 ? ' (priced as a '.PriceTable::ATTEMPTS[$cell].')' : '';

        return [$table[$row][$cell], "Plan {$plan->name}: $name$priced, ".PriceTable::ROWS[$row].' $'.number_format($table[$row][$cell], 2)];
    }

    /**
     * An order's attempts, oldest first, each with the driver's name and who set it by hand.
     *
     * @return Collection<int, object>
     */
    public static function of(int|string $orderId): Collection
    {
        if (! self::ready()) {
            return collect();
        }

        return DB::table('order_attempts')->leftJoin('users as driver', 'order_attempts.driver_id', '=', 'driver.id')->leftJoin('users as staff', 'order_attempts.recorded_by', '=', 'staff.id')
            ->where('order_attempts.order_id', $orderId)->orderBy('order_attempts.number')
            ->get(['order_attempts.*', 'driver.name as driver_name', 'driver.last_name as driver_last_name', 'staff.name as staff_name', 'staff.last_name as staff_last_name']);
    }

    /**
     * How many attempts each of these orders has had; an order without any is left out.
     *
     * @param  list<int|string>  $orderIds
     * @return array<int, int> order id => attempts
     */
    public static function counts(array $orderIds): array
    {
        if (! self::ready() || $orderIds === []) {
            return [];
        }

        return DB::table('order_attempts')->whereIn('order_id', $orderIds)->groupBy('order_id')->selectRaw('order_id, count(*) as attempts')
            ->pluck('attempts', 'order_id')->map(fn ($count): int => (int) $count)->all();
    }

    /** 1st, 2nd, 3rd, 4th. */
    public static function ordinal(int $number): string
    {
        $suffix = $number % 100 >= 11 && $number % 100 <= 13 ? 'th' : (['th', 'st', 'nd', 'rd'][$number % 10] ?? 'th');

        return $number.$suffix;
    }
}
