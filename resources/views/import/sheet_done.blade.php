@extends('layouts.master')

@section('title') Import Orders @endsection

@section('content')
@php
    $made = count($created);
    $rowsOf = fn (array $rows) => (count($rows) === 1 ? 'Row ' : 'Rows ').implode(', ', $rows);
@endphp
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <div class="alert {{ $made > 0 ? 'alert-success' : 'alert-danger' }}" role="alert" id="sheet-result">
                    {{ $made }} {{ $made === 1 ? 'order was' : 'orders were' }} created.
                    @if($leftOut !== []) {{ count($leftOut) }} {{ count($leftOut) === 1 ? 'entry was' : 'entries were' }} left out; they are listed below. @endif
                </div>
                <a href="/orders/{{ $pharmacy_id }}" class="btn btn-primary">Go to Orders</a>
                <a href="{{ route('orders.import', $pharmacy_id) }}" class="btn btn-outline-secondary ms-2">Import another file</a>
            </div>
        </div>

        @if($leftOut !== [])
        <div class="card">
            <div class="card-body">
                <h5 class="card-title text-danger">Left out</h5>
                <p class="text-muted">Correct these rows in the file and upload it again; the orders already made are not made twice.</p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" id="sheet-left-out">
                        <thead><tr><th style="width:110px">Row</th><th style="width:220px">Customer</th><th>Why</th></tr></thead>
                        <tbody>
                        @foreach($leftOut as $problem)
                            <tr><td>{{ $rowsOf($problem['rows']) }}</td><td>{{ $problem['who'] }}</td><td>{{ $problem['message'] }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        @endif

        @if($made > 0)
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Created</h5>
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0" id="sheet-created">
                        <thead><tr><th style="width:120px">Order</th><th>Customer</th><th>From</th></tr></thead>
                        <tbody>
                        @foreach($created as $order)
                            <tr>
                                <td><a href="{{ route('orders.show', [$pharmacy_id, $order['order_id']]) }}">#{{ $order['order_id'] }}</a></td>
                                <td>{{ $order['who'] }} @if($order['new_customer'])<span class="badge bg-secondary">New customer</span>@endif</td>
                                <td>{{ $rowsOf($order['rows']) }}</td>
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
