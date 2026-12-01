@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    <h4 class="card-title">Refill requests</h4>
                                    <p class="text-muted">Patients ask for refills in the QuikMedix app. Approve or decline each one and the patient is told. Approving a request for an earlier order can make the new order from it: it opens for you to check before it goes out.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Asked</th>
                                                    @if($showsPharmacy)<th>Pharmacy</th>@endif
                                                    <th>Patient</th>
                                                    <th>What they need</th>
                                                    <th>Status</th>
                                                    <th>Answer</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($refills as $refill)
                                                <tr>
                                                    <td>{{ date('m/d/Y g:i A', strtotime($refill->created_at)) }}</td>
                                                    @if($showsPharmacy)<td>{{ $refill->pharmacy_name }}</td>@endif
                                                    <td>{{ trim($refill->name.' '.$refill->last_name) }}<br><span class="text-muted">{{ $refill->phone }}</span></td>
                                                    <td>
                                                        @if($refill->order_id)
                                                        <a href="/orders/{{ $refill->pharmacy_id }}/edit/{{ $refill->order_id }}">Order #{{ $refill->order_id }}</a>@if($refill->rx_numbers), Rx {{ $refill->rx_numbers }}@endif<br>
                                                        @endif
                                                        {{ $refill->note }}
                                                    </td>
                                                    <td>
                                                        @if($refill->status === 'pending')<span class="badge badge-warning">Waiting</span>
                                                        @elseif($refill->status === 'approved')<span class="badge badge-success">Approved</span>
                                                        @else<span class="badge badge-secondary">Declined</span>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($refill->status === 'pending')
                                                        <form method="post" action="/refills/{{ $refill->id }}/answer" class="form-inline">
                                                            @csrf
                                                            <input type="text" name="answer" class="form-control form-control-sm mr-2 mb-1" maxlength="500" placeholder="Note for the patient (optional)" aria-label="Note for the patient">
                                                            @if($refill->order_id)
                                                            <label class="mr-2 mb-1"><input type="checkbox" name="make_order" value="1" checked class="mr-1"> Make the new order</label>
                                                            @endif
                                                            <button type="submit" name="decision" value="approve" class="btn btn-success btn-sm waves-effect mr-1 mb-1">Approve</button>
                                                            <button type="submit" name="decision" value="decline" class="btn btn-outline-secondary btn-sm waves-effect mb-1">Decline</button>
                                                        </form>
                                                        @else
                                                        {{ $refill->answer }}
                                                        @if($refill->new_order_id)<a href="/orders/{{ $refill->pharmacy_id }}/edit/{{ $refill->new_order_id }}">Order #{{ $refill->new_order_id }}</a>@endif
                                                        <br><span class="text-muted">{{ $refill->answered_at ? date('m/d/Y g:i A', strtotime($refill->answered_at)) : '' }}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="{{ $showsPharmacy ? 6 : 5 }}" class="text-muted">No refill requests yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
@endsection
