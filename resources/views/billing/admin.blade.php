@extends('layouts.master')

@section('title') Billing @endsection

@section('headerCss')
    <link rel="stylesheet" href="{{ URL::asset('/css/bootstrap-lib.min.css?v=quikmedix-1')}}">
@endsection

@section('content')
@php
    $money = fn ($dollars): string => ((float) $dollars < 0 ? '-' : '').'$'.number_format(abs((float) $dollars), 2);
    $settings = $overview['settings'];
    $schedule = $overview['schedule'];
    $preview = $overview['preview'];
    $said = ['unpaid' => 'Told that it is unpaid', 'reminder' => 'Reminded', 'restricted' => 'Restricted', 'restored' => 'Restored', 'override' => 'Restriction lifted', 'override_ended' => 'Override ended',
        'recorded_payment' => 'Payment written down', 'email_invoice' => 'Invoice e-mailed', 'email_receipt' => 'Receipt e-mailed'];
@endphp
<div class="row mb-3">
    <div class="col-12">
        <div class="card-title-5">
            <h5 class="mt-2"><i class="mdi mdi-cash-multiple"></i> Billing: weekly invoices of every pharmacy</h5>
        </div>
    </div>
</div>
<div class="row" id="billing-admin">
    @if(!empty($error))
    <div class="col-12"><div class="alert alert-danger" role="alert" id="billing-admin-error">{{ $error }}</div></div>
    @endif
    @if(!empty($notice))
    <div class="col-12"><div class="alert alert-success" role="status" id="billing-admin-notice">{{ $notice }}</div></div>
    @endif

    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <div class="row text-center text-black">
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">Outstanding</div>
                        <h4 class="mb-0" id="admin-outstanding">{{ $money($overview['outstanding']) }}</h4>
                        <div class="small text-muted">{{ count($overview['owing']) }} {{ count($overview['owing']) === 1 ? 'pharmacy owes' : 'pharmacies owe' }}</div>
                    </div>
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">Restricted now</div>
                        <h4 class="mb-0" id="admin-restricted">{{ $overview['restricted'] }}</h4>
                        <div class="small text-muted">{{ $settings['restrictions'] ? 'restrictions are on' : 'restrictions are off' }}</div>
                    </div>
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">On AutoPay</div>
                        <h4 class="mb-0" id="admin-autopay">{{ $overview['autopay_count'] }}</h4>
                        <div class="small text-muted">{{ $settings['autopay'] ? 'charged by themselves' : 'not charged by themselves yet' }}</div>
                    </div>
                    <div class="col-md-3 col-6 mb-2">
                        <div class="text-muted small text-uppercase">Week of {{ $overview['week']['from']->format('M j') }}</div>
                        <h4 class="mb-0" id="admin-week">{{ $schedule['invoice_at']->format('D g:i A') }}</h4>
                        <div class="small text-muted">invoiced; due {{ $schedule['charge_at']->format('D g:i A') }}; restricted {{ $schedule['restrict_at']->format('D g:i A') }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-2">Settings</h5>
                <form method="POST" action="/billing-admin/settings" id="billing-settings">
                    @csrf
                    <p class="small text-muted mb-2">What is not ticked does not run by itself. Invoices can always be made and paid by hand.</p>
                    @foreach(\App\Billing\Settings::SWITCHES as $switch => $name)
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="checkbox" name="{{ $switch }}" value="1" id="switch-{{ $switch }}" @if($settings[$switch]) checked @endif>
                        <label class="form-check-label" for="switch-{{ $switch }}">{{ $name }}</label>
                    </div>
                    @endforeach
                    <div class="row mt-3">
                        <div class="col-md-4 mb-2">
                            <label class="small mb-0" for="invoice_time">Invoices made (Monday)</label>
                            <input type="time" class="form-control form-control-sm" name="invoice_time" id="invoice_time" value="{{ $settings['invoice_time'] }}" required>
                        </div>
                        <div class="col-md-4 mb-2">
                            <label class="small mb-0" for="charge_time">Due and AutoPay (Tuesday)</label>
                            <input type="time" class="form-control form-control-sm" name="charge_time" id="charge_time" value="{{ $settings['charge_time'] }}" required>
                        </div>
                        <div class="col-md-4 mb-2">
                            <label class="small mb-0" for="grace_days">Days of grace after that</label>
                            <input type="number" min="0" max="5" class="form-control form-control-sm" name="grace_days" id="grace_days" value="{{ $settings['grace_days'] }}" required>
                        </div>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="holidays" value="1" id="switch-holidays" @if($settings['holidays']) checked @endif>
                        <label class="form-check-label" for="switch-holidays">Move each step to the next business day when the banks are closed</label>
                    </div>
                    <p class="small text-muted mb-2">Times are New York time. With one day of grace, an invoice due on Tuesday restricts its pharmacy from Thursday at the same time. A change applies to unpaid invoices too.</p>
                    <button type="submit" class="btn btn-primary btn-sm">Save the settings</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-2">Billing preview and invoices by hand</h5>
                <form method="GET" action="/billing-admin" id="billing-preview-form" class="mb-2">
                    <label class="small mb-0" for="preview-week">Any day of the week to look at</label>
                    <div class="d-flex">
                        <input type="date" class="form-control form-control-sm" style="max-width: 200px;" name="week" id="preview-week" value="{{ $preview['day'] ?? $overview['week']['from']->format('Y-m-d') }}" required>
                        <button type="submit" class="btn btn-primary btn-sm ml-2 ms-2">Run Billing Preview</button>
                    </div>
                </form>
                <p class="small text-muted mb-0">The preview writes, charges and sends nothing. It shows what the week's invoices would be.</p>
            </div>
        </div>
    </div>

    @if($preview !== null)
    <div class="col-12">
        <div class="card">
            <div class="card-body text-black" id="billing-preview">
                @if($preview['error'] !== null)
                <p class="mb-0 text-danger">{{ $preview['error'] }}</p>
                @else
                <h5 class="card-title mb-2">Preview: {{ $preview['week']['from']->format('l, F j') }} to {{ $preview['week']['to']->format('l, F j, Y') }}</h5>
                <p class="mb-2 small">Invoices: {{ $preview['schedule']['invoice_at']->format('l, F j, g:i A') }}. Due and AutoPay: {{ $preview['schedule']['charge_at']->format('l, F j, g:i A') }}. Restricted if unpaid: {{ $preview['schedule']['restrict_at']->format('l, F j, g:i A') }}.
                    @if(! $preview['ended']) <strong>This week is not over yet: more deliveries may still be added to it.</strong>@endif</p>
                @if(count($preview['drafts']) === 0)
                <p class="mb-0 text-muted" id="preview-none">Nothing to bill in this week.</p>
                @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-2" id="preview-table">
                        <thead><tr><th>Pharmacy</th><th class="text-end text-right">Lines</th><th class="text-end text-right">Charges</th><th class="text-end text-right">Co-pay credit</th><th class="text-end text-right">Invoice</th><th class="text-end text-right">Prepaid balance</th><th class="text-end text-right">To pay</th><th>Notes</th></tr></thead>
                        <tbody>
                            @foreach($preview['drafts'] as $draft)
                            <tr>
                                <td><a href="/billing/{{ $draft['pharmacy']['id'] }}">{{ $draft['pharmacy']['name'] }}</a></td>
                                <td class="text-end text-right">{{ count($draft['lines']) - count($draft['unpriced']) }}</td>
                                <td class="text-end text-right">{{ $money($draft['charges']) }}</td>
                                <td class="text-end text-right">{{ $money(-1 * $draft['copay_credit']) }}</td>
                                <td class="text-end text-right">{{ $money($draft['total']) }}</td>
                                <td class="text-end text-right">{{ $money(-1 * $draft['balance_applied']) }}</td>
                                <td class="text-end text-right"><strong>{{ $money($draft['due']) }}</strong></td>
                                <td class="small text-muted">@if(count($draft['unpriced']) > 0){{ count($draft['unpriced']) }} without a price yet. @endif @if(count($draft['already_billed']) > 0){{ count($draft['already_billed']) }} already on an invoice. @endif</td>
                            </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><th colspan="4">{{ count($preview['drafts']) }} {{ count($preview['drafts']) === 1 ? 'pharmacy' : 'pharmacies' }}</th><th class="text-end text-right">{{ $money($preview['total']) }}</th><th></th><th class="text-end text-right">{{ $money($preview['due']) }}</th><th></th></tr></tfoot>
                    </table>
                </div>
                @endif
                @if($preview['ended'])
                <form method="POST" action="/billing-admin/issue" id="billing-issue" class="mt-2">
                    @csrf
                    <input type="hidden" name="week" value="{{ $preview['day'] }}">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="confirm" value="1" id="issue-confirm" required>
                        <label class="form-check-label" for="issue-confirm">Make the invoices of this week now. A pharmacy that has one for it already gets no second one; what has no price is priced first when it can be; nothing is charged.</label>
                    </div>
                    <button type="submit" class="btn btn-dark btn-sm">Generate the invoices</button>
                </form>
                @endif
                @endif
            </div>
        </div>
    </div>
    @endif

    <div class="col-12">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-3">Pharmacies that owe</h5>
                @if(count($overview['owing']) === 0)
                <p class="mb-0 text-muted" id="owing-none">No pharmacy has an unpaid invoice.</p>
                @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="owing-table">
                        <thead><tr><th>Pharmacy</th><th class="text-end text-right">Unpaid invoices</th><th class="text-end text-right">Outstanding</th><th>Last moment to pay</th><th>Where it stands</th><th>AutoPay</th><th></th></tr></thead>
                        <tbody>
                            @foreach($overview['owing'] as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                <td class="text-end text-right">{{ $row['invoices'] }}</td>
                                <td class="text-end text-right">{{ $money($row['outstanding']) }}</td>
                                <td>{{ $row['restrict_at']->format('D, M j, g:i A') }}</td>
                                <td>
                                    @if($row['restricted'])
                                    <span class="text-danger">Restricted</span>
                                    @elseif($row['override'] !== null)
                                    <span class="text-warning">Restriction lifted until {{ date('M j, g:i A', strtotime((string) $row['override']->expires_at)) }}</span>
                                    @elseif($row['overdue'])
                                    <span class="text-warning">Past its last day{{ $settings['restrictions'] ? '' : ' (restrictions are off)' }}</span>
                                    @else
                                    {{ \App\Billing\Restrictions::timeLeft($row['restrict_at'], $overview['now']) }} left
                                    @endif
                                </td>
                                <td>{{ $row['autopay'] ? 'On' : 'Off' }}</td>
                                <td class="text-end text-right"><a href="/billing/{{ $row['id'] }}" class="btn btn-secondary btn-sm">Billing page</a></td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-3">Latest invoices</h5>
                @if(count($overview['invoices']) === 0)
                <p class="mb-0 text-muted">No weekly invoice has been made yet.</p>
                @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="admin-invoices">
                        <thead><tr><th>Invoice</th><th>Pharmacy</th><th>Week</th><th class="text-end text-right">Total</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            @foreach($overview['invoices'] as $invoice)
                            <tr>
                                <td>#{{ $invoice->id }}</td>
                                <td>{{ $invoice->pharmacy_name }}</td>
                                <td>{{ date('M j', strtotime($invoice->week_from)) }} – {{ date('M j, Y', strtotime($invoice->week_to)) }}</td>
                                <td class="text-end text-right">{{ $money($invoice->total) }}</td>
                                <td>{{ \App\Billing\WeeklyBilling::STATUS[$invoice->status] ?? $invoice->status }}@if($invoice->status === 'paid' && $invoice->paid_at) {{ date('M j', strtotime($invoice->paid_at)) }}@endif</td>
                                <td class="text-end text-right"><a href="/billing/{{ $invoice->pharmacy_id }}/weekly/{{ $invoice->id }}" class="btn btn-secondary btn-sm">View</a></td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-3">Latest payments</h5>
                @if(count($overview['payments']) === 0)
                <p class="mb-0 text-muted">No payment of a weekly invoice yet.</p>
                @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="admin-payments">
                        <thead><tr><th>Date</th><th>Pharmacy</th><th>Invoice</th><th>How</th><th class="text-end text-right">Amount</th><th>Result</th></tr></thead>
                        <tbody>
                            @foreach($overview['payments'] as $payment)
                            <tr>
                                <td>{{ date('M j, g:i A', strtotime($payment->created_at)) }}</td>
                                <td>{{ $payment->pharmacy_name }}</td>
                                <td><a href="/billing/{{ $payment->pharmacy_id }}/weekly/{{ $payment->billing_invoice_id }}">#{{ $payment->billing_invoice_id }}</a></td>
                                <td>{{ \App\Billing\RecordPayment::how($payment) }}</td>
                                <td class="text-end text-right">{{ $money((float) $payment->amount + (float) $payment->balance_applied) }}</td>
                                <td>
                                    @if($payment->status === 'completed')
                                    <span class="text-success">Paid</span>
                                    @elseif($payment->status === 'failed')
                                    <span class="text-danger" title="{{ $payment->error }}">Failed</span>
                                    @else
                                    <span class="text-info">Processing</span>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card">
            <div class="card-body text-black">
                <h5 class="card-title mb-3">What billing did</h5>
                @if(count($overview['events']) === 0)
                <p class="mb-0 text-muted">Nothing yet.</p>
                @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="admin-events">
                        <tbody>
                            @foreach($overview['events'] as $event)
                            <tr>
                                <td class="small">{{ date('M j, g:i A', strtotime($event->created_at)) }}</td>
                                <td>{{ $event->pharmacy_name }}@if($event->billing_invoice_id) <span class="text-muted">#{{ $event->billing_invoice_id }}</span>@endif</td>
                                <td>{{ $said[$event->kind] ?? $event->kind }}@if(!empty($event->note))<div class="small text-muted">{{ $event->note }}</div>@endif</td>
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
