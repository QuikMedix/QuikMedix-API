<?php

namespace App\Billing;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * The dates of weekly billing, in New York time.
 *
 * A billing week runs from Monday to Sunday. Its invoices are made on the Monday after it, cards
 * are charged the next business day, the day after that is a full day of grace, and accounts
 * still unpaid are restricted the business day after the grace. A day the banks are closed is
 * not a business day: when the Monday is a holiday the invoices are made on Tuesday, and
 * everything after them moves with them.
 *
 * Only dates are worked out here. Nothing is read or written.
 */
final class BillingCalendar
{
    public const string TIMEZONE = 'America/New_York';

    /** The schedule the owner asked for. Each can be given differently to schedule(). */
    public const array DEFAULTS = ['invoice_time' => '08:00', 'charge_time' => '10:00', 'grace_days' => 1, 'holidays' => true];

    /**
     * The days of a year the Federal Reserve Banks are closed, as they are observed:
     * a holiday on a Sunday is kept on the Monday after it; one on a Saturday is not moved.
     *
     * @return array<string, string> date (Y-m-d) => name
     */
    public static function holidays(int $year): array
    {
        $zone = new DateTimeZone(self::TIMEZONE);
        $on = fn (string $monthDay): DateTimeImmutable => new DateTimeImmutable("$year-$monthDay 00:00:00", $zone);
        $nth = fn (string $which): DateTimeImmutable => new DateTimeImmutable("$which $year 00:00:00", $zone);
        $days = [
            "New Year's Day" => $on('01-01'),
            'Martin Luther King Jr. Day' => $nth('third monday of january'),
            "Presidents' Day" => $nth('third monday of february'),
            'Memorial Day' => $nth('last monday of may'),
            'Juneteenth' => $on('06-19'),
            'Independence Day' => $on('07-04'),
            'Labor Day' => $nth('first monday of september'),
            'Columbus Day' => $nth('second monday of october'),
            'Veterans Day' => $on('11-11'),
            'Thanksgiving Day' => $nth('fourth thursday of november'),
            'Christmas Day' => $on('12-25'),
        ];
        $observed = [];
        foreach ($days as $name => $day) {
            if ($day->format('N') === '7') {
                $day = $day->modify('+1 day');
            }
            $observed[$day->format('Y-m-d')] = $name;
        }
        ksort($observed);

        return $observed;
    }

    /** The holiday the banks keep on this day, or null. */
    public static function holidayName(DateTimeInterface $day): ?string
    {
        $day = self::local($day);

        return self::holidays((int) $day->format('Y'))[$day->format('Y-m-d')] ?? null;
    }

    /** Monday to Friday, and (unless holidays are left out of account) not a day the banks are closed. */
    public static function isBusinessDay(DateTimeInterface $day, bool $holidays = true): bool
    {
        return (int) self::local($day)->format('N') <= 5 && ! ($holidays && self::holidayName($day) !== null);
    }

    /** This day when it is a business day, or else the first one after it; the time of day is kept. */
    public static function businessDayOnOrAfter(DateTimeInterface $day, bool $holidays = true): DateTimeImmutable
    {
        $day = self::local($day);
        while (! self::isBusinessDay($day, $holidays)) {
            $day = $day->modify('+1 day');
        }

        return $day;
    }

    /** The business day that comes this many business days after the given day. */
    public static function addBusinessDays(DateTimeInterface $day, int $count, bool $holidays = true): DateTimeImmutable
    {
        $day = self::local($day);
        for ($added = 0; $added < $count; $added++) {
            $day = self::businessDayOnOrAfter($day->modify('+1 day'), $holidays);
        }

        return $day;
    }

    /**
     * The billing week a moment falls in.
     *
     * @return array{from: DateTimeImmutable, to: DateTimeImmutable} Monday 00:00:00 and Sunday 23:59:59
     */
    public static function weekOf(DateTimeInterface $moment): array
    {
        $day = self::local($moment)->setTime(0, 0);
        $monday = $day->modify('-'.((int) $day->format('N') - 1).' days');

        return ['from' => $monday, 'to' => $monday->modify('+6 days')->setTime(23, 59, 59)];
    }

    /**
     * The last billing week that is over at this moment.
     *
     * @return array{from: DateTimeImmutable, to: DateTimeImmutable}
     */
    public static function lastClosedWeek(DateTimeInterface $now): array
    {
        return self::weekOf(self::weekOf($now)['from']->modify('-1 day'));
    }

    /**
     * When each step happens for the billing week that starts on this Monday.
     *
     * @param  array{invoice_time?: string, charge_time?: string, grace_days?: int, holidays?: bool}  $rules
     * @return array{invoice_at: DateTimeImmutable, charge_at: DateTimeImmutable, reminder_on: ?DateTimeImmutable, restrict_at: DateTimeImmutable, moved: list<string>} reminder_on is the first day of grace, null when there is none; moved names, in words, each day the banks are closed
     */
    public static function schedule(DateTimeInterface $weekFrom, array $rules = []): array
    {
        $rules += self::DEFAULTS;
        $holidays = (bool) $rules['holidays'];
        $grace = max(0, (int) $rules['grace_days']);
        $at = function (DateTimeImmutable $day, string $time): DateTimeImmutable {
            [$hour, $minute] = array_map('intval', explode(':', $time) + [1 => '0']);

            return $day->setTime($hour, $minute);
        };

        $monday = self::weekOf($weekFrom)['from']->modify('+7 days');
        $invoiceDay = self::businessDayOnOrAfter($monday, $holidays);
        $chargeDay = self::addBusinessDays($invoiceDay, 1, $holidays);
        $restrictDay = self::addBusinessDays($chargeDay, 1 + $grace, $holidays);

        // In words, for the people who read the schedule: which days the banks are closed between the Monday and the restriction.
        $moved = [];
        for ($day = $monday; $holidays && $day <= $restrictDay; $day = $day->modify('+1 day')) {
            $name = self::holidayName($day);
            if ($name !== null && (int) $day->format('N') <= 5) {
                $moved[] = $day->format('l, F j, Y')." is $name: the banks are closed, so the steps on and after that day move to the next business day.";
            }
        }

        return [
            'invoice_at' => $at($invoiceDay, (string) $rules['invoice_time']),
            'charge_at' => $at($chargeDay, (string) $rules['charge_time']),
            'reminder_on' => $grace > 0 ? self::addBusinessDays($chargeDay, 1, $holidays) : null,
            'restrict_at' => $at($restrictDay, (string) $rules['charge_time']),
            'moved' => $moved,
        ];
    }

    private static function local(DateTimeInterface $moment): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($moment)->setTimezone(new DateTimeZone(self::TIMEZONE));
    }
}
