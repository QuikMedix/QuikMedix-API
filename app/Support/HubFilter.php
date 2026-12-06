<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which hub the hub pages are showing. With one hub there is nothing to choose. With more, the
 * person picks a hub or "All hubs" on any hub page and the choice stays for their session; a
 * hub employee starts at the hub they work at.
 */
final class HubFilter
{
    private const string KEY = 'hub.filter';

    /**
     * The hubs, by id. Read once a request.
     *
     * @return Collection<int, string>
     */
    public static function hubs(): Collection
    {
        $key = self::class.'.hubs';
        if (! app()->bound($key)) {
            app()->instance($key, rescue(fn () => DB::table('offices')->orderBy('name')->pluck('name', 'id'), collect(), false));
        }

        return app($key);
    }

    /** The hub being shown, or null for every hub. `?hub=3` or `?hub=all` on any hub page changes it. */
    public static function current(): ?int
    {
        $hubs = self::hubs();
        $request = request();
        if ($hubs->count() < 2 || ! $request->hasSession()) {
            return null;
        }
        $asked = $request->query('hub');
        if (is_string($asked) && ($asked === 'all' || $hubs->has((int) $asked))) {
            // 0 is "All hubs", chosen on purpose: it is kept, so a hub employee who asked for every hub keeps seeing every hub.
            $request->session()->put(self::KEY, $asked === 'all' ? 0 : (int) $asked);
        }
        $kept = $request->session()->get(self::KEY);
        if ($kept === null) {
            $user = $request->user();
            $kept = $user !== null && $user->role === 'hub' && $hubs->has((int) $user->office_id) ? (int) $user->office_id : 0;
        }

        return $kept > 0 && $hubs->has((int) $kept) ? (int) $kept : null;
    }

    /** The name of the hub being shown, or null for every hub. */
    public static function name(): ?string
    {
        $hub = self::current();

        return $hub === null ? null : self::hubs()->get($hub);
    }
}
