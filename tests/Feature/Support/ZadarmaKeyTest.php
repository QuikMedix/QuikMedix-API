<?php

namespace Tests\Feature\Support;

use App\Models\User;
use App\Support\ZadarmaKey;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The phone widget's key is asked of Zadarma once and kept, and a page never fails for it:
 * asking on every page ran into Zadarma's rate limit, and its refusal broke the dashboard.
 */
class ZadarmaKeyTest extends TestCase
{
    private int $asked = 0;

    /** @return callable(string): object */
    private function zadarma(string $key = 'key-1'): callable
    {
        return function (string $sip) use ($key): object {
            $this->asked++;

            return (object) ['status' => 'success', 'key' => $key.'-for-'.$sip];
        };
    }

    public function test_the_suite_holds_no_real_key_of_an_outside_service(): void
    {
        // phpunit.xml empties them whatever the local .env contains: a test must never reach Zadarma, Square or Firebase.
        $this->assertSame(['', '', ''], [(string) config('services.zadarma.key'), (string) config('app.SQUARE_ACCESS_TOKEN'), (string) config('services.fcm.credentials')]);
        $this->assertSame('', ZadarmaKey::for('100', $this->zadarma()));
        $this->assertSame(0, $this->asked);
    }

    public function test_the_key_is_asked_for_once_and_kept_for_half_a_day(): void
    {
        config(['services.zadarma.key' => 'account', 'services.zadarma.secret' => 'secret']);
        $this->travelTo(Carbon::parse('2026-12-16 09:00:00'));

        $this->assertSame(['key' => 'key-1-for-100'], ZadarmaKey::for('100', $this->zadarma()));
        // Every page after that uses the kept key.
        foreach (range(1, 50) as $page) {
            $this->assertSame(['key' => 'key-1-for-100'], ZadarmaKey::for('100', $this->zadarma('other')));
        }
        $this->assertSame(1, $this->asked);

        // Another line has its own key; no line has none.
        $this->assertSame(['key' => 'key-1-for-200'], ZadarmaKey::for('200', $this->zadarma()));
        $this->assertSame(['', ''], [ZadarmaKey::for(null, $this->zadarma()), ZadarmaKey::for('', $this->zadarma())]);
        $this->assertSame(2, $this->asked);

        $this->travelTo(Carbon::parse('2026-12-16 20:59:59'));
        ZadarmaKey::for('100', $this->zadarma('key-2'));
        $this->assertSame(2, $this->asked);
        $this->travelTo(Carbon::parse('2026-12-16 21:00:01'));
        $this->assertSame(['key' => 'key-2-for-100'], ZadarmaKey::for('100', $this->zadarma('key-2')));
        $this->assertSame(3, $this->asked);
    }

    public function test_when_zadarma_refuses_the_page_opens_without_the_phone_and_zadarma_is_left_alone_for_a_while(): void
    {
        config(['services.zadarma.key' => 'account', 'services.zadarma.secret' => 'secret', 'services.zadarma.sip' => '100']);
        $this->travelTo(Carbon::parse('2026-12-16 09:00:00'));
        $refuses = function (): never {
            $this->asked++;
            throw new \RuntimeException('You exceeded the rate limit by User Limits');
        };

        foreach (range(1, 20) as $page) {
            $this->assertSame('', ZadarmaKey::for('100', $refuses));
        }
        $this->assertSame(1, $this->asked);
        // What the dashboard's layout prints then: a page without the phone, not an error.
        $this->assertSame('{"zadarma_sip":"100","zadarma_key":""}', (new User)->forceFill(['role' => 'superadmin'])->zadarma_key());

        // An answer without a key is no key either.
        $this->assertSame('', ZadarmaKey::for('300', fn (): object => (object) ['status' => 'error']));

        // After five minutes it is asked again, and a key it gives then is kept.
        $this->travelTo(Carbon::parse('2026-12-16 09:05:01'));
        $this->assertSame(['key' => 'key-1-for-100'], ZadarmaKey::for('100', $this->zadarma()));
        $this->assertSame(['key' => 'key-1-for-100'], ZadarmaKey::for('100', $refuses));
        $this->assertSame(2, $this->asked);
    }

    public function test_the_dashboard_gets_the_kept_key_for_staff_who_use_the_phone_and_nothing_for_others(): void
    {
        config(['services.zadarma.key' => 'account', 'services.zadarma.secret' => 'secret', 'services.zadarma.sip' => '100']);
        ZadarmaKey::for('100', $this->zadarma());

        foreach (['superadmin', 'admin', 'logist'] as $role) {
            $this->assertSame('{"zadarma_sip":"100","zadarma_key":{"key":"key-1-for-100"}}', (new User)->forceFill(['role' => $role])->zadarma_key());
        }
        foreach (['medic', 'driver', 'user'] as $role) {
            $this->assertSame('{"zadarma_sip":"","zadarma_key":""}', (new User)->forceFill(['role' => $role])->zadarma_key());
        }
        $this->assertSame(1, $this->asked);

        // Not set up: nothing is asked and the page has no key.
        config(['services.zadarma.key' => null]);
        $this->assertSame('{"zadarma_sip":"","zadarma_key":""}', (new User)->forceFill(['role' => 'superadmin'])->zadarma_key());
    }
}
