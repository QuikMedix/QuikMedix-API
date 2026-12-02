@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    {{-- Kept with the page, not in the header, so it is there when the page is swapped in without a reload. --}}
                    <style>
                    #builder-map { height: 620px; border-radius: 4px; background: #e9ecef; }
                    #builder-packages { max-height: 300px; overflow-y: auto; }
                    .builder-legend span { display: inline-block; margin-right: 12px; white-space: nowrap; }
                    .builder-legend i { display: inline-block; width: 12px; height: 12px; margin-right: 4px; vertical-align: -1px; }
                    </style>
                    <div class="row" id="route-builder">
                        <div class="col-xl-12">
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @if ($errors->any())
                                        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
                                    @endif
                                    <form method="GET" action="/routes/create" class="form-inline">
                                        <h4 class="card-title mb-0 mr-3">Create Routes</h4>
                                        <label class="mr-1" for="filter-date">Date</label>
                                        <input type="date" class="form-control form-control-sm mr-2" id="filter-date" name="date" value="{{ $day->toDateString() }}">
                                        <label class="mr-1" for="filter-zone">Borough or county</label>
                                        <select class="form-control form-control-sm mr-2" id="filter-zone" name="zone">
                                            <option value="">All</option>
                                            @foreach($zones as $zone)
                                            <option value="{{ $zone->id }}" @selected((int) $zoneId === $zone->id)>{{ $zone->name }}, {{ $zone->state }}</option>
                                            @endforeach
                                        </select>
                                        <label class="mr-1" for="filter-service">Service</label>
                                        <select class="form-control form-control-sm mr-2" id="filter-service" name="service">
                                            <option value="">All</option>
                                            @foreach($services as $service)
                                            <option value="{{ $service->id }}" @selected((int) $serviceId === (int) $service->id)>{{ $service->name }}</option>
                                            @endforeach
                                        </select>
                                        <label class="mr-1" for="filter-assignment">Orders</label>
                                        <select class="form-control form-control-sm mr-2" id="filter-assignment" name="assignment">
                                            @foreach(['unassigned' => 'Not assigned', 'offered' => 'In a published route', 'assigned' => 'With a driver', 'all' => 'All'] as $value => $label)
                                            <option value="{{ $value }}" @selected($assignment === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn btn-outline-primary btn-sm waves-effect">Show</button>
                                        <a href="/route-offers" class="btn btn-link btn-sm ml-auto">Back to Routes</a>
                                    </form>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-lg-8">
                                    <div class="card">
                                        <div class="card-body">
                                            <div class="mb-2">
                                                <button type="button" class="btn btn-primary btn-sm waves-effect" id="builder-freehand">Draw freehand</button>
                                                <button type="button" class="btn btn-primary btn-sm waves-effect" id="builder-corners">Click corners</button>
                                                <button type="button" class="btn btn-success btn-sm waves-effect" id="builder-finish" hidden>Finish</button>
                                                <button type="button" class="btn btn-outline-secondary btn-sm waves-effect" id="builder-undo" disabled>Undo</button>
                                                <button type="button" class="btn btn-outline-secondary btn-sm waves-effect" id="builder-clear" disabled>Clear</button>
                                                <span class="builder-legend small ml-2">
                                                    <span><i style="background:#0e46b7;border-radius:50%"></i>Next day</span>
                                                    <span><i style="background:#f08c00;border-radius:50%"></i>Same day</span>
                                                    <span><i style="background:#c90016;border-radius:50%"></i>ASAP</span>
                                                    <span><i style="background:#19b313"></i>Pharmacy pickup</span>
                                                    <span><i style="background:#242424;transform:rotate(45deg)"></i>Hub</span>
                                                </span>
                                            </div>
                                            <p id="builder-message" class="text-primary mb-2" role="status" aria-live="polite"></p>
                                            <div id="builder-map" role="application" aria-label="Map of the day's orders"></div>
                                            <p class="text-muted small mt-2 mb-0">Draw around the orders for one route, or click a marker to add or remove it. A pharmacy brings all its packages; untick any of them in the list. Orders already in a route or with a driver are grey and cannot be chosen again.</p>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-lg-4">
                                    <div class="card">
                                        <div class="card-body">
                                            <h5 class="card-title">This route</h5>
                                            <p class="font-size-16 font-weight-bold mb-1" id="builder-stops">No stops yet</p>
                                            <p class="mb-2" id="builder-packages-count"></p>
                                            <p class="text-warning font-weight-bold" id="builder-outside" hidden></p>
                                            <div id="builder-packages"></div>
                                            @if(count($data['missing']) > 0)
                                            <div class="alert alert-warning mt-3 mb-0" id="builder-missing">
                                                <strong>Not on the map: no coordinates</strong>
                                                <ul class="mb-0 pl-3">
                                                    @foreach($data['missing'] as $place)
                                                    <li>@if($place['kind'] === 'pharmacy')Pharmacy @else Order #{{ $place['order_id'] }}, @endif {{ $place['name'] }}@if($place['address']), {{ $place['address'] }}@endif <a href="{{ $place['fix'] }}">Fix the address</a></li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                            @endif
                                        </div>
                                    </div>

                                    <div class="card">
                                        <div class="card-body">
                                            <form method="POST" action="/route-offers" id="builder-form">
                                                @csrf
                                                <input type="hidden" name="any_zone" value="1">
                                                <input type="hidden" name="delivery_date" value="{{ $day->toDateString() }}">
                                                <div id="builder-order-inputs"></div>
                                                <div class="form-group">
                                                    <label for="builder-hub">Hub: the last stop</label>
                                                    <select class="form-control form-control-sm" id="builder-hub" name="hub_office_id">
                                                        @forelse($data['hubs'] as $hub)
                                                        <option value="{{ $hub['id'] }}">{{ $hub['name'] }}</option>
                                                        @empty
                                                        <option value="">No hub is set up</option>
                                                        @endforelse
                                                    </select>
                                                </div>
                                                <button type="button" class="btn btn-outline-primary btn-block waves-effect mb-3" id="builder-preview-button" disabled>Preview route</button>
                                                <div id="builder-preview" hidden>
                                                    <h5>Preview</h5>
                                                    <p class="mb-1" id="builder-preview-totals"></p>
                                                    <ol class="pl-3" id="builder-preview-stops"></ol>
                                                    <p class="font-weight-bold mb-1" id="builder-preview-hub"></p>
                                                    <p class="text-danger" id="builder-left-out" hidden></p>
                                                </div>
                                                <div class="form-group">
                                                    <label for="builder-zone">Service area</label>
                                                    <select class="form-control form-control-sm" id="builder-zone" name="zone_id" required>
                                                        @foreach($zones as $zone)
                                                        <option value="{{ $zone->id }}" data-pay="{{ $zone->pay_per_stop }}" data-name="{{ $zone->name }}">{{ $zone->name }}, {{ $zone->state }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="form-group">
                                                    <label for="builder-name">Route name</label>
                                                    <input type="text" class="form-control form-control-sm" id="builder-name" name="name" maxlength="100" placeholder="The service area, unless you name it">
                                                </div>
                                                <div class="form-row">
                                                    <div class="form-group col-6">
                                                        <label for="builder-pickup">Pickup window</label>
                                                        <input type="text" class="form-control form-control-sm" id="builder-pickup" name="pickup_time" maxlength="20" placeholder="From the cut-offs">
                                                    </div>
                                                    <div class="form-group col-6">
                                                        <label for="builder-pay">Pays ($)</label>
                                                        <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="builder-pay" name="pay" placeholder="Stops x the area's rate">
                                                    </div>
                                                </div>
                                                <div class="form-group">
                                                    <label for="builder-note">Note for drivers (optional)</label>
                                                    <input type="text" class="form-control form-control-sm" id="builder-note" name="note" maxlength="255">
                                                </div>
                                                <button type="submit" class="btn btn-primary btn-block waves-effect waves-light" id="builder-publish" disabled>Publish route</button>
                                                <p class="text-muted small mt-2 mb-0">Published routes are offered to drivers in the app; the first to accept gets it. The trip to the hub and back to it is not a paid stop.</p>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
@endsection

@section('footerScript')
    <script>
        window.routeBuilderPage = {{ Illuminate\Support\Js::from($data + ['date' => $day->toDateString(), 'token' => csrf_token(), 'mapsKey' => config('app.googlemaps_apikey')]) }};
    </script>
    <script src="{{ URL::asset('/js/route-builder.js?v=1') }}"></script>
@endsection
