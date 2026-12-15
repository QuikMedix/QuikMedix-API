<?php

namespace Tests\Unit\Billing;

use App\Billing\BillingCalendar;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The dates of weekly billing: Monday-to-Sunday weeks in New York time, invoices on the Monday
 * after, the charge a business day later, a day of grace, then restriction, with bank holidays.
 */
class BillingCalendarTest extends TestCase
{
    private function ny(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment, new DateTimeZone('America/New_York'));
    }

    /** @param  array<string, mixed>  $schedule */
    private function said(array $schedule): array
    {
        return [$schedule['invoice_at']->format('D Y-m-d H:i'), $schedule['charge_at']->format('D Y-m-d H:i'), $schedule['reminder_on']?->format('D Y-m-d'), $schedule['restrict_at']->format('D Y-m-d H:i')];
    }

    public function test_the_days_the_banks_are_closed_are_the_federal_reserves_as_they_are_observed(): void
    {
        $this->assertSame([
            '2026-01-01' => "New Year's Day", '2026-01-19' => 'Martin Luther King Jr. Day', '2026-02-16' => "Presidents' Day", '2026-05-25' => 'Memorial Day',
            '2026-06-19' => 'Juneteenth', '2026-07-04' => 'Independence Day', '2026-09-07' => 'Labor Day', '2026-10-12' => 'Columbus Day',
            '2026-11-11' => 'Veterans Day', '2026-11-26' => 'Thanksgiving Day', '2026-12-25' => 'Christmas Day',
        ], BillingCalendar::holidays(2026));

        // On a Sunday it is kept on the Monday; on a Saturday it is not moved (and a Saturday is no business day anyway).
        $next = BillingCalendar::holidays(2027);
        $this->assertSame('Independence Day', $next['2027-07-05']);
        $this->assertArrayNotHasKey('2027-07-04', $next);
        $this->assertSame('Juneteenth', $next['2027-06-19']);
        $this->assertSame('Christmas Day', $next['2027-12-25']);
        $this->assertSame("New Year's Day", BillingCalendar::holidays(2023)['2023-01-02']);
        $this->assertCount(11, $next);

        $this->assertSame('Thanksgiving Day', BillingCalendar::holidayName($this->ny('2026-11-26 15:00')));
        $this->assertNull(BillingCalendar::holidayName($this->ny('2026-11-27')));
    }

    public function test_a_business_day_is_a_weekday_the_banks_are_open(): void
    {
        $this->assertTrue(BillingCalendar::isBusinessDay($this->ny('2026-12-14')));
        $this->assertFalse(BillingCalendar::isBusinessDay($this->ny('2026-12-12')));
        $this->assertFalse(BillingCalendar::isBusinessDay($this->ny('2026-12-13')));
        $this->assertFalse(BillingCalendar::isBusinessDay($this->ny('2026-12-25')));
        $this->assertTrue(BillingCalendar::isBusinessDay($this->ny('2026-12-25'), false));

        $this->assertSame('2026-12-21 09:30', BillingCalendar::addBusinessDays($this->ny('2026-12-18 09:30'), 1)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-28', BillingCalendar::addBusinessDays($this->ny('2026-12-23'), 2)->format('Y-m-d'));
        $this->assertSame('2026-12-18', BillingCalendar::addBusinessDays($this->ny('2026-12-18'), 0)->format('Y-m-d'));
        $this->assertSame('2026-12-14', BillingCalendar::businessDayOnOrAfter($this->ny('2026-12-12'))->format('Y-m-d'));
        $this->assertSame('2026-12-15', BillingCalendar::businessDayOnOrAfter($this->ny('2026-12-15'))->format('Y-m-d'));
    }

    public function test_a_billing_week_runs_from_monday_to_sunday_in_new_york(): void
    {
        $week = BillingCalendar::weekOf($this->ny('2026-12-15 12:00'));
        $this->assertSame(['2026-12-14 00:00:00', '2026-12-20 23:59:59'], [$week['from']->format('Y-m-d H:i:s'), $week['to']->format('Y-m-d H:i:s')]);
        $this->assertSame('2026-12-14', BillingCalendar::weekOf($this->ny('2026-12-14 00:00:00'))['from']->format('Y-m-d'));
        $this->assertSame('2026-12-14', BillingCalendar::weekOf($this->ny('2026-12-20 23:59:59'))['from']->format('Y-m-d'));
        $this->assertSame('2026-12-21', BillingCalendar::weekOf($this->ny('2026-12-21 00:00:00'))['from']->format('Y-m-d'));

        // Whatever clock the moment was read on: three in the morning in London on Monday is still Sunday evening in New York.
        $this->assertSame('2026-12-07', BillingCalendar::weekOf(new DateTimeImmutable('2026-12-14 03:00:00', new DateTimeZone('UTC')))['from']->format('Y-m-d'));

        $closed = BillingCalendar::lastClosedWeek($this->ny('2026-12-14 08:00'));
        $this->assertSame(['2026-12-07 00:00:00', '2026-12-13 23:59:59'], [$closed['from']->format('Y-m-d H:i:s'), $closed['to']->format('Y-m-d H:i:s')]);
        $this->assertSame('2026-11-30', BillingCalendar::lastClosedWeek($this->ny('2026-12-13 23:00'))['from']->format('Y-m-d'));
        // Across the turn of the year.
        $this->assertSame(['2026-12-28', '2027-01-03'], [BillingCalendar::weekOf($this->ny('2027-01-01'))['from']->format('Y-m-d'), BillingCalendar::weekOf($this->ny('2027-01-01'))['to']->format('Y-m-d')]);
    }

    public function test_invoices_on_monday_the_charge_on_tuesday_a_day_of_grace_and_restriction_on_thursday(): void
    {
        $schedule = BillingCalendar::schedule($this->ny('2026-12-07'));
        $this->assertSame(['Mon 2026-12-14 08:00', 'Tue 2026-12-15 10:00', 'Wed 2026-12-16', 'Thu 2026-12-17 10:00'], $this->said($schedule));
        $this->assertSame([], $schedule['moved']);

        // Any day of the week names the same week.
        $this->assertSame($this->said($schedule), $this->said(BillingCalendar::schedule($this->ny('2026-12-13 23:59:59'))));
    }

    public function test_a_bank_holiday_moves_the_step_on_it_and_every_step_after_it(): void
    {
        // Monday is Martin Luther King Jr. Day: invoices on Tuesday, the charge on Wednesday.
        $schedule = BillingCalendar::schedule($this->ny('2027-01-11'));
        $this->assertSame(['Tue 2027-01-19 08:00', 'Wed 2027-01-20 10:00', 'Thu 2027-01-21', 'Fri 2027-01-22 10:00'], $this->said($schedule));
        $this->assertSame(['Monday, January 18, 2027 is Martin Luther King Jr. Day: the banks are closed, so the steps on and after that day move to the next business day.'], $schedule['moved']);

        // Thanksgiving falls on the day of restriction: it waits for Friday.
        $schedule = BillingCalendar::schedule($this->ny('2026-11-16'));
        $this->assertSame(['Mon 2026-11-23 08:00', 'Tue 2026-11-24 10:00', 'Wed 2026-11-25', 'Fri 2026-11-27 10:00'], $this->said($schedule));
        $this->assertCount(1, $schedule['moved']);
        $this->assertStringContainsString('Thursday, November 26, 2026 is Thanksgiving Day', $schedule['moved'][0]);

        // Veterans Day on the Tuesday: invoices on Monday as usual, the charge waits for Wednesday.
        $this->assertSame(['Mon 2025-11-10 08:00', 'Wed 2025-11-12 10:00', 'Thu 2025-11-13', 'Fri 2025-11-14 10:00'], $this->said(BillingCalendar::schedule($this->ny('2025-11-03'))));

        // Independence Day on a Sunday is kept on the Monday.
        $this->assertSame(['Tue 2027-07-06 08:00', 'Wed 2027-07-07 10:00', 'Thu 2027-07-08', 'Fri 2027-07-09 10:00'], $this->said(BillingCalendar::schedule($this->ny('2027-06-28'))));

        // A holiday after the week's steps changes nothing (New Year's Day on the Friday).
        $schedule = BillingCalendar::schedule($this->ny('2026-12-21'));
        $this->assertSame(['Mon 2026-12-28 08:00', 'Tue 2026-12-29 10:00', 'Wed 2026-12-30', 'Thu 2026-12-31 10:00'], $this->said($schedule));
        $this->assertSame([], $schedule['moved']);

        // With holidays left out of account nothing moves.
        $schedule = BillingCalendar::schedule($this->ny('2027-01-11'), ['holidays' => false]);
        $this->assertSame(['Mon 2027-01-18 08:00', 'Tue 2027-01-19 10:00', 'Wed 2027-01-20', 'Thu 2027-01-21 10:00'], $this->said($schedule));
        $this->assertSame([], $schedule['moved']);
    }

    public function test_the_times_and_the_days_of_grace_can_be_set(): void
    {
        $this->assertSame(['Mon 2026-12-14 06:30', 'Tue 2026-12-15 14:05', null, 'Wed 2026-12-16 14:05'],
            $this->said(BillingCalendar::schedule($this->ny('2026-12-07'), ['invoice_time' => '06:30', 'charge_time' => '14:05', 'grace_days' => 0])));
        // Two days of grace reach over the weekend.
        $this->assertSame(['Mon 2026-12-14 08:00', 'Tue 2026-12-15 10:00', 'Wed 2026-12-16', 'Fri 2026-12-18 10:00'], $this->said(BillingCalendar::schedule($this->ny('2026-12-07'), ['grace_days' => 2])));
        $this->assertSame('Mon 2026-12-21 10:00', BillingCalendar::schedule($this->ny('2026-12-07'), ['grace_days' => 3])['restrict_at']->format('D Y-m-d H:i'));
    }
}
