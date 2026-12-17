<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        Schema::connection('mongodb')->table('requisitions', function (Blueprint $collection) {
            $collection->index(['department' => 1, 'status' => 1, 'created_at' => -1], 'req_dept_status_created');
            $collection->index(['user_id' => 1, 'created_at' => -1], 'req_user_created');
            $collection->index(['vendor_email' => 1, 'status' => 1], 'req_vendor_status');
            $collection->index(['status' => 1, 'approval_stage' => 1], 'req_status_stage');
            $collection->index(['approved_at' => -1], 'req_approved_at');
            $collection->index(['paid_at' => -1], 'req_paid_at');
            $collection->index(['category' => 1, 'department' => 1], 'req_category_dept');
        });

        Schema::connection('mongodb')->table('purchase_orders', function (Blueprint $collection) {
            $collection->unique('po_number', 'po_number_unique');
            $collection->index('requisition_id', 'po_requisition_idx');
            $collection->index(['vendor_id' => 1, 'status' => 1], 'po_vendor_status');
            $collection->index(['department' => 1, 'created_at' => -1], 'po_dept_created');
        });

        Schema::connection('mongodb')->table('vendors', function (Blueprint $collection) {
            $collection->unique('email', 'vendor_email_unique');
            $collection->index(['tax_id_normalized' => 1], 'vendor_tax_id_norm_unique', null, ['unique' => true, 'sparse' => true]);
            $collection->index(['is_active' => 1, 'name' => 1], 'vendor_active_name');
        });

        Schema::connection('mongodb')->table('payments', function (Blueprint $collection) {
            $collection->unique('external_id', 'payment_external_id_unique');
            $collection->index(['requisition_id' => 1, 'status' => 1], 'payment_req_status');
        });

        Schema::connection('mongodb')->table('goods_receipts', function (Blueprint $collection) {
            $collection->unique('grn_number', 'grn_number_unique');
            $collection->index('requisition_id', 'grn_requisition_idx');
        });

        Schema::connection('mongodb')->table('notifications', function (Blueprint $collection) {
            $collection->index(['user_id' => 1, 'is_read' => 1, 'created_at' => -1], 'notif_user_read_created');
        });

        Schema::connection('mongodb')->table('audit_logs', function (Blueprint $collection) {
            $collection->index(['requisition_id' => 1, 'created_at' => -1], 'audit_req_created');
            $collection->index(['user_id' => 1, 'created_at' => -1], 'audit_user_created');
        });

        Schema::connection('mongodb')->table('budgets', function (Blueprint $collection) {
            $collection->index(['department' => 1, 'category' => 1, 'period_key' => 1], 'budget_dept_cat_period');
        });

        Schema::connection('mongodb')->table('budget_reservations', function (Blueprint $collection) {
            $collection->index(['budget_id' => 1, 'status' => 1], 'budget_res_budget_status');
            $collection->index(['requisition_id' => 1, 'status' => 1], 'budget_res_req_status');
        });

        Schema::connection('mongodb')->table('budget_transfers', function (Blueprint $collection) {
            $collection->index(['from_budget_id' => 1, 'created_at' => -1], 'budget_transfer_from');
            $collection->index(['to_budget_id' => 1, 'created_at' => -1], 'budget_transfer_to');
        });

        Schema::connection('mongodb')->table('approval_rules', function (Blueprint $collection) {
            $collection->index(['is_active' => 1, 'priority' => 1], 'approval_rules_active_priority');
        });

        Schema::connection('mongodb')->table('invoices', function (Blueprint $collection) {
            $collection->index(['vendor_id' => 1, 'invoice_number_normalized' => 1], 'invoice_vendor_number_idx');
            $collection->index('file_hash_sha256', 'invoice_file_hash_idx');
            $collection->index(['requisition_id' => 1, 'match_status' => 1], 'invoice_req_match_idx');
            $collection->index(['due_date' => 1, 'status' => 1], 'invoice_due_status_idx');
        });

        Schema::connection('mongodb')->table('payment_batches', function (Blueprint $collection) {
            $collection->unique('batch_number', 'payment_batch_number_unique');
            $collection->index(['status' => 1, 'scheduled_date' => 1], 'payment_batch_status_date');
        });

        Schema::connection('mongodb')->table('bank_statement_lines', function (Blueprint $collection) {
            $collection->index(['status' => 1, 'transaction_date' => -1], 'bank_stmt_status_date');
            $collection->index('reference', 'bank_stmt_reference_idx');
        });

        Schema::connection('mongodb')->table('vendor_disputes', function (Blueprint $collection) {
            $collection->index(['vendor_id' => 1, 'status' => 1], 'vendor_dispute_vendor_status');
        });

        Schema::connection('mongodb')->table('rfqs', function (Blueprint $collection) {
            $collection->unique('rfq_number', 'rfq_number_unique');
            $collection->index(['status' => 1, 'submission_deadline' => 1], 'rfq_status_deadline');
        });

        Schema::connection('mongodb')->table('rfq_quotes', function (Blueprint $collection) {
            $collection->index(['rfq_id' => 1, 'vendor_id' => 1], 'rfq_quote_rfq_vendor');
        });

        Schema::connection('mongodb')->table('contracts', function (Blueprint $collection) {
            $collection->unique('contract_number', 'contract_number_unique');
            $collection->index(['vendor_id' => 1, 'status' => 1, 'ends_at' => 1], 'contract_vendor_status_end');
        });

        Schema::connection('mongodb')->table('savings_records', function (Blueprint $collection) {
            $collection->index(['department' => 1, 'recorded_at' => -1], 'savings_dept_recorded');
        });

        Schema::connection('mongodb')->table('users', function (Blueprint $collection) {
            $collection->unique('email', 'users_email_unique');
            $collection->index(['role' => 1, 'department' => 1, 'is_active' => 1], 'users_role_dept_active');
        });

        Schema::connection('mongodb')->table('personal_access_tokens', function (Blueprint $collection) {
            $collection->unique('token', 'pat_token_unique');
            $collection->index(['tokenable_id' => 1, 'last_used_at' => -1], 'pat_tokenable_last_used');
        });
    }

    public function down(): void
    {
        // Non-destructive rollback: indexes can be dropped manually if needed.
    }
};
