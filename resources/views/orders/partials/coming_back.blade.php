{{-- Packages a QuikMedix driver is bringing back to this pharmacy because they were not delivered (Same Day has no hub).
     The orders page opens whether or not this list can be read. --}}
@php
    $comingBack = rescue(fn () => \App\Support\SameDayReturns::comingBack($pharmacyId), []);
@endphp
@if(session('returned_notice'))
    <div class="alert alert-success" role="status" id="returned-notice">{{ session('returned_notice') }}</div>
@endif
@if(count($comingBack) > 0)
    <div class="alert alert-warning" role="status" id="coming-back">
        <strong>{{ count($comingBack) === 1 ? '1 package is' : count($comingBack).' packages are' }} on the way back to the pharmacy.</strong>
        The driver could not deliver {{ count($comingBack) === 1 ? 'it' : 'them' }} and is bringing {{ count($comingBack) === 1 ? 'it' : 'them' }} back. Confirm each one when you have it in your hands: until then it is in the driver's name.
        <table class="table table-sm mb-0 mt-2">
            <thead><tr><th>Order</th><th>Customer</th><th>Status</th><th>Driver</th><th></th></tr></thead>
            <tbody>
                @foreach($comingBack as $package)
                <tr id="coming-back-{{ $package->order_id }}">
                    <td>#{{ $package->order_id }}{{ (int) $package->bags > 1 ? ', '.(int) $package->bags.' bags' : '' }}</td>
                    <td>{{ $package->patient }}</td>
                    <td>{{ \App\Support\OrderStatus::label($package->statuse_id, $package->status ?? '') }}</td>
                    <td>{{ $package->driver }}{{ empty($package->driver_phone) ? '' : ', '.$package->driver_phone }}</td>
                    <td class="text-end text-right">
                        <form method="POST" action="/orders/{{ $pharmacyId }}/received-back/{{ $package->order_id }}" class="d-inline" onsubmit="return confirm('Confirm that package #{{ $package->order_id }} is back at the pharmacy?');">
                            @csrf
                            <button type="submit" class="btn btn-dark btn-sm">We have it back</button>
                        </form>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
