<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RendersPages;
use App\Models\User;
use App\Support\HubBoard;
use App\Support\HubSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Hub Settings, for managers: the hubs, their shelves and storage places, their bins, who
 * works at the hub, and the operating settings.
 */
class HubSettingsController extends Controller
{
    use RendersPages;

    private const array TABS = ['locations', 'shelves', 'bins', 'employees', 'operations'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : self::TABS[0];
        $ready = HubSetup::ready();

        return $this->page($request, view('hub.settings', [
            'tab' => $tab, 'ready' => $ready, 'hubs' => DB::table('offices')->orderBy('name')->get(),
            'shelves' => $ready ? DB::table('hub_shelves')->leftJoin('offices', 'offices.id', '=', 'hub_shelves.hub_office_id')->orderBy('offices.name')->orderBy('hub_shelves.name')
                ->get(['hub_shelves.*', 'offices.name as hub'])->each(fn (object $shelf) => $shelf->bins = DB::table('hub_bins')->where('shelf_id', $shelf->id)->count()) : collect(),
            'bins' => HubBoard::bins(),
            'employees' => User::query()->where('role', 'hub')->orderBy('name')->get(['id', 'name', 'last_name', 'email', 'phone', 'role', 'office_id', 'isactive', 'isblocked']),
            'others' => User::query()->whereIn('role', ['superadmin', 'admin', 'dispadmin', 'logist'])->orderBy('role')->orderBy('name')->get(['id', 'name', 'last_name', 'email', 'role', 'isactive', 'isblocked']),
            'settings' => collect(HubSetup::SETTINGS)->map(fn (array $setting, string $key): array => $setting + ['value' => config("dispatch.$key"), 'saved' => isset(HubSetup::saved()[$key])])->all(),
            'title' => 'Hub Settings', 'br1' => 'Hub', 'br2' => 'Hub Settings',
        ]));
    }

    public function addShelf(Request $request): RedirectResponse
    {
        abort_unless(HubSetup::ready(), 503, 'Hub settings are not set up yet.');
        $data = $request->validate([
            'hub_office_id' => ['required', 'integer', Rule::exists('offices', 'id')],
            'name' => ['required', 'string', 'max:60'],
            'kind' => ['required', Rule::in(array_keys(HubSetup::KINDS))],
        ]);
        DB::table('hub_shelves')->insert($data + ['created_at' => now(), 'updated_at' => now()]);

        return redirect('/hub/settings?tab=shelves')->with('success', "{$data['name']} was added.");
    }

    /** A shelf with no bin on it can be taken away. */
    public function removeShelf(int $shelfId): RedirectResponse
    {
        abort_unless(HubSetup::ready() && DB::table('hub_shelves')->where('id', $shelfId)->exists(), 404, 'Shelf not found');
        if (DB::table('hub_bins')->where('shelf_id', $shelfId)->exists()) {
            return redirect('/hub/settings?tab=shelves')->with('error', 'Bins stand on this shelf. Move them to another shelf first.');
        }
        DB::table('hub_shelves')->where('id', $shelfId)->delete();

        return redirect('/hub/settings?tab=shelves')->with('success', 'The shelf was removed.');
    }

    /** Adds one bin, or a run of them: "A01" or "A01-A20". */
    public function addBins(Request $request): RedirectResponse
    {
        abort_unless(HubSetup::ready(), 503, 'Hub settings are not set up yet.');
        $data = $request->validate([
            'hub_office_id' => ['required', 'integer', Rule::exists('offices', 'id')],
            'codes' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z]{1,3}\d{1,3}(\s*-\s*[A-Za-z]{1,3}\d{1,3})?$/'],
            'shelf_id' => ['nullable', 'integer', Rule::exists('hub_shelves', 'id')],
        ], ['codes.regex' => 'Write one bin such as A01, or a run such as A01-A20.']);
        [$from, $to] = array_pad(array_map(fn (string $code): string => strtoupper(trim($code)), explode('-', $data['codes'])), 2, null);
        preg_match('/^([A-Z]+)(\d+)$/', $from, $first);
        $last = $to === null ? (int) $first[2] : (int) preg_replace('/\D/', '', $to);
        if ($to !== null && (! str_starts_with($to, $first[1]) || $last < (int) $first[2] || $last - (int) $first[2] > 199)) {
            return redirect('/hub/settings?tab=bins')->with('error', 'A run stays within one letter and holds at most 200 bins, such as A01-A20.');
        }
        $added = 0;
        for ($number = (int) $first[2]; $number <= $last; $number++) {
            $code = $first[1].str_pad((string) $number, strlen($first[2]), '0', STR_PAD_LEFT);
            if (! DB::table('hub_bins')->where('hub_office_id', $data['hub_office_id'])->where('code', $code)->exists()) {
                DB::table('hub_bins')->insert(['hub_office_id' => $data['hub_office_id'], 'code' => $code, 'shelf_id' => $data['shelf_id'] ?? null, 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $added++;
            }
        }

        return redirect('/hub/settings?tab=bins')->with('success', $added === 1 ? '1 bin was added.' : "$added bins were added.");
    }

    /** Moves a bin to a shelf, or takes it out of use. A bin with a route in it stays in use. */
    public function updateBin(Request $request, int $binId): RedirectResponse
    {
        abort_unless(HubSetup::ready(), 404);
        $bin = DB::table('hub_bins')->where('id', $binId)->first();
        abort_if($bin === null, 404, 'Bin not found');
        $data = $request->validate(['shelf_id' => ['nullable', 'integer', Rule::exists('hub_shelves', 'id')], 'active' => ['required', 'boolean']]);
        $occupied = HubBoard::bins()->first(fn (object $each): bool => $each->id === $bin->id)?->route !== null;
        if (! $request->boolean('active') && $occupied) {
            return redirect('/hub/settings?tab=bins')->with('error', "Bin {$bin->code} has a route in it. It can be taken out of use when the route has left.");
        }
        DB::table('hub_bins')->where('id', $binId)->update(['shelf_id' => $data['shelf_id'] ?? null, 'active' => $request->boolean('active'), 'updated_at' => now()]);

        return redirect('/hub/settings?tab=bins')->with('success', "Bin {$bin->code} was saved.");
    }

    /**
     * Makes an account a hub employee: it then opens the hub's pages and nothing else. The
     * account has to exist already; a patient with orders, a driver, pharmacy staff or an
     * admin is not turned into one from here.
     */
    public function addEmployee(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:120'], 'hub_office_id' => ['required', 'integer', Rule::exists('offices', 'id')]]);
        Gate::authorize('assign-role', 'hub');
        $back = fn (string $kind, string $message): RedirectResponse => redirect('/hub/settings?tab=employees')->with($kind, $message);
        $accounts = User::query()->where('email', trim($data['email']))->get(['id', 'name', 'last_name', 'role']);
        if ($accounts->count() !== 1) {
            return $back('error', $accounts->isEmpty() ? 'No account has that email. Create the account under Settings, Users first, then add it here.'
                : 'More than one account has that email. Change the role on the account itself, under Settings, Users.');
        }
        $account = $accounts[0];
        $name = trim($account->name.' '.$account->last_name);
        if ($account->role === 'hub') {
            DB::table('users')->where('id', $account->id)->update(['office_id' => $data['hub_office_id']]);

            return $back('success', "$name is already a hub employee. The hub was saved.");
        }
        if (! in_array($account->role, ['user', 'logist'], true)) {
            return $back('error', "$name is ".($account->role === 'driver' ? 'a driver' : "on the {$account->role} side").'. Change that account under Settings first if it should work at the hub.');
        }
        if ($account->role === 'user' && DB::table('orders')->where('user_id', $account->id)->exists()) {
            return $back('error', "$name is a patient with orders. A patient's account is not turned into a staff account.");
        }
        Gate::authorize('manage-account', [$account->id]);
        DB::table('users')->where('id', $account->id)->update(['role' => 'hub', 'office_id' => $data['hub_office_id']]);

        return $back('success', "$name is now a hub employee: the account opens the hub and nothing else.");
    }

    /** A hub employee leaves the hub: the account stays, as an ordinary account with no access to the dashboard's work. */
    public function removeEmployee(int $userId): RedirectResponse
    {
        $account = User::query()->where('role', 'hub')->findOrFail($userId, ['id', 'name', 'last_name']);
        Gate::authorize('manage-account', [$account->id]);
        DB::table('users')->where('id', $account->id)->update(['role' => 'user']);

        return redirect('/hub/settings?tab=employees')->with('success', trim($account->name.' '.$account->last_name).' is no longer a hub employee.');
    }

    /** The bins' codes, large, one label a bin, for printing. */
    public function binLabels(Request $request)
    {
        return response()->view('hub.bin_labels', ['bins' => HubBoard::bins()->where('active', 1)->whereNotNull('id')->values()]);
    }

    public function saveOperations(Request $request): RedirectResponse
    {
        abort_unless(HubSetup::ready(), 503, 'Hub settings are not set up yet.');
        $rules = [];
        foreach (HubSetup::SETTINGS as $key => $setting) {
            $rules[$key] = $setting['type'] === 'bool' ? ['required', 'boolean'] : ['required', 'integer', 'min:'.$setting['min'], 'max:'.$setting['max']];
        }
        $data = $request->validate($rules);
        HubSetup::save(collect(HubSetup::SETTINGS)->map(fn (array $setting, string $key): bool|int => $setting['type'] === 'bool' ? $request->boolean($key) : (int) $data[$key])->all(), (int) Auth::id());

        return redirect('/hub/settings?tab=operations')->with('success', 'The settings were saved. They apply from now on.');
    }
}
