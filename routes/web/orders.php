<?php

use App\Http\Controllers\AllOrdersController;
use App\Http\Controllers\FacilityOrderController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderCreationController;
use App\Http\Controllers\OrderExceptionController;
use App\Http\Controllers\OrderPrintController;
use App\Http\Controllers\OrderSheetImportController;
use App\Http\Controllers\OrderStatusController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\RefillController;
use App\Http\Controllers\ReturnedPackageController;
use Illuminate\Support\Facades\Route;

// Orders: lists, creation, editing, status changes, printing and copay payment. Loaded by routes/web.php for signed-in, active accounts.

Route::post('/orders/{pharmacy_id}/ready', [OrderController::class, 'markReady']);

Route::get('/pay/copay/{order_id}', [PaymentController::class, 'payCopay']);
Route::post('/pay/copay/{order_id}', [PaymentController::class, 'payCopayHandler']);

// Refills patients asked for in the app, answered by the pharmacy.
Route::get('/refills', [RefillController::class, 'index'])->middleware('role:medic,superadmin,admin,dispadmin');
Route::post('/refills/{refill_id}/answer', [RefillController::class, 'answer'])->whereNumber('refill_id')->middleware('role:medic,superadmin,admin,dispadmin');

Route::get('/orders/add', [OrderCreationController::class, 'create'])->name('orders.create');
Route::get('/orders/facilitys_add', [OrderCreationController::class, 'createFacility'])->name('orders.facility.create');
Route::get('/orders/{pharmacy_id}', [OrderController::class, 'index'])->whereNumber('pharmacy_id');
Route::post('/orders/{pharmacy_id}', [OrderController::class, 'updateStatus'])->whereNumber('pharmacy_id');
// A package that was not delivered is back at the pharmacy it came from (Same Day, which has no hub).
Route::post('/orders/{pharmacy_id}/received-back/{order_id}', [ReturnedPackageController::class, 'store'])->whereNumber('pharmacy_id')->whereNumber('order_id');
Route::get('/orders', [AllOrdersController::class, 'index'])->middleware('role:superadmin,admin,dispadmin,driver,logist');
Route::post('/orders', [AllOrdersController::class, 'updateStatus'])->middleware('allowed:admin');
Route::get('/orders/day/print', [OrderPrintController::class, 'day']);
Route::get('/orders/ticket/print', [OrderPrintController::class, 'ticket'])->name('orders.ticket')->middleware('role:medic,superadmin,admin,dispadmin,driver,logist');
Route::get('/orders/tickets/print', [OrderPrintController::class, 'tickets'])->middleware('role:medic,superadmin,admin,dispadmin,driver,logist');
Route::get('/orders/{pharmacy_id}/edit/{order_id}', [OrderController::class, 'edit']);
Route::post('/orders/{pharmacy_id}/edit/{order_id}', [OrderController::class, 'update']);
Route::get('/orders/preview/{order_id}', [OrderController::class, 'preview']);
Route::get('/orders/{pharmacy_id}/facilitys_edit/{order_id}', [FacilityOrderController::class, 'edit']);
Route::post('/orders/{pharmacy_id}/facilitys_edit/{order_id}', [FacilityOrderController::class, 'update']);
Route::get('/orders/{pharmacy_id}/show/{order_id}', [OrderController::class, 'show'])->name('orders.show');
Route::post('/orders/{pharmacy_id}/status/{order_id}', [OrderStatusController::class, 'update'])->whereNumber(['pharmacy_id', 'order_id'])->name('orders.status.update');
Route::post('/orders/{pharmacy_id}/exceptions/{order_id}/{exception_id}/approve', [OrderExceptionController::class, 'approve'])->whereNumber(['pharmacy_id', 'order_id', 'exception_id'])->name('orders.exceptions.approve');
Route::post('/orders/{pharmacy_id}/exceptions/{order_id}/{exception_id}/reject', [OrderExceptionController::class, 'reject'])->whereNumber(['pharmacy_id', 'order_id', 'exception_id'])->name('orders.exceptions.reject');
Route::post('/orders/{pharmacy_id}/show/{order_id}', [OrderController::class, 'handleShowAction']);
Route::post('/orders/{pharmacy_id}/quote', \App\Http\Controllers\OrderQuoteController::class)->whereNumber('pharmacy_id');
Route::get('/orders/{pharmacy_id}/id-photo/{order_id}', \App\Http\Controllers\CustomerIdPhotoController::class)->whereNumber(['pharmacy_id', 'order_id']);
// A customer who will not be home asks to have the package left with its co-pay unpaid: the pharmacy approves or denies.
Route::post('/orders/{pharmacy_id}/show/{order_id}/not-home/{request_id}', \App\Http\Controllers\NotHomeApprovalController::class)->whereNumber(['pharmacy_id', 'order_id', 'request_id'])->name('orders.not-home.decide');
Route::get('/orders/{pharmacy_id}/show/{order_id}/not-home/{request_id}/photo', [\App\Http\Controllers\NotHomeApprovalController::class, 'photo'])->whereNumber(['pharmacy_id', 'order_id', 'request_id'])->name('orders.not-home.photo');
// The delivery slip a pharmacy uploaded: as uploaded, and with the signature on it once the order is delivered.
Route::get('/orders/{pharmacy_id}/slip/{order_id}', [\App\Http\Controllers\DeliverySlipController::class, 'show'])->whereNumber(['pharmacy_id', 'order_id'])->name('orders.slip');
Route::get('/orders/{pharmacy_id}/slips', [\App\Http\Controllers\DeliverySlipController::class, 'day'])->whereNumber('pharmacy_id')->name('orders.slips');
// Many orders from one spreadsheet: upload, check every row, then create.
Route::get('/orders/{pharmacy_id}/import', [OrderSheetImportController::class, 'form'])->whereNumber('pharmacy_id')->name('orders.import');
Route::post('/orders/{pharmacy_id}/import', [OrderSheetImportController::class, 'check'])->whereNumber('pharmacy_id')->name('orders.import.check');
Route::get('/orders/{pharmacy_id}/import/template', [OrderSheetImportController::class, 'template'])->whereNumber('pharmacy_id')->name('orders.import.template');
Route::post('/orders/{pharmacy_id}/import/{batch}', [OrderSheetImportController::class, 'create'])->whereNumber('pharmacy_id')->name('orders.import.create');
Route::get('/orders/{pharmacy_id}/add', [OrderController::class, 'create'])->whereNumber('pharmacy_id')->name('orders.pharmacy.create');
Route::post('/orders/{pharmacy_id}/add', [OrderController::class, 'store'])->whereNumber('pharmacy_id')->name('orders.pharmacy.store');
Route::get('/orders/{pharmacy_id}/facilitys_add', [FacilityOrderController::class, 'create'])->whereNumber('pharmacy_id')->name('orders.pharmacy.facility.create');
Route::post('/orders/{pharmacy_id}/facilitys_add', [FacilityOrderController::class, 'store'])->whereNumber('pharmacy_id')->name('orders.pharmacy.facility.store');
Route::get('/orders/{pharmacy_id}/statistic', [OrderController::class, 'statistic']);
Route::post('/orders/{pharmacy_id}/statistic', [OrderController::class, 'statisticForDate']);
Route::get('/orders/get_records/{order_id}', [OrderController::class, 'callRecordings'])->middleware('role:superadmin,admin,dispadmin,logist,medic');
