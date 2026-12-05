<?php

namespace App\Http\Controllers;

use App\Actions\DriverSession;
use App\Http\Controllers\Concerns\RendersPages;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Driver attendance at the hub: who checked in on a day and where each of them stands, with
 * the steps hub staff and managers can take by hand.
 */
class DriverAttendanceController extends Controller
{
    use RendersPages;

    private const array MANAGERS = ['superadmin', 'admin', 'dispadmin'];

    public function index(Request $request)
    {
        $day = $this->day($request);
        $sessions = $this->sessions($day);
        $count = fn (array $keys): int => $sessions->filter(fn (object $session): bool => in_array($session->standing['key'], $keys, true))->count();

        return $this->page($request, view('hub.attendance', [
            'title' => 'Driver attendance', 'br1' => 'Hub', 'br2' => 'Driver attendance',
            'day' => $day, 'sessions' => $sessions, 'ready' => DriverSession::ready(),
            'counts' => ['Checked in' => $sessions->count(), 'On route' => $count(['on_route']), 'Pending check-out' => $count(['returned', 'pending']), 'Checked out' => $count(['checked_out'])],
            'drivers' => User::query()->where('role', 'driver')->where('isactive', 1)->where('isblocked', 0)->orderBy('name')->get(['id', 'name', 'last_name']),
            'manager' => Auth::user()->hasAnyRole(...self::MANAGERS),
        ]));
    }

    /** The day's attendance as a spreadsheet file. */
    public function export(Request $request): Response
    {
        $day = $this->day($request);
        $time = fn (?string $at): string => $at === null ? '' : Carbon::parse($at)->format('Y-m-d H:i');
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Driver ID', 'Driver', 'Hub', 'Route', 'Checked in', 'Checked in by', 'License', 'License expires', 'Bin', 'Started', 'Returned', 'Checked out', 'Checked out by', 'Hours', 'Status', 'Notes']);
        foreach ($this->sessions($day) as $session) {
            fputcsv($out, [
                $session->driver_id, $session->driver, $session->hub, $session->route, $time($session->checked_in_at), $session->checked_in_by_name ?: 'Driver',
                $session->license_accepted_by ? 'Accepted by a manager' : ($session->license_result ?? ''), $session->license_expires_on ?? '', $session->bin ?? '',
                $time($session->started_at), $time($session->returned_at), $time($session->checked_out_at), $session->checked_out_by_name ?? '', $session->hours,
                $session->standing['label'], trim(implode(' ', array_filter([$session->check_in_note, $session->license_note, $session->load_note]))),
            ]);
        }
        rewind($out);

        return response((string) stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename=driver-attendance-'.$day->format('Y-m-d').'.csv',
        ]);
    }

    /** Hub staff check a driver in by hand: the phone is off, or it places the driver outside the hub. */
    public function checkIn(Request $request): RedirectResponse
    {
        $data = $request->validate(['driver_id' => ['required', 'integer'], 'note' => ['required', 'string', 'min:5', 'max:400']], ['note.required' => 'Write why the driver is checked in by hand.']);
        $driver = User::query()->where('role', 'driver')->findOrFail($data['driver_id']);
        [$status, $answer] = DriverSession::checkIn($driver->id, null, Auth::user(), $data['note']);

        return redirect()->back()->with($status < 300 ? 'success' : 'error', $status === 201 ? trim($driver->name.' '.$driver->last_name).' is checked in.' : ($status === 200 ? 'This driver is already checked in.' : $answer['message']));
    }

    /** A manager accepts a driver's license that the scan did not verify. */
    public function acceptLicense(Request $request, int $sessionId): RedirectResponse
    {
        abort_unless(Auth::user()->hasAnyRole(...self::MANAGERS), 403);
        abort_unless(DB::table('driver_sessions')->where('id', $sessionId)->exists(), 404, 'Check-in not found');
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:400']], ['note.required' => 'Write why the license is accepted.']);
        DriverSession::acceptLicense($sessionId, Auth::user(), $data['note']);

        return redirect()->back()->with('success', 'The license is accepted for this check-in.');
    }

    /** A manager lets a route leave with a package that was not scanned. */
    public function acceptLoad(Request $request, int $sessionId): RedirectResponse
    {
        abort_unless(Auth::user()->hasAnyRole(...self::MANAGERS), 403);
        abort_unless(DB::table('driver_sessions')->where('id', $sessionId)->exists(), 404, 'Check-in not found');
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:400']], ['note.required' => 'Write why the route may leave without every package scanned.']);
        DriverSession::acceptLoad($sessionId, Auth::user(), $data['note']);

        return redirect()->back()->with('success', 'The route may start without every package scanned.');
    }

    /** Hub staff check out a driver who has nothing to hand in. A driver with packages or co-pays is checked out from the driver check-out page. */
    public function checkOut(Request $request, int $sessionId): RedirectResponse
    {
        $session = DB::table('driver_sessions')->where('id', $sessionId)->first();
        abort_if($session === null, 404, 'Check-in not found');
        $state = \App\Actions\HubCheckout::for((int) $session->driver_id);
        if (! $state['nothing_expected']) {
            return redirect('/hub/checkout/'.$session->driver_id)->with('error', 'This driver has packages, cash or checks to hand in. Check them out here.');
        }
        DriverSession::checkedOut($session->driver_id, Auth::user());

        return redirect()->back()->with('success', 'The driver is checked out.');
    }

    private function day(Request $request): Carbon
    {
        $asked = (string) $request->query('date', '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked) === 1 ? Carbon::parse($asked)->startOfDay() : today();
    }

    /**
     * @return Collection<int, object>
     */
    private function sessions(Carbon $day): Collection
    {
        if (! DriverSession::ready()) {
            return collect();
        }

        return DB::table('driver_sessions')->whereBetween('driver_sessions.checked_in_at', [$day, $day->copy()->endOfDay()])
            ->leftJoin('users as driver', 'driver.id', '=', 'driver_sessions.driver_id')->leftJoin('offices', 'offices.id', '=', 'driver_sessions.hub_office_id')
            ->leftJoin('route_offers', 'route_offers.id', '=', 'driver_sessions.route_offer_id')
            ->leftJoin('users as in_by', 'in_by.id', '=', 'driver_sessions.check_in_by')->leftJoin('users as out_by', 'out_by.id', '=', 'driver_sessions.checked_out_by')
            ->orderBy('driver_sessions.checked_in_at')
            ->get(['driver_sessions.*', 'driver.name as driver_name', 'driver.last_name as driver_last_name', 'offices.name as hub', 'route_offers.code as route_code', 'route_offers.name as route_name',
                'in_by.name as checked_in_by_name', 'out_by.name as checked_out_by_name'])
            ->each(function (object $session): void {
                $session->driver = trim($session->driver_name.' '.$session->driver_last_name);
                $session->route = $session->route_name ?: ($session->route_code ?? '');
                $session->standing = DriverSession::status($session);
                $session->licensed = DriverSession::licensed($session);
                $session->license_line = DriverSession::licenseLine($session);
                // Time at work so far, or until the check-out.
                $session->hours = round(Carbon::parse($session->checked_in_at)->diffInMinutes($session->checked_out_at ? Carbon::parse($session->checked_out_at) : now(), true) / 60, 1);
            });
    }
}
