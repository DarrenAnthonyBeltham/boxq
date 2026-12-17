<?php

use App\Http\Controllers\AiController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\ApprovalRuleController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\GoodsReceiptController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\MetaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OcrController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductivityController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\RequisitionController;
use App\Http\Controllers\RfqController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SecurityAndComplianceController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\VendorPortalController;
use App\Http\Controllers\XenditWebhookController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureFullAccessToken;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/login/2fa', [AuthController::class, 'verifyTwoFactorLogin'])->middleware('throttle:login');
Route::get('/meta', [MetaController::class, 'show'])->middleware('throttle:api');
Route::get('/health', [IntegrationController::class, 'health']);
Route::get('/auth/sso/providers', [SecurityAndComplianceController::class, 'ssoProviders']);
Route::get('/auth/sso/{provider}/redirect', [SecurityAndComplianceController::class, 'ssoRedirect'])->middleware('throttle:login');
Route::match(['get', 'post'], '/auth/sso/{provider}/callback', [SecurityAndComplianceController::class, 'ssoCallback'])->middleware('throttle:login');
Route::post('/auth/sso/exchange', [SecurityAndComplianceController::class, 'exchangeSsoCode'])->middleware('throttle:login');

Route::get('/requisitions/{id}/email-approval', [RequisitionController::class, 'emailApproval'])
    ->middleware('throttle:webhook');
Route::post('/requisitions/{id}/email-approval', [RequisitionController::class, 'emailApprovalAction'])
    ->middleware('throttle:webhook');

Route::post('/webhooks/xendit', [XenditWebhookController::class, 'handleDisbursement'])
    ->middleware(['xendit.webhook', 'throttle:webhook']);

Route::middleware(['auth:sanctum', EnsureAccountIsActive::class, EnsureFullAccessToken::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'me']);

    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::get('/users/mentionable', [CommentController::class, 'mentionableUsers']);
    Route::get('/users/{user}', [UserController::class, 'show']);
    Route::put('/users/{user}', [UserController::class, 'update']);
    Route::post('/user/delegate', [UserController::class, 'setDelegation']);

    Route::put('/user/password', [ProfileController::class, 'updatePassword']);
    Route::post('/user/avatar', [ProfileController::class, 'uploadAvatar']);
    Route::put('/user/preferences', [ProfileController::class, 'updatePreferences']);

    Route::get('/requisitions', [RequisitionController::class, 'index']);
    Route::post('/requisitions', [RequisitionController::class, 'store']);
    Route::post('/requisitions/bulk-approve', [ProductivityController::class, 'bulkApprove']);
    Route::post('/requisitions/bulk-assign-vendor', [ProductivityController::class, 'bulkAssignVendor']);
    Route::match(['put', 'post'], '/requisitions/{requisition}', [RequisitionController::class, 'update']);
    Route::get('/requisitions/{requisition}', [RequisitionController::class, 'show']);
    Route::post('/requisitions/{requisition}/duplicate', [ProductivityController::class, 'duplicateRequisition']);
    Route::patch('/requisitions/{requisition}/status', [RequisitionController::class, 'updateStatus']);
    Route::post('/requisitions/{requisition}/assign-vendor', [RequisitionController::class, 'assignVendor']);
    Route::post('/requisitions/{requisition}/invoice', [RequisitionController::class, 'uploadInvoice']);
    Route::get('/requisitions/{requisition}/po', [RequisitionController::class, 'downloadPoPdf']);
    Route::post('/requisitions/{requisition}/send-po', [RequisitionController::class, 'sendPoToVendor']);
    Route::get('/requisitions/{requisition}/file/{type}', [RequisitionController::class, 'downloadFile']);
    Route::get('/requisitions/{requisition}/file/{type}/preview', [RequisitionController::class, 'previewFile']);
    Route::post('/requisitions/{requisition}/recall', [RequisitionController::class, 'recall']);
    Route::post('/requisitions/{requisition}/cancel', [RequisitionController::class, 'cancel']);
    Route::get('/requisitions/{requisition}/audit-logs', [AnalyticsController::class, 'auditLogs']);
    Route::get('/requisitions/{requisition}/comments', [CommentController::class, 'index']);
    Route::post('/requisitions/{requisition}/comments', [CommentController::class, 'store']);

    Route::get('/search', [SearchController::class, 'search']);

    Route::get('/requisition-templates', [ProductivityController::class, 'listTemplates']);
    Route::post('/requisition-templates', [ProductivityController::class, 'storeTemplate']);
    Route::delete('/requisition-templates/{template}', [ProductivityController::class, 'deleteTemplate']);

    Route::get('/recurring-requisitions', [ProductivityController::class, 'listRecurring']);
    Route::post('/recurring-requisitions', [ProductivityController::class, 'storeRecurring']);
    Route::delete('/recurring-requisitions/{recurring}', [ProductivityController::class, 'deleteRecurring']);

    Route::get('/saved-filters', [ProductivityController::class, 'listSavedFilters']);
    Route::post('/saved-filters', [ProductivityController::class, 'storeSavedFilter']);
    Route::delete('/saved-filters/{savedFilter}', [ProductivityController::class, 'deleteSavedFilter']);

    Route::post('/vendors/import', [ProductivityController::class, 'importVendorsCsv']);
    Route::post('/products/import', [ProductivityController::class, 'importProductsCsv']);

    Route::get('/onboarding', [ProductivityController::class, 'onboarding']);
    Route::post('/onboarding/dismiss', [ProductivityController::class, 'dismissOnboarding']);

    Route::post('/ocr/scan-invoice', [OcrController::class, 'scanInvoice']);
    Route::post('/ocr/poll-invoice', [OcrController::class, 'pollInvoice']);

    Route::get('/vendor-portal/orders', [VendorPortalController::class, 'index']);
    Route::get('/vendor-portal/orders/{requisition}', [VendorPortalController::class, 'show']);
    Route::post('/vendor-portal/orders/{requisition}/invoice', [VendorPortalController::class, 'uploadInvoice']);
    Route::get('/vendor-portal/orders/{requisition}/invoice', [VendorPortalController::class, 'downloadInvoice']);
    Route::get('/vendor-portal/purchase-orders', [VendorPortalController::class, 'purchaseOrders']);
    Route::post('/vendor-portal/purchase-orders/{purchaseOrder}/acknowledge', [VendorPortalController::class, 'acknowledgePurchaseOrder']);
    Route::post('/vendor-portal/purchase-orders/{purchaseOrder}/fulfillment', [VendorPortalController::class, 'updateFulfillment']);
    Route::get('/vendor-portal/purchase-orders/{purchaseOrder}/pdf', [VendorPortalController::class, 'downloadPurchaseOrderPdf']);
    Route::get('/vendor-portal/rfqs', [VendorPortalController::class, 'rfqs']);
    Route::post('/vendor-portal/rfqs/{rfq}/quote', [VendorPortalController::class, 'submitRfqQuote']);

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read', [NotificationController::class, 'markAsRead']);

    Route::get('/budgets', [BudgetController::class, 'index']);
    Route::get('/budget/current', [BudgetController::class, 'current']);
    Route::post('/budgets', [BudgetController::class, 'store']);
    Route::post('/budgets/reallocate', [BudgetController::class, 'reallocate']);
    Route::post('/budgets/rollover', [BudgetController::class, 'rollover']);
    Route::get('/budgets/{budget}/ledger', [BudgetController::class, 'ledger']);

    Route::get('/approval-rules', [ApprovalRuleController::class, 'index']);
    Route::get('/approvals/overdue', [ApprovalRuleController::class, 'overdueApprovals']);
    Route::post('/approval-rules', [ApprovalRuleController::class, 'store']);
    Route::post('/approval-rules/reorder', [ApprovalRuleController::class, 'reorder']);
    Route::post('/approval-rules/simulate', [ApprovalRuleController::class, 'simulate']);
    Route::post('/approval-rules/seed-defaults', [ApprovalRuleController::class, 'seedDefaults']);
    Route::put('/approval-rules/{approvalRule}', [ApprovalRuleController::class, 'update']);
    Route::delete('/approval-rules/{approvalRule}', [ApprovalRuleController::class, 'destroy']);

    Route::get('/grn', [GoodsReceiptController::class, 'index']);
    Route::get('/grn/requisition/{requisition}', [GoodsReceiptController::class, 'forRequisition']);
    Route::post('/grn', [GoodsReceiptController::class, 'store']);

    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::post('/invoices', [InvoiceController::class, 'store']);
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::post('/invoices/{invoice}/rematch', [InvoiceController::class, 'rematch']);
    Route::post('/invoices/{invoice}/override', [InvoiceController::class, 'override']);

    Route::get('/payments', [PaymentController::class, 'index']);
    Route::post('/payments/schedule', [PaymentController::class, 'schedule']);
    Route::post('/payments/{payment}/retry', [PaymentController::class, 'retry']);
    Route::get('/payments/{payment}/remittance-pdf', [PaymentController::class, 'remittancePdf']);
    Route::get('/payments/cash-flow-forecast', [PaymentController::class, 'cashFlowForecast']);
    Route::get('/payment-batches', [PaymentController::class, 'batches']);
    Route::post('/payment-batches', [PaymentController::class, 'createBatch']);
    Route::post('/payment-batches/{batch}/approve', [PaymentController::class, 'approveBatch']);
    Route::post('/payment-batches/{batch}/execute', [PaymentController::class, 'executeBatch']);
    Route::get('/reconciliation/lines', [PaymentController::class, 'reconciliationLines']);
    Route::post('/reconciliation/import', [PaymentController::class, 'importBankStatement']);
    Route::post('/reconciliation/match', [PaymentController::class, 'matchBankLine']);

    Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboard']);
    Route::get('/analytics/drilldown', [AnalyticsController::class, 'drilldown']);
    Route::get('/analytics/reports/{slug}', [AnalyticsController::class, 'report']);
    Route::get('/analytics/export', [AnalyticsController::class, 'exportCsv'])->middleware('throttle:exports');
    Route::get('/analytics/views', [AnalyticsController::class, 'listViews']);
    Route::post('/analytics/views', [AnalyticsController::class, 'storeView']);
    Route::delete('/analytics/views/{view}', [AnalyticsController::class, 'deleteView']);
    Route::get('/analytics/scheduled-reports', [AnalyticsController::class, 'listScheduledReports']);
    Route::post('/analytics/scheduled-reports', [AnalyticsController::class, 'storeScheduledReport']);
    Route::delete('/analytics/scheduled-reports/{scheduledReport}', [AnalyticsController::class, 'deleteScheduledReport']);

    Route::get('/vendors', [VendorController::class, 'index']);
    Route::post('/vendors', [VendorController::class, 'store']);
    Route::post('/vendors/check-duplicates', [VendorController::class, 'checkDuplicates']);
    Route::post('/vendors/check-kyc-expiry', [VendorController::class, 'checkKycExpiry']);
    Route::get('/vendors/{vendor}', [VendorController::class, 'show']);
    Route::put('/vendors/{vendor}', [VendorController::class, 'update']);
    Route::delete('/vendors/{vendor}', [VendorController::class, 'destroy']);
    Route::post('/vendors/{vendor}/kyc', [VendorController::class, 'uploadKyc']);
    Route::patch('/vendors/{vendor}/kyc/{docId}', [VendorController::class, 'reviewKyc']);
    Route::patch('/vendors/{vendor}/status', [VendorController::class, 'updateStatus']);
    Route::get('/vendors/{vendor}/scorecard', [VendorController::class, 'scorecard']);
    Route::post('/vendors/{vendor}/disputes', [VendorController::class, 'storeDispute']);
    Route::patch('/vendors/{vendor}/disputes/{dispute}', [VendorController::class, 'resolveDispute']);

    Route::get('/rfqs', [RfqController::class, 'index']);
    Route::post('/rfqs', [RfqController::class, 'store']);
    Route::get('/rfqs/{rfq}', [RfqController::class, 'show']);
    Route::post('/rfqs/{rfq}/publish', [RfqController::class, 'publish']);
    Route::post('/rfqs/{rfq}/quotes', [RfqController::class, 'submitQuote']);
    Route::post('/rfqs/{rfq}/award/{quote}', [RfqController::class, 'award']);

    Route::get('/contracts', [ContractController::class, 'index']);
    Route::post('/contracts', [ContractController::class, 'store']);
    Route::put('/contracts/{contract}', [ContractController::class, 'update']);
    Route::delete('/contracts/{contract}', [ContractController::class, 'destroy']);
    Route::post('/contracts/check-prices', [ContractController::class, 'checkPrices']);
    Route::get('/savings', [ContractController::class, 'savings']);

    Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
    Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
    Route::get('/purchase-orders/{purchase_order}', [PurchaseOrderController::class, 'show']);
    Route::post('/purchase-orders/{purchase_order}/send', [PurchaseOrderController::class, 'send']);
    Route::post('/purchase-orders/{purchase_order}/amend', [PurchaseOrderController::class, 'amend']);
    Route::patch('/purchase-orders/{purchase_order}/fulfillment', [PurchaseOrderController::class, 'updateFulfillment']);
    Route::post('/purchase-orders/{purchase_order}/close', [PurchaseOrderController::class, 'close']);
    Route::post('/purchase-orders/{purchase_order}/cancel', [PurchaseOrderController::class, 'cancel']);
    Route::get('/purchase-orders/{purchase_order}/pdf', [PurchaseOrderController::class, 'downloadPdf'])
        ->name('purchase-orders.pdf');

    Route::apiResource('products', ProductController::class);

    // Phase 6: Security, RBAC, Multi-Entity & Compliance (PDPA/GDPR)
    Route::post('/security/2fa/setup', [SecurityAndComplianceController::class, 'setupTwoFactor']);
    Route::post('/security/2fa/enable', [SecurityAndComplianceController::class, 'enableTwoFactor']);
    Route::post('/security/2fa/disable', [SecurityAndComplianceController::class, 'disableTwoFactor']);
    Route::get('/security/sessions', [SecurityAndComplianceController::class, 'sessions']);
    Route::delete('/security/sessions/{tokenId}', [SecurityAndComplianceController::class, 'revokeSession']);
    Route::delete('/security/sessions', [SecurityAndComplianceController::class, 'revokeOtherSessions']);
    Route::get('/security/permissions', [SecurityAndComplianceController::class, 'permissionsCatalog']);
    Route::put('/users/{user}/permissions', [SecurityAndComplianceController::class, 'updateUserPermissions']);
    Route::get('/entities', [SecurityAndComplianceController::class, 'listEntities']);
    Route::post('/entities', [SecurityAndComplianceController::class, 'storeEntity']);
    Route::get('/compliance/audit-export', [SecurityAndComplianceController::class, 'exportAuditLogs']);
    Route::get('/compliance/my-data', [SecurityAndComplianceController::class, 'myPersonalData']);
    Route::post('/compliance/anonymize/{user}', [SecurityAndComplianceController::class, 'anonymizeUser']);

    // Phase 6: Webhooks, Slack/Teams, ERP Connectors & Public API Keys
    Route::get('/integrations/webhooks', [IntegrationController::class, 'listWebhooks']);
    Route::post('/integrations/webhooks', [IntegrationController::class, 'storeWebhook']);
    Route::delete('/integrations/webhooks/{webhook}', [IntegrationController::class, 'deleteWebhook']);
    Route::post('/integrations/webhooks/{webhook}/test', [IntegrationController::class, 'testWebhook']);
    Route::get('/integrations/erp', [IntegrationController::class, 'listErp']);
    Route::post('/integrations/erp', [IntegrationController::class, 'storeErp']);
    Route::post('/integrations/erp/{connection}/sync', [IntegrationController::class, 'syncErp']);
    Route::get('/integrations/api-keys', [IntegrationController::class, 'listApiKeys']);
    Route::post('/integrations/api-keys', [IntegrationController::class, 'createApiKey']);
    Route::delete('/integrations/api-keys/{tokenId}', [IntegrationController::class, 'revokeApiKey']);

    // Phase 6: AI Procurement Intelligence
    Route::get('/ai/requisitions/{requisition}/summary', [AiController::class, 'approvalSummary']);
    Route::get('/ai/invoices/{invoice}/explain-match', [AiController::class, 'explainMatch']);
    Route::post('/ai/spend-query', [AiController::class, 'nlSpendQuery']);
    Route::post('/ai/vendor-recommendations', [AiController::class, 'recommendVendors']);
});

// Public Versioned REST API v1 (Scoped API Key abilities enforced; isolated from internal SPA routes)
Route::middleware(['auth:sanctum', EnsureAccountIsActive::class])->prefix('v1')->group(function () {
    Route::middleware('ability:v1:read')->group(function () {
        Route::get('/requisitions', [RequisitionController::class, 'index']);
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
        Route::get('/vendors', [VendorController::class, 'index']);
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::get('/payments', [PaymentController::class, 'index']);
    });

    Route::middleware('ability:v1:write')->group(function () {
        Route::post('/requisitions', [RequisitionController::class, 'store']);
        Route::post('/vendors', [VendorController::class, 'store']);
    });
});
