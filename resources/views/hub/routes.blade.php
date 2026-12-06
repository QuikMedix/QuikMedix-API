@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            @include('hub.partials.tabs', ['base' => '/hub/routes', 'tabs' => ['preparing' => 'Preparing', 'ready' => 'Ready for Pickup', 'transit' => 'In Transit', 'completed' => 'Completed', 'bins' => 'All Bins'], 'badges' => $counts])
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @if($tab !== 'bins')
                                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                                        <p class="text-muted mb-2">Routes are made and put in order in Dispatch. Each route that loads at the hub is given a free bin by itself, and is ready for pickup once every package was scanned into that bin.</p>
                                        <form method="GET" action="/hub/routes" class="form-inline mb-2">
                                            <input type="hidden" name="tab" value="{{ $tab }}">
                                            <input type="search" name="q" value="{{ $search }}" class="form-control mr-2" placeholder="Route, area, bin, driver" aria-label="Search the routes">
                                            <button type="submit" class="btn btn-dark waves-effect">Search</button>
                                        </form>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Route</th><th>Area</th><th>Bin</th><th>Shelf</th><th>Packages</th><th>Sorted</th><th>Driver</th><th>Status</th></tr></thead>
                                            <tbody>
                                                @forelse($routes as $route)
                                                <tr data-route="{{ $route->id }}">
                                                    <td><strong>{{ $route->code }}</strong>@if($route->name) <span class="text-muted">{{ $route->name }}</span>@endif</td>
                                                    <td>{{ $route->area }}</td>
                                                    <td class="hub-bin">
                                                        @forelse($route->bins as $bin)<div>{{ $bin->code }}@if($bin->id && in_array($route->stage, ['preparing', 'ready'], true))
                                                            <form method="POST" action="/hub/routes/{{ $route->id }}/bins/{{ $bin->id }}/remove" class="d-inline">@csrf<input type="hidden" name="from" value="routes"><button type="submit" class="btn btn-link btn-sm text-danger p-0 align-middle" style="font-size: 12px;" title="Take this extra bin off the route. Works only while it is empty.">remove</button></form>@endif</div>
                                                        @empty — @endforelse
                                                        @if($moreBins && $route->bins->isNotEmpty() && in_array($route->stage, ['preparing', 'ready'], true))
                                                        <form method="POST" action="/hub/routes/{{ $route->id }}/bins" class="mt-1">@csrf<input type="hidden" name="from" value="routes"><button type="submit" class="btn btn-outline-dark btn-sm waves-effect" style="font-size: 13px; font-weight: 600;">Bin full: add a bin</button></form>
                                                        @endif
                                                    </td>
                                                    <td>{{ $route->shelf ?? '—' }}</td>
                                                    <td>{{ $route->bags > 0 ? $route->bags : 'Nothing to load' }}</td>
                                                    <td style="min-width: 150px;">@if($route->bags > 0)<div class="progress" style="height: 10px;"><div class="progress-bar bg-danger" style="width: {{ round($route->sorted_bags * 100 / $route->bags) }}%;"></div></div><small>{{ $route->sorted_bags }} of {{ $route->bags }}</small>@endif</td>
                                                    <td>{{ $route->driver !== '' ? $route->driver : 'Not taken yet' }}</td>
                                                    <td><span class="badge badge-{{ ['preparing' => 'warning', 'ready' => 'success', 'transit' => 'primary', 'completed' => 'secondary'][$route->stage] }}" data-route-status>{{ $route->standing['label'] }}</span></td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="8" class="text-center text-muted">No route here.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @else
                                    <p class="text-muted">A bin belongs to a route, never to a driver. A route takes the first free bin when it is made, and another when that one is full. {{ \App\Support\HubSetup::binsReturn() ? 'The bin goes out with the driver and is free again once it is scanned back in at check-out.' : 'The bin is free again when its route has left.' }} @if(Auth::user()->hasAnyRole('superadmin', 'admin', 'dispadmin'))<a href="/hub/settings/bin-labels" target="_blank" rel="noopener">Print the bin labels</a> and fix one to each bin.@endif</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Bin</th><th>Hub</th><th>Shelf</th><th>Bin code</th><th>Status</th><th>Route in it</th></tr></thead>
                                            <tbody>
                                                @forelse($bins as $bin)
                                                <tr data-bin="{{ $bin->code }}">
                                                    <td class="hub-bin">{{ $bin->code }}</td>
                                                    <td>{{ $bin->hub }}</td>
                                                    <td>{{ $bin->shelf ?? '—' }}</td>
                                                    <td><img src="data:image/png;base64,{{ DNS2D::getBarcodePNG('BIN-'.$bin->code, 'QRCODE', 4, 4, [0, 0, 0], [255, 255, 255]) }}" alt="BIN-{{ $bin->code }}" width="64" height="64"></td>
                                                    <td data-bin-state="{{ $bin->route->bin_state ?? ($bin->active ? 'available' : 'off') }}">@if($bin->route)<span class="badge badge-{{ ['occupied' => 'danger', 'out' => 'dark', 'missing' => 'warning'][$bin->route->bin_state] }}">{{ ['occupied' => 'Occupied', 'out' => 'With driver', 'missing' => 'Not brought back'][$bin->route->bin_state] }}</span>@elseif(! $bin->active)<span class="badge badge-secondary">Out of use</span>@else<span class="badge badge-success">Available</span>@endif</td>
                                                    <td>
                                                        @if($bin->route)
                                                        <strong>{{ $bin->route->code }}</strong>
                                                        @if($bin->route->bin_state === 'occupied') {{ $bin->route->sorted_bags }} of {{ $bin->route->bags }} sorted @else {{ $bin->route->driver }} @endif
                                                        @if($bin->route->bin_state !== 'occupied')
                                                        <form method="POST" action="/hub/bins/return" class="d-inline ml-2">
                                                            @csrf
                                                            <input type="hidden" name="route_offer_id" value="{{ $bin->route->id }}">
                                                            <input type="hidden" name="bin" value="{{ $bin->code }}">
                                                            <button type="submit" class="btn btn-outline-dark btn-sm waves-effect">The bin is back</button>
                                                        </form>
                                                        @endif
                                                        @endif
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="6" class="text-center text-muted">No bins are set up and no route is using one. A manager sets bins up under Hub Settings, Bin Configuration.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
@endsection
