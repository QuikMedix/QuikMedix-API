<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * The delivery prices of a tariff plan by destination and service: three destinations down,
 * three services across. A cell is the whole standard delivery fee; the plan's older area
 * prices and service markups are not added to it.
 */
final class PriceTable
{
    /** The destinations, in the order they are checked. */
    public const array ROWS = [
        'nyc' => 'Any of the five NYC boroughs',
        'near' => 'Outside NYC, up to 50 driving miles',
        'far' => 'Outside NYC, over 50 driving miles',
    ];

    /** The services, by delivery time id. After Hours (4) is not in the table and keeps its older price. */
    public const array COLUMNS = [1 => 'Next Day', 2 => 'Same Day', 3 => 'ASAP'];

    /** Outside NYC: up to and including this many driving miles from the pickup pharmacy is the nearer band. */
    public const float BAND_MILES = 50.0;

    /** The prices the table starts with, in USD. */
    public const array STANDARD = [
        'nyc' => [1 => 8.00, 2 => 12.00, 3 => 25.00],
        'near' => [1 => 9.00, 2 => 15.00, 3 => 30.00],
        'far' => [1 => 11.00, 2 => 20.00, 3 => 40.00],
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
     * @return array<string, array<int, float>>|null
     */
    public static function of(?object $plan): ?array
    {
        $saved = json_decode((string) ($plan->price_table ?? ''), true);
        if (! is_array($saved)) {
            return null;
        }
        $table = [];
        foreach (array_keys(self::ROWS) as $row) {
            foreach (array_keys(self::COLUMNS) as $column) {
                if (! is_numeric($saved[$row][$column] ?? null) || $saved[$row][$column] < 0) {
                    return null;
                }
                $table[$row][$column] = round((float) $saved[$row][$column], 2);
            }
        }

        return $table;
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
     * The nine prices as typed, checked.
     *
     * @param  mixed  $typed  [row][column] => price
     * @return array<string, array<int, float>>|string the table, or what is wrong with it
     */
    public static function clean(mixed $typed): array|string
    {
        $table = [];
        foreach (self::ROWS as $row => $destination) {
            foreach (self::COLUMNS as $column => $service) {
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
