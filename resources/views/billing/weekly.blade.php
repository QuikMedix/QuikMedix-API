{{--
  The weekly invoices of a pharmacy on its billing page: what is owed and when, AutoPay, each
  invoice with Pay Now, and the payments made. Needs $weekly (WeeklyBilling::page), $pharmacy,
  $pharmacy_id and $notice.
--}}
@php
    $money = fn ($dollars): string => '$'.number_format((float) $dollars, 2);
@endphp
@if(!empty($notice))
<div class="col-12">
    <div class="alert alert-success" role="status" id="billing-notice">{{ $notice }}</div>
</div>
@endif
@php
    $restriction = $weekly['restriction'];
    $owed = $restriction['invoice'];
@endphp
@if($restriction['running'] && $owed !== null)
<div class="col-12">
    @if($restriction['restricted'])
    <div class="alert alert-danger" role="alert" id="billing-restricted"><strong>Account restricted.</strong> Invoice #{{ $owed->id }} ({{ $money($owed->total) }}) was not paid by {{ $restriction['restrict_at']->format('l, F j, g:i A') }} New York time. New orders, bulk uploads and pickup requests are paused until it is paid. Pay it below and the account is restored at once.</div>
    @elseif($restriction['overdue'])
    <div class="alert alert-warning" role="alert" id="billing-override-note">Invoice #{{ $owed->id }} ({{ $money($owed->total) }}) is past its last day to pay. QuikMedix has lifted the restriction until {{ date('l, F j, g:i A', strtotime((string) $restriction['override']->expires_at)) }} New York time: pay it before then to keep placing orders.</div>
    @else
    <div class="alert alert-warning" role="alert" id="billing-countdown">Pay invoice #{{ $owed->id }} ({{ $money($owed->total) }}) by {{ $restriction['restrict_at']->format('l, F j, g:i A') }} New York time to keep placing orders: <strong id="billing-countdown-left">{{ \App\Billing\Restrictions::timeLeft($restriction['restrict_at'], $weekly['now']) }}</strong> left. After that, new orders, bulk uploads and pickup requests are paused until it is paid.</div>
    @endif
</div>
@endif
@if($restriction['running'] && !empty($can_override))
<div class="col-12">
    <div class="card">
        <div class="card-body text-black" id="billing-override-panel">
            <h5 class="card-title mb-2">Restriction override (Super Admin)</h5>
            @if($restriction['override'] !== null)
            <p class="mb-2">The restriction for unpaid invoices is lifted until <strong>{{ date('l, F j, Y, g:i A', strtotime((string) $restriction['override']->expires_at)) }}</strong> New York time. Reason: {{ $restriction['override']->reason }}</p>
            <form method="POST" action="/billing/{{ $pharmacy_id }}/override/end" id="override-end">
                @csrf
                <button type="submit" class="btn btn-outline-dark btn-sm">End the override now</button>
            </form>
            @else
            <p class="mb-2 text-muted">This pharmacy is {{ $restriction['restricted'] ? 'restricted now' : 'not restricted now' }}. An override lets it place orders until the time you choose, whatever is unpaid; it ends by itself then.</p>
            <form method="POST" action="/billing/{{ $pharmacy_id }}/override" id="override-start">
                @csrf
                <div class="row">
                    <div class="col-md-6 mb-2"><input type="text" name="reason" class="form-control" maxlength="500" placeholder="Reason (kept with the override)" required></div>
                    <div class="col-md-3 mb-2"><input type="datetime-local" name="until" class="form-control" required></div>
                    <div class="col-md-3 mb-2"><button type="submit" class="btn btn-primary btn-sm">Lift the restriction until then</button></div>
                </div>
                <div class="small text-muted">The end is in New York time.</div>
            </form>
            @endif
        </div>
    </div>
</div>
@endif
<div class="col-12" id="weekly-billing">
    <div class="card">
        <div class="card-body">
            <div class="row text-center text-black">
                <div class="col-md-3 col-6 mb-2">
                    <div class="text-muted small text-uppercase">Outstanding</div>
                    <h4 class="mb-0" id="weekly-outstanding">{{ $money($weekly['outstanding']) }}</h4>
                    @if($weekly['due_at'] !== null)
                    <div class="small">to pay by {{ $weekly['due_at']->format('D, M j, g:i A') }}</div>
                    @else
                    <div class="small text-muted">nothing to pay</div>
                    @endif
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="text-muted small text-uppercase">Not invoiced yet</div>
                    <h4 class="mb-0" id="weekly-unbilled">{{ $money($weekly['unbilled']) }}</h4>
                    <div class="small text-muted">deliveries since the last invoice</div>
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="text-muted small text-uppercase">Next invoice</div>
                    @if($weekly['automatic'])
                    <h4 class="mb-0" id="weekly-next-invoice">{{ $weekly['next_invoice_at']->format('D, M j') }}</h4>
                    <div class="small text-muted">{{ $weekly['next_invoice_at']->format('g:i A') }} New York time</div>
                    @else
                    <h4 class="mb-0" id="weekly-next-invoice">Not scheduled</h4>
                    <div class="small text-muted">invoices are not made automatically yet</div>
                    @endif
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="text-muted small text-uppercase">AutoPay</div>
                    <h4 class="mb-0" id="weekly-autopay-state">{{ $weekly['autopay'] ? 'On' : 'Off' }}</h4>
                    <div class="small text-muted">{{ $weekly['card'] === null ? 'no card on file' : 'card ending '.$weekly['card'] }}</div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="col-12">
    <div class="card">
        <div class="card-body text-black">
            <h5 class="card-title mb-2">AutoPay</h5>
            @if(! $weekly['autopay_running'])
            <p class="mb-2 text-muted" id="autopay-not-running">Automatic payments have not started yet. Until they do, every invoice is paid with Pay Now.</p>
            @endif
            @if($weekly['autopay'])
            <p class="mb-2">AutoPay is <strong>on</strong>@if($weekly['autopay_since']) since {{ date('M j, Y', strtotime($weekly['autopay_since'])) }}@endif. Each weekly invoice is paid by itself on its due date: the prepaid balance first, then the card ending {{ $weekly['card'] ?? '—' }} for the rest.</p>
            <form method="POST" action="/billing/{{ $pharmacy_id }}/autopay" id="autopay-off">
                @csrf
                <input type="hidden" name="autopay" value="off">
                <button type="submit" class="btn btn-outline-dark btn-sm">Turn AutoPay off</button>
            </form>
            @elseif($weekly['card'] !== null)
            <p class="mb-2">AutoPay is <strong>off</strong>. Weekly invoices are paid with Pay Now by their due date.</p>
            <form method="POST" action="/billing/{{ $pharmacy_id }}/autopay" id="autopay-on">
                @csrf
                <input type="hidden" name="autopay" value="on">
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="authorize" value="1" id="autopay-authorize" required>
                    <label class="form-check-label" for="autopay-authorize">I authorize QuikMedix to charge the card ending {{ $weekly['card'] }} for each weekly invoice on its due date, after any prepaid balance is used. I can turn this off at any time.</label>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Turn AutoPay on</button>
            </form>
            @else
            <p class="mb-0">AutoPay is <strong>off</strong>. To use it, add a card as the payment method above; a bank account cannot be charged automatically.</p>
            @endif
        </div>
    </div>
</div>

<div class="col-12">
    <div class="card">
        <div class="card-body text-black">
            <h5 class="card-title mb-3">Weekly invoices</h5>
            @if(count($weekly['invoices']) === 0)
            <p class="mb-0 text-muted" id="weekly-none">No invoices yet.@if($weekly['automatic']) The first one is made on {{ $weekly['next_invoice_at']->format('l, F j') }}.@endif</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" id="weekly-invoices">
                    <thead>
                        <tr><th>Invoice</th><th>Week</th><th class="text-end text-right">Lines</th><th class="text-end text-right">Total</th><th>Status</th><th>Payment</th><th class="text-end text-right"></th></tr>
                    </thead>
                    <tbody>
                        @foreach($weekly['invoices'] as $invoice)
                        <tr id="weekly-invoice-{{ $invoice->id }}">
                            <td>#{{ $invoice->id }}</td>
                            <td class="text-nowrap">{{ date('M j', strtotime($invoice->week_from)) }} – {{ date('M j, Y', strtotime($invoice->week_to)) }}</td>
                            <td class="text-end text-right">{{ $invoice->line_count }}</td>
                            <td class="text-end text-right">{{ $money($invoice->total) }}</td>
                            <td>
                                @if($invoice->status === 'paid')
                                <i class="mdi mdi-checkbox-blank-circle text-success"></i> Paid
                                @elseif($invoice->status === 'processing')
                                <i class="mdi mdi-checkbox-blank-circle text-info"></i> Payment processing
                                @else
                                <i class="mdi mdi-checkbox-blank-circle text-warning"></i> Waiting for payment
                                @endif
                            </td>
                            <td class="small">
                                @if($invoice->status === 'paid')
                                {{ date('M j, Y', strtotime($invoice->paid_at)) }}:
                                @if((float) $invoice->charged > 0){{ $money($invoice->charged) }} card @endif
                                @if((float) $invoice->balance_applied > 0)@if((float) $invoice->charged > 0)+ @endif{{ $money($invoice->balance_applied) }} balance @endif
                                @if((float) $invoice->charged == 0 && (float) $invoice->balance_applied == 0 && (float) $invoice->total > 0)paid by check, transfer or cash @endif
                                @elseif($invoice->status === 'processing')
                                waiting for the payment service
                                @else
                                due {{ $invoice->due_at->format('D, M j, g:i A') }}
                                @endif
                            </td>
                            <td class="text-end text-right text-nowrap">
                                <a href="/billing/{{ $pharmacy_id }}/weekly/{{ $invoice->id }}" class="btn btn-secondary btn-sm">View</a>
                                @if($invoice->status === 'open')
                                <form method="POST" action="/billing/{{ $pharmacy_id }}/weekly/{{ $invoice->id }}/pay" style="display:inline-block;" onsubmit="if(!confirm('Pay invoice #{{ $invoice->id }} ({{ $money($invoice->total) }}) now? The prepaid balance is used first and the card is charged the rest.')){return false;} this.querySelector('button').disabled = true;">
                                    @csrf
                                    <button type="submit" class="btn btn-success btn-sm" style="color:#fff;">Pay Now</button>
                                </form>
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

@if(count($weekly['payments']) > 0)
<div class="col-12">
    <div class="card">
        <div class="card-body text-black">
            <h5 class="card-title mb-3">Payment history</h5>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" id="weekly-payments">
                    <thead>
                        <tr><th>Date</th><th>Invoice</th><th>How</th><th class="text-end text-right">Card</th><th class="text-end text-right">Balance</th><th>Result</th><th>Reference</th></tr>
                    </thead>
                    <tbody>
                        @foreach($weekly['payments'] as $payment)
                        <tr>
                            <td>{{ date('M j, Y g:i A', strtotime($payment->created_at)) }}</td>
                            <td><a href="/billing/{{ $pharmacy_id }}/weekly/{{ $payment->billing_invoice_id }}">#{{ $payment->billing_invoice_id }}</a></td>
                            <td>{{ \App\Billing\RecordPayment::how($payment) }}@if($payment->kind === 'offline'): {{ $money($payment->amount) }}@endif</td>
                            <td class="text-end text-right">@if($payment->kind === 'offline')&mdash;@else{{ $money($payment->amount) }}@endif</td>
                            <td class="text-end text-right">@if($payment->kind === 'offline')&mdash;@else{{ $money($payment->balance_applied) }}@endif</td>
                            <td>
                                @if($payment->status === 'completed')
                                <span class="text-success">Paid</span>
                                @elseif($payment->status === 'failed')
                                <span class="text-danger" title="{{ $payment->error }}">Failed</span>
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
        </div>
    </div>
</div>
@endif
