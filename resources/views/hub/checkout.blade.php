@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    @php
                        $name = trim($driver->name.' '.$driver->last_name);
                        $money = fn ($amount) => '$'.number_format((float) $amount, 2);
                    @endphp
                    <div class="row">
                        <div class="col-xl-12">
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @if ($errors->any())
                                        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
                                    @endif
                                    <h4 class="card-title">Check out {{ $name }}</h4>
                                    @if($checkout['route'])
                                    <p>Route <strong>{{ $checkout['route']->name ?: $checkout['route']->code }}</strong> <span class="text-muted">{{ $checkout['route']->code }}</span>
                                        <span class="badge badge-info" data-route-status="{{ $checkout['status']['key'] }}">{{ $checkout['status']['label'] }}</span></p>
                                    @else
                                    <p class="text-muted">This driver is not on a route from Routes. Packages and co-pays can still be handed in.</p>
                                    @endif

                                    @if($checkout['discrepancies'] !== [])
                                    <div class="alert alert-danger" role="alert">
                                        <strong>The route stays open until this is settled:</strong>
                                        <ul class="mb-0">
                                            @foreach($checkout['discrepancies'] as $problem)<li>{{ $problem }}</li>@endforeach
                                        </ul>
                                    </div>
                                    @endif

                                    <h5 class="mt-3">Packages expected back: {{ count($checkout['expected']) }}</h5>
                                    <p class="text-muted">Scan each package the driver hands over. A package is received when all its bags are scanned; a bag scanned twice counts once.</p>
                                    <form method="post" action="/hub/checkout/{{ $driver->id }}/scan" class="form-inline mb-3" autocomplete="off">
                                        @csrf
                                        <input type="text" name="code" class="form-control mr-2" style="width: 320px; max-width: 100%;" placeholder="Scan a package{{ collect($checkout['bins'])->contains('returned', false) ? ' or the bin' : '' }}" aria-label="Package or bin code" autofocus>
                                        <button type="submit" class="btn btn-primary waves-effect">Receive</button>
                                    </form>
                                    @if($checkout['expected'] !== [])
                                    <div class="table-responsive">
                                        <table class="table table-sm mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Package</th>
                                                    <th>Service</th>
                                                    <th>Why it comes back</th>
                                                    <th>Pharmacy</th>
                                                    <th>Patient</th>
                                                    <th>Bags scanned</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($checkout['expected'] as $package)
                                                <tr data-expected="{{ $package['order_id'] }}">
                                                    <td class="font-weight-bold">#{{ $package['order_id'] }}</td>
                                                    <td>{{ $package['service'] }}@if($package['fridge']) <span class="badge badge-info">Refrigerated</span>@endif</td>
                                                    <td>{{ $package['reason'] }}</td>
                                                    <td>{{ $package['pharmacy'] }}</td>
                                                    <td>{{ $package['patient'] }}</td>
                                                    <td>{{ $package['scanned_bags'] }} of {{ $package['bags'] }}</td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @else
                                    <p class="text-success font-weight-bold">No package is expected from this driver.</p>
                                    @endif
                                    @if($checkout['received'] !== [])
                                    <p class="mt-2">Received in this check-out: @foreach($checkout['received'] as $id)<span class="badge badge-success mr-1" data-received="{{ $id }}">#{{ $id }}</span>@endforeach</p>
                                    @endif

                                    @if($checkout['unexpected'] !== [])
                                    <h5 class="text-danger mt-3">Scanned but not this driver's: {{ count($checkout['unexpected']) }}</h5>
                                    <p class="text-muted">Nothing was received for these. Put each aside to carry on.</p>
                                    @foreach($checkout['unexpected'] as $scan)
                                    <form method="post" action="/hub/checkout/{{ $driver->id }}/set-aside" class="form-inline mb-1">
                                        @csrf
                                        <input type="hidden" name="order_id" value="{{ $scan['order_id'] }}">
                                        <span class="font-weight-bold mr-2" data-unexpected="{{ $scan['order_id'] }}">Package #{{ $scan['order_id'] }}</span>
                                        <button type="submit" class="btn btn-outline-secondary btn-sm waves-effect">Set aside</button>
                                    </form>
                                    @endforeach
                                    @endif

                                    @if($checkout['bins'] !== [])
                                    @php $binsOut = collect($checkout['bins'])->where('returned', false)->count(); @endphp
                                    <h5 class="mt-3">{{ count($checkout['bins']) === 1 ? 'Route bin to bring back' : 'Route bins to bring back: '.count($checkout['bins']) }}</h5>
                                    @foreach($checkout['bins'] as $bin)
                                    <p class="mb-1" data-bin-due="{{ $bin['code'] }}"><span class="hub-bin" style="font-size: 28px; font-weight: 800;">{{ $bin['code'] }}</span>
                                        @if($bin['shelf'])<span class="text-muted ml-2">goes back on {{ $bin['shelf'] }}</span>@endif
                                        @if($bin['returned'])<span class="badge badge-success ml-2" data-bin-returned>Scanned back in</span>@else<span class="badge badge-danger ml-2">Not back yet</span>@endif</p>
                                    @endforeach
                                    @if($binsOut > 0)<p class="text-muted">Scan the code on {{ count($checkout['bins']) === 1 ? 'the bin' : 'each bin' }} in the same box as the packages. The route does not close without it.</p>@endif
                                    @endif

                                    @if($checkout['to_collect'] !== [])
                                    <p class="text-muted mt-3">Never collected, and released to wait for a driver when the route closes: @foreach($checkout['to_collect'] as $id)#{{ $id }} @endforeach</p>
                                    @endif
                                </div>
                            </div>

                            <div class="card">
                                <div class="card-body">
                                    <h4 class="card-title">Co-pays to hand in</h4>
                                    <p>Cash expected: <strong data-cash-expected>{{ $money($checkout['cash_expected']) }}</strong>. Checks expected: <strong data-check-expected>{{ $money($checkout['check_expected']) }}</strong>.</p>
                                    <form method="post" action="/hub/checkout/{{ $driver->id }}">
                                        @csrf
                                        <div class="form-row">
                                            <div class="form-group col-md-3">
                                                <label for="cash_received">Cash handed in ($)</label>
                                                <input type="number" step="0.01" min="0" class="form-control" id="cash_received" name="cash_received" value="{{ old('cash_received') }}" required>
                                            </div>
                                            <div class="form-group col-md-3">
                                                <label for="check_received">Checks handed in ($)</label>
                                                <input type="number" step="0.01" min="0" class="form-control" id="check_received" name="check_received" value="{{ old('check_received') }}" required>
                                            </div>
                                            <div class="form-group col-md-6">
                                                <label for="note">Note (optional)</label>
                                                <input type="text" class="form-control" id="note" name="note" maxlength="500" value="{{ old('note') }}">
                                            </div>
                                        </div>
                                        @if($checkout['nothing_expected'])
                                        <div class="form-check mb-3">
                                            <input type="checkbox" class="form-check-input" id="confirm_zero" name="confirm_zero" value="1">
                                            <label class="form-check-label" for="confirm_zero">I confirm {{ $name }} has no packages, no cash and no checks to hand in.</label>
                                        </div>
                                        @endif
                                        <button type="submit" class="btn btn-primary waves-effect waves-light">Confirm the handoff and close the route</button>
                                        <span class="text-muted ml-2">It closes only when every package is scanned in and both amounts match. A difference is never taken from the driver's pay here.</span>
                                    </form>

                                    @if($checkout['discrepancies'] !== [] && $canReconcile)
                                    <hr>
                                    <h5>Close with the difference</h5>
                                    <p class="text-muted">For a manager, once the difference is settled another way. It stays on record.</p>
                                    <form method="post" action="/hub/checkout/{{ $driver->id }}/reconcile" class="form-inline">
                                        @csrf
                                        <input type="text" name="reconcile_note" class="form-control mr-2" style="width: 420px; max-width: 100%;" maxlength="400" placeholder="How the difference was settled" aria-label="How the difference was settled" required>
                                        <button type="submit" class="btn btn-outline-danger waves-effect">Reconcile and close</button>
                                    </form>
                                    @endif
                                </div>
                            </div>

                            @if($history->isNotEmpty())
                            <div class="card">
                                <div class="card-body">
                                    <h4 class="card-title">Earlier check-outs</h4>
                                    <div class="table-responsive">
                                        <table class="table table-sm mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Closed</th>
                                                    <th>By</th>
                                                    <th>Cash</th>
                                                    <th>Checks</th>
                                                    <th>Packages missing</th>
                                                    <th>Result</th>
                                                    <th>Note</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($history as $row)
                                                <tr>
                                                    <td>{{ \Illuminate\Support\Carbon::parse($row->closed_at ?? $row->created_at)->format('m/d/Y g:i A') }}</td>
                                                    <td>{{ trim($row->closed_by_name.' '.$row->closed_by_last_name) }}</td>
                                                    <td>{{ $money($row->cash_received) }} of {{ $money($row->cash_expected) }}</td>
                                                    <td>{{ $money($row->check_received) }} of {{ $money($row->check_expected) }}</td>
                                                    <td>{{ $row->packages_missing }}</td>
                                                    <td>@if($row->status === 'settled')<span class="badge badge-success">Matched</span>@else<span class="badge badge-warning">Reconciled</span>@endif</td>
                                                    <td>{{ $row->note }}</td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                            @endif
                        </div>
                    </div>
@endsection
