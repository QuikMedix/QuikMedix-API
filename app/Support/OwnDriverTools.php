<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The part of the pharmacy portal for running deliveries with the pharmacy's own drivers:
 * Drivers, Process, Routes and the drivers panel of the dashboard.
 *
 * It belongs to the software subscription (pharmacys.saas). A pharmacy without it sends its
 * orders with QuikMedix drivers and has no drivers of its own to manage. QuikMedix staff are not
 * affected: this is about what a pharmacy's own staff see.
 */
class OwnDriverTools
{
    /** What a pharmacy's staff read when they open one of these pages without the subscription. */
    public const string REFUSAL = 'This page is part of the QuikMedix software subscription for pharmacies that deliver with their own drivers. Contact QuikMedix to turn it on.';

    /** Whether the database has the switch yet. Before the migration has run, nothing is taken away. */
    public static function ready(): bool
    {
        if (! app()->bound(self::class.'.ready')) {
            app()->instance(self::class.'.ready', Schema::hasColumn('pharmacys', 'saas'));
        }

        return app(self::class.'.ready');
    }

    /** Whether the pharmacy has the subscription. */
    public static function of(int|string|null $pharmacyId): bool
    {
        if (! self::ready()) {
            return true;
        }
        if (empty($pharmacyId)) {
            return false;
        }
        $key = self::class.'.of.'.$pharmacyId;
        if (! app()->bound($key)) {
            app()->instance($key, (bool) DB::table('pharmacys')->where('id', $pharmacyId)->value('saas'));
        }

        return app($key);
    }

    /**
     * The pharmacies that have the subscription, for the list of pharmacies.
     *
     * @return array<int, true> by pharmacy id
     */
    public static function subscribed(): array
    {
        return self::ready() ? array_fill_keys(DB::table('pharmacys')->where('saas', 1)->pluck('id')->all(), true) : [];
    }

    /** Whether this person may use the pages: anyone but the staff of a pharmacy without the subscription. */
    public static function allowedFor(?User $user): bool
    {
        return $user === null || ! $user->hasRole('medic') || self::of($user->pharmacy_id);
    }

    /** The pharmacy's own drivers who are on shift now. */
    public static function driversOnShift(int|string|null $pharmacyId): int
    {
        return empty($pharmacyId) ? 0 : DB::table('users')->where('role', 'driver')->where('pharmacy_id', $pharmacyId)
            ->where('work_now', '1')->where('isactive', 1)->where('isblocked', 0)->count();
    }

    /** Forgets what was read, after the switch is changed in the same request. */
    public static function forget(int|string $pharmacyId): void
    {
        app()->forgetInstance(self::class.'.of.'.$pharmacyId);
    }
}
