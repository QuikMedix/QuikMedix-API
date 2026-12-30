<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where QuikMedix delivers, state by state, for its two networks:
 *
 * - Same Day (Same day, ASAP and After Hours orders): straight from the pharmacy to the patient,
 *   with no hub. Open in a state when it is switched on there.
 * - Next Day: through a hub. Open in a state when it is switched on there and the state has a hub
 *   that is in use.
 *
 * The two are switched by themselves: closing one in a state never closes the other, and a hub
 * that is added, removed or taken out of use changes nothing for Same Day.
 *
 * A state is opened for Same Day only once it is marked as approved for compliance and ready to
 * operate; "activate nationwide" opens every state that is.
 */
final class ServiceMap
{
    public const string SAME_DAY = 'same_day';

    public const string NEXT_DAY = 'next_day';

    public const string LAUNCH_HUB = 'QuikMedix Brooklyn Hub';

    /** The states the first hub serves. */
    public const array LAUNCH_STATES = ['NY', 'NJ', 'CT'];

    /** What a Super Admin switches for a state, beside its hub. */
    public const array CONTROLS = ['same_day', 'next_day', 'pharmacy_registration', 'driver_registration', 'compliance_approved', 'operational_ready'];

    public const array STATES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware',
        'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa',
        'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
        'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico',
        'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
        'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];

    /**
     * The first three digits of a ZIP code, as ranges, and the state they are in. Military and
     * territory codes are left out. A handful of ZIP codes sit in a neighbouring state's range
     * (Fishers Island, NY, in Connecticut's, for one); they read as that neighbour.
     */
    private const array ZIP_RANGES = [
        [5, 5, 'NY'], [10, 27, 'MA'], [28, 29, 'RI'], [30, 38, 'NH'], [39, 49, 'ME'], [50, 54, 'VT'], [55, 55, 'MA'], [56, 59, 'VT'], [60, 69, 'CT'], [70, 89, 'NJ'],
        [100, 149, 'NY'], [150, 196, 'PA'], [197, 199, 'DE'], [200, 200, 'DC'], [201, 201, 'VA'], [202, 205, 'DC'], [206, 219, 'MD'], [220, 246, 'VA'], [247, 268, 'WV'],
        [270, 289, 'NC'], [290, 299, 'SC'], [300, 319, 'GA'], [320, 349, 'FL'], [350, 369, 'AL'], [370, 385, 'TN'], [386, 397, 'MS'], [398, 399, 'GA'], [400, 427, 'KY'],
        [430, 459, 'OH'], [460, 479, 'IN'], [480, 499, 'MI'], [500, 528, 'IA'], [530, 549, 'WI'], [550, 567, 'MN'], [569, 569, 'DC'], [570, 577, 'SD'], [580, 588, 'ND'],
        [590, 599, 'MT'], [600, 629, 'IL'], [630, 658, 'MO'], [660, 679, 'KS'], [680, 693, 'NE'], [700, 714, 'LA'], [716, 729, 'AR'], [730, 749, 'OK'], [750, 799, 'TX'],
        [800, 816, 'CO'], [820, 831, 'WY'], [832, 838, 'ID'], [840, 847, 'UT'], [850, 865, 'AZ'], [870, 884, 'NM'], [885, 885, 'TX'], [889, 898, 'NV'], [900, 961, 'CA'],
        [967, 968, 'HI'], [970, 979, 'OR'], [980, 994, 'WA'], [995, 999, 'AK'],
    ];

    /** Whether the service map is there (the migration has run). */
    public static function ready(): bool
    {
        $key = self::class.'.ready';
        if (! app()->bound($key)) {
            app()->instance($key, rescue(fn (): bool => Schema::hasTable('service_states') && Schema::hasTable('service_hubs'), false, false));
        }

        return app($key);
    }

    /** Which network an order's delivery time belongs to: Next day is 1; Same day, ASAP and After Hours are the Same Day network. */
    public static function network(int|string|null $deliveryTimeId): string
    {
        return (int) $deliveryTimeId === 1 ? self::NEXT_DAY : self::SAME_DAY;
    }

    /**
     * Every state, by its code, in the order of their names.
     *
     * @return array<string, object>
     */
    public static function states(): array
    {
        return DB::table('service_states')->orderBy('name')->get()->keyBy('code')->all();
    }

    /**
     * The offices, each with whether it is a hub in use and the states whose Next Day packages go through it.
     *
     * @return list<object>
     */
    public static function hubs(): array
    {
        $inactive = DB::table('service_hubs')->where('active', false)->pluck('office_id')->map(fn (mixed $id): int => (int) $id)->all();
        $assigned = [];
        foreach (DB::table('service_states')->whereNotNull('next_day_hub_id')->orderBy('name')->get(['code', 'next_day_hub_id']) as $state) {
            $assigned[(int) $state->next_day_hub_id][] = $state->code;
        }

        return DB::table('offices')->orderBy('name')->get(['id', 'name', 'address'])->map(function (object $office) use ($inactive, $assigned): object {
            $office->active = ! in_array((int) $office->id, $inactive, true);
            $office->states = $assigned[(int) $office->id] ?? [];

            return $office;
        })->all();
    }

    /** The hub a state's Next Day packages go through, when it has one that is in use. */
    public static function hubFor(?string $state): ?int
    {
        if ($state === null || ! self::ready()) {
            return null;
        }
        $hub = DB::table('service_states')->where('code', strtoupper($state))->value('next_day_hub_id');
        if ($hub === null || ! DB::table('offices')->where('id', $hub)->exists() || DB::table('service_hubs')->where('office_id', $hub)->where('active', false)->exists()) {
            return null;
        }

        return (int) $hub;
    }

    /**
     * Whether a network is open in a state, and when it is not, why.
     *
     * @return array{open: bool, why: ?string, hub: ?int}
     */
    public static function availability(?string $state, string $network): array
    {
        $row = $state === null ? null : DB::table('service_states')->where('code', strtoupper($state))->first();
        if ($row === null) {
            return ['open' => false, 'why' => 'The state of this address could not be told.', 'hub' => null];
        }
        if ($network === self::SAME_DAY) {
            return ['open' => (bool) $row->same_day, 'why' => $row->same_day ? null : 'Same Day delivery is not open in '.$row->name.' yet.', 'hub' => null];
        }
        $hub = self::hubFor($row->code);

        return match (true) {
            ! $row->next_day => ['open' => false, 'why' => 'Next Day delivery is not open in '.$row->name.' yet.', 'hub' => $hub],
            $hub === null => ['open' => false, 'why' => 'Next Day delivery in '.$row->name.' has no hub in use.', 'hub' => null],
            default => ['open' => true, 'why' => null, 'hub' => $hub],
        };
    }

    /** The state a ZIP code is in, or null when it is not a ZIP code of a state. */
    public static function stateOfZip(?string $zip): ?string
    {
        if (preg_match('/^\s*(\d{3})\d{2}(?:-?\d{4})?\s*$/', (string) $zip, $digits) !== 1) {
            return null;
        }
        $prefix = (int) $digits[1];
        foreach (self::ZIP_RANGES as [$from, $to, $state]) {
            if ($prefix >= $from && $prefix <= $to) {
                return $state;
            }
        }

        return null;
    }

    /**
     * The state of an address as it is written: by its ZIP code when it ends with one, or else by
     * the state it names at its end ("..., Brooklyn, NY" or "..., New Jersey").
     */
    public static function stateOfAddress(?string $address, ?string $zip = null): ?string
    {
        $address = trim(preg_replace('/,?\s*(USA|United States(?: of America)?|US)\.?\s*$/i', '', trim((string) $address)) ?? '');
        if (($state = self::stateOfZip($zip)) !== null) {
            return $state;
        }
        if (preg_match('/(\d{5})(?:-\d{4})?$/', $address, $found) === 1 && ($state = self::stateOfZip($found[1])) !== null) {
            return $state;
        }
        $end = trim(preg_replace('/\d{5}(?:-\d{4})?$/', '', $address) ?? '', " ,.\t");
        if (preg_match('/(?:^|[\s,])([A-Za-z]{2})$/', $end, $found) === 1 && isset(self::STATES[strtoupper($found[1])])) {
            return strtoupper($found[1]);
        }
        foreach (self::STATES as $code => $name) {
            if (preg_match('/(?:^|,)\s*'.preg_quote($name, '/').'$/i', $end) === 1) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Saves what the page sent for the states. Checked whole first; when something is wrong, nothing is saved.
     *
     * - Same Day opens only in a state that is approved for compliance and ready to operate.
     * - Next Day opens only in a state with a hub that is in use.
     *
     * @param  array<string, array<string, mixed>>  $input  by state code: the controls that are ticked (absent means off) and next_day_hub_id
     * @return string|null what is wrong, or null when it is saved
     */
    public static function save(array $input, ?int $by): ?string
    {
        $hubs = [];
        foreach (self::hubs() as $hub) {
            $hubs[(int) $hub->id] = $hub;
        }
        $changes = [];
        foreach (self::states() as $code => $state) {
            if (! isset($input[$code]) || ! is_array($input[$code])) {
                continue;
            }
            $sent = $input[$code];
            $values = [];
            foreach (self::CONTROLS as $control) {
                $values[$control] = ! empty($sent[$control]);
            }
            $hub = ($sent['next_day_hub_id'] ?? '') === '' || ($sent['next_day_hub_id'] ?? null) === null ? null : (int) $sent['next_day_hub_id'];
            if ($hub !== null && ! isset($hubs[$hub])) {
                return 'The hub chosen for '.$state->name.' is not one of the hubs.';
            }
            if ($values['same_day'] && ! ($values['compliance_approved'] && $values['operational_ready'])) {
                return 'Same Day cannot be opened in '.$state->name.' until it is marked as approved for compliance and ready to operate.';
            }
            // A state that is open already keeps its switch while its hub is out of use (it has no Next Day until the hub is back); it cannot be opened on one.
            $opening = $values['next_day'] && (! $state->next_day || (int) $state->next_day_hub_id !== (int) $hub);
            if ($values['next_day'] && ($hub === null || ($opening && ! $hubs[$hub]->active))) {
                return 'Next Day cannot be opened in '.$state->name.' without a hub that is in use.';
            }
            $changes[$code] = $values + ['next_day_hub_id' => $hub];
        }
        DB::transaction(function () use ($changes, $by): void {
            foreach ($changes as $code => $values) {
                DB::table('service_states')->where('code', $code)->update($values + ['updated_by' => $by, 'updated_at' => now()]);
            }
        });

        return null;
    }

    /**
     * Opens Same Day in every state that is approved for compliance and ready to operate, in one step.
     * Next Day is not touched anywhere.
     *
     * @return int how many states it opened now
     */
    public static function activateSameDayNationwide(?int $by): int
    {
        return DB::table('service_states')->where('same_day', false)->where('compliance_approved', true)->where('operational_ready', true)
            ->update(['same_day' => true, 'updated_by' => $by, 'updated_at' => now()]);
    }

    /**
     * Puts a hub in or out of use. Out of use, the states it serves have no Next Day until it is
     * back or they are given another hub; their Same Day goes on as it was, and packages and routes
     * already at the hub stay where they are.
     */
    public static function setHubActive(int $officeId, bool $active, ?int $by): bool
    {
        if (! DB::table('offices')->where('id', $officeId)->exists()) {
            return false;
        }
        DB::table('service_hubs')->updateOrInsert(['office_id' => $officeId], ['active' => $active, 'updated_by' => $by, 'updated_at' => now()]);

        return true;
    }

    /**
     * The first hub: names the chosen office "QuikMedix Brooklyn Hub", puts it in use, and sends
     * the Next Day packages of New York, New Jersey and Connecticut through it, with Next Day open
     * in the three. Their other controls and every other state are left as they are.
     */
    public static function launch(int $officeId, ?int $by): bool
    {
        if (! DB::table('offices')->where('id', $officeId)->exists()) {
            return false;
        }
        DB::transaction(function () use ($officeId, $by): void {
            DB::table('offices')->where('id', $officeId)->update(['name' => self::LAUNCH_HUB]);
            DB::table('service_hubs')->updateOrInsert(['office_id' => $officeId], ['active' => true, 'updated_by' => $by, 'updated_at' => now()]);
            DB::table('service_states')->whereIn('code', self::LAUNCH_STATES)->update(['next_day_hub_id' => $officeId, 'next_day' => true, 'updated_by' => $by, 'updated_at' => now()]);
        });

        return true;
    }
}
