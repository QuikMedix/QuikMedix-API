@extends('layouts.master')

@section('title') Tariff Map @endsection

@section('headerCss')
<link href="/leaflet/leaflet.css" rel="stylesheet" type="text/css">
<style>
    .bg_tariff {
        transform: none !important;
        z-index: 0 !important;
    }
    .leaflet-map-pane svg {
        z-index: 1 !important;
    }
</style>
@endsection

@section('content')
 <!-- start page title -->
                    
                    <div class="row mb-4">
                        <div class="col-12">
                            <div  class="card-title-5">
                                <div class="row">
                                    <div class="col-8">
                                        <h4 class="mt-2"><i class="mdi mdi-medical-bag"></i> {{$pharmacy->name}} - <i class="mdi mdi-google-maps"></i> {{$pharmacy->address}}</h4> 
                                    </div> 
                                    <div class="col-4 text-right">
                                    @if((Auth::user()->can('admin')))
                                        <a href="/billing/{{ $pharmacy->id }}"><button type="button" class="btn btn-outline-dark waves-effect waves-light">Billing</button></a>
                                        <a href="/pharmacys/edit/{{ $pharmacy->id }}"><button type="button" class="btn btn-outline-dark waves-effect waves-light">Edit</button></a>                    
                                    @endif   
                                    </div>  
                                </div>                                            
                            </div>
                        </div>    
                    </div>
                  
                    
                    <!-- end page title -->

                    @if($priceTable !== null || $ownPrices !== [])
                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-body" id="price-table-in-force">
                                    @if($priceTable !== null)
                                    <h4 class="card-title">Delivery prices in force: the price table of plan {{ $pharmacy_plan->name }}</h4>
                                    <p class="text-muted mb-2">A delivery by a QuikMedix driver costs the price below for its destination and service. If the driver has to go back, the 2nd attempt or 3rd attempt price is added once for each further attempt, whatever the service. The areas on the map no longer set that price; they still set the After Hours price and the price for the pharmacy's own driver.</p>
                                    <div class="table-responsive">
                                        <table class="table table-bordered mb-0" style="max-width: 980px;">
                                            <thead><tr><th>Destination</th>@foreach(\App\Support\PriceTable::COLUMNS + \App\Support\PriceTable::ATTEMPTS as $service)<th>{{ $service }}</th>@endforeach</tr></thead>
                                            <tbody>
                                                @foreach(\App\Support\PriceTable::ROWS as $row => $destination)
                                                <tr><td>{{ $destination }}</td>@foreach(\App\Support\PriceTable::COLUMNS + \App\Support\PriceTable::ATTEMPTS as $column => $service)<td>${{ number_format($priceTable[$row][$column], 2) }}</td>@endforeach</tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @else
                                    <h4 class="card-title">Delivery prices in force: {{ $pharmacy->name }}'s own prices</h4>
                                    <p class="text-muted mb-0">Plan {{ $pharmacy_plan->name }} has a price table in use, but this pharmacy has prices of its own
                                        ({{ collect($ownPrices)->map(fn ($amount, $field) => \App\Support\PriceTable::REPLACED[$field].' $'.number_format($amount, 2))->implode(', ') }}), so it keeps the area prices and markups shown on the map.
                                        Clear them on the pharmacy's page to price it by the table.</p>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                    @endif
                    <div class="row">
                        <div class="col-xl-12 col-sm-12">
                            <div class="card">
                                <div class="card-body">
                                    <form method="GET" class="mb-2">
                                        <label for="time_delivery">Time Delivery</label>
                                        <select name="time_delivery" id="time_delivery" class="form-control">
                                            <option value="1" @if(request()->has('time_delivery') && request()->query('time_delivery')=='1'){{"selected"}}@endif>Next day delivery</option>
                                            <option value="2" @if(request()->has('time_delivery') && request()->query('time_delivery')=='2'){{"selected"}}@endif>Same day delivery</option>
                                            <option value="3" @if(request()->has('time_delivery') && request()->query('time_delivery')=='3'){{"selected"}}@endif>ASAP Delivery</option>
                                            <option value="4" @if(request()->has('time_delivery') && request()->query('time_delivery')=='4'){{"selected"}}@endif>After Hours</option>
                                        </select>
                                    </form>
                                    <div id="map" style="height: 600px;width: 100%;"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- end row -->  
@endsection

@section('footerScript')
<script src="/leaflet/leaflet.js"></script>
<script>
    var map;
    var tariff = {
        "tariff_default":@if(!empty($pharmacy->tariff)){{number_format($pharmacy->tariff ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff ?? 0,2)}}@endif,
        "tariff_next_day":@if(!empty($pharmacy->tariff_next_day)){{number_format($pharmacy->tariff_next_day ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff_next_day ?? 0,2)}}@endif,
        "tariff_same_day":@if(!empty($pharmacy->tariff_same_day)){{number_format($pharmacy->tariff_same_day ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff_same_day ?? 0,2)}}@endif,
        "tariff_asap":@if(!empty($pharmacy->tariff_asap)){{number_format($pharmacy->tariff_asap ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff_asap ?? 0,2)}}@endif,
        "tariff_after_hours":@if(!empty($pharmacy->tariff_after_hours)){{number_format($pharmacy->tariff_after_hours ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff_after_hours ?? 0,2)}}@endif,
        "tariff_area2":@if(!empty($pharmacy->tariff_area2)){{number_format($pharmacy->tariff_area2 ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff_area2 ?? 0,2)}}@endif,
        "tariff_area3":@if(!empty($pharmacy->tariff_area3)){{number_format($pharmacy->tariff_area3 ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff_area3 ?? 0,2)}}@endif,
        "tariff_area_more":@if(!empty($pharmacy->tariff_area_more)){{number_format($pharmacy->tariff_area_more ?? 0,2)}}@else{{number_format($pharmacy_plan->tariff_area_more ?? 0,2)}}@endif
    };
    var time_delivery = @if(request()->has('time_delivery')) '{{request()->query('time_delivery')}}' @else '1' @endif;
    var locationPharmasy = "{{ $pharmacy->location }}".split(',');
    var _myPolygon;
    var polygonsList=[];
    var labelsLoc=[];
    var kof = 0.05;
    @if(!empty($polygons))
    {{-- Names go into marker HTML, so they stay HTML-escaped; areas without a polygon are skipped. --}}
    var polygons = @json(collect($polygons)->filter(fn ($pol) => $pol->polygon !== '')->map(fn ($pol) => ['name' => e($pol->name), 'type' => e($pol->type), 'coord' => json_decode($pol->polygon)])->values());
    @endif
    const here = {
        apiKey:"{{config('app.hereApiKey')}}"
    }
    const style = 'normal.day';
    const hereTileUrl = `https://maps.hereapi.com/v3/base/mc/{z}/{x}/{y}/png?apiKey=${here.apiKey}&ppi=400`;
    var map2;
    $(document).ready(function(){
        $("#time_delivery").on("change",function(){
            $("#time_delivery").parent("form").submit();
        });
        var PharmasyLatlng = [Number(locationPharmasy[0]),Number(locationPharmasy[1])];
        map2 = L.map(document.getElementById("map")).setView(PharmasyLatlng, 10);
        L.tileLayer(hereTileUrl).addTo(map2);
        var marker = L.marker(PharmasyLatlng,{
            icon: customBG(),
        }).addTo(map2);
        marker = L.marker(PharmasyLatlng,{
            icon: customPharmasyIcon(),
        }).addTo(map2);
        for(let i = 0; i < polygons.length; i++) {
            drawPolygon2(polygons[i].coord,polygons[i].name,polygons[i].type);
        }
        $('.leaflet-pane.leaflet-overlay-pane svg').first().css('opacity',0);
        var blc = $('.leaflet-pane.leaflet-overlay-pane svg').first().clone();
        blc.css('opacity',1);
        $('.leaflet-pane.leaflet-marker-pane>svg').first().remove();
        $('.leaflet-pane.leaflet-marker-pane').append(blc);
        map2.on('zoom',function() {
            var blc = $('.leaflet-pane.leaflet-overlay-pane svg').first().clone();
            blc.css('opacity',1);
            $('.leaflet-pane.leaflet-marker-pane>svg').first().remove();
            $('.leaflet-pane.leaflet-marker-pane').append(blc);
            window.dispatchEvent(new Event('resize'));
        });
        map2.on('move',function() {
            var blc = $('.leaflet-pane.leaflet-overlay-pane svg').first().clone();
            blc.css('opacity',1);
            $('.leaflet-pane.leaflet-marker-pane>svg').first().remove();
            $('.leaflet-pane.leaflet-marker-pane').append(blc);
        });
    });
    function drawPolygon2(polygon,name,index=false) {
        var polygon2 = L.polygon(polygon, {
            fillColor: '#000',
            fillOpacity: 0.35,
            stroke: true,
            color: '#000',
            opacity: 0.8,
            weight: 2
        }).addTo(map2);
        var marker = L.marker(polygon2.getCenter(),{
            icon: customIcon(name,index),
        }).addTo(map2);
    }
    function customPharmasyIcon() {
        return L.divIcon({
            zIndexOffset: 100,
            iconSize: "auto",
            html:'<div style="width:50px;height:50px;position:relative;margin-left: -50%;margin-top: -50%;"><img alt="" src="/images/i011.svg" draggable="false" style="width:50px;height:50px;"></div>'
        });
    }
    function customIcon(text='',indexX) {
        if(time_delivery==='2') {
            var plus = tariff.tariff_same_day;
        } else if(time_delivery==='3') {
            var plus = tariff.tariff_asap;
        } else if(time_delivery==='4') {
            var plus = tariff.tariff_after_hours;
        } else {
            var plus = tariff.tariff_next_day;
        }
        if(indexX==='1') {
            var zindex = 101;
            var color = '#c90016';
            name = '$'+(tariff.tariff_default+plus);
            kof = 0.1;
        } else if(indexX==='2') {
            var zindex = 101;
            var color = '#29bbe3';
            name = '$'+(tariff.tariff_area2+plus);
            kof = 0.1;
        } else if(indexX==='3') {
            var zindex = 101;
            var color = '#ec536c';
            name = '$'+(tariff.tariff_area3+plus);
            kof = 0.1;
        } else {
            var zindex = 101;
            var color = '#5d656d';
            name = '$'+(tariff.tariff_area_more+plus);
            kof = 0.13;
        }
        return L.divIcon({
            zIndexOffset: 100,
            iconSize: "auto",
            html:'<div style="width:80px;height:80px;position:relative;margin-left: -50%;margin-top: -50%;"><div style="position: absolute;top: calc(50% - 10px);"><div style="display: block;width: 80px;text-align: center;"><div class="" aria-hidden="true" style="color: #fff;line-height: 20px;font-size: 19px;font-family: Arial;text-shadow: -1px -2px 0 #000, 1px -2px 0 #000, -1px 2px 0 #000, 2px 2px 0 #000;">'+name+'</div></div></div></div>'
        });
    }
    function customBG(){
        if(time_delivery==='2') {
            var plus = tariff.tariff_same_day;
        } else if(time_delivery==='3') {
            var plus = tariff.tariff_asap;
        } else if(time_delivery==='4') {
            var plus = tariff.tariff_after_hours;
        } else {
            var plus = tariff.tariff_next_day;
        }
        var name = '$'+(tariff.tariff_area_more+plus)
        var canvas = document.createElement("canvas");
        var fontSize = 67;
        canvas.setAttribute('width', 400);
        canvas.setAttribute('height', 400);
        var context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.strokeStyle = '#000';
        context.lineWidth = 4
        context.font = 'bold '+fontSize + 'px Arial';
        context.fillText(name, 0, fontSize);
        context.strokeText(name, 0, fontSize);
        return L.divIcon({
            zIndexOffset: 0,
            iconSize: "auto",
            className: "bg_tariff",
            html:'<div style="width:1800px;height:1800px;border-radius: 900px;outline: 2px solid #000;position:relative;margin-left:-25%;margin-top:-30%;background-size: 125px;background-image:url('+canvas.toDataURL("image/png")+');"></div>'
        });
    }
</script>
@endsection