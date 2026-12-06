@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            @include('hub.partials.tabs', ['base' => '/hub', 'tabs' => [], 'tab' => ''])
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    <h4 class="card-title">Quick actions</h4>
                                    <div class="row" id="hub-quick-actions">
                                        <div class="col-6 col-lg-3 mb-3"><a class="hub-action" href="/hub/packages?tab=receive">Receive Packages</a></div>
                                        <div class="col-6 col-lg-3 mb-3"><a class="hub-action" href="/hub/packages?tab=sort">Start Sorting</a></div>
                                        <div class="col-6 col-lg-3 mb-3"><a class="hub-action hub-action-dark" href="/hub/drivers?tab=check-in">Driver Check-In</a></div>
                                        <div class="col-6 col-lg-3 mb-3"><a class="hub-action hub-action-dark" href="/hub/drivers?tab=check-out">Driver Check-Out</a></div>
                                    </div>
                                </div>
                            </div>
                            <div class="card">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h4 class="card-title mb-0">Today at the hub</h4>
                                        <small class="text-muted" id="hub-refreshed" role="status" aria-live="polite">Refreshes by itself every 30 seconds</small>
                                    </div>
                                    @php
                                        $tiles = [
                                            'received' => ['Packages received', '/hub/packages?tab=receive', false],
                                            'sorted' => ['Packages sorted', '/hub/packages?tab=sort', false],
                                            'awaiting' => ['Packages awaiting sorting', '/hub/packages?tab=sort', false],
                                            'routes_ready' => ['Routes ready for pickup', '/hub/routes?tab=ready', false],
                                            'bins_available' => ['Bins available', '/hub/routes?tab=bins', false],
                                            'bins_occupied' => ['Bins occupied', '/hub/routes?tab=bins', false],
                                            'drivers_checked_in' => ['Drivers checked in', '/hub/drivers?tab=check-in', false],
                                            'drivers_on_route' => ['Drivers on route', '/hub/drivers?tab=check-in', false],
                                            'pending_checkouts' => ['Pending check-outs', '/hub/drivers?tab=check-out', true],
                                            'missing_packages' => ['Missing packages', '/hub/drivers?tab=review', true],
                                            'copay_discrepancies' => ['Co-pay discrepancies', '/hub/drivers?tab=review', true],
                                        ];
                                    @endphp
                                    <div class="row" id="hub-counts" data-counts-url="/hub/counts">
                                        @foreach($tiles as $key => [$label, $link, $alerts])
                                        <div class="col-6 col-md-4 col-xl-3 mb-3">
                                            <a href="{{ $link }}" class="d-block hub-tile {{ $alerts && ($counts[$key] ?? 0) > 0 ? 'hub-alert' : '' }}" data-tile="{{ $key }}" data-alerts="{{ $alerts ? '1' : '0' }}">
                                                <div class="hub-number" data-count="{{ $key }}">{{ $counts[$key] ?? '—' }}</div>
                                                <div class="hub-label">{{ $label }}</div>
                                            </a>
                                        </div>
                                        @endforeach
                                    </div>
                                    @if($counts['bins_available'] === null)
                                    <p class="text-muted mb-0">Bins are named as routes are made. To count the bins that are free, set the hub's bins up under Hub Settings, Bin Configuration.</p>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
@endsection

@section('footerScript')
    <script src="{{ URL::asset('/js/hub-overview.js?v=1') }}"></script>
@endsection
