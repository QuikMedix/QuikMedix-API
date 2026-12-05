@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    {{-- Kept with the page, not in the header, so it is there when the page is swapped in without a reload. --}}
                    <style>
                    .route-map-area-controls { margin: 10px; padding: 6px; background: #fff; border-radius: 4px; }
                    .route-map-area-controls [role="status"] { display: block; max-width: 300px; color: #212529; font-size: 12px; }
                    </style>
                    <div class="row">
                        <div class="col-xl-12">
                            <div class="card">
                                <div class="card-body d-flex flex-wrap align-items-center">
                                    <a href="/routes/create" class="btn btn-primary btn-lg waves-effect waves-light mr-3 mb-1" id="create-routes"><i class="mdi mdi-plus"></i> Create Routes</a>
                                    <span class="text-muted mr-auto mb-1">Draw around the day's orders on the map, check the preview and publish the route for a driver to accept. To give work to one driver directly, use Drivers.</span>
                                    <a href="/routes-drivers" class="btn btn-outline-secondary waves-effect mr-1 mb-1">Drivers</a>
                                    <a href="/route-templates" class="btn btn-outline-secondary waves-effect mr-1 mb-1">Route Templates</a>
                                    <a href="/delivery-calendar" class="btn btn-outline-secondary waves-effect mr-1 mb-1">Delivery Calendar</a>
                                    <a href="/hub" class="btn btn-outline-secondary waves-effect mb-1">Hub</a>
                                </div>
                            </div>
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @if ($errors->any())
                                        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
                                    @endif
                                    <h4 class="card-title">Orders waiting for a driver</h4>
                                    <p class="text-muted">Pick a borough or county, or All waiting orders to put a route together by hand. Tick the orders for one route, name it, set what it pays and publish it. Drivers with the app and an active account see it under Available Routes with its stops, miles and pay; the first driver to take it gets the orders on their route.</p>
                                    <div class="mb-2">
                                        @if($counts->sum() > 0)
                                            <a href="/route-offers?zone=all" class="btn btn-sm mb-1 {{ $all ? 'btn-dark' : 'btn-outline-dark' }}">All waiting orders <span class="badge badge-light">{{ $counts->sum() }}</span></a>
                                        @endif
                                        @forelse($zones as $each)
                                            <a href="/route-offers?zone={{ $each->id }}" class="btn btn-sm mb-1 {{ $zone && $zone->id === $each->id ? 'btn-primary' : 'btn-outline-primary' }}">{{ $each->name }}, {{ $each->state }} <span class="badge badge-light">{{ $counts[$each->id] }}</span></a>
                                        @empty
                                            @if(($counts[''] ?? 0) == 0)
                                                <span class="text-muted">No order is waiting for a driver.</span>
                                            @endif
                                        @endforelse
                                        @if(($counts[''] ?? 0) > 0)
                                            <a href="/route-offers?zone=none" class="btn btn-sm mb-1 {{ $noZone ? 'btn-secondary' : 'btn-outline-secondary' }}">No zone <span class="badge badge-light">{{ $counts[''] }}</span></a>
                                        @endif
                                    </div>

                                    @if($noZone)
                                        <p class="text-muted mt-3">These orders are in no zone: the patient's address has no map position, or it is outside every zone in use. To put them in a route, tick them under All waiting orders. To have them placed by themselves, fix the address or load the zones it needs in Settings, Dispatch Zones.</p>
                                    @endif

                                    @if($all && $nameZones->isEmpty())
                                        <p class="text-danger mt-3">No zone is in use yet, so a route has no borough or county to be named after. Load the zones in Settings, Dispatch Zones first.</p>
                                    @endif

                                    @if($zone || $noZone || $all)
                                    @php $named = $zone ?? $nameZones->first(); @endphp
                                    <form method="POST" action="/route-offers" id="offer-form">
                                        @csrf
                                        @if($named)
                                        <div class="form-row align-items-end mt-3">
                                            @if($zone)
                                            <input type="hidden" name="zone_id" value="{{ $zone->id }}">
                                            @else
                                            <input type="hidden" name="any_zone" value="1">
                                            <div class="form-group col-md-3">
                                                <label for="offer-zone">Borough or county</label>
                                                <select name="zone_id" id="offer-zone" class="form-control" required>
                                                    @foreach($nameZones as $each)
                                                        <option value="{{ $each->id }}" data-name="{{ $each->name }}" data-per-stop="{{ (float) $each->pay_per_stop }}" {{ (int) old('zone_id', $named->id) === $each->id ? 'selected' : '' }}>{{ $each->name }}, {{ $each->state }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            @endif
                                            <div class="form-group col-md-3">
                                                <label for="offer-name">Route name</label>
                                                <input type="text" name="name" id="offer-name" value="{{ old('name', $named->name) }}" maxlength="100" class="form-control">
                                            </div>
                                            @if($hubs->isNotEmpty())
                                            <div class="form-group col-md-3">
                                                <label for="offer-hub">Next-day orders collected</label>
                                                <select name="hub_office_id" id="offer-hub" class="form-control">
                                                    @foreach($hubs as $hub)
                                                        <option value="{{ $hub->id }}" {{ (string) old('hub_office_id', $hubs->first()->id) === (string) $hub->id ? 'selected' : '' }}>Bring to {{ $hub->name }}</option>
                                                    @endforeach
                                                    <option value="" {{ old('hub_office_id', $hubs->first()->id) === '' ? 'selected' : '' }}>Deliver on this route</option>
                                                </select>
                                            </div>
                                            @endif
                                        </div>
                                        <div class="form-row align-items-end">
                                            <div class="form-group col-md-2">
                                                <label for="offer-date">Delivery day</label>
                                                <input type="date" name="delivery_date" id="offer-date" value="{{ old('delivery_date', now()->toDateString()) }}" class="form-control">
                                            </div>
                                            <div class="form-group col-md-2">
                                                <label for="offer-pickup">Pickup time</label>
                                                <input type="text" name="pickup_time" id="offer-pickup" value="{{ old('pickup_time') }}" maxlength="20" placeholder="1 h before closing" class="form-control" title="Left empty, it is an hour before the first of the route's pharmacies closes that day.">
                                            </div>
                                            <div class="form-group col-md-2">
                                                <label for="offer-pay">Route pays</label>
                                                <div class="input-group">
                                                    <div class="input-group-prepend"><div class="input-group-text">$</div></div>
                                                    <input type="number" name="pay" id="offer-pay" value="{{ old('pay') }}" min="0" step="0.01" class="form-control" data-per-stop="{{ (float) $named->pay_per_stop }}">
                                                </div>
                                            </div>
                                            <div class="form-group col-md-4">
                                                <label for="offer-note">Note for drivers</label>
                                                <input type="text" name="note" id="offer-note" value="{{ old('note') }}" maxlength="255" class="form-control">
                                            </div>
                                            <div class="form-group col-md-2">
                                                <button type="submit" class="btn btn-success btn-block waves-effect">Publish route</button>
                                            </div>
                                        </div>
                                        @if($running->isNotEmpty())
                                        <div class="form-row align-items-end">
                                            <div class="form-group col-md-5">
                                                <label for="offer-running">Or add the ticked orders to a route a driver is running</label>
                                                <select name="route_offer_id" id="offer-running" class="form-control">
                                                    @foreach($running as $route)
                                                        <option value="{{ $route->id }}">{{ $route->name ?: $route->code }} ({{ $route->code }}), {{ trim($route->driver_name.' '.$route->driver_last_name) }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="form-group col-md-3">
                                                <button type="submit" formaction="/route-offers/add" class="btn btn-outline-primary btn-block waves-effect">Add to this route</button>
                                            </div>
                                        </div>
                                        @endif
                                        @if($zone)
                                        <p class="text-muted small"><span id="offer-summary"></span> The target for {{ $zone->name }} is {{ $zone->target_stops }} stops at ${{ number_format((float) $zone->pay_per_stop, 2) }} a stop. Leave the pay empty to use that rate.</p>
                                        @else
                                        <p class="text-muted small"><span id="offer-summary"></span> The route takes its number and its rate for each stop from the borough or county chosen. Leave the pay empty to use that rate.</p>
                                        @endif
                                        @endif
                                        @if($named && $orders->isNotEmpty())
                                        <p class="text-muted small mb-1">On the map: press Select delivery area and click around the stops to tick every order inside, or click a pin to tick or clear it. The red line is the route through the ticked stops: the pharmacies first, then the nearest stop each time.</p>
                                        <p id="offer-map-message" class="text-danger small" role="status" hidden></p>
                                        <div id="offer-map" class="mb-3" style="height: 480px; width: 100%;"></div>
                                        @endif
                                        <div class="table-responsive">
                                            <table class="table table-striped mb-0">
                                                <thead>
                                                    <tr>
                                                        @if($named)<th><input type="checkbox" id="offer-all" title="Tick or clear every order"></th>@endif
                                                        <th>Order</th>
                                                        @if($all)<th>Zone</th>@endif
                                                        <th>Patient</th>
                                                        <th>Address</th>
                                                        <th>Pharmacy</th>
                                                        <th>Delivery</th>
                                                        <th>Bags</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @php $stops = []; @endphp
                                                    @foreach($orders as $order)
                                                    @php
                                                        // The first orders up to the zone's target are ticked; two orders for one patient are one stop.
                                                        $stops[$order->user_id] = true;
                                                        $ticked = $zone && count($stops) <= $zone->target_stops;
                                                    @endphp
                                                    <tr>
                                                        @if($named)<td><input type="checkbox" name="order_ids[]" value="{{ $order->id }}" data-patient="{{ $order->user_id }}" class="offer-order" {{ $ticked ? 'checked' : '' }}></td>@endif
                                                        <td><a href="/orders/{{ $order->pharmacy_id }}/show/{{ $order->id }}">#{{ $order->id }}</a></td>
                                                        @if($all)<td>{{ $order->zone_name ?? 'No zone' }}</td>@endif
                                                        <td>{{ trim($order->name.' '.$order->last_name) }}</td>
                                                        <td>{{ $order->delivery_address }}</td>
                                                        <td>@if((int) $order->statuse_id === \App\Support\OrderStatus::HUB)<span class="badge badge-dark">At hub</span> @endif{{ $order->pharmacy_name }}@if($order->ready === '1') <span class="badge badge-success">Ready</span>@endif</td>
                                                        <td>{{ $order->delivery_time }}@if($order->delivery_date) <span class="text-muted small">{{ date('m/d', strtotime($order->delivery_date)) }}</span>@endif</td>
                                                        <td>{{ $order->count_bags }}@if($order->fridge == 1) <span class="badge badge-info">Fridge</span>@endif</td>
                                                    </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </form>
                                    @endif
                                </div>
                            </div>

                            <div class="card">
                                <div class="card-body">
                                    <h4 class="card-title">Routes</h4>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Route</th>
                                                    <th>Zone</th>
                                                    <th>Delivery day</th>
                                                    <th>Pickup</th>
                                                    <th>Stops</th>
                                                    <th>Miles</th>
                                                    <th>Pays</th>
                                                    <th>Status</th>
                                                    <th class="text-right">Action</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($offers as $offer)
                                                <tr>
                                                    <td><strong>{{ ($offer->name ?? null) ?: $offer->zone_name }}</strong> <span class="text-muted">{{ $offer->code }}</span>@if($offer->contents)<br><span class="small">{{ $offer->contents }}</span>@endif @if($offer->note)<br><span class="text-muted small">{{ $offer->note }}</span>@endif</td>
                                                    <td>{{ $offer->zone_name }}@if(!empty($offer->bin))<br><span class="badge badge-dark">Bin {{ $offer->bin }}</span>@endif</td>
                                                    <td>{{ $offer->delivery_date ? date('m/d/Y', strtotime($offer->delivery_date)) : '' }}</td>
                                                    <td>{{ $offer->pickup_time }}</td>
                                                    <td>{{ $offer->stops }}@if($offer->orders_gone > 0)<br><span class="text-danger small">{{ $offer->orders_gone }} {{ $offer->orders_gone == 1 ? 'order has' : 'orders have' }} left this route since. Withdraw it and publish again to change what it pays.</span>@endif</td>
                                                    <td>{{ $offer->miles === null ? '' : 'about '.round((float) $offer->miles) }}@if(($offer->minutes ?? null) !== null)<br><span class="small text-muted">{{ intdiv((int) $offer->minutes, 60) }} h {{ (int) $offer->minutes % 60 }} min</span>@endif</td>
                                                    <td>${{ number_format((float) $offer->pay, 2) }}</td>
                                                    <td>
                                                        {{-- The same words the driver and the hub see. --}}
                                                        <span class="badge badge-info" data-route-status="{{ $offer->standing['key'] }}">{{ $offer->standing['label'] }}</span>
                                                        @if($offer->status === 'open')
                                                            <br><i class="mdi mdi-checkbox-blank-circle text-warning"></i> Offered to drivers
                                                        @elseif($offer->driver_id)
                                                            <br><i class="mdi mdi-checkbox-blank-circle text-success"></i> Taken by {{ trim($offer->driver_name.' '.$offer->driver_last_name) ?: 'driver #'.$offer->driver_id }}
                                                            <span class="text-muted small">{{ $offer->accepted_at ? \Illuminate\Support\Carbon::parse($offer->accepted_at)->format('m/d g:i A') : '' }}</span>
                                                        @endif
                                                    </td>
                                                    <td class="text-right">
                                                        @if($offer->status === 'open')
                                                            <form method="POST" action="/route-offers/{{ $offer->id }}/withdraw" class="d-inline">
                                                                @csrf
                                                                <button type="submit" class="btn btn-outline-danger btn-sm waves-effect">Withdraw</button>
                                                            </form>
                                                        @elseif($offer->driver_id)
                                                            <a href="/routes-list/driver/{{ $offer->driver_id }}" class="btn btn-primary btn-sm waves-effect">Driver's route</a>
                                                            @if($offer->status === 'accepted' && $offer->hub_office_id)
                                                            <a href="/hub/checkout/{{ $offer->driver_id }}" class="btn btn-outline-primary btn-sm waves-effect">Hub check-out</a>
                                                            @endif
                                                        @endif
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr>
                                                    <td colspan="9" class="text-center text-muted">No route has been offered yet.</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
@endsection

@section('footerScript')
    <script src="{{ URL::asset('/js/route-offer-form.js?v=2') }}"></script>
    @if(($zone || $all) && $orders->isNotEmpty())
    <script>
        window.routeOfferPage = {
            mapsKey: {{ Illuminate\Support\Js::from(config('app.googlemaps_apikey')) }},
            orders: {{ Illuminate\Support\Js::from($orders->map(fn ($order) => [
                'id' => $order->id, 'patient' => $order->user_id, 'name' => trim($order->name.' '.$order->last_name), 'location' => $order->delivery_location,
                'pharmacy' => $order->pharmacy_id, 'pharmacy_name' => $order->pharmacy_name, 'pharmacy_location' => $order->pharmacy_location,
            ])->values()) }},
        };
    </script>
    <script src="{{ URL::asset('/js/route-map-tools.js?v=1') }}"></script>
    <script src="{{ URL::asset('/js/route-offer-map.js?v=1') }}"></script>
    @endif
@endsection
