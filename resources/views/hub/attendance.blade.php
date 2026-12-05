@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @foreach($errors->all() as $error)
                                    <div class="alert alert-danger" role="alert">{{ $error }}</div>
                                    @endforeach
                                    <div class="d-flex flex-wrap align-items-center justify-content-between mb-2">
                                        <h4 class="card-title mb-2">Driver attendance, {{ $day->format('m/d/Y') }}</h4>
                                        <form method="GET" action="/hub/attendance" class="form-inline mb-2">
                                            <label for="attendance-date" class="mr-2">Day</label>
                                            <input type="date" id="attendance-date" name="date" class="form-control mr-2" value="{{ $day->format('Y-m-d') }}">
                                            <button type="submit" class="btn btn-outline-secondary waves-effect mr-2">Show</button>
                                            <a href="/hub/attendance/export?date={{ $day->format('Y-m-d') }}" class="btn btn-outline-primary waves-effect" id="attendance-export">Export</a>
                                        </form>
                                    </div>
                                    <p class="text-muted">Each driver checks in at the hub in the app, has their driver's license scanned, scans the bin of their route and every package in it, and starts the route. Back at the hub, staff check the driver out. Nothing of a license is kept but the outcome and the day it expires.</p>
                                    @unless($ready)
                                    <div class="alert alert-warning" role="alert">Attendance is not set up yet: the database migration has not run.</div>
                                    @endunless
                                    <div class="row text-center" id="attendance-counts">
                                        @foreach($counts as $label => $count)
                                        <div class="col-6 col-md-3 mb-2">
                                            <div class="border rounded p-3">
                                                <div class="font-size-24 font-weight-bold">{{ $count }}</div>
                                                <div class="text-muted">{{ $label }}</div>
                                            </div>
                                        </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>

                            <div class="card">
                                <div class="card-body">
                                    <h4 class="card-title">Check-ins</h4>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Driver</th>
                                                    <th>Hub</th>
                                                    <th>Route</th>
                                                    <th>Checked in</th>
                                                    <th>License</th>
                                                    <th>Started</th>
                                                    <th>Returned</th>
                                                    <th>Checked out</th>
                                                    <th>Hours</th>
                                                    <th>Status</th>
                                                    <th class="text-right">By hand</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($sessions as $session)
                                                <tr data-session="{{ $session->id }}">
                                                    <td><a href="/routes-list/driver/{{ $session->driver_id }}">{{ $session->driver }}</a> <span class="text-muted">#{{ $session->driver_id }}</span></td>
                                                    <td>{{ $session->hub }}</td>
                                                    <td>{{ $session->route }}@if($session->bin) <span class="text-muted">bin {{ $session->bin }}</span>@endif</td>
                                                    <td>{{ \Illuminate\Support\Carbon::parse($session->checked_in_at)->format('g:i A') }}@if($session->check_in_by)<br><small class="text-muted">by {{ $session->checked_in_by_name }}: {{ $session->check_in_note }}</small>@elseif($session->check_in_distance_feet !== null)<br><small class="text-muted">{{ $session->check_in_distance_feet }} ft from the hub</small>@endif</td>
                                                    <td>@if($session->licensed)<span class="badge badge-success">OK</span>@elseif($session->license_result)<span class="badge badge-danger">Not verified</span>@else<span class="badge badge-secondary">Not scanned</span>@endif<br><small class="text-muted">{{ $session->license_line }}@if($session->license_note) {{ $session->license_note }}@endif</small></td>
                                                    <td>{{ $session->started_at ? \Illuminate\Support\Carbon::parse($session->started_at)->format('g:i A') : '' }}@if($session->load_accepted_by)<br><small class="text-muted">Left with a package not scanned: {{ $session->load_note }}</small>@endif</td>
                                                    <td>{{ $session->returned_at ? \Illuminate\Support\Carbon::parse($session->returned_at)->format('g:i A') : '' }}</td>
                                                    <td>{{ $session->checked_out_at ? \Illuminate\Support\Carbon::parse($session->checked_out_at)->format('g:i A') : '' }}@if($session->checked_out_by_name)<br><small class="text-muted">by {{ $session->checked_out_by_name }}</small>@endif</td>
                                                    <td>{{ $session->hours }}</td>
                                                    <td><span class="badge badge-{{ ['checked_out' => 'success', 'on_route' => 'primary', 'pending' => 'danger', 'returned' => 'warning'][$session->standing['key']] ?? 'info' }}" data-attendance-status>{{ $session->standing['label'] }}</span></td>
                                                    <td class="text-right" style="min-width: 260px;">
                                                        @if($session->checked_out_at === null)
                                                        @if($manager && ! $session->licensed)
                                                        <form method="POST" action="/hub/attendance/{{ $session->id }}/license" class="form-inline justify-content-end mb-1">
                                                            @csrf
                                                            <input type="text" name="note" class="form-control form-control-sm mr-1" placeholder="Why the license is accepted" required minlength="5" maxlength="400">
                                                            <button type="submit" class="btn btn-outline-secondary btn-sm waves-effect">Accept license</button>
                                                        </form>
                                                        @endif
                                                        @if($manager && $session->started_at === null && ! $session->load_accepted_by)
                                                        <form method="POST" action="/hub/attendance/{{ $session->id }}/load" class="form-inline justify-content-end mb-1">
                                                            @csrf
                                                            <input type="text" name="note" class="form-control form-control-sm mr-1" placeholder="Why it may leave short" required minlength="5" maxlength="400">
                                                            <button type="submit" class="btn btn-outline-secondary btn-sm waves-effect">Allow start</button>
                                                        </form>
                                                        @endif
                                                        <form method="POST" action="/hub/attendance/{{ $session->id }}/check-out" class="d-inline">
                                                            @csrf
                                                            <button type="submit" class="btn btn-primary btn-sm waves-effect">Check out</button>
                                                        </form>
                                                        @elseif($session->standing['key'] === 'pending')
                                                        <a href="/hub/checkout/{{ $session->driver_id }}" class="btn btn-outline-danger btn-sm waves-effect">Settle the difference</a>
                                                        @endif
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr>
                                                    <td colspan="11" class="text-center text-muted">No driver checked in on this day.</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>

                            <div class="card" id="attendance-by-hand">
                                <div class="card-body">
                                    <h4 class="card-title">Check a driver in by hand</h4>
                                    <p class="text-muted">For a driver whose phone is off or places them outside the hub. The reason is kept with the check-in.</p>
                                    <form method="POST" action="/hub/attendance/check-in" class="form-inline">
                                        @csrf
                                        <select name="driver_id" class="form-control mr-2 mb-2" required aria-label="Driver">
                                            <option value="">Driver</option>
                                            @foreach($drivers as $driver)
                                            <option value="{{ $driver->id }}">{{ trim($driver->name.' '.$driver->last_name) }} #{{ $driver->id }}</option>
                                            @endforeach
                                        </select>
                                        <input type="text" name="note" class="form-control mr-2 mb-2" style="width: 320px;" placeholder="Reason" required minlength="5" maxlength="400" aria-label="Reason">
                                        <button type="submit" class="btn btn-primary waves-effect mb-2">Check in</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
@endsection
