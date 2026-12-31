<?php

namespace App\Http\Controllers;

use App\Support\DispatchZones;
use App\Models\Order;
use App\Models\Rx;
use App\Http\Controllers\Concerns\RendersPages;
use App\Support\Notifications;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Support\AccessMessages;
use App\Support\DeliverySlips;

/**
 * Imports for a pharmacy: patients from a spreadsheet and an order from a PDF. Formerly actions of
 * LexaAdmin, moved as they were.
 */
class ImportController extends Controller
{
    use RendersPages;


    /**
     * @param int|string $pharmacy_id
     */
    public function patientsImport($pharmacy_id) {
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        $res_view = view('patients.import',['step'=>"1",'title'=>'Patients Import','br1'=>'Patients','br2'=>'Patient Import','alert'=>'']);
        return $this->page(request(), $res_view);
    }

    /**
     * @param int|string $pharmacy_id
     */
    public function patientsImportHandler(Request $request,$pharmacy_id) {
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        if($request->input('step')==1) {
            $delimiter = $request->input('delimiter');
            if($request->hasFile('file')) {
                $file = $request->file('file');
                $file->move(public_path() . '/imports/',\App\Support\PublicUpload::name($request->file('file')));
                $src = '/imports/'.\App\Support\PublicUpload::name($request->file('file'));
                $csv = file_get_contents(public_path().$src);
                $rows = explode(PHP_EOL, $csv);
                $data = explode($delimiter, $rows[0]);
                return view('patients.import',['step'=>"2",'column'=>$data,'src'=>$src,'delimiter'=>$delimiter,'title'=>'Patients Import','br1'=>'Patients','br2'=>'Patient Import','alert'=>'']);
            } else {
                $src = '';
                return view('patients.import',['step'=>"1",'title'=>'Patients Import','br1'=>'Patients','br2'=>'Patient Import','alert'=>'File was not uploaded.']);
            }
        } else if ($request->input('step')==2) {
            $src = $request->input('src');
            $delimiter = $request->input('delimiter');
            $csv = file_get_contents(public_path().$src);
            $rows = explode(PHP_EOL, $csv);
            $data = explode($delimiter, $rows[0]);
            foreach($data as $key=>$r) {
                $data[$key] = str_replace(["\r\n","\r","\n"], '', $r);
            }
            $key_name = array_search($request->input('name'), $data);
            $key_last_name = array_search($request->input('last_name'), $data);
            if(empty($request->input('email'))) {
                $key_email = NULL;
            } else {
                $key_email = array_search($request->input('email'), $data);
            }
            $key_phone = array_search($request->input('phone'), $data);
            if(empty($request->input('home_phone'))) {
                $key_home_phone = NULL;
            } else {
                $key_home_phone = array_search($request->input('home_phone'), $data);
            }
            $key_address = array_search($request->input('address'), $data);
            if(empty($request->input('apartment'))) {
                $key_apartment = NULL;
            } else {
                $key_apartment = array_search($request->input('apartment'), $data);
            }
            $key_zip = array_search($request->input('zip'), $data);
            if(empty($request->input('birth_date'))) {
                $key_birth_date = NULL;
            } else {
                $key_birth_date = array_search($request->input('birth_date'), $data);
            }
            foreach ($rows as $key => $row) {
                if($key>0 && $row!='') {
                    $data0 = explode($delimiter, $row);
                    if(!empty($key_email) || !empty($data0[$key_email])){
                        if(!empty(DB::table('users')->where('email', $data0[$key_email])->where('pharmacy_id', $pharmacy_id)->first())) {
                            unset($rows[$key]);
                            //return view('patients.import',['step'=>"1",'title'=>'Patients Import','br1'=>'Patients','br2'=>'Patient Import','alert'=>"User with this email (".$data0[$key_email].") already exists"]);
                        }
                    }
                    if(!empty($key_phone) || !empty($data0[$key_phone])){
                        if(preg_match( '/^\+\d(\d{3})(\d{3})(\d{4})$/', $data0[$key_phone],  $matches )) {
                            $phone = '('.$matches[1].') ' .$matches[2] . '-' . $matches[3];
                        } else {
                            if(preg_match('/^(\d{3})(\d{3})(\d{4})$/', $data0[$key_phone],  $matches )) {
                                $phone = '('.$matches[1].') ' .$matches[2] . '-' . $matches[3];
                            } else {
                                if(preg_match('/^(\d{3})\-(\d{3})\-(\d{4})$/', $data0[$key_phone],  $matches )) {
                                    $phone = '('.$matches[1].') ' .$matches[2] . '-' . $matches[3];
                                } else {
                                    $phone = $data0[$key_phone];
                                }
                            }
                        }
                        if(!empty(DB::table('users')->where('phone', $phone)->where('pharmacy_id', $pharmacy_id)->first())) {
                            unset($rows[$key]);
                            //return view('patients.import',['step'=>"1",'title'=>'Patients Import','br1'=>'Patients','br2'=>'Patient Import','alert'=>"User with this phone (".$data0[$key_phone].") already exists"]);
                        }
                    }
                }
            }
            foreach ($rows as $key => $row) {
                if($key>0 && $row!='') {
                    $data0 = explode($delimiter, $row);
                    if(empty($key_email) || empty($data0[$key_email])){
                        $email = 'patients'.User::query()->max('id').'@'.config('branding.account_email_domain');
                    } else {
                        $email = $data0[$key_email];
                    }
                    if(empty($key_phone) || empty($data0[$key_phone])){
                        $phone = NULL;
                    } else {
                        if(preg_match( '/^\+\d(\d{3})(\d{3})(\d{4})$/', $data0[$key_phone],  $matches )) {
                            $phone = '('.$matches[1].') ' .$matches[2] . '-' . $matches[3];
                        } else {
                            if(preg_match('/^(\d{3})(\d{3})(\d{4})$/', $data0[$key_phone],  $matches )) {
                                $phone = '('.$matches[1].') ' .$matches[2] . '-' . $matches[3];
                            } else {
                                if(preg_match('/^(\d{3})\-(\d{3})\-(\d{4})$/', $data0[$key_phone],  $matches )) {
                                    $phone = '('.$matches[1].') ' .$matches[2] . '-' . $matches[3];
                                } else {
                                    $phone = $data0[$key_phone];
                                }
                            }
                        }
                    }
                    if(empty($key_home_phone) || empty($data0[$key_home_phone])){
                        $home_phone = NULL;
                    } else {
                        $home_phone = $data0[$key_home_phone];
                    }
                    if(empty($key_apartment) || empty($data0[$key_apartment])){
                        $apartment = NULL;
                    } else {
                        $apartment = $data0[$key_apartment];
                    }
                    if(empty($key_birth_date) || empty($data0[$key_birth_date])){
                        $birth_date = NULL;
                    } else {
                        $birth_date = $data0[$key_birth_date];
                    }
                    // A number that registered in the app keeps its account; it joins this pharmacy.
                    $claimed = app(\App\Actions\ClaimRegisteredPatient::class)->handle($phone, $pharmacy_id, [
                        'name' => $data0[$key_name], 'last_name' => $data0[$key_last_name],
                        'email' => empty($key_email) || empty($data0[$key_email]) ? null : $email, 'home_phone' => $home_phone,
                        'address' => $data0[$key_address], 'apartment' => $apartment, 'zip' => $data0[$key_zip],
                        'birth_date' => $birth_date === null ? null : date('Y-m-d', strtotime($birth_date)),
                    ]);
                    if ($claimed === null) {
                        $password = bin2hex(openssl_random_pseudo_bytes(4));
                        DB::table('users')->insert(['isactive' => '1','name' => $data0[$key_name],'last_name' => $data0[$key_last_name],'email' => $email,'phone' => $phone,'home_phone' => $home_phone,'address' => $data0[$key_address],'password' => Hash::make($password),'apartment' => $apartment,'zip' => $data0[$key_zip],'birth_date' => date("Y-m-d",strtotime($birth_date ?? '')),'pharmacy_id' => $pharmacy_id]);
                    }
                }
            }
            return redirect("patients/$pharmacy_id");
        }
    }

    /**
     * @param int|string $pharmacy_id
     */
    public function import_order($pharmacy_id) {
        if(Auth::user()->orders_blocked()) {
            return redirect("billing/".Auth::user()->pharmacy_id, 302);
        }
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        return view('import.step1',['alert'=>'','title'=>'Import Order','br1'=>'Import','br2'=>'Import Order']);
    }

    /**
     * @param int|string $pharmacy_id
     */
    public function import_orderHandler($pharmacy_id,Request $request) {
        if(Auth::user()->orders_blocked()) {
            return redirect("billing/".Auth::user()->pharmacy_id, 302);
        }
        abort_unless(Auth::user()->can('manage-pharmacy', $pharmacy_id), 403, AccessMessages::NO_PERMISSION);
        if($request->input('step2')>0) {
            $request->validate([
                'import' => 'required|mimes:pdf|max:2048'
            ]);
            $slip = app(\App\Actions\ReadDeliverySlip::class)->handle($request->file('import')->getRealPath());
            // A slip that was read is kept for its order, so that it can be given back signed once the order is delivered.
            $kept = $slip['recognised'] ? ['word' => DeliverySlips::setAside($request->file('import'), Auth::id()), 'name' => $request->file('import')->getClientOriginalName()] : [];

            return $this->slipReview($pharmacy_id, $slip['patient'], $slip['copay'], $slip['rxs'], $slip['recognised'] ? ''
                : 'This PDF could not be read as a delivery slip, so nothing was filled in and nothing was saved. Enter the patient and the prescriptions below to make the order by hand, or go back and upload the slip your pharmacy system prints.', $kept);
        }
        if($request->input('save')>0) {
            // What the review screen sends is checked before anything is saved: a gap brings the screen back with what was typed, not an error page.
            $typed = ['name' => (string) $request->input('name'), 'last_name' => (string) $request->input('last_name'), 'phone' => (string) $request->input('phone'), 'home_phone' => (string) $request->input('home_phone'),
                'address' => (string) $request->input('address'), 'apartment' => (string) $request->input('apartment'), 'zip' => (string) $request->input('zip')];
            $rx_dates = (array) $request->input('rx_date');
            $rx_typed = collect((array) $request->input('rx_id'))->map(fn ($id, $key): array => ['rx_id' => (string) $id, 'rx_date' => (string) ($rx_dates[$key] ?? '')])
                ->filter(fn (array $rx): bool => trim($rx['rx_id']) !== '')->values()->all();
            $kept = ['word' => $request->input('slip_word'), 'name' => $request->input('slip_name')];
            $again = fn (string $alert) => $this->slipReview($pharmacy_id, $typed, floatval($request->input('copay')), $rx_typed, $alert, $kept);
            foreach (['name' => "the patient's first name", 'last_name' => "the patient's last name", 'phone' => "the patient's phone", 'address' => 'the delivery address', 'zip' => 'the ZIP code'] as $field => $what) {
                if (trim($typed[$field]) === '') {
                    return $again("The order was not saved: enter $what.");
                }
            }
            if ($rx_typed === []) {
                return $again('The order was not saved: enter at least one RX number.');
            }
            if (! in_array((string) $request->input('delivery_time'), ['1', '2', '3', '4'], true) || ! DB::table('delivery_methods')->where('id', $request->input('delivery_method'))->exists()) {
                return $again('The order was not saved: choose the delivery option and the delivery time.');
            }
            // The Service Areas: the delivery asked for has to be open in the state of this address (when that check is on).
            if (($closed = \App\Support\ServiceGate::refusalAt($typed['address'], $typed['zip'], $request->input('delivery_time'))) !== null) {
                return $again('The order was not saved: '.$closed);
            }
            if (empty(app(\App\Actions\GeocodeAddress::class)->response($typed['address'])->results[0]->geometry->location)) {
                return $again('The order was not saved: the address could not be found on the map. Check it and send again.');
            }
            $user = DB::table('users')->where('phone', $request->input('phone'))->where('pharmacy_id', $pharmacy_id)->first();
            if(empty($user)) {
                $src = '';
                $email = $request->input('email');
                if(empty($email)){
                    $email = 'patients'.(intval(User::query()->max('id'))+1).'@'.config('branding.account_email_domain');
                }
                $address = $request->input('address');
                $data = app(\App\Actions\GeocodeAddress::class)->response($address);
                $address = $data->results[0]->formatted_address;
                $location = $data->results[0]->geometry->location->lat.','.$data->results[0]->geometry->location->lng;
                // A number that registered in the app keeps its account; it joins this pharmacy.
                $claimed = app(\App\Actions\ClaimRegisteredPatient::class)->handle($request->input('phone'), $pharmacy_id, [
                    'name' => $request->input('name'), 'last_name' => $request->input('last_name'), 'email' => $request->input('email'),
                    'address' => $address, 'location' => $location, 'zip' => $request->input('zip'), 'apartment' => $request->input('apartment'),
                ]);
                if ($claimed === null) {
                    DB::table('users')->insert(['isactive'=>1,'name' => $request->input('name'),'last_name' => $request->input('last_name'),'email' => $email,'phone' => $request->input('phone'),'image' => $src,'address' => $address,'location' => $location,'password' => Hash::make($request->input('password')),'zip' => $request->input('zip'),'apartment' => $request->input('apartment'),'pharmacy_id' => $pharmacy_id]);
                }
            } else {
                $address = $request->input('address');
                $data = app(\App\Actions\GeocodeAddress::class)->response($address);
                $address = $data->results[0]->formatted_address;
                $location = $data->results[0]->geometry->location->lat.','.$data->results[0]->geometry->location->lng;
                DB::table('users')->where('id',$user->id)->update(['name' => $request->input('name'),'last_name' => $request->input('last_name'),'address' => $address,'location' => $location,'zip' => $request->input('zip'),'apartment' => $request->input('apartment')]);
            }
            $user = DB::table('users')->where('phone', $request->input('phone'))->where('pharmacy_id', $pharmacy_id)->first();
            $id_max = Order::query()->max('id')+1;
            $copay = (empty($request->input('copay')))?'0':round($request->input('copay'),2);
            $statuse_copay = (empty($request->input('copay')))?'1':'2';
            if(!empty($request->input('copay_paid_pharm'))) {
                $statuse_copay='6';
            }
            $fridge = (empty($request->input('fridge')))?'0':$request->input('fridge');
            $special_instructions = (empty($request->input('special_instructions')))?NULL:addslashes($request->input('special_instructions'));
            $data=[];
            foreach($rx_typed as $rx){
                $data[]=["order_id"=>$id_max,"rx_id"=>str_replace(" ",'',$rx['rx_id']),"rx_date"=>$rx['rx_date'] === '' ? null : $rx['rx_date']];
            }
            Rx::query()->insert($data);
            if($request->input('delivery_time')=="1"){
                $delivery_date = DB::raw("DATE_ADD(CURDATE(), INTERVAL 1 DAY)");
            } else {
                $delivery_date = DB::raw("CURDATE()");
            }
            $time_ranges = ["9:00 AM","10:00 AM","11:00 AM","12:00 PM", "1:00 PM","2:00 PM","3:00 PM","4:00 PM","5:00 PM","6:00 PM","7:00 PM","8:00 PM","9:00 PM","10:00 PM","11:00 PM","12:00 AM"];
            if(empty($request->input('delivery_time_range'))) {
                $delivery_time_range = $time_ranges[0].";".end($time_ranges);
            } else {
                $delivery_time_range = $request->input('delivery_time_range');
            }
            if(!empty($request->input('driver'))) {
                $driver_id = $request->input('driver');
            } else {
                $driver_id = NULL;
            }
            Order::query()->insert(['id'=>$id_max,'pharmacy_id' => $pharmacy_id, 'medic_id' => Auth::user()->id, 'driver_id'=>$driver_id, 'user_id' => $user->id, 'copay' => $copay, 'statuse_copay' => $statuse_copay, 'delivery_method_id' => $request->input('delivery_method'), 'special_instructions' => $special_instructions, 'count_bags' => $request->input('count_bags'), 'extra_charge_driver'=>floatval($request->input('extra_charge_driver')), 'type_driver' => $request->input('type_driver'), 'delivery_time_id' => $request->input('delivery_time'), 'delivery_time_range' => $delivery_time_range, 'delivery_date'=>$delivery_date, 'fridge' => $fridge]);
            DispatchZones::stampOrder($id_max);
            \App\Actions\OfferSameDayOrder::quietly($id_max);
            app(\App\Actions\QuoteDelivery::class)->remember($id_max);
            DeliverySlips::attach($id_max, Auth::id(), is_string($kept['word']) ? $kept['word'] : null, is_string($kept['name']) ? $kept['name'] : null);
            Notifications::send_push($user->id,"QuikMedix","QuikMedix is greeting you! Your order #$id_max is ready to be shipped to this address: $user->address If the address is wrong, please contact ".\App\Support\Branding::supportContact()." as soon as possible");
            if($request->input('delivery_time')==3 || $request->input('delivery_time')==4) {
                $pharmacy = DB::table('pharmacys')->where('id', $pharmacy_id)->first();
                Notifications::send_push_web(array_map('strval', User::where('role', "admin")->orWhere("role","logist")->pluck('id')->toArray()),
                    "Attention!",
                    "Urgent order No.".$id_max." has been created, which needs to be processed promptly.",
                    url('/')."/orders/".$pharmacy_id."?statuse%5B%5D=1",
                    "rush_order"
                );
            }
        }
        // Nothing was sent to make an order from: back to the list without one.
        return redirect(isset($id_max) ? "orders/$pharmacy_id?added=$id_max" : "orders/$pharmacy_id");
    }

    /**
     * The review screen of the delivery-slip import: what was read from the slip, or typed, for the person to check and send.
     *
     * @param  int|string  $pharmacy_id
     * @param  array<string, string>  $patient
     * @param  list<array{rx_date: string, rx_id: string}>  $rxs
     * @param  array{word?: ?string, name?: ?string}  $kept  the uploaded slip, set aside until the order is saved
     */
    private function slipReview($pharmacy_id, array $patient, float $copay, array $rxs, string $alert, array $kept = [])
    {
        $user = new User;
        foreach ($patient as $field => $value) {
            $user->$field = $value;
        }
        $user->pharmacy_id = $pharmacy_id;
        $time_ranges = ["9:00 AM","10:00 AM","11:00 AM","12:00 PM", "1:00 PM","2:00 PM","3:00 PM","4:00 PM","5:00 PM","6:00 PM","7:00 PM","8:00 PM","9:00 PM","10:00 PM","11:00 PM","12:00 AM"];

        return view('import.step2', ['user' => $user, 'pharmacy' => DB::table('pharmacys')->where('pharmacys.id', $pharmacy_id)->first(), 'time_ranges' => $time_ranges,
            'drivers' => DB::table('users')->where('role', 'driver')->where('pharmacy_id', $pharmacy_id)->get(), 'delivery_methods' => DB::table('delivery_methods')->get(),
            'delivery_times' => DB::table('delivery_times')->get(), 'copay' => $copay, 'rxs' => $rxs, 'alert' => $alert, 'slipWord' => $kept['word'] ?? null, 'slipName' => $kept['name'] ?? null, 'title' => 'Import Order', 'br1' => 'Import', 'br2' => 'Import Order']);
    }
}
