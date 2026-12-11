<?php

use App\Http\Controllers\LexaAdminApiNoAuth;
use App\Http\Controllers\DispatchingController;
use App\Http\Controllers\DriverAttendanceController;
use App\Http\Controllers\HubController;
use App\Http\Controllers\HubSettingsController;
use App\Http\Controllers\RouteBuilderController;
use App\Http\Controllers\RouteOfferController;
use App\Http\Controllers\RoutePlanningController;
use App\Http\Controllers\RouteTemplatesController;
use Illuminate\Support\Facades\Route;

// Route planning, the dispatch board, route templates and route offers. Loaded by routes/web.php for signed-in, active accounts.

// For a pharmacy's staff the route pages are part of the software subscription (own-drivers).
Route::get('/routes-list', [RoutePlanningController::class, 'orders'])->middleware(['role:superadmin,admin,dispadmin,logist,medic', 'own-drivers']);

Route::get('/routes-drivers', [RoutePlanningController::class, 'drivers'])->middleware(['role:superadmin,admin,dispadmin,logist,medic', 'own-drivers']);

Route::get('/routes-pharmacys', [RoutePlanningController::class, 'pharmacies'])->middleware('role:superadmin,admin,dispadmin,logist');

Route::get('/routes-list/show/{order_id}', [RoutePlanningController::class, 'showOrder'])->middleware('own-drivers');
Route::post('/routes-list/show/{order_id}', [RoutePlanningController::class, 'assignOrder'])->middleware('own-drivers');
// The assign-a-driver map asks for each driver's name; the page had been calling an address that did not exist.
Route::post('/users/get', [LexaAdminApiNoAuth::class, 'getUserInfo'])->middleware('role:superadmin,admin,dispadmin,logist,medic');

Route::get('/routes-list/driver/{driver_id}', [RoutePlanningController::class, 'showDriver'])->middleware('own-drivers');
Route::post('/routes-list/driver/{driver_id}', [RoutePlanningController::class, 'updateDriver'])->middleware('own-drivers');

Route::middleware('role:superadmin,admin,dispadmin,logist')->group(function () {
    Route::get('/dispatching', [DispatchingController::class, 'index']);
    Route::post('/dispatching', [DispatchingController::class, 'update']);
    Route::get('/dispatching/show/{driver_id}', [DispatchingController::class, 'show']);
    Route::post('/dispatching/show/{driver_id}', [DispatchingController::class, 'recalculateEta']);
});

Route::middleware(['role:superadmin,admin,dispadmin,logist,medic', 'own-drivers'])->group(function () {
    Route::resource('route-templates', RouteTemplatesController::class)->only(['index', 'store', 'show', 'destroy']);
    Route::post('route-templates/{id}/items', [RouteTemplatesController::class, 'updateItems']);
    Route::post('route-templates/{id}/assign', [RouteTemplatesController::class, 'assignToDriver']);
});

Route::middleware('role:superadmin,admin,dispadmin,logist')->group(function () {
    Route::get('/routes/create', [RouteBuilderController::class, 'create']);
    Route::post('/routes/preview', [RouteBuilderController::class, 'preview']);
    Route::get('/route-offers', [RouteOfferController::class, 'index']);
    Route::post('/route-offers', [RouteOfferController::class, 'store']);
    Route::post('/route-offers/add', [RouteOfferController::class, 'addToRoute']);
    Route::post('/route-offers/{offer_id}/withdraw', [RouteOfferController::class, 'withdraw'])->whereNumber('offer_id');
});

// The hub. Hub employees work here and nowhere else; dispatch and managers can do everything a hub employee can.
Route::middleware('role:superadmin,admin,dispadmin,logist,hub')->group(function () {
    Route::get('/hub', [HubController::class, 'index']);
    Route::post('/hub/sort', [HubController::class, 'sort']);
    Route::get('/hub/checkout/{driver_id}', [HubController::class, 'checkout'])->whereNumber('driver_id');
    Route::post('/hub/checkout/{driver_id}', [HubController::class, 'settle'])->whereNumber('driver_id');
    Route::post('/hub/checkout/{driver_id}/scan', [HubController::class, 'receive'])->whereNumber('driver_id');
    Route::post('/hub/checkout/{driver_id}/set-aside', [HubController::class, 'setAside'])->whereNumber('driver_id');
    Route::post('/hub/checkout/{driver_id}/reconcile', [HubController::class, 'reconcile'])->whereNumber('driver_id');
    // Driver attendance: the day's check-ins, and what hub staff and managers do by hand.
    // The hub's five sections: Overview (/hub), Packages & Sorting, Routes & Bins, Driver Check-In / Out, and Hub Settings.
    Route::get('/hub/counts', [HubController::class, 'counts']);
    Route::get('/hub/packages', [HubController::class, 'packages']);
    Route::post('/hub/receive-scan', [HubController::class, 'receiveScan']);
    Route::get('/hub/routes', [HubController::class, 'routes']);
    Route::post('/hub/bins/return', [HubController::class, 'returnBin']);
    Route::post('/hub/routes/{route_id}/bins', [HubController::class, 'addBin'])->whereNumber('route_id');
    Route::post('/hub/routes/{route_id}/bins/{row_id}/remove', [HubController::class, 'removeBin'])->whereNumber(['route_id', 'row_id']);
    Route::get('/hub/progress', [HubController::class, 'progress']);
    Route::get('/hub/drivers', [HubController::class, 'drivers']);
    Route::middleware('role:superadmin,admin,dispadmin')->group(function () {
        Route::get('/hub/settings', [HubSettingsController::class, 'index']);
        Route::post('/hub/settings/shelves', [HubSettingsController::class, 'addShelf']);
        Route::post('/hub/settings/shelves/{shelf_id}/remove', [HubSettingsController::class, 'removeShelf'])->whereNumber('shelf_id');
        Route::post('/hub/settings/bins', [HubSettingsController::class, 'addBins']);
        Route::post('/hub/settings/bins/{bin_id}', [HubSettingsController::class, 'updateBin'])->whereNumber('bin_id');
        Route::post('/hub/settings/operations', [HubSettingsController::class, 'saveOperations']);
        Route::get('/hub/settings/bin-labels', [HubSettingsController::class, 'binLabels']);
        Route::post('/hub/settings/employees', [HubSettingsController::class, 'addEmployee']);
        Route::post('/hub/settings/employees/{user_id}/remove', [HubSettingsController::class, 'removeEmployee'])->whereNumber('user_id');
    });
    Route::get('/hub/attendance', [DriverAttendanceController::class, 'index']);
    Route::get('/hub/attendance/export', [DriverAttendanceController::class, 'export']);
    Route::post('/hub/attendance/check-in', [DriverAttendanceController::class, 'checkIn']);
    Route::post('/hub/attendance/{session_id}/license', [DriverAttendanceController::class, 'acceptLicense'])->whereNumber('session_id');
    Route::post('/hub/attendance/{session_id}/load', [DriverAttendanceController::class, 'acceptLoad'])->whereNumber('session_id');
    Route::post('/hub/attendance/{session_id}/check-out', [DriverAttendanceController::class, 'checkOut'])->whereNumber('session_id');
});
