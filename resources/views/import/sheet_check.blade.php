@extends('layouts.master')

@section('title') Import Orders @endsection

@section('content')
@php
    $ready = count($checked['orders']);
    $problemRows = collect($checked['problems'])->sum(fn ($problem) => count($problem['rows']));
    $rowsOf = fn (array $rows) => (count($rows) === 1 ? 'Row ' : 'Rows ').implode(', ', $rows);
@endphp
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title">{{ $file }}</h4>
                <p class="mb-3" id="sheet-summary">
                    {{ $checked['rows'] }} {{ $checked['rows'] === 1 ? 'row was' : 'rows were' }} read.
                    <b>{{ $ready }} {{ $ready === 1 ? 'order is' : 'orders are' }} ready to create.</b>
                    @if($problemRows > 0)
                        <span class="text-danger">{{ $problemRows }} {{ $problemRows === 1 ? 'row has a problem and is' : 'rows have a problem and are' }} left out.</span>
                    @endif
                    Nothing has been created yet.
                </p>
                @if($checked['unused'] !== [])
                    <p class="text-muted">Columns that are not used: {{ implode(', ', $checked['unused']) }}.</p>
                @endif
                @if($batch !== null)
                    <form method="post" action="{{ route('orders.import.create', [$pharmacy_id, $batch]) }}" id="sheet-create">
                        @csrf
                        @if($newCustomers > 0)
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" name="text_logins" value="1" id="text_logins">
                                <label class="form-check-label" for="text_logins">Text the {{ $newCustomers }} new {{ $newCustomers === 1 ? 'customer' : 'customers' }} a login for the QuikMedix app, as adding a customer by hand does</label>
                            </div>
                        @endif
                        <p class="text-muted mb-3">Each customer is told about their order, in the app or by text message, as with an order added by hand.</p>
                        <button type="submit" class="btn btn-primary" id="sheet-create-button">Create {{ $ready }} {{ $ready === 1 ? 'order' : 'orders' }}</button>
                        <a href="{{ route('orders.import', $pharmacy_id) }}" class="btn btn-outline-secondary ms-2">Upload another file</a>
                    </form>
                @else
                    <a href="{{ route('orders.import', $pharmacy_id) }}" class="btn btn-primary">Upload a corrected file</a>
                @endif
            </div>
        </div>

        @if($checked['problems'] !== [])
        <div class="card">
            <div class="card-body">
                <h5 class="card-title text-danger">Left out</h5>
                <p class="text-muted">Correct these rows in the file and upload it again; the orders already made are not made twice.</p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" id="sheet-problems">
                        <thead><tr><th style="width:110px">Row</th><th style="width:220px">Customer</th><th>What is wrong</th></tr></thead>
                        <tbody>
                        @foreach($checked['problems'] as $problem)
                            <tr><td>{{ $rowsOf($problem['rows']) }}</td><td>{{ $problem['who'] }}</td><td>{{ $problem['message'] }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        @endif

        @if($ready > 0)
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Ready to create</h5>
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0" id="sheet-ready">
                        <thead><tr><th>Row</th><th>Customer</th><th>Delivery address</th><th>RX</th><th>Copay</th><th>Bags</th><th>Delivery</th><th>Notes</th></tr></thead>
                        <tbody>
                        @foreach($checked['orders'] as $order)
                            <tr>
                                <td class="text-nowrap">{{ $rowsOf($order['rows']) }}</td>
                                <td>{{ $order['first_name'] }} {{ $order['last_name'] }}<br><span class="text-muted text-nowrap">{{ $order['phone'] }}</span></td>
                                <td>{{ $order['found_address'] }}@if($order['apartment'] !== ''), Apt {{ $order['apartment'] }}@endif</td>
                                <td>{{ collect($order['rxs'])->map(fn ($rx) => rtrim($rx['rx_id'], '-'))->implode(', ') }}</td>
                                <td class="text-nowrap">@if($order['copay'] > 0)${{ number_format($order['copay'], 2) }}@if($order['copay_paid']) <span class="text-muted">paid</span>@endif @else — @endif</td>
                                <td>{{ $order['bags'] }}</td>
                                <td>{{ $times[$order['delivery_time']] ?? '' }}@if($order['delivery_date']), {{ $order['delivery_date'] }}@endif<br><span class="text-muted">{{ $methods[$order['delivery_method']] ?? '' }}</span></td>
                                <td>
                                    @if($order['fridge'])<span class="badge bg-info">Refrigerated</span>@endif
                                    @if($order['id_check'])<span class="badge bg-warning text-dark">ID check</span>@endif
                                    @foreach($order['remarks'] as $remark)<div class="{{ $remark === 'New customer.' ? 'text-muted' : 'text-warning-emphasis' }}">{{ $remark }}</div>@endforeach
                                    @if($order['notes'] !== '')<div>{{ $order['notes'] }}</div>@endif
                                </td>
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
@if($batch !== null)
<script>
    document.getElementById('sheet-create').addEventListener('submit', function () {
        var button = document.getElementById('sheet-create-button');
        button.disabled = true;
        button.textContent = 'Creating the orders…';
    });
</script>
@endif
@endsection
