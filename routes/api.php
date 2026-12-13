<?php

use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\DeleteAccountController;
use App\Http\Controllers\Api\DeliveryTimeController;
use App\Http\Controllers\Api\DriverShiftController;
use App\Http\Controllers\Api\OrderFeedbackController;
use App\Http\Controllers\Integrations\BestRxController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\RouteController;
use App\Http\Controllers\Api\DispatchChatController;
use App\Http\Controllers\Api\DriverRouteController;
use App\Http\Controllers\Api\DriverSessionController;
use App\Http\Controllers\Api\FridgePhotoController;
use App\Http\Controllers\Api\RefillController;
use App\Http\Controllers\Api\RouteOfferController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\LexaAdminApiNoAuth;
use App\Http\Controllers\Integrations\MicroMerchantController;
use App\Http\Controllers\Integrations\PioneerRxController;
use App\Http\Controllers\TokenController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by bootstrap/app.php within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

//Route::middleware('auth:api')->get('/user', function (Request $request) {
    //return $request->user();
//});

Route::post('register', RegisterController::class);
Route::post('login', LoginController::class)->middleware('throttle:login');
Route::post('logout', LogoutController::class)->middleware('auth:api');
// Self-service account deletion; works even while the account is pending approval.
Route::post('account/delete', DeleteAccountController::class)->middleware('auth:api');

Route::get('/pharmacy-list', [LexaAdminApiNoAuth::class, 'pharmacyList']);
Route::post('/driver-create', [LexaAdminApiNoAuth::class, 'driversUsersAddHandler']);
// Resets the password to a random one and texts it; limited so nobody can do that to someone else over and over.
Route::post('/user/reset/', [LexaAdminApiNoAuth::class, 'reSendAuthMessage'])->middleware('throttle:password-reset');

// Called by the chat page in the mobile apps' web view: a bearer token or the page's signature says who is asking.
Route::middleware('chat.viewer')->group(function () {
    Route::post('/chat-token', [TokenController::class, 'generate'])->name('token-generate');
    Route::post('/users/get/', [LexaAdminApiNoAuth::class, 'getUserInfo']);
    Route::post('/chats/new_message', [LexaAdminApiNoAuth::class, 'new_message']);
});

Route::post('/telegram/auth/', [LexaAdminApiNoAuth::class, 'telegramAuth']);

Route::group(['prefix' => 'bestrx'], function () {
    Route::get('/Store', [BestRxController::class, 'getpharmacyinfo']);
    Route::post('/Order/CreateOrder', [BestRxController::class, 'orderAdd']);
    Route::post('/Address/ValidateAddress', [BestRxController::class, 'validateAddress']);
    Route::post('/Order/CancelOrder', [BestRxController::class, 'orderDelete']);
    Route::get('/orders/ticket', [BestRxController::class, 'ordersTicket']);
    Route::get('/orders/ticket/print', [BestRxController::class, 'ordersTicketPrintPdf']);
    Route::any('{any}', [BestRxController::class, 'NotFound'])->where('any', '.*');
});

Route::group(['prefix' => 'merchant'], function () {
    Route::get('/getpharmacyinfo/{pharmacy_id}', [MicroMerchantController::class, 'getpharmacyinfo']);
    Route::post('/orders', [MicroMerchantController::class, 'orderAdd']);
    Route::post('/orders/status', [MicroMerchantController::class, 'orderStatus']);
    Route::post('/orders/{order_id}/prescriptions', [MicroMerchantController::class, 'orderRxAdd']);
    Route::delete('/orders/{order_id}/prescriptions/{rx_number}', [MicroMerchantController::class, 'orderRxDelete']);
    Route::delete('/orders/{order_id}', [MicroMerchantController::class, 'orderDelete']);
    Route::get('/orders/ticket', [MicroMerchantController::class, 'ordersTicket']);
    Route::get('/orders/ticket/print', [MicroMerchantController::class, 'ordersTicketPrintPdf']);
    Route::any('{any}', [MicroMerchantController::class, 'NotFound'])->where('any', '.*');
});

Route::group(['prefix' => 'enterprise'], function () {
    Route::post('/IsAuthenticated', [PioneerRxController::class, 'IsAuthenticated']);
    Route::any('{any}', [PioneerRxController::class, 'NotFound'])->where('any', '.*');
});

// Signed in with a token, on an account that is neither blocked nor waiting for approval.
Route::middleware(['auth:api', 'active.api'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'profile']);
    Route::get('/banner', [ProfileController::class, 'banner']);
    Route::post('/profile', [ProfileController::class, 'profileHandler']);
    Route::get('/profile/family_members', [ProfileController::class, 'profileFamily_members']);
    Route::post('/profile/family_members/add', [ProfileController::class, 'profileFamily_membersAddHandler']);
    Route::post('/profile/family_members/remove', [ProfileController::class, 'profileFamily_membersRemoveHandler']);
    Route::get('/patient/home', [ProfileController::class, 'patient_home']);
    Route::get('/refills', [RefillController::class, 'index']);
    Route::post('/refills', [RefillController::class, 'store']);
    Route::get('/orders', [OrderController::class, 'ordersList']);
    // Every order of a stop with its prescriptions in one answer, instead of one request an order.
    Route::get('/orders/batch', \App\Http\Controllers\Api\StopOrdersController::class);
    Route::get('/orders/show/{order_id}', [OrderController::class, 'ordersShow']);
    Route::post('/orders/show/{order_id}', [OrderController::class, 'ordersShowHandler']);
    Route::get('/cards', [PaymentController::class, 'cards']);
    Route::post('/cards/add', [PaymentController::class, 'cardAddHandler']);
    Route::get('/cards/add_link', [PaymentController::class, 'cardPageLink']);
    Route::get('/routes', [RouteController::class, 'routes']);
    Route::get('/routes-logs', [RouteController::class, 'routesLogs']);
    Route::get('/routes/show/{route_id}', [RouteController::class, 'routesShow']);
    Route::get('/orders/delivery_times', [DeliveryTimeController::class, 'index']);
    Route::post('/orders/delivery_times', [DeliveryTimeController::class, 'update']);
    Route::post('/orders/qr_scaned', [DeliveryController::class, 'qr_scanedHandler']);
    Route::post('/orders/drop_off_qr', [DeliveryController::class, 'orderPatientQr']);
    Route::post('/orders/drop_off_qr2', [DeliveryController::class, 'orderPatientQr2']);
    Route::post('/orders/drop_off', [DeliveryController::class, 'drop_offHandler']);
    Route::post('/orders/signature', [DeliveryController::class, 'signatureHandler']);
    // A fridge order: the driver's photo of the medication in the portable fridge, for the pharmacy.
    Route::post('/orders/fridge_photo', [FridgePhotoController::class, 'store']);
    // An order that needs an ID check: the scan of the customer's ID and the picture of its front.
    Route::post('/orders/id_check', [\App\Http\Controllers\Api\CustomerIdController::class, 'scan']);
    Route::post('/orders/id_photo', [\App\Http\Controllers\Api\CustomerIdController::class, 'photo']);
    Route::post('/orders/update_status', [OrderController::class, 'update_status']);
    Route::post('/orders/{order_id}/add_note', [OrderFeedbackController::class, 'storeNote']);
    // "I won't be home": the patient asks for the package to be left at a spot, or for another day; the driver reports a spot that cannot be reached.
    Route::get('/orders/{order_id}/not-home', [\App\Http\Controllers\Api\NotHomeController::class, 'show'])->whereNumber('order_id');
    Route::post('/orders/{order_id}/not-home/leave', [\App\Http\Controllers\Api\NotHomeController::class, 'leave'])->whereNumber('order_id');
    Route::post('/orders/{order_id}/not-home/code', [\App\Http\Controllers\Api\NotHomeController::class, 'code'])->whereNumber('order_id')->middleware('throttle:10,10');
    Route::post('/orders/{order_id}/not-home/verify', [\App\Http\Controllers\Api\NotHomeController::class, 'verify'])->whereNumber('order_id')->middleware('throttle:30,10');
    Route::post('/orders/{order_id}/not-home/withdraw', [\App\Http\Controllers\Api\NotHomeController::class, 'withdraw'])->whereNumber('order_id');
    Route::post('/orders/{order_id}/not-home/by-phone', [\App\Http\Controllers\Api\NotHomeController::class, 'askByPhone'])->whereNumber('order_id');
    Route::post('/orders/{order_id}/not-home/reschedule', [\App\Http\Controllers\Api\NotHomeController::class, 'reschedule'])->whereNumber('order_id');
    Route::post('/orders/{order_id}/not-home/no-access', [\App\Http\Controllers\Api\NotHomeController::class, 'noAccess'])->whereNumber('order_id');
    Route::post('/orders/{order_id}/rating', [OrderFeedbackController::class, 'storeRating']);
    Route::post('/orders/copay/pay/{order_id}', [PaymentController::class, 'payCopay']);
    Route::post('/orders/copay/pay_cash/{order_id}', [PaymentController::class, 'PayedCashCopay']);
    Route::post('/orders/copay/pay_check/{order_id}', [PaymentController::class, 'PayedCheckCopay']);
    Route::post('/orders/copay/method/{order_id}', [PaymentController::class, 'chooseCopayMethod']);
    Route::post('/orders/copay/not_pay/{order_id}', [PaymentController::class, 'notPayedCashCopay']);
    Route::post('/driver/add_location', [DriverShiftController::class, 'storeLocation']);
    Route::get('/driver/qr', [DriverShiftController::class, 'qr']);
    Route::get('/driver/packages', [DeliveryController::class, 'packages']);
    Route::get('/driver/manifest', [DriverRouteController::class, 'manifest']);
    Route::post('/driver/arrived', [DriverRouteController::class, 'arrived']);
    // Hub check-in: the driver's day at the hub, step by step.
    Route::get('/driver/session', [DriverSessionController::class, 'show']);
    Route::post('/driver/session/check-in', [DriverSessionController::class, 'checkIn']);
    Route::post('/driver/session/license', [DriverSessionController::class, 'license']);
    Route::post('/driver/session/bin', [DriverSessionController::class, 'bin']);
    // The driver app's chat with dispatch: the dashboard's Internal chat, as one conversation.
    Route::get('/dispatch-chat', [DispatchChatController::class, 'index']);
    Route::post('/dispatch-chat', [DispatchChatController::class, 'store']);
    Route::get('/dispatch-chat/unread', [DispatchChatController::class, 'unread']);
    Route::post('/update/device', [ProfileController::class, 'updateDevice']);
    Route::get('/driver/status', [DriverShiftController::class, 'status']);
    Route::get('/driver/status/start', [DriverShiftController::class, 'start']);
    Route::get('/driver/status/finish', [DriverShiftController::class, 'finish']);
    Route::get('/test/notification/{user_id}', [ChatController::class, 'testNotification']);
    Route::get('/user/countunread', [ChatController::class, 'userCountunread']);
    Route::get('/chats', [ChatController::class, 'chats']);
    Route::get('/chats/user/{user_id}', [ChatController::class, 'chatUser']);
    Route::get('/routes/start', [RouteController::class, 'startRoute']);
    Route::get('/route-offers', [RouteOfferController::class, 'index']);
    Route::post('/route-offers/{offer_id}/accept', [RouteOfferController::class, 'accept'])->whereNumber('offer_id');
    Route::get('/user/count_noread', [ChatController::class, 'get_unread_mess']);
    Route::get('/driver/payouts', [DriverShiftController::class, 'payouts']);
    Route::get('/driver/earnings', [DriverShiftController::class, 'earnings']);
    Route::get('/news', [ProfileController::class, 'news']);
});
