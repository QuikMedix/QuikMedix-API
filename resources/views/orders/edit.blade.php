@extends('layouts.master')

@section('title') Edit Order @endsection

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
                                    <form method="post" enctype="multipart/form-data" id="form">
                                        @csrf
                                        <input type="hidden" name="save" value="1">
                                        @if($alert!='') 
                                            <div class="alert alert-danger" role="alert">{{ $alert }}</div>
                                        @endif
                                        <div class="form-group row">
                                            <label class="col-sm-2 col-form-label">Edit Order</label>
                                            <div class="col-sm-4">
                                                <input type="radio" class="btn-check" value="1" name="type_driver" id="success-outlined" autocomplete="off" {{ ($order->type_driver==1)?'checked':'' }}>
                                                <label class="btn btn-outline-primary" for="success-outlined">QuikMedix driver</label>
                                                <input type="radio" class="btn-check" value="2" name="type_driver" id="danger-outlined" autocomplete="off" {{ ($order->type_driver==2)?'checked':'' }}>
                                                <label class="btn btn-outline-primary" for="danger-outlined">Pharmacy driver</label>
                                            </div>
                                            <div class="col-sm-5 row">
                                                <div class="col-sm-5 d-flex">
                                                    <label for="example-text-input" class="col-form-label">Fridge</label>
                                                    <div class="form-check form-switch form-switch-md ml-4" dir="ltr">
                                                        <input type="checkbox" class="form-check-input" value="1" name="fridge" id="fridge" {{ ($order->fridge>0)?'checked':'' }}>
                                                    </div>
                                                </div>
                                                @if(\App\Actions\NotHome::ready())
                                                @php $unattended = DB::table('orders')->where('id', $order->id)->value('unattended'); @endphp
                                                <div class="col-sm-12 d-flex order-last mt-2" title="A customer who will not be home can ask in the app to have the order left at a spot they name and sign for">
                                                    <label for="unattended" class="col-form-label">May be left unattended</label>
                                                    <select name="unattended" id="unattended" class="form-select ml-4" style="max-width: 230px;">
                                                        <option value="" @selected($unattended === null)>By delivery option</option>
                                                        <option value="1" @selected($unattended !== null && (int) $unattended === 1)>Yes, if the customer asks</option>
                                                        <option value="0" @selected($unattended !== null && (int) $unattended === 0)>No, hand it to someone</option>
                                                    </select>
                                                </div>
                                                @endif
                                                @if(\App\Actions\CustomerIdCheck::ready())
                                                <div class="col-sm-12 d-flex order-last mt-2" title="The driver scans the customer's ID and takes a picture of the front of it before handing the order over">
                                                    <label for="id_check" class="col-form-label">ID check</label>
                                                    <div class="form-check form-switch form-switch-md ml-4" dir="ltr">
                                                        <input type="hidden" name="id_check" value="0">
                                                        <input type="checkbox" class="form-check-input" value="1" name="id_check" id="id_check" @checked((\App\Actions\CustomerIdCheck::of((int) $order->id)->id_check ?? 0) == 1)>
                                                    </div>
                                                </div>
                                                @endif
                                                <div class="col-sm-7 d-flex">
                                                    <label for="example-text-input" class="col-form-label w-100">Count bags</label>
                                                    <input type="number" min="1" max="10" name="count_bags" class="form-control ml-4" value="{{ $order->count_bags }}">
                                                </div>
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Select Patient</label>
                                            <div class="col-sm-4">
                                                <div id="users-b">
                                                    <small>Patient</small>
                                                    <select id="select-state" placeholder="Customer..." name="user">
                                                        <option value="">Customer...</option>
                                                        @foreach($users as $user)
                                                            @if($order->user_id==$user->id)
                                                            <option value="{{ $user->id }}" selected>{{ $user->name }} {{ $user->last_name }} - {{ $user->phone }}</option>
                                                            @else
                                                            <option value="{{ $user->id }}">{{ $user->name }} {{ $user->last_name }} - {{ $user->phone }}</option>
                                                            @endif
                                                        @endforeach
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="col-sm-2">
                                                <small>Co-pay ($)</small>
                                                <input type="number" min="0" step="0.01" class="form-control" name="copay" placeholder="Co-pay" value="{{ $order->copay }}">
                                                @if($order->statuse_id==4 && $order->copay>0 && !\App\Support\CopayStatus::isCollected($order->statuse_copay))
                                                <div class="d-flex">
                                                    <label for="example-text-22" class="col-form-label">Paid in cash?</label>
                                                    <div class="form-check form-switch form-switch-md ml-4 mt-1" dir="ltr">
                                                        <input type="checkbox" id="example-text-22" class="form-check-input" value="4" name="statuse_copay">
                                                    </div>
                                                </div>
                                                @endif
                                                <div style="padding: 5px 20px;" class="paidph"> 
                                                    <input class="form-check-input" type="checkbox" id="formCheck2" value="1" name="copay_paid_pharm" @if($order->statuse_copay=='6'){{'checked'}}@endif>
                                                    <label class="form-check-label" for="formCheck2">Paid at the pharmacy</label>
                                                </div>
                                            </div>
                                            <div class="col-sm-2">
                                                <small>Delivery options</small>
                                                <select name="delivery_method" placeholder="Delivery options" class="form-control" required>
                                                    <option value="">Delivery options...</option>
                                                    @foreach($delivery_methods as $delivery_method)
                                                        @if($order->delivery_method_id==$delivery_method->id)
                                                            <option selected value="{{ $delivery_method->id }}">{{ $delivery_method->name }}</option>
                                                        @else
                                                            <option value="{{ $delivery_method->id }}">{{ $delivery_method->name }}</option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="col-sm-2">
                                                <small>Preferred delivery time</small>
                                                <select name="delivery_time" placeholder="Preferred delivery time" class="form-control" required>
                                                    <option value="">Preferred delivery time...</option>
                                                    @foreach($delivery_times as $delivery_time)
                                                        @if($order->delivery_time_id==$delivery_time->id)
                                                            <option selected value="{{ $delivery_time->id }}">{{ $delivery_time->name }}</option>
                                                        @else
                                                            <option value="{{ $delivery_time->id }}">{{ $delivery_time->name }}</option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>                                        
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label"></label>                                        
                                            <div class="col-sm-2">
                                                <small>Delivery Date </small>
                                                <div class="input-group">
                                                    <input type="text" name="delivery_date" class="form-control" placeholder="mm/dd/yyyy" data-date-format="mm/dd/yyyy" data-date-start-date="0d" data-date-end-date="+14d" data-provide="datepicker" data-date-autoclose="true">
                                                    <span class="input-group-text"><i class="mdi mdi-calendar"></i></span>
                                                </div>
                                            </div>
                                            <label for="example-text-input" class="col-sm-1 col-form-label"></label>   
                                            <div class="col-sm-2">
                                                <small>Any time delivery</small>
                                                <div class="form-check form-switch form-switch-md" dir="ltr">
                                                    <input type="checkbox" class="form-check-input" id="swith_time_id" @if(empty($order->delivery_time_range) || $order->delivery_time_range=='9:00 AM;12:00 AM') checked @endif>
                                                    <small class="form-check-label" for="swith_time_id" style="padding: 3px;"></small>
                                                </div>  
                                            </div>
                                            <div class="col-sm-5">
                                                <small>Delivery Time Frame (Test)</small>
                                                <input type="text" style="display:none;" name="delivery_time_range" id="range_10">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Family member</label>
                                            <div class="col-sm-10 d-flex">
                                                <div class="form-check form-switch form-switch-md mr-4" dir="ltr">
                                                    <input type="checkbox" class="form-check-input" id="swith_family_id" @if(!empty($order->family_id)) checked @endif>
                                                </div>
                                                <select id="family_id" name="family_id" class="form-control" @if(empty($order->family_id)) style="display:none;" @endif>
                                                    <option value="">Select Family member...</option>
                                                    @foreach($family_members as $family_member)
                                                        @if($order->family_id==$family_member->id)
                                                            <option value="{{$family_member->id}}" selected>{{$family_member->family_name}}, {{$family_member->family_phone}} ({{$family_member->family_type}}), {{$family_member->family_address}}</option>
                                                        @else
                                                            <option value="{{$family_member->id}}">{{$family_member->family_name}}, {{$family_member->family_phone}} ({{$family_member->family_type}}), {{$family_member->family_address}}</option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Select Status</label>
                                            <div class="col-sm-10">
                                                <select class="form-control" @if(!(Auth::user()->can('change-order-status')) && $order->statuse_id!=1){{"disabled"}}@endif placeholder="Select Status..." name="statuse">
                                                    <option value="">Status...</option>
                                                    @foreach($statuses as $statuse)
                                                        @if($order->statuse_id==$statuse->id)
                                                            <option value="{{ $statuse->id }}" selected>{{ \App\Support\OrderStatus::label($statuse->id, $statuse->name) }}</option>
                                                        @else
                                                            @if(!(Auth::user()->can('change-order-status')) && in_array($statuse->id,[1,5]))
                                                            <option value="{{ $statuse->id }}">{{ \App\Support\OrderStatus::label($statuse->id, $statuse->name) }}</option>
                                                            @elseif(Auth::user()->can('change-order-status') && !in_array((int) $statuse->id, \App\Support\OrderStatus::NEEDS_DISPATCH_APPROVAL, true))
                                                            <option value="{{ $statuse->id }}">{{ \App\Support\OrderStatus::label($statuse->id, $statuse->name) }}</option>
                                                            @endif
                                                        @endif
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Select Driver</label>
                                            <div class="col-sm-10">
                                                <select class="" placeholder="Select Driver..." name="driver" @if($order->type_driver==2) style="display:none;" @endif @if(Auth::user()->hasRole('medic')) disabled @endif>
                                                    <option value="">Select Driver...</option>
                                                    @foreach($drivers as $driver)
                                                        @if($order->driver_id==$driver->id)
                                                            <option value="{{ $driver->id }}" selected>{{ $driver->name }}, {{ $driver->phone }}, {{ $driver->car_info }}</option>
                                                        @else
                                                            <option value="{{ $driver->id }}">{{ $driver->name }}, {{ $driver->phone }}, {{ $driver->car_info }}</option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                                <select class="" placeholder="Select Driver..." name="driver2" @if($order->type_driver==1) style="display:none;" @endif>
                                                    <option value="">Select Driver...</option>
                                                    @foreach($drivers2 as $driver)
                                                        @if($order->driver_id==$driver->id)
                                                            <option value="{{ $driver->id }}" selected>{{ $driver->name }}, {{ $driver->phone }}, {{ $driver->car_info }}</option>
                                                        @else
                                                            <option value="{{ $driver->id }}">{{ $driver->name }}, {{ $driver->phone }}, {{ $driver->car_info }}</option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">RX</label>
                                            <div class="col-sm-10 row rx-list">
                                                @if(count($rxs)==0)
                                                    <div class="rx-row col-sm-12 row rx-items">
                                                        <div class="col-sm-3 rx-field">
                                                        <small>RX#</small>
                                                            <input type="text" maxlength="256" placeholder="" name="rx_id[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-2 rx-field">
                                                        <small>Rf#</small>
                                                            <input type="text" maxlength="20" placeholder="" name="rf_id[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-2 rx-field">
                                                        <small>Qty</small>
                                                            <input type="number" value="1" min="1" name="rx_count[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-3 rx-field">
                                                            <small>Date</small>
                                                            <input type="date" value="" placeholder="Date" name="rx_date[]" class="form-control">
                                                        </div>
                                                    </div>
                                                @endif
                                                @foreach($rxs as $key=>$rx)
                                                    @if($key<1)
                                                    <div class="rx-row col-sm-12 row rx-items">
                                                        <div class="col-sm-3 rx-field">
                                                        <small>RX#</small>
                                                            <input type="text" maxlength="256" value="{{explode('-',$rx->rx_id)[0]}}" placeholder="Enter RX ID" name="rx_id[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-2 rx-field">
                                                        <small>Rf#</small>
                                                            <input type="text" maxlength="20" value="@if(count(explode('-',$rx->rx_id))>1){{explode('-',$rx->rx_id)[1]}}@endif" placeholder="Enter RF" name="rf_id[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-2 rx-field">
                                                        <small>Qty</small>
                                                            <input type="number"  value="{{$rx->rx_count}}" min="1" name="rx_count[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-3 rx-field">
                                                            <small>Date</small>
                                                            <input type="date" value="{{$rx->rx_date}}" placeholder="Date" name="rx_date[]" class="form-control">
                                                        </div>                                                
                                                    </div>
                                                    @else
                                                    <div class="rx-row col-sm-12 row rx-items">
                                                        <div class="col-sm-3 rx-field">
                                                        <small>RX#</small>
                                                            <input type="text" maxlength="256" value="{{explode('-',$rx->rx_id)[0]}}" placeholder="Enter RX ID" name="rx_id[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-2 rx-field">
                                                        <small>Rf#</small>
                                                            <input type="text" maxlength="20" value="@if(count(explode('-',$rx->rx_id))>1){{explode('-',$rx->rx_id)[1]}}@endif" placeholder="Enter RF" name="rf_id[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-2 rx-field">
                                                        <small>Qty</small>
                                                            <input type="number"  value="{{$rx->rx_count}}" min="1" name="rx_count[]" class="form-control">
                                                        </div>
                                                        <div class="col-sm-3 rx-field">
                                                        <small>Date</small>
                                                            <input type="date" value="{{$rx->rx_date}}" placeholder="Date" name="rx_date[]" class="form-control">
                                                        </div>
                                                        <div class="rx-field"  style="position: absolute;right: 15px;top: 0px;"><i class="fas  fa-eye-slash remove-rx"></i></div>
                                                    </div>
                                                    @endif
                                                @endforeach
                                            </div>
                                            <div class="col-sm-2">
                                            </div>
                                            <div class="col-sm-2">
                                                <div id="add_rx">
                                                    <i class="fas fa-plus-circle" style="font-size:30px;"></i><text style="font-size:15px;margin-left:5px;margin-top: 5px;">Add RX</text>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <label for="example-text-input" class="col-sm-2 col-form-label">Special instructions</label>
                                            <div class="col-sm-10">
                                                <textarea class="form-control" name="special_instructions" rows="3">{{ $order->special_instructions }}</textarea>
                                            </div>
                                        </div>
                                        <div class="mb-3 mt-3 float-right text-center text-black" style="background: #deeeff;width: 280px;max-width: 100%;padding: 8px 14px;border-radius: 8px;box-shadow: 0 -3px 31px 0 rgb(0 0 0 / 5%), 0 6px 20px 0 rgb(201 0 22 / 20%);border: solid 1px #ffffff;">
                                            <h5 class="mb-0">Cost <span class="badge bg-dark text-light" id="tariff" data-state="idle">—</span></h5>
                                            <div id="tariff-detail" class="small mt-1" style="line-height: 1.3;" aria-live="polite"></div>
                                            <button type="button" id="tariff-retry" class="btn btn-sm btn-dark mt-1" hidden>Try again</button>
                                                @if($order->statuse_id!=4) 
                                                <div class="extra_charge" style="display:none;"> 
                                                    <span class="badge bg-warning text-black">Custom tariff</span>
                                                    <span class="badge bg-light">Extra charge to driver</span> 
                                                    <div class="input-group">
                                                        <div class="input-group-text">$</div>
                                                        <input type="number" step="0.01" min="0" value="{{$order->extra_charge_driver}}" class="form-control" name="extra_charge_driver">
                                                    </div>
                                                </div>
                                                @endif
                                            <span class="badge bg-light">Test Mode</span> 
                                            <!-- <b id="tariff">(Teriff: $ <b>{{$pharmacy->tariff}}</b>)</b> -->
                                        </div>	                             
                                        <button type="submit" class="btn btn-primary">Save</button>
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
<script src="{{ URL::asset('/js/ion.rangeSlider.min.js')}}"></script>
<script src="{{ URL::asset('/js/order-quote.js?v=1') }}"></script>
<script>
    // The Cost box asks the server for the fee as soon as the page is ready, on its own, whatever the rest of the page's script does.
    (function () {
        function start() { OrderQuote.start(document, window, { url: '/orders/{{ $pharmacy->id }}/quote', orderId: '{{ $order->id }}' }); }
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
        @if(!empty($order->delivery_time_range))
        from:{{intval(array_search(explode(';',$order->delivery_time_range)[0],$time_ranges))}},
        to:{{intval(array_search(explode(';',$order->delivery_time_range)[1],$time_ranges))}},
        @else
        disable: true,
        from:0,
        to:3,
        @endif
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
    $('body').find('#fridge').on('change',function(){
        if($(this).is(':checked')){
            $('input[name="count_bags"]').css('box-shadow','0px 0px 16px 5px #ec536c');
        } else {
            $('input[name="count_bags"]').css('box-shadow','none');
        }
    });
    var tariff_pharmacy = parseFloat("{{$pharmacy->tariff}}");
    var tariff_next_day = parseFloat("{{$pharmacy->tariff_next_day}}");
    var tariff_same_day = parseFloat("{{$pharmacy->tariff_same_day}}");
    var tariff_asap = parseFloat("{{$pharmacy->tariff_asap}}");
    var tariff_after_hours = parseFloat("{{$pharmacy->tariff_after_hours}}");
    var tariff_patient = parseFloat("@if(!empty($zip_tariff)){{$zip_tariff->tariff}}@endif");
    var count_bags = 1;
    var type_driver = 1;
    var tariff_time;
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
$(document).ready(function(){
    calc_tariff();
    $("#swith_time_id").change();
    $('select.select-state').selectize();
    if($('select[name="driver"]').css("display")!="none") {
        $('select[name="driver"]').selectize();
    }
    if($('select[name="driver2"]').css("display")!="none") {
        $('select[name="driver2"]').selectize();
    }
});
$('.js-example-basic-multiple').select2({
  placeholder: 'Enter RX ID2',
  tags: true
});
</script>
@endsection
