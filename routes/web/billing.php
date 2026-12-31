<?php

use App\Http\Controllers\BillingAdminController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ServiceAreaController;
use App\Http\Controllers\QuickbookController;
use App\Http\Controllers\WeeklyBillingController;
use Illuminate\Support\Facades\Route;

// Invoices, payment methods and QuickBooks. Loaded by routes/web.php for signed-in, active accounts.

Route::get('/billing-old/{pharmacy_id}', [BillingController::class, 'billing2']);

Route::get('/billing/{pharmacy_id}', [BillingController::class, 'billing']);
Route::post('/billing/{pharmacy_id}', [BillingController::class, 'billingHandler']);
// The weekly invoices of the page (billing by delivery attempt): one invoice with its lines, Pay Now, and the pharmacy's AutoPay switch.
Route::get('/billing/{pharmacy_id}/weekly/{invoice_id}', [WeeklyBillingController::class, 'show']);
Route::post('/billing/{pharmacy_id}/weekly/{invoice_id}/pay', [WeeklyBillingController::class, 'pay']);
Route::post('/billing/{pharmacy_id}/autopay', [WeeklyBillingController::class, 'autopay']);
// A Super Admin lifts a pharmacy's restriction for unpaid invoices for a time, and ends that.
Route::post('/billing/{pharmacy_id}/override', [WeeklyBillingController::class, 'override'])->middleware('role:superadmin');
Route::post('/billing/{pharmacy_id}/override/end', [WeeklyBillingController::class, 'endOverride'])->middleware('role:superadmin');

// The Super Admin's billing page: settings, the preview of a week, making a week's invoices, who owes what.
Route::middleware('role:superadmin')->group(function (): void {
    Route::get('/billing-admin', [BillingAdminController::class, 'index']);
    Route::post('/billing-admin/settings', [BillingAdminController::class, 'settings']);
    Route::post('/billing-admin/issue', [BillingAdminController::class, 'issue']);
    Route::post('/billing/{pharmacy_id}/weekly/{invoice_id}/record-payment', [BillingAdminController::class, 'recordPayment']);
});

// Service areas: which states have Same Day and Next Day, each by itself, and the hub each state's Next Day goes through.
Route::middleware('role:superadmin')->group(function (): void {
    Route::get('/service-areas', [ServiceAreaController::class, 'index']);
    Route::post('/service-areas', [ServiceAreaController::class, 'save']);
    Route::post('/service-areas/same-day-nationwide', [ServiceAreaController::class, 'sameDayNationwide']);
    Route::post('/service-areas/check', [ServiceAreaController::class, 'gate']);
    Route::post('/service-areas/same-day-offers', [ServiceAreaController::class, 'sameDayOffers']);
    Route::post('/service-areas/launch', [ServiceAreaController::class, 'launch']);
    Route::post('/service-areas/hub/{office_id}', [ServiceAreaController::class, 'hub']);
});

Route::get('/cards', [PaymentController::class, 'cardAdd'])->middleware('role:superadmin,admin,dispadmin,logist');
Route::post('/cards', [PaymentController::class, 'cardAddHandler'])->middleware('role:superadmin,admin,dispadmin,logist');

Route::get('/payment-method/{pharmacy_id}', [PaymentController::class, 'cardPharmacyAdd']);
Route::post('/payment-method/{pharmacy_id}', [PaymentController::class, 'cardPharmacyAddHandler']);
Route::get('/payment-method/{pharmacy_id}/refill', [PaymentController::class, 'refillPharmacyBalance']);
Route::post('/payment-method/{pharmacy_id}/refill', [PaymentController::class, 'refillPharmacyBalanceHandler']);

Route::get('/quickbook', [QuickbookController::class, 'quickbook'])->middleware('allowed:admin');

Route::get('/quickbook_callback', [QuickbookController::class, 'quickbookCallback'])->middleware('allowed:admin');
