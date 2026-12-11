<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What happened to an order, in order, with who did it and when (order_events).
 *
 * The rows hang on the original order, so the pharmacy that placed it, dispatch and the super
 * admin read the same timeline on the order's page. Nothing is ever changed or removed here.
 */
class OrderTimeline
{
    /** Whether the database has the table yet. */
    public static function ready(): bool
    {
        if (! app()->bound(self::class.'.ready')) {
            app()->instance(self::class.'.ready', Schema::hasTable('order_events'));
        }

        return app(self::class.'.ready');
    }

    /**
     * @param  object|null  $actor  the users row of who did it; null for something the system did
     * @param  string|null  $file  a picture that belongs to the entry: a signature or a delivery photo
     */
    public static function add(int|string $orderId, string $kind, string $text, ?object $actor = null, ?string $file = null): void
    {
        if (! self::ready()) {
            return;
        }
        DB::table('order_events')->insert([
            'order_id' => $orderId, 'kind' => $kind, 'text' => mb_substr($text, 0, 700),
            'actor_id' => $actor->id ?? null,
            'actor_name' => $actor === null ? 'QuikMedix' : mb_substr(trim(($actor->name ?? '').' '.($actor->last_name ?? '')) ?: 'Account #'.$actor->id, 0, 120),
            'actor_role' => $actor === null ? 'system' : self::role((string) ($actor->role ?? '')),
            'file' => $file, 'created_at' => now(),
        ]);
    }

    /**
     * An order's timeline, oldest first.
     *
     * @return Collection<int, object>
     */
    public static function of(int|string $orderId): Collection
    {
        return self::ready() ? DB::table('order_events')->where('order_id', $orderId)->orderBy('id')->get() : collect();
    }

    /** A role as the timeline names it. */
    private static function role(string $role): string
    {
        return match ($role) {
            'user' => 'customer', 'medic' => 'pharmacy', 'driver' => 'driver', 'superadmin' => 'super admin',
            'admin', 'dispadmin', 'logist' => 'dispatch', 'hub' => 'hub', default => $role === '' ? 'staff' : $role,
        };
    }
}
