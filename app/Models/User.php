<?php

namespace App\Models;

use App\Support\Sms;
use App\Enums\Role;
use Laravel\Passport\AccessToken;
use Laravel\Passport\HasApiTokens;
use Laravel\Passport\Passport;
use Laravel\Passport\Contracts\OAuthenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Exception;

class User extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens, HasFactory, Notifiable;
    
    protected $table = 'users';
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name', 'last_name', 'phone', 'email', 'password', 'role', 'address', 'location', 'apartment', 'zip', 'pharmacy_id', 'isactive', 'ip', 'last_login'
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password', 'remember_token',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    //protected $appends = ['notifications','generateCode','notification_count','isblocked_or_isactive','get_unread_mess','pharmacy_name'];

    public function generateCode() {
        $code = rand(100000, 999999);

        DB::table('user_codes')->insert(['user_id' => auth()->user()->id,'code' => $code]);
        $message = "Authorization Code ". $code;
        if(empty(auth()->user()->auth_chat_id)){
            app(Sms::class)->send(auth()->user()->phone, $message);
        } else {
            $bot = new \TelegramBot\Api\Client(config('services.telegram.bot_token'));
            $bot->sendMessage(auth()->user()->auth_chat_id, $message);
        }
    }

    /**
     * Pushes the stored expiry of the current API token 7 days out.
     * Passport 13 wraps the token row, so the row is updated directly.
     */
    public function extendTokenExpiry(): void
    {
        $token = $this->token();

        if ($token instanceof AccessToken) {
            Passport::token()->newQuery()
                ->whereKey($token->oauth_access_token_id)
                ->update(['expires_at' => now()->addDays(7)]);
        }
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class, 'pharmacy_id');
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'office_id');
    }

    /**
     * Orders this person receives as a patient.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'user_id');
    }

    /**
     * Orders this person carries as a driver.
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Order::class, 'driver_id');
    }

    /**
     * The stops on this driver's current route.
     */
    public function routeStops(): HasMany
    {
        return $this->hasMany(RouteStop::class, 'driver_id');
    }

    public function familyMembers(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'user_id');
    }

    public function additionalRecipients(): HasMany
    {
        return $this->hasMany(AdditionalRecipient::class, 'user_id');
    }

    /**
     * Whether the user has one of the given roles.
     */
    public function hasAnyRole(Role|string ...$roles): bool
    {
        return in_array($this->role, array_map(fn (Role|string $role): string => $role instanceof Role ? $role->value : $role, $roles), true);
    }

    public function hasRole(Role|string $role): bool
    {
        return $this->hasAnyRole($role);
    }

    /**
     * QuikMedix administration staff: superadmin, admin and dispatch admin.
     */
    public function isAdmin(): bool
    {
        return Role::tryFrom((string) $this->role)?->isAdmin() ?? false;
    }

    /**
     * Accounts every chat user sees as "support": the QuikMedix superadmins.
     *
     * @return list<int>
     */
    public static function supportContactIds(): array
    {
        return static::where('role', 'superadmin')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Administration staff, or a pharmacy user (medic) working for this pharmacy.
     */
    public function canManagePharmacy(int|string|null $pharmacyId): bool
    {
        return $this->isAdmin() || ($this->role == 'medic' && $this->pharmacy_id == $pharmacyId);
    }

    public function get_unread_mess() {
        $count_noread=ChMessage::where('to_id',$this->id)->where('seen',0)->count();
        return $count_noread;
    }

    public function get_unread_news() {
        $res=Redis::get(request()->getHttpHost().':get_unread_news:'.$this->id);
        if($res!=NULL) {
            return (int)$res;
        }
        $news = News::query()->count();
        $news_read = DB::table('news_read')->where("user_id",$this->id)->count();
        $res = ($news-$news_read);
        Redis::setex(request()->getHttpHost().':get_unread_news:'.$this->id, 300, $res);
        return (int)$res;
    }

    public function get_pharmacy_route() {
        $res=Redis::get(request()->getHttpHost().':get_pharmacy_route');
        if($res!=NULL) {
            return (int)$res;
        }
        $res = DB::table('orders')->where("orders.statuse_id",1)->where("ready",'1')->select(DB::raw("count(DISTINCT orders.pharmacy_id) as count"));
        if(!empty($this->zone_id)){
            $res=$res->join('pharmacys','pharmacys.id','=','orders.pharmacy_id')->where('pharmacys.zone_id',$this->zone_id);
        }
        $res=$res->first()->count;
        Redis::setex(request()->getHttpHost().':get_pharmacy_route', 120, $res);
        return (int)$res;
    }

    /**
     * @param int|string $pharmacy_id
     */
    public function get_pharmacy_notReady($pharmacy_id) {
        $pharmacys = DB::table('orders')->where('orders.pharmacy_id',$pharmacy_id)->where("orders.statuse_id",1)->where("ready",'0');
        if(!empty($this->zone_id)){
            $pharmacys=$pharmacys->join('pharmacys','pharmacys.id','=','orders.pharmacy_id')->where('pharmacys.zone_id',$this->zone_id);
        }
        $pharmacys=$pharmacys->count();
        return (int)($pharmacys);
    }

    public function pharmacy_name() {
        $res=Redis::get(request()->getHttpHost().':pharmacy_name:'.$this->pharmacy_id);
        if(!empty($res)) {
            return $res;
        }
        if($this->pharmacy_id>0) {
            $res = DB::table('pharmacys')->where('id', $this->pharmacy_id)->value('name') ?? '';
        } else {
            $res = '';
        }
        Redis::setex(request()->getHttpHost().':pharmacy_name:'.$this->pharmacy_id, 600, $res);
        return $res;
    }

    public function pharmacy_balance() {
        $res=Redis::get(request()->getHttpHost().':pharmacy_balance:'.$this->pharmacy_id);
        if($res!=NULL) {
            return $res;
        }
        if($this->pharmacy_id>0) {
            $res = DB::table('pharmacys')->where('id', $this->pharmacy_id)->value('balance') ?? 0;
        } else {
            $res = 0;
        }
        Redis::setex(request()->getHttpHost().':pharmacy_balance:'.$this->pharmacy_id, 120, $res);
        return $res;
    }

    public function pharmacy_balance_ban() {
        $res=Redis::get(request()->getHttpHost().':pharmacy_balance_ban:'.$this->pharmacy_id);
        if($res!=NULL) {
            return $res;
        }
        if($this->pharmacy_id>0) {
            $pharmacy = DB::table('pharmacys')->where('id', $this->pharmacy_id)->select('balance', 'balance_ban')->first();
            $pharmacy_balance = $pharmacy->balance ?? 0;
            $pharmacy_balance_ban = $pharmacy->balance_ban ?? '0';
            if($pharmacy_balance_ban==='1') {
                $res = 1;
                if($pharmacy_balance>=0) {
                    Pharmacy::query()->where('id', $this->pharmacy_id)->update(['balance_ban'=>'0']);
                    $res = 0;
                }
            } else {
                $res = 0;
            }
        } else {
            $res = 0;
        }
        Redis::setex(request()->getHttpHost().':pharmacy_balance_ban:'.$this->pharmacy_id, 120, $res);
        return $res;
    }

    /**
     * Whether this account's pharmacy may not make new orders now: the balance block above, or an
     * unpaid weekly invoice whose last day to pay has passed (App\Billing\Restrictions).
     */
    public function orders_blocked(): bool
    {
        return (bool) $this->pharmacy_balance_ban() || ($this->pharmacy_id > 0 && \App\Billing\Restrictions::active((int) $this->pharmacy_id));
    }

    public function income_today() {
        $res=Redis::get(request()->getHttpHost().':income_today');
        if($res!=NULL) {
            return number_format($res ?? 0,2);
        }
        $res = DB::table('pharmacy_payments')->whereDate("pharmacy_payments.created",date("Y-m-d"));
        if(!empty($this->zone_id)){
            $res=$res->join('pharmacys','pharmacys.id','=','pharmacy_payments.pharmacy_id')->where('pharmacys.zone_id',$this->zone_id);
        }
        $res=$res->sum("pharmacy_payments.amount");
        // With what came in for weekly invoices today.
        $res += \App\Billing\Income::fromWeeklyInvoices(fn ($query, $column) => $query->whereDate($column, date('Y-m-d')), $this->zone_id);
        Redis::setex(request()->getHttpHost().':income_today', 300, $res);
        return number_format($res ?? 0,2);
    }

    public function copay_cash_today() {
        $res=Redis::get(request()->getHttpHost().':copay_cash_today');
        if($res!=NULL) {
            return number_format($res ?? 0,2);
        }
        $res = DB::table('cash_log')->whereDate("cash_log.created",date("Y-m-d"));
        if(!empty($this->zone_id)){
            $res=$res->join('orders','orders.id','=','cash_log.order_id')->join('pharmacys','pharmacys.id','=','orders.pharmacy_id')->where('pharmacys.zone_id',$this->zone_id);
        }
        $res=$res->sum("cash_log.copay");
        Redis::setex(request()->getHttpHost().':copay_cash_today', 300, $res);
        return number_format($res ?? 0,2);
    }

    public function copay_app_today() {
        $res=Redis::get(request()->getHttpHost().':copay_app_today');
        if($res!=NULL) {
            return number_format($res ?? 0,2);
        }
        $res = DB::table('payments')->join('orders','payments.order_id','=','orders.id')->where('payments.type','copay')->whereDate("payments.created",date("Y-m-d"));
        if(!empty($this->zone_id)){
            $res=$res->join('pharmacys','pharmacys.id','=','orders.pharmacy_id')->where('pharmacys.zone_id',$this->zone_id);
        }
        $res=$res->sum("orders.copay");
        Redis::setex(request()->getHttpHost().':copay_app_today', 300, $res);
        return number_format($res ?? 0,2);
    }

    public function notifications() {
        $notifications = DB::table('notifications')->where('user_id', $this->id)->where('viewed',0)->orderBy('id','desc')->limit(5)->get();
        return $notifications;
    }

    public function notification_count() {
        $res=Redis::get(request()->getHttpHost().':notification_count:'.$this->id);
        if($res!=NULL) {
            return (int)$res;
        }
        $res = DB::table('notifications')->where('user_id', $this->id)->where('viewed',0)->count();
        Redis::setex(request()->getHttpHost().':notification_count:'.$this->id, 300, $res);
        return $res;
    }

    public function ready_pickup_count() { 
        if($this->pharmacy_id>0) {
            $orders = DB::table('orders')->join('users', 'orders.user_id', '=', 'users.id')->where('orders.pharmacy_id',$this->pharmacy_id)->where('orders.statuse_id',1);
        } else {
            $orders = DB::table('orders')->join('users', 'orders.user_id', '=', 'users.id')->where('orders.statuse_id',1);
        }
        if(!empty($this->zone_id)){
            $orders=$orders->join('pharmacys','pharmacys.id','=','orders.pharmacy_id')->where('pharmacys.zone_id',$this->zone_id);
        }
        $orders=$orders->select(DB::raw('count(distinct orders.id) as count'))->first()->count;
        return $orders;
    }
    
    public function isblocked_or_isactive() {
        if($this->isactive == 0 || $this->isblocked == 1) {
            return true;
        }
        $pharmacy = DB::table('pharmacys')->where('pharmacys.id',$this->pharmacy_id)->first();
        if(!empty($pharmacy)) {
            if($this->role == 'medic' && ($pharmacy->isblocked == 1 || $pharmacy->isactive == 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether this person sees the pages for running deliveries with a pharmacy's own drivers:
     * anyone but the staff of a pharmacy without the software subscription.
     */
    public function hasOwnDriverTools(): bool
    {
        return \App\Support\OwnDriverTools::allowedFor($this);
    }

    public function is_massiveBagsTransfer() {
        $pharmacy = DB::table('pharmacys')->where('pharmacys.id',$this->pharmacy_id)->first();
        if(!empty($pharmacy)) {
            if($pharmacy->massiveBagsTransfer>0) {
                return true;
            }
        }
        return false;
    }

    public function zadarma_key() {
        $zadarma_key = '';
        $zadarma_sip = '';
        if(($this->role == 'superadmin' || $this->role == 'admin' || $this->role == 'logist') && config('services.zadarma.key')) {
            $zadarma_sip = config('services.zadarma.sip');
            // Asked of Zadarma once and kept: asking on every page ran into its rate limit, and its refusal broke the page.
            $zadarma_key = \App\Support\ZadarmaKey::for($zadarma_sip);
        }
        return json_encode(["zadarma_sip"=>$zadarma_sip,"zadarma_key"=>$zadarma_key]);
    }

}
