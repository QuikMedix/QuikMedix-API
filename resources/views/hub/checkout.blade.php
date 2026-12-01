@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @if ($errors->any())
                                        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
                                    @endif
                                    <h4 class="card-title">Check out {{ trim($driver->name.' '.$driver->last_name) }}</h4>
                                    <p class="text-muted">Delivered today: {{ $checkout['delivered'] }}. Packages scanned in at the hub: {{ $checkout['returned'] }}.</p>

                                    @foreach(['to_return' => ['Packages missing: expected at the hub and not scanned in', 'text-danger'], 'to_deliver' => ['Deliveries not done', 'text-warning'], 'to_collect' => ['Pickups not done', 'text-warning']] as $key => [$heading, $colour])
                                    @if($checkout[$key] !== [])
                                    <h5 class="{{ $colour }} mt-3">{{ $heading }}: {{ count($checkout[$key]) }}</h5>
                                    <div class="table-responsive">
                                        <table class="table table-sm mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Order</th>
                                                    <th>Bags</th>
                                                    <th>Pharmacy</th>
                                                    <th>Patient</th>
                                                    <th>Status</th>
                                                    <th>Why</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($checkout[$key] as $package)
                                                <tr>
                                                    <td>#{{ $package['order_id'] }}</td>
                                                    <td>{{ $package['bags'] }}</td>
                                                    <td>{{ $package['pharmacy'] }}</td>
                                                    <td>{{ $package['patient'] }}</td>
                                                    <td>{{ $package['status'] }}</td>
                                                    <td>{{ $key === 'to_return' ? $package['reason'] : '' }}</td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif
                                    @endforeach
                                    @if($checkout['to_return'] === [] && $checkout['to_deliver'] === [] && $checkout['to_collect'] === [])
                                        <p class="text-success font-weight-bold">Every package is accounted for.</p>
                                    @endif

                                    <h5 class="mt-4">Co-pays to hand in</h5>
                                    <p class="text-muted">Cash and checks are counted apart. If less is handed in than was collected, the check-out goes to a manager; nothing is taken from the driver's pay here.</p>
                                    <form method="POST" action="/hub/checkout/{{ $driver->id }}">
                                        @csrf
                                        <div class="form-row align-items-end">
                                            <div class="form-group col-md-3">
                                                <label for="cash-received">Cash received (collected: ${{ number_format($checkout['cash_expected'], 2) }})</label>
                                                <input type="number" name="cash_received" id="cash-received" value="{{ old('cash_received', number_format($checkout['cash_expected'], 2, '.', '')) }}" min="0" step="0.01" required class="form-control">
                                            </div>
                                            <div class="form-group col-md-3">
                                                <label for="check-received">Checks received (collected: ${{ number_format($checkout['check_expected'], 2) }})</label>
                                                <input type="number" name="check_received" id="check-received" value="{{ old('check_received', number_format($checkout['check_expected'], 2, '.', '')) }}" min="0" step="0.01" required class="form-control">
                                            </div>
                                            <div class="form-group col-md-4">
                                                <label for="checkout-note">Note</label>
                                                <input type="text" name="note" id="checkout-note" value="{{ old('note') }}" maxlength="500" class="form-control">
                                            </div>
                                            <div class="form-group col-md-2">
                                                <button type="submit" class="btn btn-success btn-block waves-effect">Check out</button>
                                            </div>
                                        </div>
                                    </form>

                                    @if($history->isNotEmpty())
                                    <h5 class="mt-4">Earlier check-outs</h5>
                                    <div class="table-responsive">
                                        <table class="table table-sm mb-0">
                                            <thead>
                                                <tr>
                                                    <th>When</th>
                                                    <th>Cash</th>
                                                    <th>Checks</th>
                                                    <th>Packages missing</th>
                                                    <th>Result</th>
                                                    <th>Note</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($history as $settlement)
                                                <tr>
                                                    <td>{{ \Illuminate\Support\Carbon::parse($settlement->created_at)->format('m/d/Y g:i A') }}</td>
                                                    <td>${{ number_format((float) $settlement->cash_received, 2) }} of ${{ number_format((float) $settlement->cash_expected, 2) }}</td>
                                                    <td>${{ number_format((float) $settlement->check_received, 2) }} of ${{ number_format((float) $settlement->check_expected, 2) }}</td>
                                                    <td>{{ $settlement->packages_missing }}</td>
                                                    <td>{{ $settlement->status === 'settled' ? 'Settled' : 'For review' }}</td>
                                                    <td>{{ $settlement->note }}</td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif
                                    <p class="mt-3 mb-0"><a href="/hub">Back to the hub</a></p>
                                </div>
                            </div>
                        </div>
                    </div>
@endsection
