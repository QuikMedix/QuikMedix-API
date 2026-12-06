<?php

namespace App\Http\Controllers;

use App\Actions\DriverSession;
use App\Support\HubBoard;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Driver attendance at the hub: who checked in on a day and where each of them stands, with
 * the steps hub staff and managers can take by hand.
 */
class DriverAttendanceController extends Controller
{
    private const array MANAGERS = ['superadmin', 'admin', 'dispadmin'];

    /** The attendance page moved into Driver Check-In / Out; its old address still leads there. */
    public function index(Request $request): RedirectResponse
    {
        return redirect('/hub/drivers?tab=history&date='.$this->day($request)->format('Y-m-d'));
    }

    /** The day's attendance as a spreadsheet file. */
    public function export(Request $request): Response
    {
        $day = $this->day($request);
        $time = fn (?string $at): string => $at === null ? '' : Carbon::parse($at)->format('Y-m-d H:i');
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Driver ID', 'Driver', 'Hub', 'Route', 'Checked in', 'Checked in by', 'License', 'License expires', 'Bin', 'Started', 'Returned', 'Checked out', 'Checked out by', 'Hours', 'Status', 'Notes']);
        foreach (HubBoard::sessions($day, \App\Support\HubFilter::current()) as $session) {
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
}
