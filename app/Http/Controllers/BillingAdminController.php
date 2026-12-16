<?php

namespace App\Http\Controllers;

use App\Billing\AdminOverview;
use App\Billing\BillingCalendar;
use App\Billing\IssueWeekInvoices;
use App\Billing\RecordPayment;
use App\Billing\Settings;
use App\Http\Controllers\Concerns\RendersPages;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The Super Admin's billing page: the settings of the weekly billing, the preview of a week, making
 * a week's invoices by hand, who owes what, and writing down a payment made without Square.
 * Super Admin only (routes/web/billing.php).
 */
class BillingAdminController extends Controller
{
    use RendersPages;

    public function index(Request $request)
    {
        $week = $request->query('week');
        $view = view('billing.admin', ['overview' => AdminOverview::page(is_string($week) ? $week : null), 'error' => session()->get('error'), 'notice' => session()->get('billing_notice'),
            'title' => 'Billing', 'br1' => 'Billing', 'br2' => 'Super Admin']);

        return $this->page($request, $view);
    }

    public function settings(Request $request)
    {
        $refused = Settings::save($request->only([...array_keys(Settings::SWITCHES), 'invoice_time', 'charge_time', 'grace_days', 'holidays']), (int) Auth::id());

        return redirect('/billing-admin')->with($refused === null ? ['billing_notice' => 'The billing settings are saved.'] : ['error' => $refused]);
    }

    /** Makes the invoices of a week that has ended, for every pharmacy that has none for it yet. */
    public function issue(Request $request)
    {
        $day = (string) $request->input('week');
        $at = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone(BillingCalendar::TIMEZONE));
        if ($at === false || $at->format('Y-m-d') !== $day) {
            return redirect('/billing-admin')->with(['error' => 'Choose the week to invoice.']);
        }
        $back = '/billing-admin?week='.$day;
        if (empty($request->input('confirm'))) {
            return redirect($back)->with(['error' => 'Tick the box to confirm that the invoices of this week are to be made.']);
        }
        $week = BillingCalendar::weekOf($at);
        if ($week['to'] >= now()) {
            return redirect($back)->with(['error' => 'This week is not over yet. A week is invoiced after its Sunday.']);
        }
        $made = $there = $left = 0;
        foreach (IssueWeekInvoices::handle($week['from'], $week['to'], null, (int) Auth::id()) as $result) {
            $made += $result['outcome'] === IssueWeekInvoices::MADE ? 1 : 0;
            $there += $result['outcome'] === IssueWeekInvoices::EXISTS ? 1 : 0;
            $left += $result['unpriced'];
        }
        $count = fn (int $number, string $one, string $many): string => $number.' '.($number === 1 ? $one : $many);

        return redirect($back)->with(['billing_notice' => $count($made, 'invoice', 'invoices').' made for '.$week['from']->format('M j').' – '.$week['to']->format('M j, Y')
            .($there > 0 ? '; '.$count($there, 'pharmacy was', 'pharmacies were').' invoiced for it already' : '')
            .($left > 0 ? '; '.$count($left, 'delivery without a price was', 'deliveries without a price were').' left unbilled' : '')
            .'. Nothing was charged.']);
    }

    /**
     * Writes down that an invoice was paid without Square.
     *
     * @param  int|string  $pharmacy_id
     * @param  int|string  $invoice_id
     */
    public function recordPayment(Request $request, $pharmacy_id, $invoice_id)
    {
        $invoice = ctype_digit((string) $invoice_id) && ctype_digit((string) $pharmacy_id) ? DB::table('billing_invoices')->where('id', (int) $invoice_id)->where('pharmacy_id', (int) $pharmacy_id)->first() : null;
        abort_if($invoice === null, 404, 'Not found invoice');
        $refused = RecordPayment::handle((int) $invoice->id, (string) $request->input('method'), (string) $request->input('reference'), (int) Auth::id());

        return redirect('/billing/'.$invoice->pharmacy_id)->with($refused === null ? ['billing_notice' => 'Invoice #'.$invoice->id.' is written down as paid.'] : ['error' => $refused]);
    }
}
