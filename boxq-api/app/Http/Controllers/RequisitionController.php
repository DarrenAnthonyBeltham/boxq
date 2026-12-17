<?php

namespace App\Http\Controllers;

use App\Http\Requests\Requisition\AssignVendorRequest;
use App\Http\Requests\Requisition\IndexRequisitionRequest;
use App\Http\Requests\Requisition\StoreRequisitionRequest;
use App\Http\Requests\Requisition\UpdateRequisitionRequest;
use App\Http\Requests\Requisition\UpdateRequisitionStatusRequest;
use App\Http\Requests\Requisition\UploadInvoiceRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Http\Resources\RequisitionResource;
use App\Mail\PurchaseOrderMail;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BudgetService;
use App\Services\PaymentService;
use App\Services\PurchaseOrderService;
use App\Services\RequisitionCalculator;
use App\Services\RequisitionNotifier;
use App\Services\RequisitionWorkflowService;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class RequisitionController extends Controller
{
    public function __construct(
        private readonly RequisitionCalculator $calculator,
        private readonly BudgetService $budgets,
        private readonly RequisitionWorkflowService $workflow,
        private readonly RequisitionNotifier $notifier,
        private readonly PurchaseOrderService $purchaseOrders,
        private readonly PaymentService $payments
    ) {}

    public function index(IndexRequisitionRequest $request)
    {
        $this->authorize('viewAny', Requisition::class);

        $user = $request->user();
        $query = Requisition::query();

        $uid = (string) $user->getKey();
        if ($user->isAdmin()) {
            // Full visibility.
        } elseif ($user->isFinance() || $user->isVp()) {
            $query->where(function ($builder) use ($uid) {
                $builder->where('status', '!=', Requisition::STATUS_DRAFT)
                    ->orWhere('user_id', $uid);
            });
        } elseif ($user->isManager()) {
            $departments = array_values(array_unique(array_merge(
                [$user->department],
                $user->delegatedDepartments()
            )));

            $query->where(function ($builder) use ($departments, $uid) {
                $builder->where(function ($inner) use ($departments) {
                    $inner->whereIn('department', $departments)
                        ->where('status', '!=', Requisition::STATUS_DRAFT);
                })->orWhere('user_id', $uid)
                    ->orWhere('approval_workflow.steps.eligible_approver_ids', $uid);
            });
        } else {
            $query->where(function ($builder) use ($uid) {
                $builder->where('user_id', $uid)
                    ->orWhere('approval_workflow.steps.eligible_approver_ids', $uid);
            });
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('requester', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhere('justification', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('department')) {
            $query->where('department', $request->input('department'));
        }

        $perPage = min(
            max((int) ($request->input('per_page') ?: config('boxq.pagination.per_page')), 1),
            (int) config('boxq.pagination.max_per_page')
        );

        return RequisitionResource::collection(
            $query->orderBy('created_at', 'desc')->paginate($perPage)
        );
    }

    public function store(StoreRequisitionRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();
        $status = $validated['status'];
        $hasTax = filter_var($validated['has_tax'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $calculation = $this->calculator->calculate($validated['items'], $hasTax, $validated['currency']);

        $isOverBudget = false;
        $budgetStatus = 'ok';
        $category = isset($validated['category']) && $validated['category'] !== '' ? (string) $validated['category'] : null;

        if ($status === Requisition::STATUS_PENDING) {
            $budget = $this->budgets->check((string) $user->department, $calculation['total_price_usd'], $category);

            if ($budget['hard_block']) {
                return response()->json([
                    'message' => 'This request exceeds your remaining department budget.',
                    'budget' => $budget,
                ], 422);
            }

            $isOverBudget = (bool) $budget['over_budget'];
            $budgetStatus = (string) ($budget['status'] ?? 'ok');
        }

        $attachmentPath = $request->hasFile('attachment')
            ? $request->file('attachment')->store('attachments', config('boxq.attachments.disk'))
            : null;

        $requisition = Requisition::create([
            'user_id' => (string) $user->getKey(),
            'requester' => $user->name,
            'department' => $user->department,
            'category' => $category,
            'justification' => strip_tags((string) ($validated['justification'] ?? '')),
            'items' => $validated['items'],
            'subtotal' => $calculation['subtotal'],
            'has_tax' => $hasTax,
            'tax_amount' => $calculation['tax_amount'],
            'total_price' => $calculation['total_price'],
            'total_price_usd' => $calculation['total_price_usd'],
            'currency' => $validated['currency'],
            'exchange_rate' => $calculation['exchange_rate'],
            'cost_centers' => $validated['cost_centers'] ?? [],
            'status' => $status,
            'approval_stage' => null,
            'attachment' => $attachmentPath,
            'is_over_budget' => $isOverBudget,
            'budget_status' => $budgetStatus,
            'amount_paid' => 0,
        ]);

        $this->logActivity($requisition, $user, 'Created Requisition', $request->ip());

        if ($status === Requisition::STATUS_PENDING) {
            $this->budgets->reserve($requisition);
            $this->workflow->initialize($requisition, $user);
        }

        return response()->json(new RequisitionResource($requisition->fresh()), 201);
    }

    public function update(UpdateRequisitionRequest $request, Requisition $requisition): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();
        $status = $validated['status'];
        $oldStatus = $requisition->status;
        $hasTax = filter_var($validated['has_tax'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $calculation = $this->calculator->calculate($validated['items'], $hasTax, $validated['currency']);

        $isOverBudget = false;
        $budgetStatus = 'ok';
        $category = isset($validated['category']) && $validated['category'] !== '' ? (string) $validated['category'] : null;

        if ($status === Requisition::STATUS_PENDING) {
            $budget = $this->budgets->check((string) $user->department, $calculation['total_price_usd'], $category);

            if ($budget['hard_block']) {
                return response()->json([
                    'message' => 'This request exceeds your remaining department budget.',
                    'budget' => $budget,
                ], 422);
            }

            $isOverBudget = (bool) $budget['over_budget'];
            $budgetStatus = (string) ($budget['status'] ?? 'ok');
        }

        if ($request->hasFile('attachment')) {
            if ($requisition->attachment) {
                Storage::disk(config('boxq.attachments.disk'))->delete($requisition->attachment);
            }

            $requisition->attachment = $request->file('attachment')->store(
                'attachments',
                config('boxq.attachments.disk')
            );
        }

        $requisition->category = $category;
        $requisition->justification = strip_tags((string) ($validated['justification'] ?? ''));
        $requisition->items = $validated['items'];
        $requisition->subtotal = $calculation['subtotal'];
        $requisition->has_tax = $hasTax;
        $requisition->tax_amount = $calculation['tax_amount'];
        $requisition->total_price = $calculation['total_price'];
        $requisition->total_price_usd = $calculation['total_price_usd'];
        $requisition->currency = $validated['currency'];
        $requisition->exchange_rate = $calculation['exchange_rate'];
        $requisition->cost_centers = $validated['cost_centers'] ?? [];
        $requisition->status = $status;
        $requisition->is_over_budget = $isOverBudget;
        $requisition->budget_status = $budgetStatus;

        if ($status === Requisition::STATUS_DRAFT) {
            $requisition->approval_stage = null;
            $this->workflow->clearToken($requisition);
            $this->budgets->release($requisition);
        }

        $requisition->save();

        $this->logActivity($requisition, $user, 'Updated Requisition', $request->ip());

        if ($status === Requisition::STATUS_PENDING && $oldStatus === Requisition::STATUS_DRAFT) {
            $this->budgets->reserve($requisition);
            $this->workflow->initialize($requisition, $user);
        }

        return response()->json(new RequisitionResource($requisition->fresh()));
    }

    public function show(Requisition $requisition): RequisitionResource
    {
        $this->authorize('view', $requisition);

        return new RequisitionResource($requisition);
    }

    public function updateStatus(UpdateRequisitionStatusRequest $request, Requisition $requisition): JsonResponse
    {
        $user = $request->user();
        $status = $request->validated('status');
        $reason = strip_tags((string) ($request->validated('reason') ?? ''));
        $note = strip_tags((string) ($request->validated('note') ?? ''));

        try {
            if ($status === Requisition::STATUS_APPROVED) {
                $this->authorize('approve', $requisition);
                $this->workflow->approve($requisition, $user, $reason ?: null);
                $this->logActivity($requisition, $user, 'Approved Request', $request->ip());
            } elseif ($status === Requisition::STATUS_REJECTED) {
                $this->authorize('reject', $requisition);
                $this->workflow->reject($requisition, $user, $reason ?: null);
                $this->logActivity($requisition, $user, 'Rejected Request', $request->ip());
            } elseif ($status === Requisition::STATUS_PROCESSING_PAYMENT) {
                $this->authorize('pay', $requisition);
                $this->payments->initiate(
                    $requisition,
                    $user,
                    (float) $request->validated('payment_amount'),
                    $note ?: ($reason ?: null)
                );
                $this->logActivity($requisition, $user, 'Initiated Payment', $request->ip());
            } elseif ($status === Requisition::STATUS_RECONCILED) {
                $this->authorize('updateStatus', $requisition);

                if ($requisition->status !== Requisition::STATUS_PAID) {
                    return response()->json(['message' => 'Only paid requisitions can be reconciled.'], 422);
                }

                $requisition->status = Requisition::STATUS_RECONCILED;
                $requisition->reconciled_by = $user->name;
                $requisition->reconciled_at = now();
                $requisition->save();

                $this->notifier->reconciled($requisition);
                $this->logActivity($requisition, $user, 'Reconciled Request', $request->ip());
            } elseif ($status === Requisition::STATUS_CANCELLED) {
                $this->authorize('cancel', $requisition);

                $requisition->status = Requisition::STATUS_CANCELLED;
                $requisition->cancelled_by = $user->name;
                $requisition->cancelled_at = now();
                $this->workflow->clearToken($requisition);
                $requisition->save();
                $this->budgets->release($requisition);

                Notification::create([
                    'user_id' => (string) $requisition->user_id,
                    'title' => 'Requisition Cancelled',
                    'message' => 'This requisition was cancelled by '.$user->name.'.',
                    'type' => 'warning',
                    'link' => '/requisition/'.$requisition->getKey(),
                    'is_read' => false,
                ]);

                $this->logActivity($requisition, $user, 'Cancelled Requisition', $request->ip());
            }
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(new RequisitionResource($requisition->fresh()));
    }

    public function emailApproval(Request $request, string $id)
    {
        $requisition = Requisition::query()->find($id);
        $token = (string) $request->query('token');
        $action = (string) $request->query('action');

        $error = $this->validateApprovalToken($requisition, $token, $action);

        if ($error !== null) {
            return response()->view('emails.approval-result', [
                'success' => false,
                'message' => $error,
            ], 422);
        }

        return response()->view('emails.approval-confirm', [
            'requisition' => $requisition,
            'token' => $token,
            'action' => $action,
        ]);
    }

    public function emailApprovalAction(Request $request, string $id)
    {
        $requisition = Requisition::query()->find($id);
        $token = (string) $request->input('token');
        $action = (string) $request->input('action');

        $error = $this->validateApprovalToken($requisition, $token, $action);

        if ($error !== null) {
            return response()->view('emails.approval-result', [
                'success' => false,
                'message' => $error,
            ], 422);
        }

        try {
            if ($action === 'approve') {
                $this->workflow->approve($requisition, null, $request->input('reason'));
            } else {
                $this->workflow->reject($requisition, null, (string) $request->input('reason'));
            }
        } catch (DomainException $exception) {
            return response()->view('emails.approval-result', [
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        AuditLog::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => 'system',
            'user_name' => 'Email Approver',
            'ip_address' => $request->ip(),
            'action' => $action === 'approve' ? 'Approved Request via Email' : 'Rejected Request via Email',
        ]);

        return response()->view('emails.approval-result', [
            'success' => true,
            'message' => $action === 'approve'
                ? 'The requisition has been approved successfully.'
                : 'The requisition has been rejected.',
        ]);
    }

    public function downloadPoPdf(Requisition $requisition)
    {
        $this->authorize('view', $requisition);

        $purchaseOrder = PurchaseOrder::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
            ->orderBy('created_at', 'desc')
            ->first();
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('boxq.attachments.disk'));

        if ($purchaseOrder?->pdf_path && $disk->exists($purchaseOrder->pdf_path)) {
            return $disk->download($purchaseOrder->pdf_path, $purchaseOrder->po_number.'.pdf');
        }

        $poNumber = $purchaseOrder?->po_number ?? 'PO-'.strtoupper(substr((string) $requisition->getKey(), -8));

        $po = (object) [
            'po_number' => $poNumber,
            'created_at' => $requisition->created_at,
            'total_amount' => (float) $requisition->total_price,
        ];

        $vendor = (object) [
            'name' => $requisition->vendor_account_name ?: 'N/A',
            'address' => $requisition->vendor_address ?: 'N/A',
            'email' => $requisition->vendor_email ?: 'N/A',
            'tax_id' => $requisition->vendor_tax_id ?: 'N/A',
            'payment_terms' => $requisition->vendor_payment_terms ?: 'N/A',
        ];

        $pdf = Pdf::loadView('pdf.po', compact('requisition', 'po', 'vendor'));

        return response()->streamDownload(function () use ($pdf) {
            echo $pdf->output();
        }, $poNumber.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function downloadFile(Request $request, Requisition $requisition, string $type)
    {
        $this->authorize('downloadFile', $requisition);

        if (! in_array($type, ['request', 'invoice'], true)) {
            return response()->json(['message' => 'Unknown file type.'], 404);
        }

        if ($type === 'request' && $request->user()->isVendor()) {
            return response()->json(['message' => 'You do not have permission to download this file.'], 403);
        }

        $path = $type === 'invoice' ? $requisition->invoice_attachment : $requisition->attachment;

        if (! $path) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('boxq.attachments.disk'));

        if (! $disk->exists($path)) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        return $disk->download($path);
    }

    public function previewFile(Request $request, Requisition $requisition, string $type)
    {
        $this->authorize('downloadFile', $requisition);

        if (! in_array($type, ['request', 'invoice'], true)) {
            return response()->json(['message' => 'Unknown file type.'], 404);
        }

        if ($type === 'request' && $request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $path = $type === 'invoice' ? $requisition->invoice_attachment : $requisition->attachment;
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('boxq.attachments.disk'));

        if (! $path || ! $disk->exists($path)) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $mime = $disk->mimeType($path) ?: 'application/octet-stream';
        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
            return $disk->download($path);
        }

        return response($disk->get($path), 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.basename($path).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function sendPoToVendor(Request $request, Requisition $requisition): JsonResponse
    {
        $this->authorize('sendPurchaseOrder', $requisition);

        if (! $requisition->vendor_email) {
            return response()->json(['message' => 'Vendor email is missing from this requisition.'], 422);
        }

        $purchaseOrder = PurchaseOrder::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
            ->orderBy('created_at', 'desc')
            ->first();

        if (! $purchaseOrder) {
            return response()->json(['message' => 'Generate a purchase order before emailing the vendor.'], 422);
        }

        try {
            $this->purchaseOrders->send($purchaseOrder, $request->user(), $request->ip());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        Notification::create([
            'user_id' => (string) $request->user()->getKey(),
            'title' => 'PO Sent to Vendor',
            'message' => 'Purchase Order emailed to '.$requisition->vendor_email,
            'type' => 'success',
            'link' => '/requisition/'.$requisition->getKey(),
            'is_read' => false,
        ]);

        return response()->json(['message' => 'PO sent successfully.']);
    }

    public function assignVendor(AssignVendorRequest $request, Requisition $requisition): JsonResponse
    {
        $validated = $request->validated();

        if (! empty($validated['vendor_id'])) {
            $vendor = Vendor::query()->findOrFail($validated['vendor_id']);
        } else {
            $vendor = Vendor::query()->firstOrCreate(
                ['email' => $validated['vendor_email']],
                [
                    'name' => $validated['vendor_account_name'],
                    'tax_id' => $validated['vendor_tax_id'] ?? 'N/A',
                    'payment_terms' => $validated['vendor_payment_terms'] ?? 'N/A',
                    'address' => $validated['vendor_address'] ?? 'N/A',
                    'is_active' => true,
                ]
            );
        }

        try {
            $purchaseOrder = $this->purchaseOrders->create($requisition, $vendor, $request->user());
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $this->logActivity($requisition, $request->user(), 'Assigned Vendor & Generated PO', $request->ip(), [
            'vendor' => ['old' => null, 'new' => $vendor->name],
        ]);

        return response()->json([
            'message' => 'Vendor assigned and purchase order generated.',
            'requisition' => new RequisitionResource($requisition->fresh()),
            'purchase_order' => new PurchaseOrderResource($purchaseOrder),
        ]);
    }

    public function uploadInvoice(UploadInvoiceRequest $request, Requisition $requisition): JsonResponse
    {
        if (! in_array($requisition->status, [
            Requisition::STATUS_APPROVED,
            Requisition::STATUS_PO_CREATED,
            Requisition::STATUS_RECEIVED,
            Requisition::STATUS_PARTIALLY_PAID,
            Requisition::STATUS_PAYMENT_FAILED,
        ], true)) {
            return response()->json(['message' => 'An invoice cannot be attached in the current status.'], 422);
        }

        $validated = $request->validated();

        if ($requisition->status === Requisition::STATUS_APPROVED) {
            if ($requisition->invoice_attachment) {
                Storage::disk(config('boxq.attachments.disk'))->delete($requisition->invoice_attachment);
            }
            $requisition->invoice_attachment = $request->file('invoice')->store('invoices', config('boxq.attachments.disk'));
            $requisition->invoice_amount = (float) $validated['invoice_amount'];
            $requisition->vendor_bank_code = $validated['vendor_bank_code'];
            $requisition->vendor_account_number = $validated['vendor_account_number'];
            $requisition->vendor_account_name = $validated['vendor_account_name'];
            $requisition->save();
        } else {
            try {
                app(\App\Services\InvoiceService::class)->createAndMatch(
                    $requisition,
                    $request->user(),
                    [
                        'invoice_number' => $request->input('invoice_number') ?: ('INV-'.strtoupper(substr((string) $requisition->getKey(), -6)).'-'.now()->format('ymdHis')),
                        'total_amount' => (float) $validated['invoice_amount'],
                        'vendor_bank_code' => $validated['vendor_bank_code'],
                        'vendor_account_number' => $validated['vendor_account_number'],
                        'vendor_account_name' => $validated['vendor_account_name'],
                    ],
                    $request->file('invoice')
                );
            } catch (DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        $this->notifier->invoiceUploaded($requisition->fresh(), (string) $request->user()->name);
        $this->logActivity($requisition, $request->user(), 'Uploaded Invoice', $request->ip());

        return response()->json(new RequisitionResource($requisition->fresh()));
    }

    public function recall(Request $request, Requisition $requisition): JsonResponse
    {
        $this->authorize('recall', $requisition);

        $requisition->status = Requisition::STATUS_DRAFT;
        $requisition->approval_stage = null;
        $this->workflow->clearToken($requisition);
        $requisition->save();
        $this->budgets->release($requisition);

        $this->logActivity($requisition, $request->user(), 'Recalled to Draft', $request->ip());

        return response()->json(new RequisitionResource($requisition->fresh()));
    }

    public function cancel(Request $request, Requisition $requisition): JsonResponse
    {
        $this->authorize('cancel', $requisition);

        $requisition->status = Requisition::STATUS_CANCELLED;
        $requisition->cancelled_by = $request->user()->name;
        $requisition->cancelled_at = now();
        $this->workflow->clearToken($requisition);
        $requisition->save();
        $this->budgets->release($requisition);

        Notification::create([
            'user_id' => (string) $requisition->user_id,
            'title' => 'Requisition Cancelled',
            'message' => 'This requisition was cancelled by '.$request->user()->name.'.',
            'type' => 'warning',
            'link' => '/requisition/'.$requisition->getKey(),
            'is_read' => false,
        ]);

        $this->logActivity($requisition, $request->user(), 'Cancelled Requisition', $request->ip());

        return response()->json(new RequisitionResource($requisition->fresh()));
    }

    private function validateApprovalToken(?Requisition $requisition, string $token, string $action): ?string
    {
        if (! $requisition) {
            return 'This requisition no longer exists.';
        }

        if ($token === '' || ! $requisition->approval_token || ! hash_equals((string) $requisition->approval_token, $token)) {
            return 'This approval link is invalid or has already been used.';
        }

        if ($requisition->approval_token_expires_at && $requisition->approval_token_expires_at->isPast()) {
            return 'This approval link has expired.';
        }

        if (! in_array($action, ['approve', 'reject'], true)) {
            return 'Unknown approval action.';
        }

        if (! $requisition->isPending()) {
            return 'This requisition is no longer awaiting approval.';
        }

        return null;
    }

    private function logActivity(Requisition $requisition, User $user, string $action, ?string $ip, ?array $changes = null): void
    {
        AuditLog::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => (string) $user->getKey(),
            'user_name' => $user->name,
            'ip_address' => $ip,
            'action' => $action,
            'changes' => $changes,
        ]);
    }
}
