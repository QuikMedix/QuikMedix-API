@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            <div class="card" id="hub-sorting">
                                <div class="card-body">
                                    <x-flash-messages />
                                    <h4 class="card-title">Sort packages into route bins</h4>
                                    <p class="text-muted">Scan a package and the page says which bin it belongs in. Put it there and scan the bin's code to confirm. A package scanned into the wrong bin is refused. Routes get their bin when they are published on Route Offers.</p>
                                    <form id="hub-sort" class="form-inline mb-2" action="/hub/sort" autocomplete="off">
                                        @csrf
                                        <input type="text" id="hub-sort-code" class="form-control mr-2" style="width: 320px;" placeholder="Scan a package, then its bin" autofocus>
                                        <button type="submit" class="btn btn-primary waves-effect">Enter</button>
                                    </form>
                                    <p id="hub-sort-message" class="font-size-18 font-weight-bold" role="status" aria-live="polite"></p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Bin</th>
                                                    <th>Bin code</th>
                                                    <th>Route</th>
                                                    <th>Delivery day</th>
                                                    <th>Sorted</th>
                                                    <th>Driver</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($routes as $route)
                                                <tr data-bin="{{ $route->bin }}">
                                                    <td class="font-size-24 font-weight-bold">{{ $route->bin }}</td>
                                                    <td><img src="data:image/png;base64,{{ DNS2D::getBarcodePNG('BIN-'.$route->bin, 'QRCODE', 4, 4, [0, 0, 0], [255, 255, 255]) }}" alt="BIN-{{ $route->bin }}" width="72" height="72"><br><span class="small text-muted">BIN-{{ $route->bin }}</span></td>
                                                    <td><strong>{{ $route->name ?: $route->code }}</strong> <span class="text-muted">{{ $route->code }}</span></td>
                                                    <td>{{ $route->delivery_date ? date('m/d/Y', strtotime($route->delivery_date)) : '' }}</td>
                                                    <td class="hub-sorted">@if($route->bags > 0 && $route->sorted_bags >= $route->bags)<span class="badge badge-success">Ready</span> @endif<span class="hub-sorted-count">{{ $route->sorted_bags }}</span> of {{ $route->bags }} bags</td>
                                                    <td>{{ $route->status === 'accepted' ? trim($route->driver_name.' '.$route->driver_last_name) : 'Not taken yet' }}</td>
                                                </tr>
                                                @empty
                                                <tr>
                                                    <td colspan="6" class="text-center text-muted">No route loads at the hub right now. Publish one from the orders marked "At hub" on Route Offers.</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>

                            <div class="card" id="hub-routes">
                                <div class="card-body">
                                    <h4 class="card-title">Routes</h4>
                                    <p class="text-muted">Where each route that works from the hub stands. Dispatch and the driver see the same words.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Route</th>
                                                    <th>Delivery day</th>
                                                    <th>Driver</th>
                                                    <th>Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($today as $route)
                                                <tr data-route="{{ $route->id }}">
                                                    <td><strong>{{ $route->name ?: $route->code }}</strong> <span class="text-muted">{{ $route->code }}</span></td>
                                                    <td>{{ $route->delivery_date ? date('m/d/Y', strtotime($route->delivery_date)) : '' }}</td>
                                                    <td>@if($route->driver_id)<a href="/hub/checkout/{{ $route->driver_id }}">{{ trim($route->driver_name.' '.$route->driver_last_name) }}</a>@else<span class="text-muted">Not taken yet</span>@endif</td>
                                                    <td><span class="badge badge-info" data-route-status="{{ $route->standing['key'] }}">{{ $route->standing['label'] }}</span></td>
                                                </tr>
                                                @empty
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted">No route works from the hub right now.</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>

                            <div class="card" id="hub-check-out">
                                <div class="card-body">
                                    <h4 class="card-title">Driver check-out</h4>
                                    <p class="text-muted">Drivers on a route that ends at the hub, or holding packages or co-pays. Open the check-out to scan each package received and enter the cash and checks handed over. The route closes when it all matches.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Driver</th>
                                                    <th>Packages expected back</th>
                                                    <th>Cash expected</th>
                                                    <th>Checks expected</th>
                                                    <th class="text-right">Action</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($drivers as $driver)
                                                <tr>
                                                    <td>{{ trim($driver->name.' '.$driver->last_name) }}</td>
                                                    <td>{{ count($driver->checkout['expected']) }}@if($driver->checkout['expected'] !== []) <span class="text-muted">(@foreach($driver->checkout['expected'] as $package)#{{ $package['order_id'] }}@if(! $loop->last), @endif @endforeach)</span>@endif</td>
                                                    <td>${{ number_format($driver->checkout['cash_expected'], 2) }}</td>
                                                    <td>${{ number_format($driver->checkout['check_expected'], 2) }}</td>
                                                    <td class="text-right"><a href="/hub/checkout/{{ $driver->id }}" class="btn btn-primary btn-sm waves-effect">Check out</a></td>
                                                </tr>
                                                @empty
                                                <tr>
                                                    <td colspan="5" class="text-center text-muted">No driver has anything to hand in.</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>

                            <div class="card" id="hub-reviews">
                                <div class="card-body">
                                    <h4 class="card-title">Check-outs with a difference, for a manager</h4>
                                    @if($reviews->isEmpty())
                                    <p class="text-muted mb-0">No check-out is waiting for a manager.</p>
                                    @else
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>When</th>
                                                    <th>Driver</th>
                                                    <th>Cash</th>
                                                    <th>Checks</th>
                                                    <th>Packages missing</th>
                                                    <th>Note</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($reviews as $review)
                                                <tr>
                                                    <td>{{ \Illuminate\Support\Carbon::parse($review->created_at)->format('m/d g:i A') }}</td>
                                                    <td><a href="/hub/checkout/{{ $review->driver_id }}">{{ trim($review->name.' '.$review->last_name) }}</a></td>
                                                    <td>${{ number_format((float) $review->cash_received, 2) }} of ${{ number_format((float) $review->cash_expected, 2) }}</td>
                                                    <td>${{ number_format((float) $review->check_received, 2) }} of ${{ number_format((float) $review->check_expected, 2) }}</td>
                                                    <td>{{ $review->packages_missing }}</td>
                                                    <td>{{ $review->note }}</td>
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

@section('footerScript')
    <script src="{{ URL::asset('/js/hub-sort.js?v=1') }}"></script>
@endsection
