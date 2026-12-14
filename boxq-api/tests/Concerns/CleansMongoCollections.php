<?php

namespace Tests\Concerns;

use App\Models\ApprovalRule;
use App\Models\AuditLog;
use App\Models\BankStatementLine;
use App\Models\Budget;
use App\Models\BudgetReservation;
use App\Models\BudgetTransfer;
use App\Models\Comment;
use App\Models\Contract;
use App\Models\Entity;
use App\Models\GoodsReceipt;
use App\Models\IntegrationConnection;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PersonalAccessToken;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\RecurringRequisition;
use App\Models\Requisition;
use App\Models\RequisitionTemplate;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\SavedAnalyticsView;
use App\Models\SavedFilter;
use App\Models\SavingsRecord;
use App\Models\ScheduledReport;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDispute;
use App\Models\WebhookEndpoint;

trait CleansMongoCollections
{
    protected function cleanCollections(): void
    {
        $models = [
            User::class,
            PersonalAccessToken::class,
            Entity::class,
            ApprovalRule::class,
            Budget::class,
            BudgetReservation::class,
            BudgetTransfer::class,
            Product::class,
            Vendor::class,
            VendorDispute::class,
            Requisition::class,
            PurchaseOrder::class,
            GoodsReceipt::class,
            Invoice::class,
            Payment::class,
            PaymentBatch::class,
            BankStatementLine::class,
            Rfq::class,
            RfqQuote::class,
            Contract::class,
            SavingsRecord::class,
            Comment::class,
            AuditLog::class,
            RequisitionTemplate::class,
            RecurringRequisition::class,
            SavedFilter::class,
            SavedAnalyticsView::class,
            ScheduledReport::class,
            WebhookEndpoint::class,
            IntegrationConnection::class,
            Notification::class,
        ];

        foreach ($models as $modelClass) {
            $modelClass::query()->delete();
        }
    }
}
