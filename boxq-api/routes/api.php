<?php

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\GoodsReceiptController;
use App\Http\Controllers\MetaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OcrController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\RequisitionController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\VendorPortalController;
use App\Http\Controllers\XenditWebhookController;
use App\Http\Middleware\EnsureAccountIsActive;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/meta', [MetaController::class, 'show'])->middleware('throttle:api');

Route::get('/requisitions/{id}/email-approval', [RequisitionController::class, 'emailApproval'])
    ->middleware('throttle:webhook');
Route::post('/requisitions/{id}/email-approval', [RequisitionController::class, 'emailApprovalAction'])
    ->middleware('throttle:webhook');

Route::post('/webhooks/xendit', [XenditWebhookController::class, 'handleDisbursement'])
    ->middleware(['xendit.webhook', 'throttle:webhook']);

Route::middleware(['auth:sanctum', EnsureAccountIsActive::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'me']);

    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::get('/users/{user}', [UserController::class, 'show']);
    Route::put('/users/{user}', [UserController::class, 'update']);
    Route::post('/user/delegate', [UserController::class, 'setDelegation']);

    Route::put('/user/password', [ProfileController::class, 'updatePassword']);
    Route::post('/user/avatar', [ProfileController::class, 'uploadAvatar']);
    Route::put('/user/preferences', [ProfileController::class, 'updatePreferences']);

    Route::get('/requisitions', [RequisitionController::class, 'index']);
    Route::post('/requisitions', [RequisitionController::class, 'store']);
    Route::match(['put', 'post'], '/requisitions/{requisition}', [RequisitionController::class, 'update']);
    Route::get('/requisitions/{requisition}', [RequisitionController::class, 'show']);
    Route::patch('/requisitions/{requisition}/status', [RequisitionController::class, 'updateStatus']);
    Route::post('/requisitions/{requisition}/assign-vendor', [RequisitionController::class, 'assignVendor']);
    Route::post('/requisitions/{requisition}/invoice', [RequisitionController::class, 'uploadInvoice']);
    Route::get('/requisitions/{requisition}/po', [RequisitionController::class, 'downloadPoPdf']);
    Route::post('/requisitions/{requisition}/send-po', [RequisitionController::class, 'sendPoToVendor']);
    Route::get('/requisitions/{requisition}/file/{type}', [RequisitionController::class, 'downloadFile']);
    Route::post('/requisitions/{requisition}/recall', [RequisitionController::class, 'recall']);
    Route::post('/requisitions/{requisition}/cancel', [RequisitionController::class, 'cancel']);
    Route::get('/requisitions/{requisition}/audit-logs', [AnalyticsController::class, 'auditLogs']);

    Route::post('/ocr/scan-invoice', [OcrController::class, 'scanInvoice']);
    Route::post('/ocr/poll-invoice', [OcrController::class, 'pollInvoice']);

    Route::get('/vendor-portal/orders', [VendorPortalController::class, 'index']);
    Route::get('/vendor-portal/orders/{requisition}', [VendorPortalController::class, 'show']);
    Route::post('/vendor-portal/orders/{requisition}/invoice', [VendorPortalController::class, 'uploadInvoice']);
    Route::get('/vendor-portal/orders/{requisition}/invoice', [VendorPortalController::class, 'downloadInvoice']);

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read', [NotificationController::class, 'markAsRead']);

    Route::get('/budgets', [BudgetController::class, 'index']);
    Route::get('/budget/current', [BudgetController::class, 'current']);
    Route::post('/budgets', [BudgetController::class, 'store']);

    Route::get('/grn', [GoodsReceiptController::class, 'index']);
    Route::post('/grn', [GoodsReceiptController::class, 'store']);

    Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboard']);
    Route::get('/analytics/export', [AnalyticsController::class, 'exportCsv'])->middleware('throttle:exports');

    Route::get('/vendors', [VendorController::class, 'index']);
    Route::post('/vendors', [VendorController::class, 'store']);
    Route::get('/vendors/{vendor}', [VendorController::class, 'show']);
    Route::put('/vendors/{vendor}', [VendorController::class, 'update']);
    Route::delete('/vendors/{vendor}', [VendorController::class, 'destroy']);

    Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
    Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
    Route::get('/purchase-orders/{purchase_order}/pdf', [PurchaseOrderController::class, 'downloadPdf'])
        ->name('purchase-orders.pdf');

    Route::apiResource('products', ProductController::class);
});
