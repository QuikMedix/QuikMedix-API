@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            @include('hub.partials.tabs', ['base' => '/hub/drivers', 'tabs' => ['check-in' => 'Check-In', 'check-out' => 'Check-Out', 'review' => 'Pending Review', 'history' => 'Attendance History'], 'badges' => ['check-out' => $checkouts->count(), 'review' => $reviews->count()]])
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @foreach($errors->all() as $error)
                                    <div class="alert alert-danger" role="alert">{{ $error }}</div>
                                    @endforeach
                                    @unless($ready)
                                    <div class="alert alert-warning" role="alert">Attendance is not set up yet: the database migration has not run.</div>
                                    @endunless

                                    @if($tab === 'check-in')
                                    <h4 class="card-title">Morning: today's check-ins</h4>
                                    <p class="text-muted">In the app the driver checks in at the hub, scans their driver's license, scans the bin of their route and every package in it. The packages are then in the driver's hands and the route can start. Nothing of a license is kept but the outcome and the day it expires.</p>
                                    @include('hub.partials.attendance')
                                    <hr>
                                    <h5 id="attendance-by-hand">Check a driver in by hand</h5>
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
                                        <button type="submit" class="btn btn-dark waves-effect mb-2">Check in</button>
                                    </form>
                                    @endif

                                    @if($tab === 'check-out')
                                    <h4 class="card-title">Evening: drivers to check out</h4>
                                    <p class="text-muted">Drivers on a route that ends at the hub, or holding packages or co-pays. Open the check-out to scan each undelivered package and each pharmacy pickup the driver brings back, {{ \App\Support\HubSetup::binsReturn() ? "to scan the route's bin back in, " : '' }}and to enter the cash and checks handed over. You approve it, the time the driver leaves is written down, and the route closes when it all matches.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Driver</th><th>Packages expected back</th><th>Cash expected</th><th>Checks expected</th><th class="text-right">Action</th></tr></thead>
                                            <tbody>
                                                @forelse($checkouts as $driver)
                                                <tr>
                                                    <td>{{ trim($driver->name.' '.$driver->last_name) }}</td>
                                                    <td>{{ count($driver->checkout['expected']) }}@if($driver->checkout['expected'] !== []) <span class="text-muted">(@foreach($driver->checkout['expected'] as $package)#{{ $package['order_id'] }}@if(! $loop->last), @endif @endforeach)</span>@endif</td>
                                                    <td>${{ number_format($driver->checkout['cash_expected'], 2) }}</td>
                                                    <td>${{ number_format($driver->checkout['check_expected'], 2) }}</td>
                                                    <td class="text-right"><a href="/hub/checkout/{{ $driver->id }}" class="btn btn-danger waves-effect">Check out</a></td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="5" class="text-center text-muted">No driver has anything to hand in.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif

                                    @if($tab === 'review')
                                    <h4 class="card-title">Check-outs with a difference, for a manager</h4>
                                    @if($reviews->isEmpty())
                                    <p class="text-muted mb-0">No check-out is waiting for a manager.</p>
                                    @else
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>When</th><th>Driver</th><th>Cash</th><th>Checks</th><th>Packages missing</th><th>Note</th><th class="text-right">Action</th></tr></thead>
                                            <tbody>
                                                @foreach($reviews as $review)
                                                <tr>
                                                    <td>{{ \Illuminate\Support\Carbon::parse($review->created_at)->format('m/d g:i A') }}</td>
                                                    <td>{{ trim($review->name.' '.$review->last_name) }}</td>
                                                    <td>${{ number_format((float) $review->cash_received, 2) }} of ${{ number_format((float) $review->cash_expected, 2) }}</td>
                                                    <td>${{ number_format((float) $review->check_received, 2) }} of ${{ number_format((float) $review->check_expected, 2) }}</td>
                                                    <td>{{ $review->packages_missing }}</td>
                                                    <td>{{ $review->note }}</td>
                                                    <td class="text-right"><a href="/hub/checkout/{{ $review->driver_id }}" class="btn btn-outline-danger btn-sm waves-effect">Review</a></td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif
                                    @endif

                                    @if($tab === 'history')
                                    <div class="d-flex flex-wrap align-items-center justify-content-between mb-2">
                                        <h4 class="card-title mb-2">Driver attendance, {{ $day->format('m/d/Y') }}</h4>
                                        <form method="GET" action="/hub/drivers" class="form-inline mb-2">
                                            <input type="hidden" name="tab" value="history">
                                            <label for="attendance-date" class="mr-2">Day</label>
                                            <input type="date" id="attendance-date" name="date" class="form-control mr-2" value="{{ $day->format('Y-m-d') }}">
                                            <button type="submit" class="btn btn-dark waves-effect mr-2">Show</button>
                                            <a href="/hub/attendance/export?date={{ $day->format('Y-m-d') }}" class="btn btn-outline-dark waves-effect" id="attendance-export">Export</a>
                                        </form>
                                    </div>
                                    @include('hub.partials.attendance')
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
@endsection
