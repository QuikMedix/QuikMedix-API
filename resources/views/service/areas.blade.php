@extends('layouts.master')

@section('title') Service Areas @endsection

@section('headerCss')
    <link rel="stylesheet" href="{{ URL::asset('/css/bootstrap-lib.min.css?v=quikmedix-1')}}">
@endsection

@section('content')
@php
    $open = fn (string $control): int => count(array_filter($states, fn (object $state): bool => (bool) $state->{$control}));
    $inUse = [];
    foreach ($hubs as $hub) {
        if ($hub->active) {
            $inUse[(int) $hub->id] = true;
        }
    }
    $nextDayOpen = count(array_filter($states, fn (object $state): bool => $state->next_day && isset($inUse[(int) $state->next_day_hub_id])));
    $labels = ['same_day' => 'Same Day', 'next_day' => 'Next Day', 'pharmacy_registration' => 'Pharmacies may register', 'driver_registration' => 'Drivers may register',
        'compliance_approved' => 'Compliance approved', 'operational_ready' => 'Ready to operate'];
    // The settings of the system's own Same Day offers: label, unit, step of the number field.
    $offerFields = [
        'pay_base' => ['Base pay for an offer', '$', '0.01'],
        'pay_per_mile' => ['Pay for each mile', '$', '0.01'],
        'pay_extra_stop' => ['Pay for each stop after the first', '$', '0.01'],
        'pay_minimum' => ['An offer never pays less than', '$', '0.01'],
        'radius_miles' => ['A new offer is shown within', 'miles', '1'],
        'radius_step_miles' => ['While it waits the radius grows by', 'miles', '1'],
        'radius_step_minutes' => ['every', 'minutes', '1'],
        'radius_max_miles' => ['and never beyond', 'miles', '1'],
        'max_stops' => ['Most orders in one offer', 'orders', '1'],
    ];
    $hubNames = [];
    foreach ($hubs as $hub) {
        $hubNames[(int) $hub->id] = $hub->name;
    }
@endphp
<div class="row mb-3">
    <div class="col-12">
        <div class="card-title-5">
            <h5 class="mt-2"><i class="mdi mdi-map-marker-radius"></i> Service areas: where QuikMedix delivers</h5>
        </div>
    </div>
</div>
<div class="row" id="service-areas">
    @if(!empty($error))
    <div class="col-12"><div class="alert alert-danger" role="alert" id="service-error">{{ $error }}</div></div>
    @endif
    @if(!empty($notice))
    <div class="col-12"><div class="alert alert-success" role="status" id="service-notice">{{ $notice }}</div></div>
    @endif

    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <div class="row text-center text-black">
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">Same Day open</div>
                        <h4 class="mb-0" id="same-day-open">{{ $open('same_day') }} of {{ count($states) }}</h4>
                        <div class="small text-muted">straight from pharmacy to patient, no hub</div>
                    </div>
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">Next Day open</div>
                        <h4 class="mb-0" id="next-day-open">{{ $nextDayOpen }} of {{ count($states) }}</h4>
                        <div class="small text-muted">switched on, with a hub in use</div>
                    </div>
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">Approved, Same Day not open</div>
                        <h4 class="mb-0" id="same-day-waiting">{{ $waiting }}</h4>
                        <div class="small text-muted">approved and ready to operate</div>
                    </div>
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">Hubs in use</div>
                        <h4 class="mb-0" id="hubs-active">{{ count(array_filter($hubs, fn (object $hub): bool => $hub->active)) }}</h4>
                        <div class="small text-muted">of {{ count($hubs) }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-2">Same Day nationwide</h5>
                <p class="mb-2 text-muted">Opens Same Day in every state that is marked as approved for compliance and ready to operate. It needs no hub, and Next Day is not changed anywhere.</p>
                <form method="POST" action="/service-areas/same-day-nationwide" id="same-day-nationwide">
                    @csrf
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="confirm" value="1" id="nationwide-confirm" required>
                        <label class="form-check-label" for="nationwide-confirm">Open Same Day in {{ $waiting === 1 ? 'the 1 approved state' : 'the '.$waiting.' approved states' }} where it is not open yet.</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Activate Same Day nationwide</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-2">Check an address</h5>
                <form method="GET" action="/service-areas" id="service-check" class="mb-2">
                    <div class="d-flex">
                        <input type="text" class="form-control form-control-sm" name="check" value="{{ $check['asked'] ?? '' }}" placeholder="A ZIP code, or an address that ends with its state or ZIP code" required>
                        <button type="submit" class="btn btn-secondary btn-sm ml-2 ms-2">Check</button>
                    </div>
                </form>
                @if($check !== null)
                <div id="service-check-answer">
                    @if($check['state'] === null)
                    <p class="mb-0 text-danger">The state of "{{ $check['asked'] }}" could not be told. Add the ZIP code or the state.</p>
                    @else
                    <p class="mb-1"><strong>{{ $check['name'] }}</strong></p>
                    <p class="mb-1">Same Day: {{ $check['same_day']['open'] ? 'open' : $check['same_day']['why'] }}</p>
                    <p class="mb-0">Next Day: {{ $check['next_day']['open'] ? 'open, through '.($hubNames[$check['next_day']['hub']] ?? 'its hub') : $check['next_day']['why'] }}</p>
                    @endif
                </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-body text-black" id="service-gate">
                <h5 class="card-title mb-2">New orders checked against this map: <span id="service-gate-state">{{ $gate['on'] ? 'On' : 'Off' }}</span></h5>
                <p class="mb-2 text-muted">Off: orders are taken as before, whatever the map says. On: an order for a QuikMedix driver is taken only when its delivery is open in the state of the customer's address; Same day, ASAP and After Hours orders ask for Same Day, Next day orders for Next Day. Orders a pharmacy's own driver delivers are never refused.</p>
                @if($gate['look'] !== null)
                <div id="service-gate-look" class="mb-2">
                    @if($gate['look']['orders'] === 0)
                    <p class="mb-0">No order for a QuikMedix driver was made in the last {{ $gate['look']['days'] }} days, so there is nothing to compare with.</p>
                    @elseif($gate['look']['refused'] === 0)
                    <p class="mb-0">The last {{ $gate['look']['days'] }} days: {{ $gate['look']['orders'] }} {{ $gate['look']['orders'] === 1 ? 'order' : 'orders' }} for QuikMedix drivers, and the check would have taken every one.</p>
                    @else
                    <p class="mb-1">The last {{ $gate['look']['days'] }} days: {{ $gate['look']['orders'] }} {{ $gate['look']['orders'] === 1 ? 'order' : 'orders' }} for QuikMedix drivers. With the check on, <strong>{{ $gate['look']['refused'] }}</strong> would not have been taken:</p>
                    <ul class="mb-0">
                        @foreach($gate['look']['reasons'] as $why => $count)
                        <li>{{ $count }}: {{ $why }}</li>
                        @endforeach
                    </ul>
                    @endif
                </div>
                @endif
                <form method="POST" action="/service-areas/check" id="service-gate-form">
                    @csrf
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="enforce" value="1" id="gate-enforce" @if($gate['on']) checked @endif>
                        <label class="form-check-label" for="gate-enforce">Check new orders against the service areas</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Save</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-body text-black" id="same-day-offers">
                <h5 class="card-title mb-2">Same Day orders offered to nearby drivers by the system: <span id="same-day-offers-state">{{ $offers['on'] ? 'On' : 'Off' }}</span></h5>
                <p class="mb-2 text-muted">Off: every order waits for dispatch on Route Offers, as before. On: a Same day, ASAP or After Hours order for a QuikMedix driver is offered the moment it is made, straight from its pharmacy to the patient with no hub, where Same Day is open in the state. Orders of one pharmacy that wait at the same time share one offer. Drivers on shift near the pharmacy are told at once; an offer nobody takes is shown to drivers farther away as it waits. Dispatch sees these offers on Route Offers too.</p>
                <form method="POST" action="/service-areas/same-day-offers" id="same-day-offers-form">
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="on" value="1" id="offers-on" @if($offers['on']) checked @endif>
                        <label class="form-check-label" for="offers-on">Offer Same Day orders to nearby drivers as they are made</label>
                    </div>
                    <div class="row">
                        @foreach($offerFields as $key => $field)
                        <div class="col-md-4 col-sm-6 mb-2">
                            <label class="small mb-0" for="offers-{{ $key }}">{{ $field[0] }} ({{ $field[1] }})</label>
                            <input type="number" class="form-control form-control-sm" id="offers-{{ $key }}" name="{{ $key }}" value="{{ $field[2] === '1' ? $offers[$key] : number_format($offers[$key], 2, '.', '') }}" min="0" max="1000" step="{{ $field[2] }}" required>
                        </div>
                        @endforeach
                    </div>
                    <p class="small text-muted mb-2" id="same-day-offers-example">With these numbers a single delivery 4 miles from its pharmacy pays ${{ number_format(\App\Support\SameDayOffers::pay(4, 1), 2) }}, and three deliveries over 9 miles pay ${{ number_format(\App\Support\SameDayOffers::pay(9, 3), 2) }}.</p>
                    <button type="submit" class="btn btn-primary btn-sm">Save</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-2">Hubs</h5>
                @if(count($hubs) === 0)
                <p class="mb-0 text-muted" id="hubs-none">There is no hub yet. A hub is an office: add one under <a href="/offices">Settings, Offices</a>, and it is listed here.</p>
                @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-3" id="hubs-table">
                        <thead><tr><th>Hub</th><th>Address</th><th>Next Day for</th><th>In use</th><th></th></tr></thead>
                        <tbody>
                            @foreach($hubs as $hub)
                            <tr>
                                <td>{{ $hub->name }}</td>
                                <td>{{ $hub->address }}</td>
                                <td>{{ count($hub->states) === 0 ? 'No state yet' : implode(', ', $hub->states) }}</td>
                                <td>{{ $hub->active ? 'Yes' : 'No' }}</td>
                                <td class="text-end text-right">
                                    <form method="POST" action="/service-areas/hub/{{ $hub->id }}" class="d-inline">
                                        @csrf
                                        @if($hub->active)
                                        <button type="submit" class="btn btn-outline-dark btn-sm" onclick="return confirm('Take this hub out of use? The states it serves have no Next Day until it is back. Same Day is not affected.');">Take out of use</button>
                                        @else
                                        <input type="hidden" name="active" value="1">
                                        <button type="submit" class="btn btn-secondary btn-sm">Put in use</button>
                                        @endif
                                    </form>
                                    <a href="/offices/edit/{{ $hub->id }}" class="btn btn-secondary btn-sm">Edit</a>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <form method="POST" action="/service-areas/launch" id="service-launch" onsubmit="return confirm('Name this office {{ \App\Support\ServiceMap::LAUNCH_HUB }} and send Next Day for New York, New Jersey and Connecticut through it?');">
                    @csrf
                    <label class="small mb-0" for="launch-office">First hub: {{ \App\Support\ServiceMap::LAUNCH_HUB }}, for New York, New Jersey and Connecticut</label>
                    <div class="d-flex">
                        <select name="office_id" id="launch-office" class="form-control form-control-sm" style="max-width: 320px;" required>
                            <option value="">The office that is the Brooklyn hub</option>
                            @foreach($hubs as $hub)
                            <option value="{{ $hub->id }}">{{ $hub->name }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-dark btn-sm ml-2 ms-2">Set up the first hub</button>
                    </div>
                    <div class="small text-muted mt-1">A new hub is an office: add it under <a href="/offices">Settings, Offices</a>, then give it states below.</div>
                </form>
                @endif
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-2">States</h5>
                <p class="small text-muted mb-2">Each switch works by itself: closing Next Day in a state never closes its Same Day. Same Day opens only in a state that is approved for compliance and ready to operate; Next Day only in a state with a hub in use.</p>
                <form method="POST" action="/service-areas" id="service-states">
                    @csrf
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-3" id="states-table">
                            <thead>
                                <tr>
                                    <th>State</th>
                                    @foreach($labels as $label)
                                    <th class="text-center">{{ $label }}</th>
                                    @endforeach
                                    <th>Next Day hub</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($states as $state)
                                <tr id="state-{{ $state->code }}">
                                    <td>{{ $state->name }}<input type="hidden" name="states[{{ $state->code }}][listed]" value="1"></td>
                                    @foreach($labels as $control => $label)
                                    <td class="text-center"><input type="checkbox" name="states[{{ $state->code }}][{{ $control }}]" value="1" aria-label="{{ $label }} in {{ $state->name }}" @if($state->{$control}) checked @endif></td>
                                    @endforeach
                                    <td>
                                        <select name="states[{{ $state->code }}][next_day_hub_id]" class="form-control form-control-sm" aria-label="Next Day hub of {{ $state->name }}">
                                            <option value="">No hub</option>
                                            @foreach($hubs as $hub)
                                            <option value="{{ $hub->id }}" @if((int) $state->next_day_hub_id === (int) $hub->id) selected @endif>{{ $hub->name }}{{ $hub->active ? '' : ' (out of use)' }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Save the service areas</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
