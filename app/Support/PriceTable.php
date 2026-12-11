<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * The delivery prices of a tariff plan by destination and service: four destinations down,
 * three services and two repeat attempts across. A service cell is the whole standard delivery
 * fee of the first attempt; the plan's older area prices and service markups are not added to
 * it. A repeat-attempt cell is what going back costs, whatever the service.
 */
final class PriceTable
{
    /** The destinations, in the order they are checked. */
    public const array ROWS = [
        'manh' => 'Manhattan',
        'nyc' => 'Brooklyn, Queens, the Bronx and Staten Island',
        'near' => 'Outside NYC, up to 50 driving miles',
        'far' => 'Outside NYC, over 50 driving miles',
    ];

    /** The borough that has a row of its own; the other four share the next one. */
    public const string OWN_ROW_BOROUGH = 'Manhattan';

    /** The services, by delivery time id. After Hours (4) is not in the table and keeps its older price. */
    public const array COLUMNS = [1 => 'Next Day', 2 => 'Same Day', 3 => 'ASAP'];

    /** What a repeat attempt costs, by the cell that holds it. A fourth attempt and later ones cost what the third does. */
    public const array ATTEMPTS = ['a2' => '2nd attempt', 'a3' => '3rd attempt'];

    /** Outside NYC: up to and including this many driving miles from the pickup pharmacy is the nearer band. */
    public const float BAND_MILES = 50.0;

    /** The prices the table starts with, in USD. */
    public const array STANDARD = [
        'manh' => [1 => 8.50, 2 => 12.00, 3 => 25.00, 'a2' => 6.00, 'a3' => 6.00],
        'nyc' => [1 => 8.00, 2 => 12.00, 3 => 25.00, 'a2' => 6.00, 'a3' => 6.00],
        'near' => [1 => 9.00, 2 => 15.00, 3 => 30.00, 'a2' => 7.00, 'a3' => 7.00],
        'far' => [1 => 11.00, 2 => 20.00, 3 => 40.00, 'a2' => 9.00, 'a3' => 9.00],
    ];

    /** A pharmacy's own prices that the table would take the place of: its area prices and its service markups. */
    public const array REPLACED = [
        'tariff' => 'Area 1 price', 'tariff_area2' => 'Area 2 price', 'tariff_area3' => 'Area 3 price', 'tariff_area_more' => 'Other areas price',
        'tariff_next_day' => 'Next Day markup', 'tariff_same_day' => 'Same Day markup', 'tariff_asap' => 'ASAP markup',
    ];

    /** The plans and orders can hold a table and a quote. Looked up once a request. */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasColumn('plans', 'price_table') && Schema::hasColumn('orders', 'quote_fee'), false, false));
        }

        return (bool) app($key);
    }

    /**
     * The plan's table when it has a whole one, else null.
     *
     * A table saved before Manhattan had a row of its own and before repeat attempts had a
     * price is still a whole table: Manhattan is priced by the row of the other boroughs, as it
     * was, and a repeat attempt costs nothing, as it did. The migration that adds the attempts
     * gives such a table the standard prices for both.
     *
     * @return array<string, array<int|string, float>>|null
     */
    public static function of(?object $plan): ?array
    {
        $saved = json_decode((string) ($plan->price_table ?? ''), true);
        if (! is_array($saved)) {
            return null;
        }
        if (! isset($saved['manh']) && isset($saved['nyc'])) {
            $saved['manh'] = $saved['nyc'];
        }
        $table = [];
        foreach (array_keys(self::ROWS) as $row) {
            foreach (array_keys(self::COLUMNS) as $column) {
                if (! is_numeric($saved[$row][$column] ?? null) || $saved[$row][$column] < 0) {
                    return null;
                }
                $table[$row][$column] = round((float) $saved[$row][$column], 2);
            }
            foreach (array_keys(self::ATTEMPTS) as $attempt) {
                $fee = $saved[$row][$attempt] ?? 0;
                $table[$row][$attempt] = is_numeric($fee) && $fee >= 0 ? round((float) $fee, 2) : 0.0;
            }
        }

        return $table;
    }

    /** The row of a delivery address inside the city, by its borough. */
    public static function cityRow(string $borough): string
    {
        return $borough === self::OWN_ROW_BOROUGH ? 'manh' : 'nyc';
    }

    /** The cell that prices an attempt after the first: the second its own, the third and any later one the third's. */
    public static function attemptCell(int $number): string
    {
        return $number <= 2 ? 'a2' : 'a3';
    }

    /** The plan prices its pharmacies by its table. */
    public static function active(?object $plan): bool
    {
        return self::ready() && ! empty($plan->price_table_active) && self::of($plan) !== null;
    }

    /**
     * The pharmacy's own prices that conflict with a table, by field.
     *
     * @return array<string, float>
     */
    public static function ownPrices(object $pharmacy): array
    {
        $own = [];
        foreach (array_keys(self::REPLACED) as $field) {
            if (is_numeric($pharmacy->$field ?? null)) {
                $own[$field] = (float) $pharmacy->$field;
            }
        }

        return $own;
    }

    /**
     * Whether the pharmacy is priced by its plan's table. A pharmacy with prices of its own
     * keeps them: its own prices have always taken the place of its plan's.
     */
    public static function appliesTo(object $pharmacy, ?object $plan): bool
    {
        return self::active($plan) && self::ownPrices($pharmacy) === [];
    }

    /**
     * The prices as typed, checked: a service price and a repeat-attempt price for every destination.
     *
     * @param  mixed  $typed  [row][column] => price
     * @return array<string, array<int|string, float>>|string the table, or what is wrong with it
     */
    public static function clean(mixed $typed): array|string
    {
        $table = [];
        foreach (self::ROWS as $row => $destination) {
            foreach (self::COLUMNS + self::ATTEMPTS as $column => $service) {
                $price = is_array($typed) ? ($typed[$row][$column] ?? null) : null;
                if (! is_numeric($price) || $price < 0 || $price > 9999.99) {
                    return "Enter a price from 0 to 9999.99 for $service, $destination.";
                }
                $table[$row][$column] = round((float) $price, 2);
            }
        }

        return $table;
    }
}
