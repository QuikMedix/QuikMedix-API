<?php

namespace App\Http\Controllers;

use App\Http\Requests\SavePlanRequest;
use App\Models\Plan;
use App\Http\Controllers\Concerns\RendersPages;
use App\Support\PageLinks;
use App\Support\PriceTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Tariff plans in settings: list, add and edit. Formerly actions of LexaAdmin, moved as they were.
 */
class PlanController extends Controller
{
    use RendersPages;


    public function settingsPlans() {
        $countOnPage=20;
        $max_pages=ceil(Plan::query()->count()/$countOnPage);
        $page = $this->currentPage(request());
        $pages = PageLinks::around($page, $max_pages);
        $plans = Plan::query()->orderBy('id','desc')->offset(($page-1)*$countOnPage)->limit($countOnPage)->get();
        $res_view = view('plans.list',['plans'=>$plans,'pages'=>$pages,'title'=>'Tariff Plans List','br1'=>'Tariff','br2'=>'Tariff Plans']);
        return $this->page(request(), $res_view);
    }

    public function settingsPlansHandler(Request $request) {
        if($request->input('remove')>0) {
            Plan::query()->where('id', $request->input('plan_id'))->delete();
        }
        return redirect("settings/plans");
    }

    public function settingsPlansAdd() {
        $plan = new \stdClass();
        $plan->name="";
        $plan->order_rate="";
        $plan->tariff="";
        $plan->tariff_next_day="";
        $plan->tariff_same_day="";
        $plan->tariff_asap="";
        $plan->tariff_after_hours="";
        $plan->tariff_fridge="";
        $plan->tariff_area2="";
        $plan->tariff_area3="";
        $plan->tariff_area_more="";
        $res_view = view('plans.form',['plan'=>$plan,'alert'=>'','title'=>'Tariff Plan Add','br1'=>'Tariff','br2'=>'Tariff Plan Add'] + $this->priceTable($plan));
        return $this->page(request(), $res_view);
    }

    public function settingsPlansAddHandler(SavePlanRequest $request) {
        if($request->input('save')>0) {
            $plan_id = Plan::query()->insertGetId(['name' => $request->input('name'),'order_rate' => $request->input('order_rate'),'tariff' => $request->input('tariff'),'tariff_next_day' => $request->input('tariff_next_day'),'tariff_same_day' => $request->input('tariff_same_day'),'tariff_asap' => $request->input('tariff_asap'),'tariff_after_hours' => $request->input('tariff_after_hours'),'tariff_fridge' => $request->input('tariff_fridge'),'tariff_area2' => $request->input('tariff_area2'),'tariff_area3' => $request->input('tariff_area3'),'tariff_area_more' => $request->input('tariff_area_more')]);
            if (($problem = $this->savePriceTable($plan_id, $request)) !== null) {
                return redirect("settings/plans/$plan_id/edit")->with('plan_alert', $problem);
            }
        }
        return redirect("settings/plans");
    }

    /**
     * @param int|string $plan_id
     */
    public function settingsPlansEdit($plan_id) {
        $plan = DB::table('plans')->where('id', $plan_id)->first();
        abort_if($plan === null, 404, 'Tariff plan not found');
        $res_view = view('plans.form',['plan'=>$plan,'alert'=>(string) session('plan_alert', ''),'title'=>'Tariff Plan Edit','br1'=>'Tariff','br2'=>'Tariff Plan Edit'] + $this->priceTable($plan));
        return $this->page(request(), $res_view);
    }

    /**
     * @param int|string $plan_id
     */
    public function settingsPlansEditHandler($plan_id, SavePlanRequest $request) {
        if($request->input('save')>0) {
            Plan::query()->where("id",$plan_id)->update(['name' => $request->input('name'),'order_rate' => $request->input('order_rate'),'tariff' => $request->input('tariff'),'tariff_next_day' => $request->input('tariff_next_day'),'tariff_same_day' => $request->input('tariff_same_day'),'tariff_asap' => $request->input('tariff_asap'),'tariff_after_hours' => $request->input('tariff_after_hours'),'tariff_fridge' => $request->input('tariff_fridge'),'tariff_area2' => $request->input('tariff_area2'),'tariff_area3' => $request->input('tariff_area3'),'tariff_area_more' => $request->input('tariff_area_more')]);
            if (($problem = $this->savePriceTable($plan_id, $request)) !== null) {
                return redirect("settings/plans/$plan_id/edit")->with('plan_alert', $problem);
            }
        }
        return redirect("settings/plans");
    }

    /**
     * What the plan form shows of the delivery price table: the nine prices, whether the plan
     * prices by them, who may change them, and each pharmacy on the plan with the prices that
     * will be in force for it and where they come from.
     *
     * @return array<string, mixed>
     */
    private function priceTable(object $plan): array
    {
        $pharmacies = empty($plan->id) || ! PriceTable::ready() ? collect() : DB::table('pharmacys')->where('plan_id', $plan->id)->orderBy('name')->get()->map(function (object $pharmacy) use ($plan): object {
            $own = PriceTable::ownPrices($pharmacy);

            return (object) ['id' => $pharmacy->id, 'name' => $pharmacy->name, 'own' => $own,
                // What the pharmacy pays by the older calculation, piece by piece, each from the pharmacy or from the plan.
                'pieces' => collect(PriceTable::REPLACED)->map(fn (string $label, string $field): array => ['label' => $label, 'amount' => (float) ($own[$field] ?? $plan->$field ?? 0), 'from' => isset($own[$field]) ? 'pharmacy' : 'plan'])->values()->all(),
                'fridge' => ['amount' => (float) (is_numeric($pharmacy->tariff_fridge ?? null) ? $pharmacy->tariff_fridge : ($plan->tariff_fridge ?? 0)), 'from' => is_numeric($pharmacy->tariff_fridge ?? null) ? 'pharmacy' : 'plan']];
        });

        return ['priceTableReady' => PriceTable::ready(), 'priceTable' => PriceTable::of($plan) ?? PriceTable::STANDARD, 'priceTableSaved' => PriceTable::of($plan) !== null,
            'priceTableActive' => PriceTable::active($plan), 'canPrice' => Auth::user()->hasRole('superadmin'), 'planPharmacies' => $pharmacies];
    }

    /**
     * Saves the delivery price table of a plan. Only a Super Admin changes it. Switching it on
     * while pharmacies on the plan have prices of their own needs those to have been seen.
     *
     * @param  int|string  $plan_id
     * @return string|null what stopped it, or null when it was saved or left alone
     */
    private function savePriceTable($plan_id, Request $request): ?string
    {
        if (! PriceTable::ready() || ! Auth::user()->hasRole('superadmin') || ! $request->has('price_table')) {
            return null;
        }
        $table = PriceTable::clean($request->input('price_table'));
        if (is_string($table)) {
            return 'The delivery price table was not saved. '.$table;
        }
        $plan = DB::table('plans')->where('id', $plan_id)->first();
        $activate = $request->boolean('price_table_active');
        $keeping = DB::table('pharmacys')->where('plan_id', $plan_id)->get()->filter(fn (object $pharmacy): bool => PriceTable::ownPrices($pharmacy) !== []);
        if ($activate && ! PriceTable::active($plan) && $keeping->isNotEmpty() && ! $request->boolean('conflicts_seen')) {
            DB::table('plans')->where('id', $plan_id)->update(['price_table' => json_encode($table), 'price_table_by' => Auth::id(), 'price_table_at' => now()]);

            return 'The prices were saved, but the table was not switched on: '.$keeping->count().' '.($keeping->count() === 1 ? 'pharmacy on this plan has' : 'pharmacies on this plan have')
                .' prices of their own and would keep them ('.$keeping->pluck('name')->take(5)->implode(', ').'). Look at them below, tick the box that you have seen them, and save again.';
        }
        DB::table('plans')->where('id', $plan_id)->update(['price_table' => json_encode($table), 'price_table_active' => $activate ? 1 : 0, 'price_table_by' => Auth::id(), 'price_table_at' => now()]);

        return null;
    }
}
