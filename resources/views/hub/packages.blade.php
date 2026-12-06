@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            @include('hub.partials.tabs', ['base' => '/hub/packages', 'tabs' => ['receive' => 'Receive Packages', 'sort' => 'Sort Packages', 'inventory' => 'Inventory', 'exceptions' => 'Exceptions'], 'badges' => ['exceptions' => $exceptions->count()]])
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @if($tab === 'receive' || $tab === 'sort')
                                    <h4 class="card-title">{{ $tab === 'receive' ? 'Receive packages' : 'Sort packages into route bins' }}</h4>
                                    <p class="text-muted">@if($tab === 'receive')Scan each package as it comes in. It is taken from the driver who carries it and counted in that driver's check-out, and the page says where it goes next. Keep scanning: there is nothing to click.@else Scan a package: the page shows its bin and shelf. Put it there and scan the bin's code to confirm. The page is then ready for the next package. A package scanned into the wrong bin is refused.@if($moreBins) When a route's bin is full, press "Bin full: add a bin" on its row: the route gets the next free bin and its next packages go there.@endif @endif</p>
                                    <form id="hub-scan" action="{{ $tab === 'receive' ? '/hub/receive-scan' : '/hub/sort' }}" data-mode="{{ $tab }}" data-progress-url="/hub/progress" autocomplete="off" class="mb-3">
                                        @csrf
                                        <div class="input-group">
                                            <input type="text" id="hub-scan-code" class="form-control hub-scan-box" placeholder="{{ $tab === 'receive' ? 'Scan a package' : 'Scan a package, then its bin' }}" aria-label="Scan" autofocus>
                                            <div class="input-group-append"><button type="submit" class="btn btn-dark waves-effect px-4">Enter</button></div>
                                        </div>
                                    </form>
                                    <div class="text-center py-3" id="hub-scan-result" role="status" aria-live="assertive">
                                        <div class="hub-big" id="hub-scan-big">&nbsp;</div>
                                        <div class="font-size-18 font-weight-bold mt-2" id="hub-scan-message">Ready to scan.</div>
                                    </div>
                                    @endif

                                    @if($tab === 'sort')
                                    <div class="mb-3">
                                        <div class="d-flex justify-content-between"><strong>Sorting progress</strong><span><span id="hub-progress-sorted">{{ $sorted }}</span> of <span id="hub-progress-total">{{ $bags }}</span> bags in their bins</span></div>
                                        <div class="progress" style="height: 14px;"><div class="progress-bar bg-danger" id="hub-progress-bar" role="progressbar" style="width: {{ $bags > 0 ? round($sorted * 100 / $bags) : 0 }}%;" aria-valuenow="{{ $sorted }}" aria-valuemin="0" aria-valuemax="{{ $bags }}"></div></div>
                                    </div>
                                    <p class="text-danger font-weight-bold" id="hub-progress-stale" hidden>A route or a bin was added since this page was opened. <a href="/hub/packages?tab=sort">Open the page again</a> to see it.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Bin</th><th>Shelf</th><th>Bin code</th><th>Route</th><th>Delivery day</th><th>Sorted</th><th>Driver</th></tr></thead>
                                            <tbody>
                                                @forelse($routes as $route)
                                                <tr data-bin="{{ $route->bin }}" data-route="{{ $route->id }}" data-bags="{{ $route->bags }}">
                                                    <td class="hub-bin" data-route-bins="{{ $route->bins->pluck('code')->implode(',') }}">
                                                        @foreach($route->bins as $bin)<div>{{ $bin->code }}@if($loop->count > 1 && $loop->last) <span class="badge badge-danger align-middle" style="font-size: 12px;">filling now</span>@endif</div>@endforeach
                                                        @if($moreBins)
                                                        <form method="POST" action="/hub/routes/{{ $route->id }}/bins" class="mt-1">@csrf<button type="submit" class="btn btn-outline-dark btn-sm waves-effect" style="font-size: 13px; font-weight: 600;">Bin full: add a bin</button></form>
                                                        @endif
                                                    </td>
                                                    <td>@foreach($route->bins as $bin)<div style="min-height: 42px;">{{ $bin->shelf ?? '—' }}</div>@endforeach</td>
                                                    <td>@foreach($route->bins as $bin)<div class="d-inline-block text-center mr-2 mb-1"><img src="data:image/png;base64,{{ DNS2D::getBarcodePNG('BIN-'.$bin->code, 'QRCODE', 4, 4, [0, 0, 0], [255, 255, 255]) }}" alt="BIN-{{ $bin->code }}" width="64" height="64">@if($loop->count > 1)<div class="small font-weight-bold">{{ $bin->code }}</div>@endif</div>@endforeach</td>
                                                    <td><strong>{{ $route->name ?: $route->code }}</strong> <span class="text-muted">{{ $route->code }}</span></td>
                                                    <td>{{ $route->delivery_date ? date('m/d/Y', strtotime($route->delivery_date)) : '' }}</td>
                                                    <td class="hub-sorted"><span class="badge badge-success hub-ready-badge" @if(! ($route->bags > 0 && $route->sorted_bags >= $route->bags)) hidden @endif>Ready</span> <span class="hub-sorted-count">{{ $route->sorted_bags }}</span> of {{ $route->bags }}</td>
                                                    <td>{{ $route->status === 'accepted' ? $route->driver : 'Not taken yet' }}</td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="7" class="text-center text-muted">No route loads at the hub right now. Routes are made in Dispatch, on Route Offers, from the orders marked "At hub".</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif

                                    @if($tab === 'inventory')
                                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                                        <h4 class="card-title mb-2">In the building: {{ $inventory->count() }} {{ $inventory->count() === 1 ? 'order' : 'orders' }}</h4>
                                        <form method="GET" action="/hub/packages" class="form-inline mb-2">
                                            <input type="hidden" name="tab" value="inventory">
                                            <input type="search" name="q" value="{{ $search }}" class="form-control mr-2" placeholder="Order, bin, route, pharmacy" aria-label="Search the inventory">
                                            <button type="submit" class="btn btn-dark waves-effect">Search</button>
                                        </form>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Order</th><th>Service</th><th>Pharmacy</th><th>Bags</th><th>Route</th><th>Bin</th><th>Shelf</th><th>State</th></tr></thead>
                                            <tbody>
                                                @forelse($inventory as $package)
                                                <tr>
                                                    <td><strong>#{{ $package->id }}</strong>@if($package->fridge) <span class="badge badge-info">Refrigerated</span>@endif</td>
                                                    <td>{{ $package->service }}</td>
                                                    <td>{{ $package->pharmacy }}</td>
                                                    <td>{{ $package->sorted_bags }} of {{ $package->bags }} sorted</td>
                                                    <td>{{ $package->route ?? '—' }}</td>
                                                    <td class="font-weight-bold">{{ $package->bin ?? '—' }}</td>
                                                    <td>{{ $package->shelf ?? '—' }}</td>
                                                    <td><span class="badge badge-{{ ['In its bin' => 'success', 'Awaiting sorting' => 'warning'][$package->state] ?? 'secondary' }}">{{ $package->state }}</span></td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="8" class="text-center text-muted">{{ $search === '' ? 'No package is in the building.' : 'Nothing in the building matches.' }}</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif

                                    @if($tab === 'exceptions')
                                    <h4 class="card-title">Packages that need attention</h4>
                                    <p class="text-muted">In the building with no route, refrigerated, or with a delivery report still waiting for dispatch. A scan that is refused says where to put the package, and is listed below with who made it.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Order</th><th>Service</th><th>Pharmacy</th><th>Bin</th><th>Why</th></tr></thead>
                                            <tbody>
                                                @forelse($exceptions as $package)
                                                <tr>
                                                    <td><strong>#{{ $package->id }}</strong></td>
                                                    <td>{{ $package->service }}</td>
                                                    <td>{{ $package->pharmacy }}</td>
                                                    <td>{{ $package->bin ?? '—' }}</td>
                                                    <td>{{ implode('. ', $package->reasons) }}.</td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="5" class="text-center text-muted">Nothing needs attention.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @if($refused->isNotEmpty())
                                    <h4 class="card-title mt-4">Scans refused today: {{ $refused->count() }}</h4>
                                    <p class="text-muted">A wrong bin, a package that is not the driver's, a package nobody carries. Nothing was moved by these scans.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0" id="hub-refused">
                                            <thead><tr><th>Time</th><th>Where</th><th>Scanned</th><th>By</th><th>What the page said</th></tr></thead>
                                            <tbody>
                                                @foreach($refused as $scan)
                                                <tr>
                                                    <td>{{ \Illuminate\Support\Carbon::parse($scan->created_at)->format('g:i A') }}</td>
                                                    <td>{{ ['receive' => 'Receiving', 'sort' => 'Sorting', 'checkout' => 'Check-out', 'bin_return' => 'Bin return'][$scan->action] ?? $scan->action }}</td>
                                                    <td><strong>{{ $scan->code }}</strong></td>
                                                    <td>{{ trim($scan->staff_name.' '.$scan->staff_last_name) }}</td>
                                                    <td>{{ $scan->message }}</td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
@endsection

@section('footerScript')
    <script src="{{ URL::asset('/js/hub-scan.js?v=3') }}"></script>
@endsection
