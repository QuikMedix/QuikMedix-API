{{-- Each time a driver went to the door with the order, and what the pharmacy is charged for it: how the delivery fee adds up. --}}
@if(count($attempts) > 0 && ! Auth::user()->hasRole('driver'))
    @php
        $priced = $attempts->every(fn ($attempt) => $attempt->charge !== null);
        $sum = round((float) $attempts->sum(fn ($attempt) => (float) $attempt->charge), 2);
        $saved = is_numeric($deliveryFee->tariff ?? null) ? round((float) $deliveryFee->tariff, 2) : null;
        $who = fn (?string $name, ?string $last) => trim(($name ?? '').' '.($last ?? ''));
    @endphp
    <div class="card" id="order-attempts">
        <div class="card-body py-3">
            <h5 class="qm-section-title"><i class="mdi mdi-cash-multiple"></i> Delivery attempts and charges</h5>
            <p class="text-muted small mb-2">The first attempt costs the delivery fee of the order's service and destination. Each time the driver has to go back, the destination's repeat-attempt price is added once, whatever the service.</p>
            {{-- The order page gives every table cell half the width; these columns take their own. --}}
            <style>#order-attempts-table { min-width: 640px; } #order-attempts-table th, #order-attempts-table td { width: auto; }</style>
            <div class="table-responsive">
                <table class="table table-sm mb-2" id="order-attempts-table">
                    <thead><tr><th>Attempt</th><th>When</th><th>How it ended</th><th>Driver</th><th class="text-right text-end">Charge</th><th>How the charge comes about</th></tr></thead>
                    <tbody>
                    @foreach($attempts as $attempt)
                        <tr>
                            <td>{{ \App\Support\OrderAttempts::ordinal((int) $attempt->number) }}</td>
                            <td>{{ date('m/d/Y g:i A', strtotime($attempt->created_at)) }}</td>
                            <td>{{ \App\Support\OrderAttempts::OUTCOMES[$attempt->outcome] ?? $attempt->outcome }}@if($attempt->recorded_by) <span class="text-muted">(set by {{ $who($attempt->staff_name, $attempt->staff_last_name) ?: 'staff' }})</span>@endif</td>
                            <td>{{ $who($attempt->driver_name, $attempt->driver_last_name) ?: '—' }}</td>
                            <td class="text-right text-end">@if($attempt->charge === null)<span class="text-muted">not priced yet</span>@else${{ number_format((float) $attempt->charge, 2) }}@endif</td>
                            <td class="small">{{ $attempt->basis }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot>
                        <tr><th colspan="4">Total for {{ count($attempts) }} {{ count($attempts) === 1 ? 'attempt' : 'attempts' }}</th>
                            <th class="text-right text-end" id="order-attempts-total">@if($priced)${{ number_format($sum, 2) }}@else<span class="text-muted">not priced yet</span>@endif</th><th></th></tr>
                    </tfoot>
                </table>
            </div>
            @if(! $priced)
                <div class="small text-muted">An attempt is priced as soon as the delivery address and the distance can be verified, at the latest with the invoice.</div>
            @elseif($saved !== null && $saved !== $sum)
                {{-- A fee saved before attempts were charged, or changed since: what the invoice takes is the saved one. --}}
                <div class="small text-muted" id="order-attempts-saved">The delivery fee saved on this order, which is what its invoice takes, is ${{ number_format($saved, 2) }}.</div>
            @endif
        </div>
    </div>
@endif
