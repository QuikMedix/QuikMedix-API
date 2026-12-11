@extends('layouts.master')

@section('title') {{$title}} @endsection

@section('headerCss')
    <!-- Responsive Table css -->
    <link href="{{ URL::asset('/libs/rwd-table/rwd-table.min.css')}}" rel="stylesheet" type="text/css" /> <!-- Bootstrap Css -->
    <style>
        #add_rx {
            display: flex;
            cursor:pointer;
        }
        .rx-field {
            margin-bottom:10px;
        }
        .remove-rx {
            color:red;
            font-size:20px;
            cursor:pointer;
            margin-top: 7px;
        }
    </style>
@endsection
@section('content')
 <!-- start page title -->

                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                            <div class="card-body">
                                    <form method="post" enctype="multipart/form-data">
                                        @csrf
                                        <input type="hidden" name="save" value="1">
                                        <x-form-errors />
                                        @if($alert!='') 
                                            <div class="alert alert-danger" role="alert">{{ $alert }}</div>
                                        @endif
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Name Tariff Plan</label>
                                            <div class="col-sm-10">
                                                <input type="text" class="form-control" required name="name" value="{{$plan->name}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Monthly Order Rate</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="1" min="1" class="form-control" required name="order_rate" value="{{$plan->order_rate}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Default Tariff</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff" value="{{$plan->tariff}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Markup Time Next Day</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_next_day" value="{{$plan->tariff_next_day}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Markup Time Same Day</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_same_day" value="{{$plan->tariff_same_day}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Markup Time Asap</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_asap" value="{{$plan->tariff_asap}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Markup Time After Hours</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_after_hours" value="{{$plan->tariff_after_hours}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Markup Delivery With Fridge</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_fridge" value="{{$plan->tariff_fridge}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Second Area</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_area2" value="{{$plan->tariff_area2}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Third Area</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_area3" value="{{$plan->tariff_area3}}">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Far Area</label>
                                            <div class="col-sm-10">
                                                <input type="number" step="0.01" min="0" class="form-control" required name="tariff_area_more" value="{{$plan->tariff_area_more}}">
                                            </div>
                                        </div>
                                        @if($priceTableReady)
                                        <hr>
                                        <h4 class="card-title" id="price-table">Delivery prices by service and destination (USD)</h4>
                                        <p class="text-muted mb-2">Each price is the whole standard delivery fee for a QuikMedix driver: the area prices and the Next Day, Same Day and ASAP markups above are not added to it.
                                            A delivery address in Manhattan is the first row and one in Brooklyn, Queens, the Bronx or Staten Island the second, whatever the mileage. Outside the city the driving distance from the pharmacy that hands over the package decides, and exactly 50 miles is still the nearer row.
                                            The service price is charged for the first attempt. Each time the driver has to go back, the 2nd attempt or 3rd attempt price of the row is added once, whatever the service; an attempt after the third costs what the third does.
                                            A refrigerated package still adds the fridge markup above, After Hours orders keep the area price and the After Hours markup, and co-pays are never part of the delivery fee.</p>
                                        <div class="table-responsive">
                                            <table class="table table-bordered mb-2" style="max-width: 1080px;">
                                                <thead><tr><th>Destination</th>@foreach(\App\Support\PriceTable::COLUMNS + \App\Support\PriceTable::ATTEMPTS as $service)<th style="width: 150px;">{{ $service }}</th>@endforeach</tr></thead>
                                                <tbody>
                                                    @foreach(\App\Support\PriceTable::ROWS as $row => $destination)
                                                    <tr>
                                                        <td>{{ $destination }}</td>
                                                        @foreach(\App\Support\PriceTable::COLUMNS + \App\Support\PriceTable::ATTEMPTS as $column => $service)
                                                        <td><div class="input-group"><div class="input-group-prepend"><span class="input-group-text">$</span></div><input type="number" step="0.01" min="0" max="9999.99" class="form-control" required name="price_table[{{ $row }}][{{ $column }}]" value="{{ number_format($priceTable[$row][$column], 2, '.', '') }}" aria-label="{{ $service }}, {{ $destination }}" @disabled(! $canPrice)></div></td>
                                                        @endforeach
                                                    </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                        @unless($priceTableSaved)<p class="text-muted">These are the standard prices. They are not saved on this plan yet.</p>@endunless
                                        <div class="form-check mb-2">
                                            <input type="hidden" name="price_table_active" value="0" @disabled(! $canPrice)>
                                            <input class="form-check-input" type="checkbox" id="price_table_active" name="price_table_active" value="1" @checked($priceTableActive) @disabled(! $canPrice)>
                                            <label class="form-check-label font-weight-bold" for="price_table_active">Price the pharmacies on this plan by this table</label>
                                            <span class="badge badge-{{ $priceTableActive ? 'success' : 'secondary' }} ml-2" id="price-table-state">{{ $priceTableActive ? 'In use' : 'Not in use' }}</span>
                                        </div>
                                        @unless($canPrice)<p class="text-muted">Only a Super Admin changes these prices.</p>@endunless

                                        @if($planPharmacies->isNotEmpty())
                                        <h5 class="mt-3">Pharmacies on this plan: the price in force for each, and where it comes from</h5>
                                        <div class="table-responsive">
                                            <table class="table table-striped mb-2" id="plan-pharmacies">
                                                <thead><tr><th>Pharmacy</th><th>Priced by</th><th>Prices in force</th></tr></thead>
                                                <tbody>
                                                    @foreach($planPharmacies as $pharmacy)
                                                    <tr data-pharmacy="{{ $pharmacy->id }}" data-priced-by="{{ $pharmacy->own === [] ? 'table' : 'own' }}">
                                                        <td><a href="/pharmacys/edit/{{ $pharmacy->id }}">{{ $pharmacy->name }}</a></td>
                                                        @if($pharmacy->own === [])
                                                        <td><span class="badge badge-success">This table</span>@unless($priceTableActive) <span class="text-muted">once it is switched on</span>@endunless</td>
                                                        <td>The prices above. Refrigerated: +${{ number_format($pharmacy->fridge['amount'], 2) }} <span class="text-muted">({{ $pharmacy->fridge['from'] === 'pharmacy' ? "the pharmacy's own" : 'plan' }})</span>.</td>
                                                        @else
                                                        <td><span class="badge badge-warning">Its own prices</span><div class="small text-muted">The table does not apply to it. Clear its own area prices and markups on the pharmacy's page to move it to the table.</div></td>
                                                        <td>
                                                            @foreach($pharmacy->pieces as $piece)<span class="d-inline-block mr-3">{{ $piece['label'] }}: <strong>${{ number_format($piece['amount'], 2) }}</strong> <span class="{{ $piece['from'] === 'pharmacy' ? 'text-danger' : 'text-muted' }}">({{ $piece['from'] === 'pharmacy' ? "pharmacy's own" : 'plan' }})</span></span>@endforeach
                                                            <div class="small text-muted">A delivery costs the area price plus the markup of its service, as before.</div>
                                                        </td>
                                                        @endif
                                                    </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                        @if($canPrice && ! $priceTableActive && $planPharmacies->contains(fn ($pharmacy) => $pharmacy->own !== []))
                                        <div class="form-check mb-2">
                                            <input class="form-check-input" type="checkbox" id="conflicts_seen" name="conflicts_seen" value="1">
                                            <label class="form-check-label" for="conflicts_seen">I have seen which pharmacies keep their own prices</label>
                                        </div>
                                        @endif
                                        @endif
                                        @endif
                                        <button type="submit" style="margin-top:10px;" class="btn btn-primary">Save</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <!-- end col -->
                    </div>
                    <!-- end row -->

@endsection

@section('footerScript')
   
@endsection