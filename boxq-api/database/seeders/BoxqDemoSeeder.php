<?php

namespace Database\Seeders;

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
use Illuminate\Database\Seeder;

class BoxqDemoSeeder extends Seeder
{
    public function run(): void
    {
        $models = [
            User::class, Entity::class, ApprovalRule::class, Budget::class, BudgetReservation::class,
            BudgetTransfer::class, Product::class, Vendor::class, VendorDispute::class, Requisition::class,
            PurchaseOrder::class, GoodsReceipt::class, Invoice::class, Payment::class, PaymentBatch::class,
            BankStatementLine::class, Rfq::class, RfqQuote::class, Contract::class, SavingsRecord::class,
            Comment::class, AuditLog::class, RequisitionTemplate::class, RecurringRequisition::class,
            SavedFilter::class, SavedAnalyticsView::class, ScheduledReport::class, WebhookEndpoint::class,
            IntegrationConnection::class, Notification::class,
        ];

        foreach ($models as $modelClass) {
            $modelClass::truncate();
        }

        $prefs = ['email_on_status' => true, 'email_on_new' => true];

        // 1. Entities
        $entityId = Entity::create([
            'code' => 'BQ-ID', 'name' => 'BoxQ Indonesia', 'legal_name' => 'PT BoxQ Teknologi Nusantara',
            'tax_id' => '01.234.567.8-012.000', 'base_currency' => 'IDR', 'default_tax_rate' => 0.11,
            'address' => 'SCBD Lot 28, Jl. Jend. Sudirman, Jakarta Selatan', 'is_active' => true,
        ]);
        $entitySg = Entity::create([
            'code' => 'BQ-SG', 'name' => 'BoxQ Singapore', 'legal_name' => 'BoxQ APAC Holdings Pte. Ltd.',
            'tax_id' => '202409182K', 'base_currency' => 'USD', 'default_tax_rate' => 0.09,
            'address' => '10 Marina Boulevard, MBFC Tower 2, Singapore', 'is_active' => true,
        ]);
        Entity::create([
            'code' => 'BQ-US', 'name' => 'BoxQ United States', 'legal_name' => 'BoxQ Procurement Inc.',
            'tax_id' => '84-3910294', 'base_currency' => 'USD', 'default_tax_rate' => 0.0,
            'address' => '548 Market St, San Francisco, CA 94104', 'is_active' => true,
        ]);

        // 2. Users (Password for all accounts: password123)
        $admin = User::create([
            'name' => 'System Admin', 'email' => 'admin@boxq.com', 'password' => 'password123',
            'department' => 'IT', 'role' => User::ROLE_ADMIN, 'is_active' => true, 'preferences' => $prefs,
            'default_entity_id' => (string) $entityId->getKey(), 'entity_ids' => [(string) $entityId->getKey(), (string) $entitySg->getKey()],
        ]);
        $vp = User::create([
            'name' => 'Elena Vance (VP)', 'email' => 'vp@boxq.com', 'password' => 'password123',
            'department' => 'Operations', 'role' => User::ROLE_VP, 'is_active' => true, 'preferences' => $prefs,
            'default_entity_id' => (string) $entitySg->getKey(),
        ]);
        $finance = User::create([
            'name' => 'Marcus Finance', 'email' => 'marcus@boxq.com', 'password' => 'password123',
            'department' => 'Finance', 'role' => User::ROLE_FINANCE, 'is_active' => true, 'preferences' => $prefs,
            'default_entity_id' => (string) $entityId->getKey(),
        ]);
        $engManager = User::create([
            'name' => 'Albert Leonardi', 'email' => 'albert@boxq.com', 'password' => 'password123',
            'department' => 'Engineering', 'role' => User::ROLE_MANAGER, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $itManager = User::create([
            'name' => 'Budi Santoso', 'email' => 'budi@boxq.com', 'password' => 'password123',
            'department' => 'IT', 'role' => User::ROLE_MANAGER, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $hrManager = User::create([
            'name' => 'Sarah Jenkins', 'email' => 'sarah@boxq.com', 'password' => 'password123',
            'department' => 'HR', 'role' => User::ROLE_MANAGER, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $mktManager = User::create([
            'name' => 'Nadia Kusuma', 'email' => 'nadia@boxq.com', 'password' => 'password123',
            'department' => 'Marketing', 'role' => User::ROLE_MANAGER, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $engStaff1 = User::create([
            'name' => 'Darren Beltham', 'email' => 'darren@boxq.com', 'password' => 'password123',
            'department' => 'Engineering', 'role' => User::ROLE_EMPLOYEE, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $engStaff2 = User::create([
            'name' => 'Alex Chen', 'email' => 'alex@boxq.com', 'password' => 'password123',
            'department' => 'Engineering', 'role' => User::ROLE_EMPLOYEE, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $itStaff = User::create([
            'name' => 'Raka Pratama', 'email' => 'raka@boxq.com', 'password' => 'password123',
            'department' => 'IT', 'role' => User::ROLE_EMPLOYEE, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $hrStaff = User::create([
            'name' => 'Esdeekid', 'email' => 'esdeekid@boxq.com', 'password' => 'password123',
            'department' => 'HR', 'role' => User::ROLE_EMPLOYEE, 'is_active' => true, 'preferences' => $prefs,
        ]);
        $mktStaff = User::create([
            'name' => 'Clara Wijaya', 'email' => 'clara@boxq.com', 'password' => 'password123',
            'department' => 'Marketing', 'role' => User::ROLE_EMPLOYEE, 'is_active' => true, 'preferences' => $prefs,
        ]);
        User::create([
            'name' => 'PT Nusantara Tech Portal', 'email' => 'vendor@nusantaratech.co.id', 'password' => 'password123',
            'department' => 'Vendor', 'role' => User::ROLE_VENDOR, 'is_active' => true, 'preferences' => $prefs,
        ]);
        User::create([
            'name' => 'Pacific Cloud Systems Portal', 'email' => 'vendor@pacificcloud.io', 'password' => 'password123',
            'department' => 'Vendor', 'role' => User::ROLE_VENDOR, 'is_active' => true, 'preferences' => $prefs,
        ]);

        // 3. Approval Rules
        ApprovalRule::create([
            'name' => 'Auto-Approve Low Value (< $500)',
            'description' => 'Fast-track small operational purchases under $500 USD.',
            'priority' => 1, 'is_active' => true, 'version' => 1, 'auto_approve' => true,
            'conditions' => ['departments' => ['*'], 'categories' => ['*'], 'currencies' => ['*'], 'min_amount_usd' => 0, 'max_amount_usd' => 499.99, 'over_budget_only' => false],
            'stages' => [], 'created_by' => (string) $admin->getKey(),
        ]);
        ApprovalRule::create([
            'name' => 'IT Hardware Parallel Review ($2k+)',
            'description' => 'Requires parallel IT Manager + Finance approval for IT Hardware above $2,000.',
            'priority' => 2, 'is_active' => true, 'version' => 1, 'auto_approve' => false,
            'conditions' => ['departments' => ['IT', 'Engineering'], 'categories' => ['Hardware'], 'currencies' => ['*'], 'min_amount_usd' => 2000, 'max_amount_usd' => 15000, 'over_budget_only' => false],
            'stages' => [
                ['stage_key' => 'it_parallel', 'name' => 'IT & Finance Review', 'mode' => 'parallel', 'quorum' => 'all', 'quorum_count' => 2, 'sla_hours' => 24, 'approvers' => [['type' => 'department_manager', 'value' => ''], ['type' => 'role', 'value' => 'finance']]],
                ['stage_key' => 'vp_exec', 'name' => 'VP Sign-Off', 'mode' => 'serial', 'quorum' => 'any', 'quorum_count' => 1, 'sla_hours' => 48, 'approvers' => [['type' => 'role', 'value' => 'vp']]],
            ],
            'created_by' => (string) $admin->getKey(),
        ]);
        ApprovalRule::create([
            'name' => 'Executive Multi-Stage (> $5,000)',
            'description' => 'Manager -> VP -> Finance Director serial approval chain.',
            'priority' => 3, 'is_active' => true, 'version' => 1, 'auto_approve' => false,
            'conditions' => ['departments' => ['*'], 'categories' => ['*'], 'currencies' => ['*'], 'min_amount_usd' => 5000.01, 'max_amount_usd' => null, 'over_budget_only' => false],
            'stages' => [
                ['stage_key' => 'mgr', 'name' => 'Manager', 'mode' => 'serial', 'quorum' => 'any', 'quorum_count' => 1, 'sla_hours' => 24, 'approvers' => [['type' => 'department_manager', 'value' => '']]],
                ['stage_key' => 'vp', 'name' => 'VP', 'mode' => 'serial', 'quorum' => 'any', 'quorum_count' => 1, 'sla_hours' => 36, 'approvers' => [['type' => 'role', 'value' => 'vp']]],
                ['stage_key' => 'fin', 'name' => 'Finance Director', 'mode' => 'serial', 'quorum' => 'any', 'quorum_count' => 1, 'sla_hours' => 24, 'approvers' => [['type' => 'role', 'value' => 'finance']]],
            ],
            'created_by' => (string) $admin->getKey(),
        ]);
        ApprovalRule::create([
            'name' => 'Standard Department Approval ($500 - $5,000)',
            'description' => 'Default single-stage department manager approval.',
            'priority' => 4, 'is_active' => true, 'version' => 1, 'auto_approve' => false,
            'conditions' => ['departments' => ['*'], 'categories' => ['*'], 'currencies' => ['*'], 'min_amount_usd' => 500, 'max_amount_usd' => 5000, 'over_budget_only' => false],
            'stages' => [
                ['stage_key' => 'mgr', 'name' => 'Manager', 'mode' => 'serial', 'quorum' => 'any', 'quorum_count' => 1, 'sla_hours' => 24, 'approvers' => [['type' => 'department_manager', 'value' => '']]],
            ],
            'created_by' => (string) $admin->getKey(),
        ]);

        // 4. Budgets (Current Month + Category Budgets)
        $periodKey = now()->format('Y-m');
        $budgetEng = Budget::create([
            'department' => 'Engineering', 'category' => null, 'period_type' => 'monthly', 'period_key' => $periodKey,
            'currency' => 'USD', 'monthly_limit' => 35000, 'allocated_amount' => 35000, 'rollover_amount' => 4200,
            'reallocated_in' => 2000, 'reallocated_out' => 0, 'soft_threshold_pct' => 80, 'hard_threshold_pct' => 100, 'enforcement_mode' => 'hard_block',
        ]);
        $budgetIt = Budget::create([
            'department' => 'IT', 'category' => null, 'period_type' => 'monthly', 'period_key' => $periodKey,
            'currency' => 'USD', 'monthly_limit' => 28000, 'allocated_amount' => 28000, 'rollover_amount' => 1500,
            'reallocated_in' => 0, 'reallocated_out' => 0, 'soft_threshold_pct' => 80, 'hard_threshold_pct' => 100, 'enforcement_mode' => 'hard_block',
        ]);
        Budget::create([
            'department' => 'IT', 'category' => 'Hardware', 'period_type' => 'monthly', 'period_key' => $periodKey,
            'currency' => 'USD', 'monthly_limit' => 18000, 'allocated_amount' => 18000, 'rollover_amount' => 0,
            'reallocated_in' => 0, 'reallocated_out' => 0, 'soft_threshold_pct' => 75, 'hard_threshold_pct' => 100, 'enforcement_mode' => 'hard_block',
        ]);
        $budgetMkt = Budget::create([
            'department' => 'Marketing', 'category' => null, 'period_type' => 'monthly', 'period_key' => $periodKey,
            'currency' => 'USD', 'monthly_limit' => 22000, 'allocated_amount' => 22000, 'rollover_amount' => 0,
            'reallocated_in' => 0, 'reallocated_out' => 2000, 'soft_threshold_pct' => 80, 'hard_threshold_pct' => 100, 'enforcement_mode' => 'warn_only',
        ]);
        Budget::create([
            'department' => 'HR', 'category' => null, 'period_type' => 'monthly', 'period_key' => $periodKey,
            'currency' => 'USD', 'monthly_limit' => 12000, 'allocated_amount' => 12000, 'rollover_amount' => 800,
            'reallocated_in' => 0, 'reallocated_out' => 0, 'soft_threshold_pct' => 80, 'hard_threshold_pct' => 100, 'enforcement_mode' => 'hard_block',
        ]);
        Budget::create([
            'department' => 'Operations', 'category' => null, 'period_type' => 'monthly', 'period_key' => $periodKey,
            'currency' => 'USD', 'monthly_limit' => 16000, 'allocated_amount' => 16000, 'rollover_amount' => 1000,
            'reallocated_in' => 0, 'reallocated_out' => 0, 'soft_threshold_pct' => 80, 'hard_threshold_pct' => 100, 'enforcement_mode' => 'hard_block',
        ]);

        BudgetTransfer::create([
            'from_budget_id' => (string) $budgetMkt->getKey(), 'to_budget_id' => (string) $budgetEng->getKey(),
            'from_department' => 'Marketing', 'to_department' => 'Engineering',
            'from_period_key' => $periodKey, 'to_period_key' => $periodKey,
            'amount_usd' => 2000, 'type' => BudgetTransfer::TYPE_REALLOCATION,
            'reason' => 'Reallocated Q4 campaign surplus to Engineering GPU cluster expansion.',
            'approved_by' => (string) $finance->getKey(), 'approved_by_name' => $finance->name,
        ]);

        // 5. Catalog Products (14 items)
        $catalog = [
            ['MacBook Pro 14 M4 Pro', 'HW-MBP-14M4', 'Hardware', 2399.00, '36GB RAM, 1TB SSD developer laptop'],
            ['Dell UltraSharp 27 4K Monitor', 'HW-MON-U2723', 'Hardware', 620.00, 'USB-C Hub 4K IPS Black display'],
            ['NVIDIA RTX 4090 GPU Workstation Card', 'HW-GPU-4090', 'Hardware', 1850.00, '24GB GDDR6X for ML model training'],
            ['Cisco Meraki MR46 Access Point', 'HW-NET-MR46', 'Hardware', 890.00, 'Enterprise Wi-Fi 6 indoor access point'],
            ['Figma Enterprise License (Annual)', 'SW-FIGMA-ENT', 'Software', 540.00, 'UI/UX design system & Dev Mode seat'],
            ['JetBrains All Products Pack', 'SW-JB-ALL', 'Software', 289.00, 'Annual IDE bundle for engineering'],
            ['Datadog Pro APM Node (Monthly)', 'CLD-DD-APM', 'Cloud & SaaS', 310.00, 'Production observability & tracing'],
            ['AWS Reserved Compute Pack (Monthly)', 'CLD-AWS-EC2', 'Cloud & SaaS', 1450.00, 'Multi-AZ Kubernetes worker pool'],
            ['Google Workspace Enterprise Plus', 'CLD-GWS-ENT', 'Cloud & SaaS', 260.00, '10-seat monthly productivity pack'],
            ['Ergonomic Mesh Chair Herman-Grade', 'OFF-CHR-ERG', 'Office Supplies', 480.00, 'Lumbar support task seating'],
            ['Standing Desk Dual-Motor 160cm', 'OFF-DSK-STD', 'Office Supplies', 650.00, 'Electric height-adjustable desk'],
            ['Steel Lateral File Cabinet 4-Drawer', 'OFF-CAB-STL', 'Office Supplies', 265.00, 'Lockable fire-resistant HR cabinet'],
            ['SOC2 Type II Penetration Test', 'PRO-SEC-PEN', 'Professional Services', 6500.00, 'Annual external security audit'],
            ['Jakarta-Singapore Executive Flight', 'TRV-JKT-SIN', 'Travel', 420.00, 'Round-trip business airfare'],
        ];
        foreach ($catalog as [$name, $sku, $cat, $price, $desc]) {
            Product::create(['name' => $name, 'sku' => $sku, 'category' => $cat, 'price' => $price, 'description' => $desc, 'is_active' => true]);
        }

        // 6. Vendors (7 vendors with KYC, Bank Accounts, Scorecards, Disputes)
        $vNusantara = Vendor::create([
            'name' => 'PT Nusantara Tech Solutions', 'email' => 'vendor@nusantaratech.co.id', 'phone' => '+62-21-555-0182',
            'address' => 'Menara Astra Lt. 22, Jakarta Pusat', 'tax_id' => '01.882.441.2-011.000', 'tax_id_normalized' => '018824412011000',
            'payment_terms' => 'Net 30', 'status' => Vendor::STATUS_PREFERRED, 'compliance_status' => Vendor::COMPLIANCE_COMPLIANT, 'is_active' => true,
            'bank_accounts' => [['bank_code' => 'BCA', 'account_number' => '8810293844', 'account_name' => 'PT Nusantara Tech Solutions', 'is_primary' => true]],
            'kyc_documents' => [
                ['id' => 'kyc_1', 'type' => 'npwp', 'document_number' => '01.882.441.2-011.000', 'status' => 'approved', 'expires_at' => now()->addMonths(18)->toDateString()],
                ['id' => 'kyc_2', 'type' => 'siup', 'document_number' => 'SIUP-2024-8821', 'status' => 'approved', 'expires_at' => now()->addMonths(10)->toDateString()],
                ['id' => 'kyc_3', 'type' => 'bank_letter', 'document_number' => 'BCA-REF-991', 'status' => 'approved', 'expires_at' => now()->addMonths(8)->toDateString()],
            ],
            'scorecard_summary' => ['overall_score' => 94.2, 'otif_pct' => 96.0, 'quality_pct' => 98.5, 'price_variance_pct' => 0.4, 'avg_response_hours' => 4.2, 'dispute_count' => 0],
        ]);
        $vPacific = Vendor::create([
            'name' => 'Pacific Cloud Systems Pte Ltd', 'email' => 'vendor@pacificcloud.io', 'phone' => '+65-6412-9088',
            'address' => 'One Raffles Place #18-04, Singapore', 'tax_id' => '201933412M', 'tax_id_normalized' => '201933412M',
            'payment_terms' => 'Net 30', 'status' => Vendor::STATUS_PREFERRED, 'compliance_status' => Vendor::COMPLIANCE_EXPIRING_SOON, 'is_active' => true,
            'bank_accounts' => [['bank_code' => 'MANDIRI', 'account_number' => '1220099118821', 'account_name' => 'Pacific Cloud Systems', 'is_primary' => true]],
            'kyc_documents' => [
                ['id' => 'kyc_p1', 'type' => 'npwp', 'document_number' => '201933412M', 'status' => 'approved', 'expires_at' => now()->addDays(14)->toDateString()],
                ['id' => 'kyc_p2', 'type' => 'siup', 'document_number' => 'ACRA-2019-334', 'status' => 'approved', 'expires_at' => now()->addMonths(12)->toDateString()],
                ['id' => 'kyc_p3', 'type' => 'bank_letter', 'document_number' => 'MDR-4421', 'status' => 'approved', 'expires_at' => now()->addMonths(6)->toDateString()],
            ],
            'scorecard_summary' => ['overall_score' => 91.5, 'otif_pct' => 93.0, 'quality_pct' => 97.0, 'price_variance_pct' => 1.1, 'avg_response_hours' => 6.0, 'dispute_count' => 0],
        ]);
        $vKarya = Vendor::create([
            'name' => 'CV Karya Office & Furniture', 'email' => 'sales@karyaoffice.co.id', 'phone' => '+62-21-720-4411',
            'address' => 'Jl. Fatmawati Raya No. 88, Jakarta Selatan', 'tax_id' => '02.419.882.1-015.000', 'tax_id_normalized' => '024198821015000',
            'payment_terms' => 'Net 45', 'status' => Vendor::STATUS_APPROVED, 'compliance_status' => Vendor::COMPLIANCE_COMPLIANT, 'is_active' => true,
            'bank_accounts' => [['bank_code' => 'BNI', 'account_number' => '0445511229', 'account_name' => 'CV Karya Office', 'is_primary' => true]],
            'kyc_documents' => [
                ['id' => 'kyc_k1', 'type' => 'npwp', 'document_number' => '02.419.882.1-015.000', 'status' => 'approved', 'expires_at' => now()->addMonths(20)->toDateString()],
                ['id' => 'kyc_k2', 'type' => 'siup', 'document_number' => 'SIUP-KRY-991', 'status' => 'approved', 'expires_at' => now()->addMonths(14)->toDateString()],
                ['id' => 'kyc_k3', 'type' => 'bank_letter', 'document_number' => 'BNI-1102', 'status' => 'approved', 'expires_at' => now()->addMonths(9)->toDateString()],
            ],
            'scorecard_summary' => ['overall_score' => 84.0, 'otif_pct' => 86.0, 'quality_pct' => 91.0, 'price_variance_pct' => 2.5, 'avg_response_hours' => 11.4, 'dispute_count' => 1],
        ]);
        $vCyber = Vendor::create([
            'name' => 'Sentinel Cyber Assurance', 'email' => 'billing@sentinelcyber.com', 'phone' => '+65-6908-1120',
            'address' => '80 Robinson Road #10-01, Singapore', 'tax_id' => '202188741D', 'tax_id_normalized' => '202188741D',
            'payment_terms' => 'Net 15', 'status' => Vendor::STATUS_APPROVED, 'compliance_status' => Vendor::COMPLIANCE_COMPLIANT, 'is_active' => true,
            'bank_accounts' => [['bank_code' => 'CIMB', 'account_number' => '7001928374', 'account_name' => 'Sentinel Cyber Assurance', 'is_primary' => true]],
            'kyc_documents' => [
                ['id' => 'kyc_c1', 'type' => 'npwp', 'document_number' => '202188741D', 'status' => 'approved', 'expires_at' => now()->addMonths(16)->toDateString()],
                ['id' => 'kyc_c2', 'type' => 'siup', 'document_number' => 'SGP-SEC-221', 'status' => 'approved', 'expires_at' => now()->addMonths(16)->toDateString()],
                ['id' => 'kyc_c3', 'type' => 'bank_letter', 'document_number' => 'CIMB-7712', 'status' => 'approved', 'expires_at' => now()->addMonths(11)->toDateString()],
            ],
            'scorecard_summary' => ['overall_score' => 96.0, 'otif_pct' => 100.0, 'quality_pct' => 99.0, 'price_variance_pct' => 0.0, 'avg_response_hours' => 3.5, 'dispute_count' => 0],
        ]);
        $vMedia = Vendor::create([
            'name' => 'PT Kreasi Digital Media', 'email' => 'finance@kreasimedia.id', 'phone' => '+62-21-579-2290',
            'address' => 'Jl. Kemang Raya No. 45, Jakarta Selatan', 'tax_id' => '03.551.229.4-019.000', 'tax_id_normalized' => '035512294019000',
            'payment_terms' => 'Net 30', 'status' => Vendor::STATUS_APPROVED, 'compliance_status' => Vendor::COMPLIANCE_INCOMPLETE, 'is_active' => true,
            'bank_accounts' => [['bank_code' => 'BNI', 'account_number' => '0445511229', 'account_name' => 'PT Kreasi Digital Media', 'is_primary' => true]], // Intentional shared bank acct for Anomaly rule!
            'kyc_documents' => [
                ['id' => 'kyc_m1', 'type' => 'npwp', 'document_number' => '03.551.229.4-019.000', 'status' => 'approved', 'expires_at' => now()->addMonths(9)->toDateString()],
            ],
            'scorecard_summary' => ['overall_score' => 76.5, 'otif_pct' => 79.0, 'quality_pct' => 84.0, 'price_variance_pct' => 4.2, 'avg_response_hours' => 18.0, 'dispute_count' => 1],
        ]);
        $vBlocked = Vendor::create([
            'name' => 'CV Sinar Abadi (Suspended)', 'email' => 'ops@sinarabadi-old.id', 'phone' => '+62-21-440-1129',
            'address' => 'Jl. Mangga Dua Raya, Jakarta Utara', 'tax_id' => '09.112.004.8-021.000', 'tax_id_normalized' => '091120048021000',
            'payment_terms' => 'COD', 'status' => Vendor::STATUS_BLOCKED, 'block_reason' => 'Repeated damaged hardware deliveries and expired tax registration.',
            'compliance_status' => Vendor::COMPLIANCE_NON_COMPLIANT, 'is_active' => true,
            'bank_accounts' => [['bank_code' => 'BRI', 'account_number' => '002918273645', 'account_name' => 'CV Sinar Abadi', 'is_primary' => true]],
            'kyc_documents' => [
                ['id' => 'kyc_b1', 'type' => 'npwp', 'document_number' => '09.112.004.8-021.000', 'status' => 'approved', 'expires_at' => now()->subDays(20)->toDateString()],
            ],
            'scorecard_summary' => ['overall_score' => 48.0, 'otif_pct' => 52.0, 'quality_pct' => 60.0, 'price_variance_pct' => 11.5, 'avg_response_hours' => 48.0, 'dispute_count' => 2],
        ]);

        VendorDispute::create([
            'vendor_id' => (string) $vKarya->getKey(), 'type' => 'quality', 'severity' => 'medium',
            'status' => 'open', 'description' => '2 of 10 ergonomic chairs arrived with scratched armrests.',
            'opened_by' => (string) $hrStaff->getKey(), 'opened_by_name' => $hrStaff->name,
        ]);
        VendorDispute::create([
            'vendor_id' => (string) $vBlocked->getKey(), 'type' => 'delivery', 'severity' => 'high',
            'status' => 'resolved', 'description' => 'Shipment delayed 18 days past PO promised date.',
            'resolution' => 'Vendor suspended from directory.', 'opened_by' => (string) $itManager->getKey(),
            'opened_by_name' => $itManager->name, 'resolved_at' => now()->subDays(10),
        ]);

        // 7. Requisitions across every lifecycle status + realistic dates & anomalies
        $req1Paid = Requisition::create([
            'user_id' => (string) $engStaff1->getKey(), 'requester' => $engStaff1->name, 'department' => 'Engineering', 'category' => 'Hardware',
            'justification' => 'New M4 Pro MacBooks and 4K displays for 3 senior backend hires starting Q4.',
            'items' => [
                ['name' => 'MacBook Pro 14 M4 Pro', 'price' => 2399, 'qty' => 3],
                ['name' => 'Dell UltraSharp 27 4K Monitor', 'price' => 620, 'qty' => 3],
            ],
            'subtotal' => 9057, 'has_tax' => true, 'tax_amount' => 996.27, 'total_price' => 10053.27, 'total_price_usd' => 10053.27,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Engineering', 'percentage' => 100]],
            'status' => Requisition::STATUS_RECONCILED, 'approval_stage' => 'Completed',
            'vendor_id' => (string) $vNusantara->getKey(), 'vendor_account_name' => $vNusantara->name, 'vendor_email' => $vNusantara->email,
            'vendor_bank_code' => 'BCA', 'vendor_account_number' => '8810293844', 'invoice_amount' => 10053.27,
            'amount_paid' => 155825685, 'paid_by' => $finance->name, 'reconciled_by' => $finance->name,
            'submitted_at' => now()->subDays(18), 'approved_at' => now()->subDays(16), 'po_issued_at' => now()->subDays(15),
            'paid_at' => now()->subDays(6), 'reconciled_at' => now()->subDays(4), 'created_at' => now()->subDays(18),
        ]);

        $req2Received = Requisition::create([
            'user_id' => (string) $itStaff->getKey(), 'requester' => $itStaff->name, 'department' => 'IT', 'category' => 'Hardware',
            'justification' => 'Replace aging office Wi-Fi access points across floors 12 and 14 for zero-drop video calls.',
            'items' => [
                ['name' => 'Cisco Meraki MR46 Access Point', 'price' => 890, 'qty' => 6],
            ],
            'subtotal' => 5340, 'has_tax' => true, 'tax_amount' => 587.40, 'total_price' => 5927.40, 'total_price_usd' => 5927.40,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'IT', 'percentage' => 100]],
            'status' => Requisition::STATUS_RECEIVED, 'approval_stage' => 'Completed',
            'vendor_id' => (string) $vNusantara->getKey(), 'vendor_account_name' => $vNusantara->name, 'vendor_email' => $vNusantara->email,
            'vendor_bank_code' => 'BCA', 'vendor_account_number' => '8810293844', 'invoice_amount' => 5927.40, 'amount_paid' => 0,
            'submitted_at' => now()->subDays(11), 'approved_at' => now()->subDays(9), 'po_issued_at' => now()->subDays(8), 'created_at' => now()->subDays(11),
        ]);

        $req3PoCreated = Requisition::create([
            'user_id' => (string) $engStaff2->getKey(), 'requester' => $engStaff2->name, 'department' => 'Engineering', 'category' => 'Cloud & SaaS',
            'justification' => 'Production Kubernetes reserved compute capacity and Datadog APM monitoring for Q4 traffic peak.',
            'items' => [
                ['name' => 'AWS Reserved Compute Pack (Monthly)', 'price' => 1450, 'qty' => 2],
                ['name' => 'Datadog Pro APM Node (Monthly)', 'price' => 310, 'qty' => 4],
            ],
            'subtotal' => 4140, 'has_tax' => true, 'tax_amount' => 455.40, 'total_price' => 4595.40, 'total_price_usd' => 4595.40,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Engineering', 'percentage' => 70], ['department' => 'IT', 'percentage' => 30]],
            'status' => Requisition::STATUS_PO_CREATED, 'approval_stage' => 'Completed',
            'vendor_id' => (string) $vPacific->getKey(), 'vendor_account_name' => $vPacific->name, 'vendor_email' => $vPacific->email,
            'vendor_bank_code' => 'MANDIRI', 'vendor_account_number' => '1220099118821', 'amount_paid' => 0,
            'submitted_at' => now()->subDays(7), 'approved_at' => now()->subDays(6), 'po_issued_at' => now()->subDays(5), 'created_at' => now()->subDays(7),
        ]);

        $req4PendingVp = Requisition::create([
            'user_id' => (string) $engStaff1->getKey(), 'requester' => $engStaff1->name, 'department' => 'Engineering', 'category' => 'Hardware',
            'justification' => 'Dedicated GPU training rig (4x RTX 4090) for internal invoice OCR fine-tuning and anomaly scoring.',
            'items' => [
                ['name' => 'NVIDIA RTX 4090 GPU Workstation Card', 'price' => 1850, 'qty' => 4],
            ],
            'subtotal' => 7400, 'has_tax' => true, 'tax_amount' => 814.00, 'total_price' => 8214.00, 'total_price_usd' => 8214.00,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Engineering', 'percentage' => 100]],
            'status' => Requisition::STATUS_PENDING, 'approval_stage' => 'VP',
            'approval_workflow' => [
                'rule_id' => 'exec_rule', 'rule_name' => 'Executive Multi-Stage (> $5,000)', 'auto_approved' => false, 'current_step_index' => 1,
                'steps' => [
                    ['index' => 0, 'name' => 'Manager', 'mode' => 'serial', 'quorum' => 'any', 'sla_hours' => 24, 'status' => 'approved', 'decisions' => [['user_id' => (string) $engManager->getKey(), 'user_name' => $engManager->name, 'decision' => 'approved', 'decided_at' => now()->subDays(3)->toISOString()]]],
                    ['index' => 1, 'name' => 'VP', 'mode' => 'serial', 'quorum' => 'any', 'sla_hours' => 36, 'status' => 'pending', 'started_at' => now()->subDays(3)->toISOString(), 'sla_due_at' => now()->subHours(18)->toISOString(), 'approvers' => [['type' => 'role', 'value' => 'vp']], 'eligible_approver_ids' => [(string) $vp->getKey()], 'eligible_approvers' => [['id' => (string) $vp->getKey(), 'name' => $vp->name, 'role' => 'vp']], 'decisions' => []],
                    ['index' => 2, 'name' => 'Finance Director', 'mode' => 'serial', 'quorum' => 'any', 'sla_hours' => 24, 'status' => 'pending', 'approvers' => [['type' => 'role', 'value' => 'finance']], 'eligible_approver_ids' => [(string) $finance->getKey()], 'decisions' => []],
                ],
            ],
            'submitted_at' => now()->subDays(4), 'created_at' => now()->subDays(4),
        ]);

        $req5PendingMgr = Requisition::create([
            'user_id' => (string) $hrStaff->getKey(), 'requester' => $hrStaff->name, 'department' => 'HR', 'category' => 'Office Supplies',
            'justification' => 'New ergonomic chairs and standing desks for 4 Q1 onboarding hires.',
            'items' => [
                ['name' => 'Ergonomic Mesh Chair Herman-Grade', 'price' => 480, 'qty' => 4],
                ['name' => 'Standing Desk Dual-Motor 160cm', 'price' => 650, 'qty' => 2],
            ],
            'subtotal' => 3220, 'has_tax' => true, 'tax_amount' => 354.20, 'total_price' => 3574.20, 'total_price_usd' => 3574.20,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'HR', 'percentage' => 100]],
            'status' => Requisition::STATUS_PENDING, 'approval_stage' => 'Manager',
            'approval_workflow' => [
                'rule_id' => 'std_rule', 'rule_name' => 'Standard Department Approval ($500 - $5,000)', 'auto_approved' => false, 'current_step_index' => 0,
                'steps' => [
                    ['index' => 0, 'name' => 'Manager', 'mode' => 'serial', 'quorum' => 'any', 'sla_hours' => 24, 'status' => 'pending', 'started_at' => now()->subDays(2)->toISOString(), 'sla_due_at' => now()->subHours(28)->toISOString(), 'approvers' => [['type' => 'department_manager', 'value' => '']], 'eligible_approver_ids' => [(string) $hrManager->getKey()], 'eligible_approvers' => [['id' => (string) $hrManager->getKey(), 'name' => $hrManager->name, 'role' => 'manager']], 'decisions' => []],
                ],
            ],
            'submitted_at' => now()->subDays(2), 'created_at' => now()->subDays(2),
        ]);

        $req6Approved = Requisition::create([
            'user_id' => (string) $itStaff->getKey(), 'requester' => $itStaff->name, 'department' => 'IT', 'category' => 'Professional Services',
            'justification' => 'Annual external penetration test and SOC2 Type II readiness assessment.',
            'items' => [['name' => 'SOC2 Type II Penetration Test', 'price' => 6500, 'qty' => 1]],
            'subtotal' => 6500, 'has_tax' => true, 'tax_amount' => 715.00, 'total_price' => 7215.00, 'total_price_usd' => 7215.00,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'IT', 'percentage' => 100]],
            'status' => Requisition::STATUS_APPROVED, 'approval_stage' => 'Completed',
            'submitted_at' => now()->subDays(5), 'approved_at' => now()->subDays(2), 'created_at' => now()->subDays(5),
        ]);

        $req7PaidIdr = Requisition::create([
            'user_id' => (string) $mktStaff->getKey(), 'requester' => $mktStaff->name, 'department' => 'Marketing', 'category' => 'Professional Services',
            'justification' => 'Q4 product launch video production and paid social creatives (IDR local billing).',
            'items' => [['name' => 'Product Launch Campaign Production', 'price' => 75000000, 'qty' => 1]],
            'subtotal' => 75000000, 'has_tax' => true, 'tax_amount' => 8250000, 'total_price' => 83250000, 'total_price_usd' => 5370.97,
            'currency' => 'IDR', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Marketing', 'percentage' => 100]],
            'status' => Requisition::STATUS_PAID, 'approval_stage' => 'Completed',
            'vendor_id' => (string) $vMedia->getKey(), 'vendor_account_name' => $vMedia->name, 'vendor_email' => $vMedia->email,
            'vendor_bank_code' => 'BNI', 'vendor_account_number' => '0445511229', 'invoice_amount' => 83250000,
            'amount_paid' => 83250000, 'paid_by' => $finance->name,
            'submitted_at' => now()->subDays(14), 'approved_at' => now()->subDays(12), 'po_issued_at' => now()->subDays(11), 'paid_at' => now()->subDays(3), 'created_at' => now()->subDays(14),
        ]);

        // Intentional split-PO + duplicate-amount requisitions for rich Analytics & Anomaly Detection!
        $reqSplit1 = Requisition::create([
            'user_id' => (string) $mktStaff->getKey(), 'requester' => $mktStaff->name, 'department' => 'Marketing', 'category' => 'Software',
            'justification' => 'Marketing automation seats batch A.',
            'items' => [['name' => 'Figma Enterprise License (Annual)', 'price' => 540, 'qty' => 8]],
            'subtotal' => 4320, 'has_tax' => true, 'tax_amount' => 475.20, 'total_price' => 4795.20, 'total_price_usd' => 4795.20,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Marketing', 'percentage' => 100]],
            'status' => Requisition::STATUS_APPROVED, 'approval_stage' => 'Completed',
            'vendor_id' => (string) $vPacific->getKey(), 'vendor_account_name' => $vPacific->name,
            'submitted_at' => now()->subDays(3), 'approved_at' => now()->subDays(2), 'created_at' => now()->subDays(3),
        ]);
        Requisition::create([
            'user_id' => (string) $mktStaff->getKey(), 'requester' => $mktStaff->name, 'department' => 'Marketing', 'category' => 'Software',
            'justification' => 'Marketing automation seats batch B (same week).',
            'items' => [['name' => 'Figma Enterprise License (Annual)', 'price' => 540, 'qty' => 8]],
            'subtotal' => 4320, 'has_tax' => true, 'tax_amount' => 475.20, 'total_price' => 4795.20, 'total_price_usd' => 4795.20,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Marketing', 'percentage' => 100]],
            'status' => Requisition::STATUS_APPROVED, 'approval_stage' => 'Completed',
            'vendor_id' => (string) $vPacific->getKey(), 'vendor_account_name' => $vPacific->name,
            'submitted_at' => now()->subDays(2), 'approved_at' => now()->subDays(1), 'created_at' => now()->subDays(2),
        ]);

        // Historical prior-month spend for Period Comparison charts
        $historicalSpecs = [
            [$engStaff2, 'Engineering', 'Cloud & SaaS', $vPacific, 4800, 38],
            [$itStaff, 'IT', 'Hardware', $vNusantara, 6400, 42],
            [$hrStaff, 'HR', 'Office Supplies', $vKarya, 2900, 35],
            [$mktStaff, 'Marketing', 'Professional Services', $vMedia, 5200, 40],
        ];
        foreach ($historicalSpecs as [$u, $dept, $cat, $v, $amt, $daysAgo]) {
            Requisition::create([
                'user_id' => (string) $u->getKey(), 'requester' => $u->name, 'department' => $dept, 'category' => $cat,
                'justification' => "Prior period {$cat} fulfillment for {$dept}.",
                'items' => [['name' => "{$cat} Package", 'price' => $amt, 'qty' => 1]],
                'subtotal' => $amt, 'has_tax' => false, 'tax_amount' => 0, 'total_price' => $amt, 'total_price_usd' => $amt,
                'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => $dept, 'percentage' => 100]],
                'status' => Requisition::STATUS_PAID, 'approval_stage' => 'Completed',
                'vendor_id' => (string) $v->getKey(), 'vendor_account_name' => $v->name, 'vendor_email' => $v->email,
                'amount_paid' => $amt * 15500, 'paid_by' => $finance->name,
                'submitted_at' => now()->subDays($daysAgo), 'approved_at' => now()->subDays($daysAgo - 1),
                'po_issued_at' => now()->subDays($daysAgo - 2), 'paid_at' => now()->subDays($daysAgo - 5),
                'created_at' => now()->subDays($daysAgo),
            ]);
        }

        // Draft + Rejected requisitions
        Requisition::create([
            'user_id' => (string) $engStaff2->getKey(), 'requester' => $engStaff2->name, 'department' => 'Engineering', 'category' => 'Software',
            'justification' => 'Draft renewal for JetBrains licenses next month.',
            'items' => [['name' => 'JetBrains All Products Pack', 'price' => 289, 'qty' => 10]],
            'subtotal' => 2890, 'has_tax' => true, 'tax_amount' => 317.90, 'total_price' => 3207.90, 'total_price_usd' => 3207.90,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Engineering', 'percentage' => 100]],
            'status' => Requisition::STATUS_DRAFT, 'created_at' => now()->subDay(),
        ]);
        Requisition::create([
            'user_id' => (string) $mktStaff->getKey(), 'requester' => $mktStaff->name, 'department' => 'Marketing', 'category' => 'Travel',
            'justification' => 'Unbudgeted conference booth upgrade.',
            'items' => [['name' => 'Jakarta-Singapore Executive Flight', 'price' => 420, 'qty' => 6]],
            'subtotal' => 2520, 'has_tax' => false, 'tax_amount' => 0, 'total_price' => 2520, 'total_price_usd' => 2520,
            'currency' => 'USD', 'exchange_rate' => 15500, 'cost_centers' => [['department' => 'Marketing', 'percentage' => 100]],
            'status' => Requisition::STATUS_REJECTED, 'approval_stage' => 'Rejected',
            'reason' => 'Deferred to Q1 travel allocation.', 'created_at' => now()->subDays(9),
        ]);

        // 8. Budget Reservations
        BudgetReservation::create([
            'budget_id' => (string) $budgetEng->getKey(), 'requisition_id' => (string) $req1Paid->getKey(),
            'department' => 'Engineering', 'period_key' => $periodKey, 'amount_usd' => 10053.27,
            'status' => BudgetReservation::STATUS_CONSUMED, 'committed_at' => now()->subDays(18), 'consumed_at' => now()->subDays(6),
        ]);
        BudgetReservation::create([
            'budget_id' => (string) $budgetEng->getKey(), 'requisition_id' => (string) $req4PendingVp->getKey(),
            'department' => 'Engineering', 'period_key' => $periodKey, 'amount_usd' => 8214.00,
            'status' => BudgetReservation::STATUS_COMMITTED, 'committed_at' => now()->subDays(4),
        ]);
        BudgetReservation::create([
            'budget_id' => (string) $budgetIt->getKey(), 'requisition_id' => (string) $req2Received->getKey(),
            'department' => 'IT', 'period_key' => $periodKey, 'amount_usd' => 5927.40,
            'status' => BudgetReservation::STATUS_COMMITTED, 'committed_at' => now()->subDays(11),
        ]);

        // 9. Purchase Orders (with Lifecycle, Amendments & E-Signature)
        $po1 = PurchaseOrder::create([
            'po_number' => 'PO-2026-0001', 'requisition_id' => (string) $req1Paid->getKey(), 'vendor_id' => (string) $vNusantara->getKey(),
            'vendor_name' => $vNusantara->name, 'vendor_email' => $vNusantara->email, 'vendor_address' => $vNusantara->address,
            'vendor_tax_id' => $vNusantara->tax_id, 'payment_terms' => 'Net 30', 'currency' => 'USD', 'total_amount' => 10053.27,
            'status' => PurchaseOrder::STATUS_CLOSED, 'version' => 2,
            'items' => [
                ['line_id' => 'line_0', 'name' => 'MacBook Pro 14 M4 Pro', 'qty' => 3, 'unit_price' => 2399, 'line_total' => 7197],
                ['line_id' => 'line_1', 'name' => 'Dell UltraSharp 27 4K Monitor', 'qty' => 3, 'unit_price' => 620, 'line_total' => 1860],
            ],
            'amendments' => [[
                'version' => 2, 'reason' => 'Added USB-C calibration cables at zero additional cost.',
                'amended_by' => $finance->name, 'amended_at' => now()->subDays(14)->toISOString(),
            ]],
            'sent_at' => now()->subDays(15), 'acknowledged_at' => now()->subDays(14), 'closed_at' => now()->subDays(4),
            'vendor_signature' => ['signer_name' => 'Hendra Wijaya (Director)', 'signed_at' => now()->subDays(14)->toISOString(), 'sha256_hash' => hash('sha256', 'PO-2026-0001-signed')],
            'issued_by' => $finance->name,
        ]);

        $po2 = PurchaseOrder::create([
            'po_number' => 'PO-2026-0002', 'requisition_id' => (string) $req2Received->getKey(), 'vendor_id' => (string) $vNusantara->getKey(),
            'vendor_name' => $vNusantara->name, 'vendor_email' => $vNusantara->email, 'vendor_address' => $vNusantara->address,
            'vendor_tax_id' => $vNusantara->tax_id, 'payment_terms' => 'Net 30', 'currency' => 'USD', 'total_amount' => 5927.40,
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED, 'version' => 1,
            'items' => [['line_id' => 'line_0', 'name' => 'Cisco Meraki MR46 Access Point', 'qty' => 6, 'unit_price' => 890, 'line_total' => 5340]],
            'sent_at' => now()->subDays(8), 'acknowledged_at' => now()->subDays(7),
            'vendor_signature' => ['signer_name' => 'Hendra Wijaya', 'signed_at' => now()->subDays(7)->toISOString(), 'sha256_hash' => hash('sha256', 'PO-2026-0002-signed')],
            'issued_by' => $finance->name,
        ]);

        $po3 = PurchaseOrder::create([
            'po_number' => 'PO-2026-0003', 'requisition_id' => (string) $req3PoCreated->getKey(), 'vendor_id' => (string) $vPacific->getKey(),
            'vendor_name' => $vPacific->name, 'vendor_email' => $vPacific->email, 'vendor_address' => $vPacific->address,
            'vendor_tax_id' => $vPacific->tax_id, 'payment_terms' => 'Net 30', 'currency' => 'USD', 'total_amount' => 4595.40,
            'status' => PurchaseOrder::STATUS_SENT, 'version' => 1,
            'items' => [
                ['line_id' => 'line_0', 'name' => 'AWS Reserved Compute Pack (Monthly)', 'qty' => 2, 'unit_price' => 1450, 'line_total' => 2900],
                ['line_id' => 'line_1', 'name' => 'Datadog Pro APM Node (Monthly)', 'qty' => 4, 'unit_price' => 310, 'line_total' => 1240],
            ],
            'sent_at' => now()->subDays(5), 'issued_by' => $finance->name,
        ]);

        // 10. Goods Receipts (Line-Level Partial & Full Receipts)
        GoodsReceipt::create([
            'grn_number' => 'GRN-2026-0001', 'requisition_id' => (string) $req1Paid->getKey(), 'purchase_order_id' => (string) $po1->getKey(),
            'received_by' => $engStaff1->name, 'received_at' => now()->subDays(10), 'status' => 'Received in Full',
            'notes' => 'All 3 MacBooks and 3 monitors inspected and asset-tagged.',
            'items' => [
                ['po_line_id' => 'line_0', 'name' => 'MacBook Pro 14 M4 Pro', 'ordered_qty' => 3, 'received_qty' => 3, 'accepted_qty' => 3, 'rejected_qty' => 0, 'damaged_qty' => 0],
                ['po_line_id' => 'line_1', 'name' => 'Dell UltraSharp 27 4K Monitor', 'ordered_qty' => 3, 'received_qty' => 3, 'accepted_qty' => 3, 'rejected_qty' => 0, 'damaged_qty' => 0],
            ],
        ]);
        GoodsReceipt::create([
            'grn_number' => 'GRN-2026-0002', 'requisition_id' => (string) $req2Received->getKey(), 'purchase_order_id' => (string) $po2->getKey(),
            'received_by' => $itStaff->name, 'received_at' => now()->subDays(4), 'status' => 'Partially Received',
            'notes' => 'Batch 1 received: 5 units accepted, 1 unit had crushed carton (damaged).',
            'items' => [
                ['po_line_id' => 'line_0', 'name' => 'Cisco Meraki MR46 Access Point', 'ordered_qty' => 6, 'received_qty' => 6, 'accepted_qty' => 5, 'rejected_qty' => 0, 'damaged_qty' => 1],
            ],
        ]);

        // 11. Invoices (Matched, Tolerance, & Exception for 3-Way Matching & AI Explain Match)
        $inv1 = Invoice::create([
            'invoice_number' => 'INV-NT-2026-881', 'invoice_number_normalized' => 'INVNT2026881',
            'requisition_id' => (string) $req1Paid->getKey(), 'purchase_order_id' => (string) $po1->getKey(),
            'vendor_id' => (string) $vNusantara->getKey(), 'vendor_name' => $vNusantara->name,
            'currency' => 'USD', 'issue_date' => now()->subDays(9), 'due_date' => now()->addDays(21),
            'subtotal' => 9057, 'tax_amount' => 996.27, 'total_amount' => 10053.27,
            'items' => [
                ['po_line_id' => 'line_0', 'name' => 'MacBook Pro 14 M4 Pro', 'qty' => 3, 'unit_price' => 2399],
                ['po_line_id' => 'line_1', 'name' => 'Dell UltraSharp 27 4K Monitor', 'qty' => 3, 'unit_price' => 620],
            ],
            'match_status' => Invoice::MATCH_MATCHED, 'status' => Invoice::STATUS_PAID,
            'match_report' => [
                'po_total' => 9057, 'invoice_total' => 9057, 'total_variance' => 0, 'total_variance_pct' => 0,
                'header_issues' => [], 'duplicate_flags' => [],
                'lines' => [
                    ['po_line_id' => 'line_0', 'name' => 'MacBook Pro 14 M4 Pro', 'po_qty' => 3, 'grn_accepted_qty' => 3, 'invoice_qty' => 3, 'po_unit_price' => 2399, 'invoice_unit_price' => 2399, 'qty_variance' => 0, 'price_variance' => 0, 'price_variance_pct' => 0, 'status' => 'matched', 'issues' => []],
                    ['po_line_id' => 'line_1', 'name' => 'Dell UltraSharp 27 4K Monitor', 'po_qty' => 3, 'grn_accepted_qty' => 3, 'invoice_qty' => 3, 'po_unit_price' => 620, 'invoice_unit_price' => 620, 'qty_variance' => 0, 'price_variance' => 0, 'price_variance_pct' => 0, 'status' => 'matched', 'issues' => []],
                ],
            ],
            'submitted_by' => (string) $finance->getKey(),
        ]);

        $inv2Exception = Invoice::create([
            'invoice_number' => 'INV-NT-2026-904', 'invoice_number_normalized' => 'INVNT2026904',
            'requisition_id' => (string) $req2Received->getKey(), 'purchase_order_id' => (string) $po2->getKey(),
            'vendor_id' => (string) $vNusantara->getKey(), 'vendor_name' => $vNusantara->name,
            'currency' => 'USD', 'issue_date' => now()->subDays(3), 'due_date' => now()->addDays(12),
            'subtotal' => 5550, 'tax_amount' => 610.50, 'total_amount' => 6160.50,
            'items' => [['po_line_id' => 'line_0', 'name' => 'Cisco Meraki MR46 Access Point', 'qty' => 6, 'unit_price' => 925]],
            'match_status' => Invoice::MATCH_EXCEPTION, 'status' => Invoice::STATUS_DISPUTED,
            'match_report' => [
                'po_total' => 5340, 'invoice_total' => 5550, 'total_variance' => 210, 'total_variance_pct' => 3.93,
                'header_issues' => ['Invoice total exceeds PO total by 3.93% (tolerance: 2%).'], 'duplicate_flags' => [],
                'lines' => [[
                    'po_line_id' => 'line_0', 'name' => 'Cisco Meraki MR46 Access Point',
                    'po_qty' => 6, 'grn_accepted_qty' => 5, 'invoice_qty' => 6,
                    'po_unit_price' => 890, 'invoice_unit_price' => 925,
                    'qty_variance' => 1, 'price_variance' => 35, 'price_variance_pct' => 3.93,
                    'status' => 'exception', 'issues' => ['Invoiced qty (6) exceeds GRN accepted qty (5).', 'Unit price variance 3.93% exceeds 2% tolerance.'],
                ]],
            ],
            'submitted_by' => (string) $finance->getKey(),
        ]);

        // 12. Payments, Payment Batches & Bank Reconciliation
        $pay1 = Payment::create([
            'requisition_id' => (string) $req1Paid->getKey(), 'invoice_id' => (string) $inv1->getKey(),
            'vendor_id' => (string) $vNusantara->getKey(), 'vendor_name' => $vNusantara->name,
            'amount' => 155825685, 'currency' => 'IDR', 'amount_usd' => 10053.27,
            'status' => Payment::STATUS_RECONCILED, 'payment_method' => 'Xendit Disbursement',
            'bank_code' => 'BCA', 'account_number' => '8810293844', 'account_name' => $vNusantara->name,
            'reference_number' => 'XND-DISB-20261201', 'due_date' => now()->subDays(5),
            'paid_at' => now()->subDays(6), 'reconciled_at' => now()->subDays(4), 'processed_by' => $finance->name,
        ]);
        $pay2Scheduled = Payment::create([
            'requisition_id' => (string) $req3PoCreated->getKey(), 'vendor_id' => (string) $vPacific->getKey(),
            'vendor_name' => $vPacific->name, 'amount' => 71228700, 'currency' => 'IDR', 'amount_usd' => 4595.40,
            'status' => Payment::STATUS_SCHEDULED, 'payment_method' => 'Bank Transfer',
            'bank_code' => 'MANDIRI', 'account_number' => '1220099118821', 'account_name' => $vPacific->name,
            'due_date' => now()->addDays(6), 'scheduled_for' => now()->addDays(5), 'processed_by' => $finance->name,
        ]);
        Payment::create([
            'requisition_id' => (string) $req2Received->getKey(), 'invoice_id' => (string) $inv2Exception->getKey(),
            'vendor_id' => (string) $vNusantara->getKey(), 'vendor_name' => $vNusantara->name,
            'amount' => 91874700, 'currency' => 'IDR', 'amount_usd' => 5927.40,
            'status' => Payment::STATUS_FAILED, 'payment_method' => 'Xendit Disbursement',
            'bank_code' => 'BCA', 'account_number' => '8810293844', 'account_name' => $vNusantara->name,
            'due_date' => now()->subDays(2), 'failure_reason' => 'Bank cut-off window exceeded — ready for retry.', 'retry_count' => 1,
            'processed_by' => $finance->name,
        ]);

        PaymentBatch::create([
            'batch_number' => 'PAY-2026-0001', 'name' => 'Mid-Month Vendor Settlement Run',
            'status' => PaymentBatch::STATUS_APPROVED, 'currency' => 'IDR', 'total_amount' => 71228700, 'payment_count' => 1,
            'payment_ids' => [(string) $pay2Scheduled->getKey()], 'scheduled_for' => now()->addDays(5),
            'created_by' => (string) $finance->getKey(), 'created_by_name' => $finance->name,
            'approved_by' => (string) $vp->getKey(), 'approved_by_name' => $vp->name, 'approved_at' => now()->subDay(),
        ]);

        BankStatementLine::create([
            'statement_date' => now()->subDays(6)->toDateString(), 'bank_code' => 'BCA', 'reference' => 'XND-DISB-20261201',
            'description' => 'TRF TO PT NUSANTARA TECH SOLUTIONS', 'amount' => 155825685, 'currency' => 'IDR',
            'status' => 'matched', 'matched_payment_id' => (string) $pay1->getKey(), 'matched_at' => now()->subDays(4),
        ]);
        BankStatementLine::create([
            'statement_date' => now()->subDays(3)->toDateString(), 'bank_code' => 'BNI', 'reference' => 'BNI-RTGS-99812',
            'description' => 'TRF TO PT KREASI DIGITAL MEDIA', 'amount' => 83250000, 'currency' => 'IDR',
            'status' => 'unmatched',
        ]);

        // 13. RFQs & Competing Quotes
        $rfqOpen = Rfq::create([
            'rfq_number' => 'RFQ-2026-0001', 'title' => 'Q1 2027 Developer Laptop Refresh (15 Units)',
            'description' => 'Competitive quote request for 15x MacBook Pro 14 M4 Pro and 15x 4K USB-C monitors.',
            'department' => 'Engineering', 'category' => 'Hardware', 'currency' => 'USD', 'status' => Rfq::STATUS_OPEN,
            'submission_deadline' => now()->addDays(10), 'published_at' => now()->subDays(2),
            'invited_vendor_ids' => [(string) $vNusantara->getKey(), (string) $vPacific->getKey()],
            'items' => [
                ['line_id' => 'rfq_0', 'name' => 'MacBook Pro 14 M4 Pro', 'qty' => 15, 'unit' => 'unit', 'baseline_unit_price' => 2399],
                ['line_id' => 'rfq_1', 'name' => 'Dell UltraSharp 27 4K Monitor', 'qty' => 15, 'unit' => 'unit', 'baseline_unit_price' => 620],
            ],
            'created_by' => (string) $engManager->getKey(), 'created_by_name' => $engManager->name,
        ]);

        RfqQuote::create([
            'rfq_id' => (string) $rfqOpen->getKey(), 'vendor_id' => (string) $vNusantara->getKey(), 'vendor_name' => $vNusantara->name,
            'currency' => 'USD', 'total_amount' => 41850.00, 'lead_time_days' => 7, 'payment_terms' => 'Net 30',
            'valid_until' => now()->addDays(30), 'status' => 'submitted', 'notes' => 'Includes 3-year AppleCare+ enterprise support.',
            'items' => [
                ['rfq_line_id' => 'rfq_0', 'name' => 'MacBook Pro 14 M4 Pro', 'qty' => 15, 'unit_price' => 2210, 'line_total' => 33150],
                ['rfq_line_id' => 'rfq_1', 'name' => 'Dell UltraSharp 27 4K Monitor', 'qty' => 15, 'unit_price' => 580, 'line_total' => 8700],
            ],
        ]);
        RfqQuote::create([
            'rfq_id' => (string) $rfqOpen->getKey(), 'vendor_id' => (string) $vPacific->getKey(), 'vendor_name' => $vPacific->name,
            'currency' => 'USD', 'total_amount' => 43200.00, 'lead_time_days' => 12, 'payment_terms' => 'Net 45',
            'valid_until' => now()->addDays(25), 'status' => 'submitted', 'notes' => 'Free delivery to Jakarta & Singapore offices.',
            'items' => [
                ['rfq_line_id' => 'rfq_0', 'name' => 'MacBook Pro 14 M4 Pro', 'qty' => 15, 'unit_price' => 2290, 'line_total' => 34350],
                ['rfq_line_id' => 'rfq_1', 'name' => 'Dell UltraSharp 27 4K Monitor', 'qty' => 15, 'unit_price' => 590, 'line_total' => 8850],
            ],
        ]);

        // 14. Contracts & Savings Tracking
        Contract::create([
            'contract_number' => 'CTR-2026-0001', 'vendor_id' => (string) $vNusantara->getKey(), 'vendor_name' => $vNusantara->name,
            'title' => 'Master IT Hardware Rate Card 2026-2027', 'type' => 'rate_card', 'status' => Contract::STATUS_ACTIVE,
            'starts_at' => now()->subMonths(4), 'ends_at' => now()->addMonths(8), 'auto_renew' => true,
            'currency' => 'USD', 'committed_spend_cap' => 120000, 'utilized_spend' => 34500, 'enforce_prices' => true,
            'agreed_prices' => [
                ['sku' => 'HW-MBP-14M4', 'product_name' => 'MacBook Pro 14 M4 Pro', 'agreed_unit_price' => 2250, 'baseline_unit_price' => 2399, 'min_qty' => 1],
                ['sku' => 'HW-MON-U2723', 'product_name' => 'Dell UltraSharp 27 4K Monitor', 'agreed_unit_price' => 585, 'baseline_unit_price' => 620, 'min_qty' => 1],
                ['sku' => 'HW-NET-MR46', 'product_name' => 'Cisco Meraki MR46 Access Point', 'agreed_unit_price' => 890, 'baseline_unit_price' => 960, 'min_qty' => 1],
            ],
            'created_by' => (string) $finance->getKey(),
        ]);
        Contract::create([
            'contract_number' => 'CTR-2026-0002', 'vendor_id' => (string) $vPacific->getKey(), 'vendor_name' => $vPacific->name,
            'title' => 'Cloud Infrastructure & SaaS Volume Agreement', 'type' => 'msa', 'status' => Contract::STATUS_EXPIRING,
            'starts_at' => now()->subMonths(11), 'ends_at' => now()->addDays(22), 'auto_renew' => false,
            'currency' => 'USD', 'committed_spend_cap' => 80000, 'utilized_spend' => 61200, 'enforce_prices' => true,
            'agreed_prices' => [
                ['sku' => 'CLD-AWS-EC2', 'product_name' => 'AWS Reserved Compute Pack (Monthly)', 'agreed_unit_price' => 1380, 'baseline_unit_price' => 1550, 'min_qty' => 1],
            ],
            'created_by' => (string) $finance->getKey(),
        ]);

        SavingsRecord::create([
            'source_type' => 'contract', 'requisition_id' => (string) $req1Paid->getKey(), 'department' => 'Engineering',
            'vendor_name' => $vNusantara->name, 'currency' => 'USD', 'baseline_amount' => 11200, 'negotiated_amount' => 10053.27,
            'actual_paid_amount' => 10053.27, 'negotiated_savings' => 1146.73, 'realized_savings' => 1146.73,
            'notes' => 'Master Hardware Rate Card discount applied.',
        ]);
        SavingsRecord::create([
            'source_type' => 'rfq', 'requisition_id' => (string) $req3PoCreated->getKey(), 'department' => 'Engineering',
            'vendor_name' => $vPacific->name, 'currency' => 'USD', 'baseline_amount' => 5400, 'negotiated_amount' => 4595.40,
            'actual_paid_amount' => 0, 'negotiated_savings' => 804.60, 'realized_savings' => 0,
            'notes' => 'Competitive cloud volume tier bid.',
        ]);

        // 15. Comments, Audit Logs, Templates, Recurring, Saved Views, Scheduled Reports, Integrations, Notifications
        Comment::create([
            'requisition_id' => (string) $req4PendingVp->getKey(), 'user_id' => (string) $engManager->getKey(),
            'user_name' => $engManager->name, 'user_role' => 'manager',
            'body' => 'Approved from Engineering side. @Elena please review GPU ROI estimate attached before VP sign-off.',
            'mentions' => [(string) $vp->getKey()],
        ]);
        Comment::create([
            'requisition_id' => (string) $req4PendingVp->getKey(), 'user_id' => (string) $engStaff1->getKey(),
            'user_name' => $engStaff1->name, 'user_role' => 'employee',
            'body' => 'Thanks @Albert! Benchmark shows 4x faster OCR inference vs cloud GPU rental.',
            'mentions' => [(string) $engManager->getKey()],
        ]);

        AuditLog::create([
            'requisition_id' => (string) $req1Paid->getKey(), 'user_id' => (string) $finance->getKey(),
            'user_name' => $finance->name, 'action' => 'Reconciled',
            'changes' => ['status' => ['old' => 'Paid', 'new' => 'Reconciled']], 'ip_address' => '10.0.14.22',
        ]);
        AuditLog::create([
            'requisition_id' => (string) $req4PendingVp->getKey(), 'user_id' => (string) $engManager->getKey(),
            'user_name' => $engManager->name, 'action' => 'Stage Approved (Manager -> VP)',
            'changes' => ['approval_stage' => ['old' => 'Manager', 'new' => 'VP']], 'ip_address' => '10.0.14.19',
        ]);

        RequisitionTemplate::create([
            'name' => 'New Engineer Onboarding Kit', 'scope' => 'department', 'department' => 'Engineering',
            'category' => 'Hardware', 'currency' => 'USD', 'has_tax' => true,
            'justification' => 'Standard laptop + 4K monitor onboarding bundle for new Engineering hire.',
            'items' => [
                ['name' => 'MacBook Pro 14 M4 Pro', 'price' => 2399, 'qty' => 1],
                ['name' => 'Dell UltraSharp 27 4K Monitor', 'price' => 620, 'qty' => 1],
            ],
            'cost_centers' => [['department' => 'Engineering', 'percentage' => 100]],
            'created_by' => (string) $engManager->getKey(), 'created_by_name' => $engManager->name,
        ]);
        RequisitionTemplate::create([
            'name' => 'Monthly Cloud Observability Pack', 'scope' => 'global', 'department' => 'IT',
            'category' => 'Cloud & SaaS', 'currency' => 'USD', 'has_tax' => true,
            'justification' => 'Monthly Datadog APM + AWS reserved worker pack.',
            'items' => [
                ['name' => 'AWS Reserved Compute Pack (Monthly)', 'price' => 1450, 'qty' => 1],
                ['name' => 'Datadog Pro APM Node (Monthly)', 'price' => 310, 'qty' => 2],
            ],
            'cost_centers' => [['department' => 'IT', 'percentage' => 100]],
            'created_by' => (string) $admin->getKey(), 'created_by_name' => $admin->name,
        ]);

        RecurringRequisition::create([
            'name' => 'Monthly AWS Staging Cluster', 'user_id' => (string) $engStaff2->getKey(), 'user_name' => $engStaff2->name,
            'department' => 'Engineering', 'category' => 'Cloud & SaaS', 'frequency' => 'monthly', 'auto_submit' => false,
            'is_active' => true, 'next_run_at' => now()->addDays(12),
            'payload' => [
                'justification' => 'Recurring monthly AWS staging cluster compute.', 'currency' => 'USD', 'has_tax' => true,
                'items' => [['name' => 'AWS Reserved Compute Pack (Monthly)', 'price' => 1450, 'qty' => 1]],
                'cost_centers' => [['department' => 'Engineering', 'percentage' => 100]],
            ],
        ]);

        SavedFilter::create([
            'user_id' => (string) $admin->getKey(), 'name' => 'Pending High-Value Reviews', 'scope' => 'requisitions',
            'filters' => ['status' => 'Pending', 'department' => 'Engineering'],
        ]);
        SavedAnalyticsView::create([
            'user_id' => (string) $finance->getKey(), 'name' => 'Engineering Paid Spend (MTD)', 'report_type' => 'dashboard',
            'is_shared' => true, 'filters' => ['date_basis' => 'paid', 'department' => 'Engineering'],
        ]);
        ScheduledReport::create([
            'user_id' => (string) $finance->getKey(), 'name' => 'Weekly CFO Procurement Digest', 'report_type' => 'dashboard',
            'format' => 'pdf', 'frequency' => 'weekly', 'recipients' => ['marcus@boxq.com', 'vp@boxq.com'],
            'filters' => ['date_basis' => 'approved'], 'is_active' => true, 'next_run_at' => now()->addDays(3),
        ]);

        WebhookEndpoint::create([
            'name' => 'Slack #procurement-alerts', 'url' => 'https://hooks.slack.com/services/T000/B000/DEMO',
            'channel_type' => 'slack', 'secret' => 'whsec_demo_slack_123456',
            'events' => ['requisition.approved', 'po.sent', 'invoice.exception'], 'is_active' => true, 'created_by' => (string) $admin->getKey(),
        ]);
        IntegrationConnection::create([
            'provider' => 'xero', 'name' => 'Xero APAC Production Ledger', 'base_url' => 'https://api.xero.com/api.xro/2.0',
            'company_id' => 'XERO-ORG-9921', 'is_active' => true, 'last_synced_at' => now()->subHours(4),
            'created_by' => (string) $admin->getKey(),
        ]);
        IntegrationConnection::create([
            'provider' => 'accurate', 'name' => 'Accurate Online Indonesia (PT BoxQ)', 'base_url' => 'https://zeus.accurate.id/accurate/api',
            'company_id' => 'ACC-ID-88412', 'is_active' => true, 'created_by' => (string) $finance->getKey(),
        ]);

        Notification::create([
            'user_id' => (string) $vp->getKey(), 'title' => 'SLA Reminder: VP Approval Overdue',
            'message' => 'Engineering GPU requisition ($8,214.00) is awaiting VP approval.', 'type' => 'warning',
            'link' => '/requisition/'.(string) $req4PendingVp->getKey(), 'is_read' => false,
        ]);
        Notification::create([
            'user_id' => (string) $finance->getKey(), 'title' => '3-Way Match Exception Flagged',
            'message' => 'Invoice INV-NT-2026-904 has qty shortfall (5/6 GRN accepted) and 3.93% price variance.', 'type' => 'danger',
            'link' => '/invoices', 'is_read' => false,
        ]);
        Notification::create([
            'user_id' => (string) $admin->getKey(), 'title' => 'Vendor KYC Expiring Soon',
            'message' => 'Pacific Cloud Systems NPWP/Tax ID expires in 14 days.', 'type' => 'info',
            'link' => '/vendors/'.(string) $vPacific->getKey(), 'is_read' => false,
        ]);
    }
}
