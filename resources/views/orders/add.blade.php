@extends('layouts.master')

@section('title') Add Order @endsection

@section('headerCss')
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<link href="/css/ion.rangeSlider.min.css" rel="stylesheet" />
<style>
.select2-container--default .select2-selection--multiple .select2-selection__choice__display {
    padding-left: 15px;
    padding-right: 0px;
}
.select2-container .select2-selection--multiple .select2-search__field {
    color: rgb(51, 51, 51);
    font-family: inherit;
    font-size: inherit;
    margin-top: 9px;
    margin-left: 0px;
}
.select2-container .select2-selection--multiple .select2-selection__rendered {
    padding: 2px 6px !important;
}
[type="date"]::-webkit-calendar-picker-indicator {
  color: transparent;
  opacity: 1;
  background: url(https://cdn1.iconfinder.com/data/icons/cc_mono_icon_set/blacks/16x16/calendar_2.png) no-repeat center;
  background-size: contain;
  filter: opacity(0.5) drop-shadow(0 0 0 blue);
}
#add_rx {
    display: flex;
    cursor:pointer;
}
.rx-field {
    margin-bottom:10px;
}
.remove-rx {
    color: #ff5200;
    font-size: 13px;
    cursor: pointer;
}
.rx-items {
  margin: 0;
  padding: 0;
}
.rx-items .form-control {
  font-size: 10px;
  padding-right: 5px;
}
.rx-items .rx-field {
  padding: 2px;
}
.btn-check:active+.btn-outline-primary, .btn-check:checked+.btn-outline-primary, .btn-outline-primary.active, .btn-outline-primary.dropdown-toggle.show, .btn-outline-primary:active {
    color: #fff;
    background-color: #c90016;
    border-color: #c90016;
}
.btn-check {
    position: absolute;
    clip: rect(0,0,0,0);
    pointer-events: none;
}
.form-check {
    cursor:pointer;
    display: block;
    min-height: 1.21875rem;
    padding-left: 1.5em;
    margin-bottom: 0;
}
.form-switch-md {
    padding-left: 2.5rem;
    min-height: 24px;
    line-height: 24px;
}
.form-check-input {
    width: 1em;
    height: 1em;
    margin-top: 0.25em;
    vertical-align: top;
    background-color: #fff;
    background-repeat: no-repeat;
    background-position: center;
    background-size: contain;
    border: 1px solid #adb5bd;
    -webkit-appearance: none;
    -moz-appearance: none;
    appearance: none;
    -webkit-print-color-adjust: exact;
    color-adjust: exact;
    -webkit-transition: background-color .15s ease-in-out,background-position .15s ease-in-out,border-color .15s ease-in-out,-webkit-box-shadow .15s ease-in-out;
    transition: background-color .15s ease-in-out,background-position .15s ease-in-out,border-color .15s ease-in-out,-webkit-box-shadow .15s ease-in-out;
    transition: background-color .15s ease-in-out,background-position .15s ease-in-out,border-color .15s ease-in-out,box-shadow .15s ease-in-out;
    transition: background-color .15s ease-in-out,background-position .15s ease-in-out,border-color .15s ease-in-out,box-shadow .15s ease-in-out,-webkit-box-shadow .15s ease-in-out;
}
.form-check-input:checked[type=checkbox] {
    background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3e%3cpath fill='none' stroke='%23fff' stroke-linecap='round' stroke-linejoin='round' stroke-width='3' d='M6 10l3 3l6-6'/%3e%3c/svg%3e");
}
.form-switch .form-check-input:checked {
    background-position: right center;
    background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='-4 -4 8 8'%3e%3ccircle r='3' fill='%23fff'/%3e%3c/svg%3e");
}
.form-check-input:checked {
    background-color: #c90016;
    border-color: #c90016;
}
.form-switch .form-check-input {
    width: 2em;
    background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='-4 -4 8 8'%3e%3ccircle r='3' fill='rgba%280, 0, 0, 0.25%29'/%3e%3c/svg%3e");
    background-position: left center;
    border-radius: 2em;
    -webkit-transition: background-position .15s ease-in-out;
    transition: background-position .15s ease-in-out;
}
.form-switch-md .form-check-input {
    width: 40px;
    height: 20px;
    position: relative;
}
.irs-hidden-input {
    position: absolute !important;
    display: block !important;
    top: 0 !important;
    left: 0 !important;
    width: 0 !important;
    height: 0 !important;
    font-size: 0 !important;
    line-height: 0 !important;
    padding: 0 !important;
    margin: 0 !important;
    overflow: hidden;
    outline: none !important;
    z-index: -9999 !important;
    background: none !important;
    border-style: solid !important;
    border-color: transparent !important;
}
.irs--square .irs-from, .irs--square .irs-to, .irs--square .irs-single {
    font-size: 12px;
    background-color: #c90016;
}
.irs--square .irs-bar {
    top: 29px;
    height: 8px;
    background-color: #c90016;
}
.irs--square .irs-handle {
    border: 3px solid #c90016;
    border-radius: 50%;
}
.datepicker table tr td.disabled.day {
    color: #adb5bd;
    opacity: 0.6;
}
</style>
@endsection

@section('content')
 <!-- start page title -->
                    <div class="row">

                   
                    </div>
                    <!-- end page title -->

                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-body">
									<div class="row">
                                        <div class="col-12">
                                            <h5 class="qm-section-title">New Order</h5>
                                        </div>
                                    </div>									
                                    <form method="post" enctype="multipart/form-data" id="form">
                                        @csrf
                                        <input type="hidden" name="save" value="1">
                                        @if($alert!='') 
                                            <div class="alert alert-danger" role="alert">{{ $alert }}</div>
                                        @endif
                                        @if($errors->any())
                                            <div class="alert alert-danger" role="alert">
                                                <b>The order was not saved:</b>
                                                <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                                            </div>
                                        @endif
							<div class="row">
                                <div class="col-5">
										<h5 class="qm-section-title" style="margin-bottom: 24px;"><i class="mdi mdi-information-outline"></i> Details</h5>
                                           <div class="row">
                                             <div class="col-8">
                                                <div id="users-b">
                                                    <select id="select-state" placeholder="Customer..." name="user">
                                                        <option value="">Customer...</option>
                                                        @foreach($users as $user)
                                                            @if((request()->has('patient') && request()->query('patient')==$user->id) || old('user')==$user->id)
                                                            <option value="{{ $user->id }}" selected>{{ $user->name }} {{ $user->last_name }} - {{ $user->phone }}</option>
                                                            @else
                                                            <option value="{{ $user->id }}">{{ $user->name }} {{ $user->last_name }} - {{ $user->phone }}</option>
                                                            @endif
                                                        @endforeach
                                                    </select>
                                                </div>
                                            </div>
											<div class="col-4">                                         
                                            <div style="float: right;">  
                                                <div class="form-check form-switch form-switch-md mr-4" dir="ltr">
                                                    <input type="checkbox" class="form-check-input" id="swith_family_id">
													<label class="form-check-label" for="swith_family_id" style="padding: 3px;">Family</label>
                                                </div>                                               
											</div>
											</div>
											<div class="col-12" style="margin-bottom: 20px;">
											    <select id="family_id" name="family_id" class="form-control" style="display:none;">
                                                    <option value="">Select Family Member...</option>
                                                </select>
											</div>										
											   
												
											
											<div class="col-sm-4" style="margin-bottom: 20px;">
                                                    <small>Count bags</small>
                                                    <input type="number" min="1" max="10" name="count_bags" class="form-control" value="{{ old('count_bags', 1) }}">
                                            </div>
											<div class="col-sm-4" style="margin-bottom: 20px;">
                                                <small>Co-pay ($)</small>
                                                <input type="number" min="0" step="0.01" class="form-control" name="copay" placeholder="Co-pay" value="{{ old('copay') }}">   
                                                <div style="padding: 5px 20px;" class="paidph">
                                                    <input class="form-check-input" type="checkbox" id="formCheck2" value="1" name="copay_paid_pharm">
                                                    <label class="form-check-label" for="formCheck2">Paid at the pharmacy</label>
                                                </div>                                                                                        
                                            </div>                                              
											<div class="col-sm-4" style="margin-bottom: 20px;padding-top: 22px;"> 
												<div style="float: right;">
                                                    <div class="form-check form-switch form-switch-md mr-4" dir="ltr">
                                                        <input type="checkbox" class="form-check-input" value="1" name="fridge" id="Fridge">
														<label class="form-check-label" for="Fridge" style="padding: 3px;">Fridge</label>
                                                    </div>
                                                    @if(\App\Actions\NotHome::ready())
                                                    <div class="mt-2" title="A customer who will not be home can ask in the app to have the order left at a spot they name and sign for">
                                                        <label for="unattended" class="form-label mb-0" style="font-size: 12px;">May be left unattended</label>
                                                        <select name="unattended" id="unattended" class="form-select form-select-sm" style="width: 100%; max-width: 190px;">
                                                            <option value="">By delivery option</option>
                                                            <option value="1">Yes, if the customer asks</option>
                                                            <option value="0">No, hand it to someone</option>
                                                        </select>
                                                    </div>
                                                    @endif
                                                    @if(\App\Actions\CustomerIdCheck::ready())
                                                    <div class="form-check form-switch form-switch-md mr-4 mt-2" dir="ltr" title="The driver scans the customer's ID and takes a picture of the front of it before handing the order over">
                                                        <input type="checkbox" class="form-check-input" value="1" name="id_check" id="id_check">
                                                        <label class="form-check-label" for="id_check" style="padding: 3px;">ID check</label>
                                                    </div>
                                                    @endif
                                                </div>
                                            </div>
											
											<div class="col-sm-6">
                                                <small>Delivery options</small>
                                                <select name="delivery_method" placeholder="Delivery options" class="form-control" required>
                                                    <option value="">Delivery options...</option>
                                                    @foreach($delivery_methods as $delivery_method)
                                                        <option value="{{ $delivery_method->id }}" @selected(old('delivery_method') == $delivery_method->id)>{{ $delivery_method->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="col-sm-6">
                                                <small>Preferred delivery time</small>
                                                <select name="delivery_time" placeholder="Preferred delivery time" class="form-control" required>
                                                    <option value="">Preferred delivery time...</option>
                                                    @foreach($delivery_times as $delivery_time)
                                                        <option value="{{ $delivery_time->id }}" @selected(old('delivery_time') == $delivery_time->id)>{{ $delivery_time->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="col-sm-12 mt-4">
                                                <small>Delivery Date </small>
                                                <div class="input-group">
                                                    <input type="text" name="delivery_date" class="form-control" placeholder="mm/dd/yyyy" data-date-format="mm/dd/yyyy" data-date-start-date="0d" data-date-end-date="+14d" data-provide="datepicker" data-date-autoclose="true">
                                                    <span class="input-group-text"><i class="mdi mdi-calendar"></i></span>
                                                </div>
                                            </div>
                                            <div class="col-sm-6 mt-4">
                                                <small>Delivery Time Frame (Test)</small> 

                                            </div>
                                            <div class="col-6 mt-4">                                         
                                                <div style="float: right;">
                                                    <div class="form-check form-switch form-switch-md" dir="ltr">
                                                        <input type="checkbox" class="form-check-input" id="swith_time_id" checked>
                                                        <small class="form-check-label" for="swith_time_id" style="padding: 3px;">Any time delivery</small>
                                                    </div>                                               
                                                </div>
											</div>
                                            <div class="col-sm-12 mt-4">                                                
                                                <input type="text" style="display:none;" name="delivery_time_range" id="range_10">
                                            </div>                                          
									</div>
							    </div>
								<div class="col-7">
                                    <h5 class="qm-section-title" style="margin-bottom: 24px;"><i class="mdi mdi-package-variant-closed"></i> Order Items</h5>
                                    <div class="row">                                            
                                        <div class="col-sm-12 rx-list">
                                            @foreach(old('rx_id', ['']) as $i => $rx_value)
                                            <div class="rx-row col-sm-12 row rx-items">
                                                <div class="col-sm-3 rx-field">
                                                    <small>RX#</small>
                                                    <input type="text" maxlength="15" placeholder="" name="rx_id[]" class="form-control" value="{{ $rx_value }}" required>
                                                </div>
                                                <div class="col-sm-2 rx-field">
                                                    <small>Rf#</small>
                                                    <input type="text" maxlength="4" pattern="\d{1,4}" title="Up to 4 digits" placeholder="" name="rf_id[]" class="form-control" value="{{ old('rf_id.'.$i) }}">
                                                </div>
                                                <div class="col-sm-2 rx-field">
                                                    <small>Qty</small>
                                                    <input type="number" value="{{ old('rx_count.'.$i, 1) }}" min="1" name="rx_count[]" class="form-control">
                                                </div>
                                                <div class="col-sm-3 rx-field">
                                                    <small>Date</small>
                                                    <input type="date" placeholder="Date" name="rx_date[]" class="form-control" value="{{ old('rx_date.'.$i) }}">
                                                </div>
                                                @if($i > 0)<div class="rx-field" style="position: absolute;right: 3px;top: 0px;"><i class="fas fa-eye-slash remove-rx"></i></div>@endif
                                            </div>
                                            @endforeach
                                        </div>                                            
                                        <div class="col-sm-12"  style="margin: 24px 0">
                                            <div id="add_rx2"> 	
                                            <button type="button" class="btn btn-secondary btn-sm btn-block waves-effect">Add RX <i class="fas fa-plus-circle" style="font-size:12px;"></i> </button>
                                            </div>
                                        </div>
                                    </div>
                                    <h5 class="qm-section-title" style="margin-bottom: 24px;"><i class="mdi mdi-alert-outline"></i> Special instructions</h5>
                                    <div class="col-sm-12" >
                                        <textarea class="form-control" name="special_instructions" rows="3" maxlength="1000">{{ old('special_instructions') }}</textarea>
                                    </div>
                                    <div class="col-sm-12" style="margin: 20px 0;text-align: center;">
                                        <input type="radio" class="btn-check" value="1" name="type_driver" id="success-outlined" autocomplete="off" @checked(old('type_driver', '1') == '1')>
                                        <label class="btn btn-outline-primary" for="success-outlined">QuikMedix driver</label>
                                        <input type="radio" class="btn-check" value="2" name="type_driver" id="danger-outlined" autocomplete="off" @checked(old('type_driver') == '2')>
                                        <label class="btn btn-outline-primary" for="danger-outlined">Pharmacy driver</label>
                                    </div>
                                    <div class="col-sm-12 drivers-list" style="display:none;">
                                        <select class="select-state" placeholder="Select Driver..." name="driver">
                                            <option value="">Select Driver...</option>
                                            @foreach($drivers as $driver)
                                                <option value="{{ $driver->id }}">{{ $driver->name }}, {{ $driver->phone }}, {{ $driver->car_info }}</option>
                                            @endforeach
                                        </select>
                                    </div>										
								</div>	
					        </div>
										
															
                                        <div class="mb-3 mt-3 float-right text-center text-black" style="background: #deeeff;width: 280px;max-width: 100%;padding: 8px 14px;border-radius: 8px;box-shadow: 0 -3px 31px 0 rgb(0 0 0 / 5%), 0 6px 20px 0 rgb(201 0 22 / 20%);border: solid 1px #ffffff;">
                                            <h5 class="mb-0">Cost <span class="badge bg-dark text-light" id="tariff" data-state="idle">—</span></h5>
                                            <div id="tariff-detail" class="small mt-1" style="line-height: 1.3;" aria-live="polite"></div>
                                            <button type="button" id="tariff-retry" class="btn btn-sm btn-dark mt-1" hidden>Try again</button>
                                            <div class="extra_charge" style="display:none;"> 
                                                <span class="badge bg-warning text-black">Custom tariff</span>
                                                <span class="badge bg-light">Extra charge to driver</span> 
                                                <div class="input-group">
                                                    <div class="input-group-text">$</div>
                                                    <input type="number" step="0.01" value="0" class="form-control" name="extra_charge_driver">
                                                </div>
                                            </div>
                                            <span class="badge bg-light">Test Mode</span> 
                                            <!-- <b id="tariff">(Teriff: $ <b>{{$pharmacy->tariff}}</b>)</b> -->
                                        </div>	
									
                                    
                                    <div class="mt-5 text-center py-2">  <button type="submit" class="btn btn-outline-dark waves-effect waves-light" style="min-width: 350px;">Submit <i class="fas fa-arrow-alt-circle-right"></i></button></div>
                                    

                                    
                                    </form>
                                </div>
                            </div>
                        </div>
                        <!-- end col -->
                    </div>
                    <!-- end row -->
                    
                    <script type='text/javascript'>
                    function insertAfter(parent, node, referenceNode) {
                        parent.insertBefore(node, referenceNode.nextSibling);
                    }
                    var listMed = `<option value="">Select Medicine...</option>
                                    @foreach($medicines as $medicine)
                                        <option value="{{ $medicine->id }}">{{ $medicine->name }}</option>
                                    @endforeach`;
                    function changeCountInput(element) {
                        if(element.value>=1) {
                            var lengt = document.getElementsByClassName('medication').length;
                            while (lengt!=element.value) {
                                if(lengt>element.value) {
                                    document.getElementsByClassName('medication')[lengt-1].remove();
                                } else {
                                    let divFirst = document.createElement('div');
                                    divFirst.classList.add('form-group','row','medication');
                                    divFirst.innerHTML = '<label for="example-text-input" class="col-sm-2 col-form-label">Select Medicine '+(lengt+1)+'</label><div class="col-6 pr-0"><select id="select-state'+(lengt+1)+'" required placeholder="Select Medicine..." name="medicine_id[]">'+listMed+'</select></div><div class="col-2"><input type="text" class="form-control" name="dosage[]" placeholder="Dosage..."></div><div class="col-2"><input type="number" min="1" class="form-control" name="count_medicine[]" value="1"></div>';
                                    document.getElementById('medications').append(divFirst);
                                    $('#select-state'+(lengt+1)).selectize({
                                        create: true,
                                        sortField: 'text'
                                    });
                                }
                                lengt = document.getElementsByClassName('medication').length;
                            }
                        }
                    }
                    </script>
@endsection

@section('footerScript')
<script src="{{ URL::asset('/js/bootstrap-datepicker.min.js')}}"></script>
<script src="{{ URL::asset('/js/select2.min.js')}}"></script>
<script src="{{ URL::asset('/libs/rwd-table/rwd-table.min.js')}}"></script>
<script src="{{ URL::asset('/js/ion.rangeSlider.min.js')}}"></script>

<script src="{{ URL::asset('/js/order-quote.js?v=1') }}"></script>
<script>
    // The Cost box asks the server for the fee as soon as the page is ready, on its own, whatever the rest of the page's script does.
    (function () {
        function start() { OrderQuote.start(document, window, { url: '/orders/{{ $pharmacy->id }}/quote', orderId: '' }); }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
    }());
</script>
<script type='text/javascript'>
    $("#range_10").ionRangeSlider({
        type:"double",
        skin:"square",
        grid:!0,
        drag_interval:true,
        min_interval:3,
        max_interval:3,
        disable: true,
        from:0,
        to:3,
        values:[@foreach($time_ranges as $time) "{{$time}}", @endforeach]
    });
    $("#swith_time_id").on("change",function(){
        let my_range = $("#range_10").data("ionRangeSlider");
        if(this.checked) {
            my_range.update({
                disable: true
            });
        } else {
            my_range.update({
                disable: false,
                from:0,
                to:3
            });
        }
    });
    var tariff_pharmacy = parseFloat("{{$pharmacy->tariff}}");
    var tariff_next_day = parseFloat("{{$pharmacy->tariff_next_day}}");
    var tariff_same_day = parseFloat("{{$pharmacy->tariff_same_day}}");
    var tariff_asap = parseFloat("{{$pharmacy->tariff_asap}}");
    var tariff_after_hours = parseFloat("{{$pharmacy->tariff_after_hours}}");
    var tariff_patient = parseFloat("");
    var count_bags = 1;
    var type_driver = 1;
    var tariff_time;
    $('select[name="user"]').on('change',function(){
        $.post(location.href, { _token: $('input[name="_token"]').val(), user_id: this.value }).done(function( data ) {
            data=JSON.parse(data);
            if(data.message=="OK") {
                tariff_patient=parseFloat(data.tariff);
                calc_tariff();
            } else {
                console.log("Error");
            }
        });
    });
    $('select[name="delivery_time"]').on('change',function(){
        calc_tariff();
    });
    $('input[name="count_bags"]').on('change',function(){
        calc_tariff();
    });
    // The fee itself comes from the server (order-quote.js). What is left here shows or hides the extra charge.
    function calc_tariff() {
        tariff_time = $('select[name="delivery_time"] option:selected').val();
        count_bags = parseFloat($('input[name="count_bags"]').val());
        type_driver = $('input[name="type_driver"]:checked').val()
        if(type_driver=="1") {
            if(tariff_patient>0){
                $(".extra_charge").hide();
                if(tariff_time=="1"){
                } else if (tariff_time=="2") {
                } else if (tariff_time=="3") {
                } else if (tariff_time=="4") {
                } else {
                }
            } else {
                if(tariff_time=="1"){
                    $(".extra_charge").hide();
                } else if (tariff_time=="2") {
                    $(".extra_charge").show();
                } else if (tariff_time=="3") {
                    $(".extra_charge").show();
                } else if (tariff_time=="4") {
                    $(".extra_charge").show();
                } else {
                }
            }
        } else {
        }
    }
$('.js-example-basic-multiple').select2({
  placeholder: 'Enter RX ID',
  tags: true
});
$(document).on('keypress', '.select2-search__field', function () {
    $(this).val($(this).val().replace(/[^\d].+/, ""));
    if ((event.which < 48 || event.which > 57)) {
      event.preventDefault();
    }
});
$('#add_rx2').on('click',function() {
    $('.rx-list').append('<div class="rx-row col-sm-12 row rx-items"><div class="col-sm-3 rx-field"><small>RX#</small><input type="text" maxlength="15" placeholder="" name="rx_id[]" class="form-control" required></div><div class="col-sm-2 rx-field"><small>Rf#</small><input type="text" maxlength="4" pattern="\\d{1,4}" title="Up to 4 digits" placeholder="" name="rf_id[]" class="form-control"></div><div class="col-sm-2 rx-field"><small>Qty</small><input type="number" value="1" min="1" name="rx_count[]" class="form-control"></div><div class="col-sm-3 rx-field"><small>Date</small><input type="date" placeholder="Date" name="rx_date[]" class="form-control"></div><div class="rx-field"  style="position: absolute;right: 3px;top: 0px;"><i class="fas  fa-eye-slash remove-rx"></i></div></div>');
});
$('body').on('click','.remove-rx', function() {
    $(this).parent().parent('.rx-row').remove();
});
$('input[name="type_driver"]').on('change',function(){
    calc_tariff();
    if($(this).val()==2) {
        $(".drivers-list").show(100);
    } else {
        $('select[name="driver"]').selectize()[0].selectize.clear()
        $(".drivers-list").hide(100);
    }
});
$('#select-state').on("change",function(){
    var id = $(this).val();
    $.get("/patients/"+id+"/family", function( data ) {
        $("#family_id").html(data);
    });
});
$( document ).ready(function() {
    if($('#select-state').val()!='') {
        var id = $('#select-state').val();
        $.get("/patients/"+id+"/family", function( data ) {
            $("#family_id").html(data);
        });
    }
});
$("#swith_family_id").on("change",function(){
    if(this.checked) {
        $("#family_id").show(100);
    } else {
        $("#family_id").hide(100);
        $("#family_id").val("").change();
    }
});
</script>
@endsection
