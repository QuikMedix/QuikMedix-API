{{-- "I won't be home": what the customer asked for in the app, and the pharmacy's answer where one is needed. --}}
@php
    $day = fn ($date) => $date ? date('m/d/Y', strtotime($date)) : '';
    $states = ['awaiting_approval' => ['Waiting for the pharmacy', 'warning'], 'active' => ['With the driver', 'info'], 'done' => ['Done', 'success'], 'denied' => ['Denied', 'danger'],
        'no_access' => ['Driver could not reach the spot', 'danger'], 'replaced' => ['Replaced', 'secondary'], 'returning' => ['Package returning to the hub', 'warning']];
@endphp
@if(! empty($notHome['waiting']))
    @php $waiting = $notHome['waiting']; @endphp
    <div class="alert alert-warning" role="alert" id="not-home-approval">
        <h5 class="alert-heading mb-2"><i class="mdi mdi-home-export-outline"></i> The customer will not be home</h5>
        <p class="mb-2">They ask for order #{{ $order->id }} to be left at: <b>{{ $waiting->spot }}</b>, with the co-pay of <b>${{ number_format((float) $waiting->copay_amount, 2) }}</b> unpaid. They signed for this delivery in the app on {{ date('m/d/Y g:i A', strtotime($waiting->created_at)) }}.</p>
        @if(! empty($waiting->signature))
            <p class="mb-2"><img src="{{ $waiting->signature }}" alt="The customer's signature" style="max-height: 70px; background: #fff; border: 1px solid #ddd; border-radius: 4px; padding: 2px;"></p>
        @endif
        @if($notHome['mayDecide'])
            <p class="mb-2">The driver gets these instructions only if you approve. If you deny, the customer is asked to pay in the app or to pick another day.</p>
            <form method="POST" action="{{ route('orders.not-home.decide', [$order->pharmacy_id, $order->id, $waiting->id]) }}" class="row g-2 align-items-center">
                @csrf
                <div class="col-md-6"><input type="text" class="form-control" name="note" maxlength="500" placeholder="Note for the record (optional)" aria-label="Note"></div>
                <div class="col-md-6">
                    <button type="submit" name="decision" value="approve" class="btn btn-success" id="not-home-approve">Approve leaving it unpaid</button>
                    <button type="submit" name="decision" value="deny" class="btn btn-outline-danger ms-1" id="not-home-deny">Deny</button>
                </div>
            </form>
        @else
            <p class="mb-0">The pharmacy that placed the order has been asked to approve or deny it.</p>
        @endif
    </div>
@endif
@if(! empty($notHome['requests']) && count($notHome['requests']) > 0)
    <div class="card" id="not-home-requests">
        <div class="card-body py-3">
            <h5 class="qm-section-title"><i class="mdi mdi-home-export-outline"></i> "I won't be home" from the customer</h5>
            <ul class="list-unstyled mb-0">
                @foreach($notHome['requests'] as $request)
                    <li class="mb-1">
                        <span class="badge badge-{{ $states[$request->status][1] ?? 'secondary' }} bg-{{ $states[$request->status][1] ?? 'secondary' }}">{{ $states[$request->status][0] ?? $request->status }}</span>
                        {{ date('m/d/Y g:i A', strtotime($request->created_at)) }}:
                        @if($request->kind === 'leave')
                            leave the package at <b>{{ $request->spot }}</b>@if((float) $request->copay_amount > 0), co-pay ${{ number_format((float) $request->copay_amount, 2) }}
                                {{ ['paid' => 'paid', 'approved' => 'left unpaid with the pharmacy\'s approval', 'approval_pending' => 'unpaid, approval asked', 'denied' => 'unpaid, approval denied'][$request->copay_state] ?? '' }}@endif.
                        @else
                            delivery moved from {{ $day($request->old_date) }} to <b>{{ $day($request->new_date) }}</b>.
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="small text-muted mt-1">Every step, with who did it and when, is under History.</div>
        </div>
    </div>
@endif
