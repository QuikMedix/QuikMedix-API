<?php

namespace App\Actions;

use App\Exceptions\PriceUnavailable;
use App\Support\GeoPoint;
use App\Support\HereMaps;
use App\Support\NycBoroughs;
use App\Support\PriceTable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The delivery fee of an order, worked out in one place for the quote on the order form, the
 * price saved on the order, and through that the invoice.
 *
 * A pharmacy whose tariff plan has an active price table is priced by the table:
 *   1. the delivery address in any of the five boroughs is a city row, whatever the mileage:
 *      Manhattan its own, the other four boroughs theirs;
 *   2. otherwise the driving distance from the pharmacy that hands over the package decides:
 *      up to and including 50 miles the nearer row, above it the farther one;
 *   3. the cell of that row and the order's service is the whole standard fee of the first attempt;
 *   4. a refrigerated package adds the fridge surcharge, and an order's own extra charge is added.
 * Going back after an attempt that did not deliver is charged on top, once an attempt (OrderAttempts).
 * After Hours orders, orders a pharmacy's own driver delivers, and pharmacies with prices of
 * their own keep the older calculation (CalculateOrderTariff::legacy).
 *
 * When the address or the distance cannot be verified the order is not priced: PriceUnavailable
 * says what is missing. It is never priced at $0 and a band is never guessed.
 */
class QuoteDelivery
{
    private const float METERS_IN_MILE = 1609.344;

    /** A measured distance is kept this long, so the form, the saved order and a retry all see the same miles. */
    private const int DISTANCE_DAYS = 30;

    /**
     * The fee of an order as it stands, for saving on it. A table price that was quoted for the
     * same pharmacy, address, service, fridge and extra charge is returned as quoted.
     *
     * @param  object  $order  the orders row
     *
     * @throws PriceUnavailable
     */
    public function forOrder(object $order): float
    {
        return $this->priced($order)['fee'];
    }

    /**
     * The same, with how the fee comes about: the quote as quote() gives it, kept on the order.
     *
     * @return array<string, mixed>
     *
     * @throws PriceUnavailable
     */
    public function priced(object $order): array
    {
        $quote = $this->quote($order, true);
        if (! $quote['ok']) {
            throw new PriceUnavailable($quote['missing']);
        }
        if ($quote['pricing'] === 'table' && ! empty($order->id) && ($order->quote_key ?? null) !== $quote['key']) {
            DB::table('orders')->where('id', $order->id)->update(['quote_fee' => $quote['fee'], 'quote_zone' => $quote['zone'], 'quote_miles' => $quote['miles'],
                'quote_key' => $quote['key'], 'quote_basis' => mb_substr($quote['basis'], 0, 255)]);
        }

        return $quote;
    }

    /** The customer's delivery address as a stored "lat,lng": the one of their addresses they marked as the one to deliver to. */
    public static function addressOf(?object $patient): ?string
    {
        return match ((int) ($patient->primary_address ?? 1)) {
            3 => $patient->location3 ?? null,
            2 => $patient->location2 ?? null,
            default => $patient->location ?? null,
        };
    }

    /**
     * Prices a saved order now, where its plan prices by the table, and keeps the quote on it, so
     * that the price saved at delivery is this one. An order priced the older way is left alone.
     *
     * @return list<string>|null what is missing when it could not be priced; null when it was, or need not be
     */
    public function remember(int|string $orderId): ?array
    {
        if (! PriceTable::ready()) {
            return null;
        }
        $order = DB::table('orders')->where('id', $orderId)->first();
        $pharmacy = $order === null ? null : DB::table('pharmacys')->where('id', $order->pharmacy_id)->first();
        if ($pharmacy === null || ! PriceTable::appliesTo($pharmacy, DB::table('plans')->where('id', $pharmacy->plan_id)->first())) {
            return null;
        }
        try {
            $this->forOrder($order);

            return null;
        } catch (PriceUnavailable $problem) {
            return $problem->missing;
        } catch (Throwable $problem) {
            Log::warning('Delivery price: an order could not be quoted when it was saved.', ['order' => $orderId, 'problem' => $problem->getMessage()]);

            return null;
        }
    }

    /**
     * The fee and how it comes about. Asked by the order forms before an order exists, with the
     * fields of an order that matter: pharmacy_id, user_id, delivery_time_id, fridge,
     * type_driver, extra_charge_driver.
     *
     * @param  bool  $saving  the price is being saved on an order, not shown on a form
     * @return array{ok: bool, pricing: string, fee?: float, lines?: list<array{label: string, amount: float}>, source?: string, basis?: string, zone?: ?string, miles?: ?float, key?: string, missing?: list<string>}
     */
    public function quote(object $order, bool $saving = false): array
    {
        $pharmacy = DB::table('pharmacys')->where('id', $order->pharmacy_id ?? 0)->first();
        if ($pharmacy === null) {
            return ['ok' => false, 'pricing' => 'plan', 'missing' => ['the pharmacy of the order']];
        }
        $plan = DB::table('plans')->where('id', $pharmacy->plan_id)->first();
        if ($plan === null) {
            return ['ok' => false, 'pricing' => 'plan', 'missing' => ["a tariff plan for {$pharmacy->name} (choose one on the pharmacy's page)"]];
        }
        $patient = DB::table('users')->where('id', $order->user_id ?? 0)->first();
        if ($patient === null) {
            return ['ok' => false, 'pricing' => 'plan', 'missing' => ['the customer of the order']];
        }
        $service = (int) ($order->delivery_time_id ?? 0);
        $own = PriceTable::ownPrices($pharmacy);
        if (! PriceTable::active($plan) || $own !== [] || (int) ($order->type_driver ?? 1) !== 1 || ! isset(PriceTable::COLUMNS[$service])) {
            return $this->older($order, $pharmacy, $plan, $own, $saving);
        }

        return $this->byTable($order, $pharmacy, $plan, $patient, $service);
    }

    /**
     * The plan's area prices and service markups, as before the table.
     *
     * @param  array<string, float>  $own  the pharmacy's own prices
     * @return array<string, mixed>
     */
    private function older(object $order, object $pharmacy, object $plan, array $own, bool $saving): array
    {
        try {
            $fee = app(CalculateOrderTariff::class)->legacy($order);
        } catch (\UnexpectedValueException $unknown) {
            // Saving an order's price has always failed loudly on a delivery time nobody knows; the form only says so.
            throw_if($saving, $unknown);

            return ['ok' => false, 'pricing' => 'plan', 'missing' => ['the delivery time of the order']];
        }
        $source = match (true) {
            $own !== [] => "{$pharmacy->name}'s own prices",
            PriceTable::active($plan) && (int) ($order->type_driver ?? 1) !== 1 => "Plan {$plan->name}: area price for the pharmacy's own driver",
            PriceTable::active($plan) => "Plan {$plan->name}: After Hours price (area price and After Hours markup)",
            default => "Plan {$plan->name}: area price and service markup",
        };

        return ['ok' => true, 'pricing' => 'plan', 'fee' => round($fee, 2), 'lines' => [['label' => $source, 'amount' => round($fee, 2)]], 'source' => $source, 'basis' => $source, 'zone' => null, 'miles' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function byTable(object $order, object $pharmacy, object $plan, object $patient, int $service): array
    {
        $table = PriceTable::of($plan);
        $address = self::addressOf($patient);
        $fridge = (int) ($order->fridge ?? 0) === 1;
        $extra = round((float) ($order->extra_charge_driver ?? 0), 2);
        $where = substr(md5($pharmacy->id.'|'.$pharmacy->location.'|'.$address), 0, 16);
        // What the price depends on. A quote on the order with this key is the order's price: a later change of the table does not move it.
        $key = $where.':'.substr(md5(implode('|', [$plan->id, $service, (int) $fridge, number_format($extra, 2, '.', '')])), 0, 16);
        if (($order->quote_key ?? null) === $key && is_numeric($order->quote_fee ?? null)) {
            return ['ok' => true, 'pricing' => 'table', 'fee' => (float) $order->quote_fee, 'lines' => [['label' => (string) $order->quote_basis, 'amount' => (float) $order->quote_fee]],
                'source' => "Plan {$plan->name}: price table", 'basis' => (string) $order->quote_basis, 'zone' => $order->quote_zone, 'miles' => $order->quote_miles === null ? null : (float) $order->quote_miles, 'key' => $key];
        }

        $missing = [];
        if (GeoPoint::bindings($address) === [0.0, 0.0]) {
            $missing[] = "the delivery address on the map (open the customer and save the address again)";
        }
        $zone = $miles = $borough = null;
        if ($missing === []) {
            $borough = NycBoroughs::of($address);
            if ($borough !== null) {
                $zone = PriceTable::cityRow($borough);
            } elseif (str_starts_with((string) ($order->quote_key ?? ''), $where.':') && in_array($order->quote_zone ?? null, ['near', 'far'], true) && is_numeric($order->quote_miles ?? null)) {
                // Same pharmacy and same address as when the order was last priced: the distance measured then stands.
                [$zone, $miles] = [$order->quote_zone, (float) $order->quote_miles];
            } elseif (GeoPoint::bindings($pharmacy->location ?? null) === [0.0, 0.0]) {
                $missing[] = "the location of {$pharmacy->name} on the map (save the pharmacy's address again)";
            } else {
                $meters = $this->drivingMeters((string) $pharmacy->location, (string) $address);
                if ($meters === null) {
                    $missing[] = "the driving distance from {$pharmacy->name} to the delivery address (the map service did not answer; try again)";
                } else {
                    // Compared as measured, in the metres the map service gave, not rounded and not after a division: exactly 50 miles is still the nearer band.
                    $zone = $meters > PriceTable::BAND_MILES * self::METERS_IN_MILE ? 'far' : 'near';
                    $miles = $meters / self::METERS_IN_MILE;
                }
            }
        }
        if ($missing !== []) {
            return ['ok' => false, 'pricing' => 'table', 'missing' => $missing];
        }

        $destination = match ($zone) {
            'manh', 'nyc' => 'NYC ('.ucfirst($borough).')',
            'near' => 'Outside NYC, '.self::milesText($miles, false).' driving miles (up to 50)',
            default => 'Outside NYC, '.self::milesText($miles, true).' driving miles (over 50)',
        };
        $lines = [['label' => $destination.', '.PriceTable::COLUMNS[$service], 'amount' => $table[$zone][$service]]];
        if ($fridge) {
            $lines[] = ['label' => 'Refrigerated package', 'amount' => round((float) (is_numeric($pharmacy->tariff_fridge ?? null) ? $pharmacy->tariff_fridge : $plan->tariff_fridge), 2)];
        }
        if ($extra != 0.0) {
            $lines[] = ['label' => 'Extra charge on this order', 'amount' => $extra];
        }
        $fee = round(array_sum(array_column($lines, 'amount')), 2);
        $basis = "Plan {$plan->name}: ".implode(' + ', array_map(fn (array $line): string => $line['label'].' $'.number_format($line['amount'], 2), $lines));

        return ['ok' => true, 'pricing' => 'table', 'fee' => $fee, 'lines' => $lines, 'source' => "Plan {$plan->name}: price table", 'basis' => $basis, 'zone' => $zone, 'miles' => $miles, 'key' => $key];
    }

    /**
     * Metres by road from one stored "lat,lng" to another, as the map service measured them, or
     * null when it could not say. A measured distance is remembered; a failure is not.
     */
    public function drivingMeters(string $from, string $to): ?float
    {
        [$from, $to] = [preg_replace('/\s+/', '', $from), preg_replace('/\s+/', '', $to)];
        $key = 'drive.meters.'.md5($from.'>'.$to);
        $known = Cache::get($key);
        if (is_numeric($known)) {
            return (float) $known;
        }
        try {
            $legs = HereMaps::route('car', $from, $to);
        } catch (Throwable $problem) {
            Log::warning('Delivery price: the driving distance could not be had.', ['from' => $from, 'to' => $to, 'problem' => $problem->getMessage()]);

            return null;
        }
        $meters = 0.0;
        foreach ($legs ?? [] as $leg) {
            if (! is_numeric($leg->summary->length ?? null)) {
                return null;
            }
            $meters += (float) $leg->summary->length;
        }
        if (empty($legs) || $meters <= 0) {
            return null;
        }
        Cache::put($key, $meters, now()->addDays(self::DISTANCE_DAYS));

        return $meters;
    }

    /** Miles for reading, to two decimals; a distance a hair over the line is not printed as 50.00. */
    private static function milesText(?float $miles, bool $over): string
    {
        $text = number_format((float) $miles, 2);

        return $over && $text === number_format(PriceTable::BAND_MILES, 2) ? 'just over 50.00' : $text;
    }
}
