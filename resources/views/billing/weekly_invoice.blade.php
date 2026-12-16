@extends('layouts.master')

@section('title') Invoice #{{ $invoice->id }} @endsection

@section('headerCss')
    <link rel="stylesheet" href="{{ URL::asset('/css/bootstrap-lib.min.css?v=quikmedix-1')}}">
    <style>
        @media print {
            .no-print, .vertical-menu, #page-topbar, .footer, .navbar-custom { display: none !important; }
            .main-content { margin: 0 !important; }
            .card { border: 0 !important; box-shadow: none !important; }
        }
    </style>
@endsection

@section('content')
@php
    $money = fn ($dollars): string => ((float) $dollars < 0 ? '-' : '').'$'.number_format(abs((float) $dollars), 2);
    $status = \App\Billing\WeeklyBilling::STATUS[$invoice->status] ?? $invoice->status;
@endphp
<div class="row mb-3">
    <div class="col-12">
        <div class="card-title-5">
            <div class="row">
                <div class="col-8">
                    <h5 class="mt-2"><i class="mdi mdi-medical-bag"></i> {{ $pharmacy->name }} - <i class="mdi mdi-google-maps"></i> {{ $pharmacy->address }}</h5>
                </div>
                <div class="col-4 text-right no-print">
                    <a href="/billing/{{ $pharmacy->id }}"><button type="button" class="btn btn-dark waves-effect waves-light">Billing</button></a>
                    <button type="button" class="btn btn-outline-dark waves-effect waves-light" onclick="window.print();" id="download-invoice">Download / Print</button>
                    <a href="/feedback"><button type="button" class="btn btn-outline-dark waves-effect waves-light">Report an Issue</button></a>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body text-black" id="weekly-invoice">
                <div class="row">
                    <div class="col-md-6">
                        <h4 class="mb-1">Invoice #{{ $invoice->id }}</h4>
                        <p class="mb-1">Deliveries from {{ date('l, F j', strtotime($invoice->week_from)) }} to {{ date('l, F j, Y', strtotime($invoice->week_to)) }}</p>
                        <p class="mb-0 text-muted small">Made {{ $invoice->created_at ? date('M j, Y g:i A', strtotime($invoice->created_at)) : '' }} (New York time). An invoice is not changed after it is made; a later correction is recorded apart.</p>
                    </div>
                    <div class="col-md-6 text-md-end text-md-right">
                        <h4 class="mb-1" id="invoice-total">{{ $money($invoice->total) }}</h4>
                        <p class="mb-1" id="invoice-status">
                            @if($invoice->status === 'paid')
                            <i class="mdi mdi-checkbox-blank-circle text-success"></i> Paid {{ date('M j, Y', strtotime($invoice->paid_at)) }}
                            @elseif($invoice->status === 'processing')
                            <i class="mdi mdi-checkbox-blank-circle text-info"></i> {{ $status }}
                            @else
                            <i class="mdi mdi-checkbox-blank-circle text-warning"></i> {{ $status }}: due {{ $due_at->format('l, F j, g:i A') }}
                            @endif
                        </p>
                        @if($invoice->status === 'open')
                        <form method="POST" action="/billing/{{ $pharmacy->id }}/weekly/{{ $invoice->id }}/pay" class="no-print" onsubmit="if(!confirm('Pay invoice #{{ $invoice->id }} ({{ $money($invoice->total) }}) now? The prepaid balance is used first and the card is charged the rest.')){return false;} this.querySelector('button').disabled = true;">
                            @csrf
                            <button type="submit" class="btn btn-success" style="color:#fff;">Pay Now</button>
                        </form>
                        @endif
                        @if(!empty($can_record) && $invoice->status === 'open')
                        <form method="POST" action="/billing/{{ $pharmacy->id }}/weekly/{{ $invoice->id }}/record-payment" class="no-print mt-3" id="record-payment" onsubmit="return confirm('Write down invoice #{{ $invoice->id }} ({{ $money($invoice->total) }}) as paid? Nothing is charged.');">
                            @csrf
                            <div class="small text-muted mb-1">Super Admin: paid by check, bank transfer or cash?</div>
                            <select name="method" class="form-control form-control-sm mb-1" required>
                                <option value="">How it was paid</option>
                                @foreach(\App\Billing\RecordPayment::METHODS as $method => $name)
                                <option value="{{ $method }}">{{ $name }}</option>
                                @endforeach
                            </select>
                            <input type="text" name="reference" class="form-control form-control-sm mb-1" maxlength="191" placeholder="Check number, transfer reference or note" required>
                            <button type="submit" class="btn btn-outline-dark btn-sm">Record the payment</button>
                        </form>
                        @endif
                    </div>
                </div>

                <h5 class="mt-4 mb-2">Deliveries</h5>
                <div class="table-responsive">
                    <table class="table table-sm align-middle" id="invoice-lines">
                        <thead>
                            <tr><th>Date</th><th>Order</th><th>Service</th><th>What is billed</th><th class="text-end text-right">Charge</th></tr>
                        </thead>
                        <tbody>
                            @foreach($lines as $line)
                            <tr>
                                <td>{{ date('D, M j, g:i A', strtotime($line->happened_at)) }}</td>
                                <td><a href="/orders/{{ $pharmacy->id }}/show/{{ $line->order_id }}" target="_blank" rel="noopener noreferrer" title="Delivery history and proof">#{{ $line->order_id }}</a></td>
                                <td>{{ $line->service }}</td>
                                <td>
                                    @if($line->kind === 'attempt')
                                    {{ \App\Support\OrderAttempts::ordinal((int) $line->number) }} attempt: {{ strtolower(\App\Support\OrderAttempts::OUTCOMES[$line->outcome] ?? (string) $line->outcome) }}
                                    @else
                                    Delivery
                                    @endif
                                </td>
                                <td class="text-end text-right">{{ $money($line->amount) }}</td>
                            </tr>
                            @endforeach
                            <tr>
                                <th colspan="4" class="text-end text-right">Delivery charges</th>
                                <th class="text-end text-right" id="invoice-charges">{{ $money($invoice->charges) }}</th>
                            </tr>
                            @foreach($credits as $credit)
                            <tr>
                                <td>{{ date('D, M j, g:i A', strtotime($credit->happened_at)) }}</td>
                                <td><a href="/orders/{{ $pharmacy->id }}/show/{{ $credit->order_id }}" target="_blank" rel="noopener noreferrer">#{{ $credit->order_id }}</a></td>
                                <td></td>
                                <td>Co-pay collected for the pharmacy</td>
                                <td class="text-end text-right">{{ $money($credit->amount) }}</td>
                            </tr>
                            @endforeach
                            @if((float) $invoice->copay_credit > 0)
                            <tr>
                                <th colspan="4" class="text-end text-right">Co-pay credit</th>
                                <th class="text-end text-right" id="invoice-copay-credit">{{ $money(-1 * (float) $invoice->copay_credit) }}</th>
                            </tr>
                            @endif
                            <tr>
                                <th colspan="4" class="text-end text-right">Invoice total</th>
                                <th class="text-end text-right">{{ $money($invoice->total) }}</th>
                            </tr>
                            @php
                                $recorded = null;
                                foreach ($payments as $payment) {
                                    if ($payment->kind === 'offline' && $payment->status === 'completed') {
                                        $recorded = $payment;
                                    }
                                }
                            @endphp
                            @if($invoice->status === 'paid' && $recorded !== null)
                            <tr>
                                <td colspan="4" class="text-end text-right" id="invoice-recorded">Paid by {{ strtolower(\App\Billing\RecordPayment::METHODS[$recorded->method] ?? 'other means') }} ({{ $recorded->reference }})</td>
                                <td class="text-end text-right">{{ $money($invoice->total) }}</td>
                            </tr>
                            <tr>
                                <th colspan="4" class="text-end text-right">Amount due</th>
                                <th class="text-end text-right">$0.00</th>
                            </tr>
                            @elseif($invoice->status === 'paid')
                            <tr>
                                <td colspan="4" class="text-end text-right">Paid from the prepaid balance</td>
                                <td class="text-end text-right" id="invoice-balance-applied">{{ $money($invoice->balance_applied) }}</td>
                            </tr>
                            <tr>
                                <td colspan="4" class="text-end text-right">Charged to the card</td>
                                <td class="text-end text-right" id="invoice-charged">{{ $money($invoice->charged) }}</td>
                            </tr>
                            <tr>
                                <th colspan="4" class="text-end text-right">Amount due</th>
                                <th class="text-end text-right">$0.00</th>
                            </tr>
                            @else
                            <tr>
                                <th colspan="4" class="text-end text-right">Amount due</th>
                                <th class="text-end text-right" id="invoice-due">{{ $money($invoice->total) }}</th>
                            </tr>
                            @endif
                        </tbody>
                    </table>
                </div>

                @if(count($payments) > 0)
                <h5 class="mt-4 mb-2">Payments</h5>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="invoice-payments">
                        <thead>
                            <tr><th>Date</th><th>How</th><th class="text-end text-right">Card</th><th class="text-end text-right">Balance</th><th>Result</th><th>Reference</th></tr>
                        </thead>
                        <tbody>
                            @foreach($payments as $payment)
                            <tr>
                                <td>{{ date('M j, Y g:i A', strtotime($payment->created_at)) }}</td>
                                <td>{{ \App\Billing\RecordPayment::how($payment) }}@if($payment->kind === 'offline'): {{ $money($payment->amount) }}@endif</td>
                                <td class="text-end text-right">@if($payment->kind === 'offline')&mdash;@else{{ $money($payment->amount) }}@endif</td>
                                <td class="text-end text-right">@if($payment->kind === 'offline')&mdash;@else{{ $money($payment->balance_applied) }}@endif</td>
                                <td>
                                    @if($payment->status === 'completed')
                                    <span class="text-success">Paid</span>
                                    @elseif($payment->status === 'failed')
                                    <span class="text-danger">Failed</span>@if(!empty($payment->error)) <span class="small text-muted">{{ \Illuminate\Support\Str::limit((string) $payment->error, 160) }}</span>@endif
                                    @else
                                    <span class="text-info">Processing</span>
                                    @endif
                                </td>
                                <td class="small text-muted">{{ $payment->kind === 'offline' ? $payment->reference : $payment->square_payment_id }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
