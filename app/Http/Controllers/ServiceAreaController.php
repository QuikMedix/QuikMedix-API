<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RendersPages;
use App\Support\ServiceMap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Service Areas, the Super Admin's page for where QuikMedix delivers: each state's Same Day and
 * Next Day switches, its hub and what has to be in place before it opens; the hubs and whether
 * each is in use; opening Same Day in every approved state at once; and the first hub's set-up.
 * Super Admin only (routes/web/billing.php).
 */
class ServiceAreaController extends Controller
{
    use RendersPages;

    public function index(Request $request)
    {
        $asked = trim((string) $request->query('check'));
        $check = null;
        if ($asked !== '') {
            $state = ServiceMap::stateOfAddress($asked);
            $check = ['asked' => $asked, 'state' => $state, 'name' => $state === null ? null : ServiceMap::STATES[$state],
                'same_day' => ServiceMap::availability($state, ServiceMap::SAME_DAY), 'next_day' => ServiceMap::availability($state, ServiceMap::NEXT_DAY)];
        }
        $states = ServiceMap::states();
        $view = view('service.areas', ['states' => $states, 'hubs' => ServiceMap::hubs(), 'check' => $check,
            'waiting' => count(array_filter($states, fn (object $state): bool => ! $state->same_day && $state->compliance_approved && $state->operational_ready)),
            'error' => session()->get('error'), 'notice' => session()->get('service_notice'), 'title' => 'Service Areas', 'br1' => 'Service Areas', 'br2' => 'Super Admin']);

        return $this->page($request, $view);
    }

    public function save(Request $request)
    {
        $refused = ServiceMap::save((array) $request->input('states', []), (int) Auth::id());

        return redirect('/service-areas')->with($refused === null ? ['service_notice' => 'The service areas are saved.'] : ['error' => $refused]);
    }

    /** Opens Same Day in every state that is approved for compliance and ready to operate. */
    public function sameDayNationwide(Request $request)
    {
        if (empty($request->input('confirm'))) {
            return redirect('/service-areas')->with(['error' => 'Tick the box to confirm that Same Day is to be opened in every approved state.']);
        }
        $opened = ServiceMap::activateSameDayNationwide((int) Auth::id());

        return redirect('/service-areas')->with(['service_notice' => $opened === 0
            ? 'Same Day was open already in every state that is approved and ready. No state was changed.'
            : 'Same Day is now open in '.$opened.' more '.($opened === 1 ? 'state' : 'states').'. Next Day was not changed anywhere.']);
    }

    /** The first hub: the chosen office becomes the QuikMedix Brooklyn Hub for New York, New Jersey and Connecticut. */
    public function launch(Request $request)
    {
        $office = (string) $request->input('office_id');
        if (! ctype_digit($office) || ! ServiceMap::launch((int) $office, (int) Auth::id())) {
            return redirect('/service-areas')->with(['error' => 'Choose the office that is the Brooklyn hub. A new one is added under Settings, Offices.']);
        }

        return redirect('/service-areas')->with(['service_notice' => ServiceMap::LAUNCH_HUB.' is in use, and Next Day in New York, New Jersey and Connecticut goes through it.']);
    }

    /**
     * Puts a hub in or out of use.
     *
     * @param  int|string  $office_id
     */
    public function hub(Request $request, $office_id)
    {
        $active = ! empty($request->input('active'));
        abort_unless(ctype_digit((string) $office_id) && ServiceMap::setHubActive((int) $office_id, $active, (int) Auth::id()), 404, 'Not found hub');

        return redirect('/service-areas')->with(['service_notice' => $active
            ? 'The hub is in use.'
            : 'The hub is out of use. The states it serves have no Next Day until it is back or they are given another hub. Same Day is not affected.']);
    }
}
