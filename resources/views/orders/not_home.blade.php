{{-- "I won't be home": what the customer asked for in the app, and the pharmacy's answer where one is needed. --}}
@php
    $day = fn ($date) => $date ? date('m/d/Y', strtotime($date)) : '';
    $states = ['awaiting_approval' => ['Waiting for the pharmacy', 'warning'], 'active' => ['Approved, with the driver', 'info'], 'done' => ['Done', 'success'], 'denied' => ['Declined', 'danger'],
        'no_access' => ['Driver could not reach the spot', 'danger'], 'replaced' => ['Replaced', 'secondary'], 'returning' => ['Package returning to the hub', 'warning'], 'withdrawn' => ['Withdrawn by the customer', 'secondary']];
@endphp
@if(! empty($notHome['waiting']))
    @php
        $waiting = $notHome['waiting'];
        $unpaid = $waiting->copay_state === 'approval_pending';
    @endphp
    <div class="alert alert-warning" role="alert" id="not-home-approval">
        <h5 class="alert-heading mb-2"><i class="mdi mdi-home-export-outline"></i> The customer will not be home and asks to have this order left unattended</h5>
        <p class="mb-2">Leave order #{{ $order->id }} at: <b>{{ $waiting->spot }}</b>. Asked in the app on {{ date('m/d/Y g:i A', strtotime($waiting->created_at)) }}. Nothing has been given to the driver.</p>
        <ul class="mb-2" id="not-home-checks">
            <li>Identity: @if(! empty($waiting->verified_at))confirmed with a code texted to the number ending in <b>{{ $waiting->verified_phone }}</b> at {{ date('g:i A', strtotime($waiting->verified_at)) }}.@else not confirmed by text.@endif</li>
            <li>Co-pay: @if((float) $waiting->copay_amount <= 0)none on this order.@elseif($unpaid)<b>${{ number_format((float) $waiting->copay_amount, 2) }} is unpaid</b>, and the customer asks to leave it unpaid.@else${{ number_format((float) $waiting->copay_amount, 2) }}, paid.@endif</li>
            <li>They ticked "I understand and confirm this request" and signed.</li>
        </ul>
        <div class="d-flex flex-wrap align-items-end mb-2" style="gap: 16px;">
            @if(! empty($waiting->signature))
                <figure class="mb-0"><img src="{{ $waiting->signature }}" alt="The customer's signature" style="max-height: 70px; background: #fff; border: 1px solid #ddd; border-radius: 4px; padding: 2px;"><figcaption class="small text-muted">Signature</figcaption></figure>
            @endif
            @if(! empty($waiting->photo) && ! empty($notHome['maySeePhoto']))
                {{-- Taken by the app's camera while the customer signed. Read through the application, for this pharmacy and QuikMedix managers only. --}}
                <figure class="mb-0"><a href="{{ route('orders.not-home.photo', [$order->pharmacy_id, $order->id, $waiting->id]) }}" target="_blank" rel="noopener"><img id="not-home-photo" src="{{ route('orders.not-home.photo', [$order->pharmacy_id, $order->id, $waiting->id]) }}" alt="Picture taken while the customer signed" style="max-height: 140px; border: 1px solid #ddd; border-radius: 4px;"></a><figcaption class="small text-muted">Taken while signing. Check that it is your customer.</figcaption></figure>
            @endif
        </div>
        @if($notHome['mayDecide'])
            <p class="mb-2">The driver gets these instructions only if you approve. If you decline, the customer is told to contact you or to pick another day. A note for the driver is never permission to leave an order.</p>
            <form method="POST" action="{{ route('orders.not-home.decide', [$order->pharmacy_id, $order->id, $waiting->id]) }}" class="row g-2 align-items-center">
                @csrf
                <div class="col-md-6"><input type="text" class="form-control" name="note" maxlength="500" placeholder="Note for the record (optional)" aria-label="Note"></div>
                <div class="col-md-6">
                    <button type="submit" name="decision" value="approve" class="btn btn-success" id="not-home-approve">{{ $unpaid ? 'Approve unattended delivery, co-pay unpaid' : 'Approve unattended delivery' }}</button>
                    <button type="submit" name="decision" value="deny" class="btn btn-outline-danger ms-1" id="not-home-deny">Decline</button>
                </div>
            </form>
        @else
            <p class="mb-0">The pharmacy that placed the order has been asked to approve or decline it.</p>
        @endif
    </div>
@endif
@if(! empty($notHome['requests']) && count($notHome['requests']) > 0)
    <div class="card" id="not-home-requests">
        <div class="card-body py-3">
            <h5 class="qm-section-title"><i class="mdi mdi-home-export-outline"></i> Delivery changes asked by the customer</h5>
            <ul class="list-unstyled mb-0">
                @foreach($notHome['requests'] as $request)
                    <li class="mb-1">
                        <span class="badge badge-{{ $states[$request->status][1] ?? 'secondary' }} bg-{{ $states[$request->status][1] ?? 'secondary' }}">{{ $states[$request->status][0] ?? $request->status }}</span>
                        {{ date('m/d/Y g:i A', strtotime($request->created_at)) }}:
                        @if($request->kind === 'leave')
                            leave it unattended at <b>{{ $request->spot }}</b>@if((float) $request->copay_amount > 0), co-pay ${{ number_format((float) $request->copay_amount, 2) }}
                                {{ ['paid' => 'paid', 'approved' => 'left unpaid with the pharmacy\'s approval', 'approval_pending' => 'unpaid, approval asked', 'denied' => 'unpaid, declined'][$request->copay_state] ?? '' }}@endif.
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
