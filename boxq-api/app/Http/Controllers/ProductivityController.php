<?php

namespace App\Http\Controllers;

use App\Http\Resources\RequisitionResource;
use App\Models\ApprovalRule;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\Product;
use App\Models\RecurringRequisition;
use App\Models\Requisition;
use App\Models\RequisitionTemplate;
use App\Models\SavedFilter;
use App\Models\Vendor;
use App\Services\CsvImportParser;
use App\Services\PurchaseOrderService;
use App\Services\RequisitionWorkflowService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductivityController extends Controller
{
    public function __construct(
        private readonly RequisitionWorkflowService $workflow,
        private readonly PurchaseOrderService $purchaseOrders,
        private readonly CsvImportParser $csvParser
    ) {}

    public function bulkApprove(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'string'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = $request->user();
        $succeeded = [];
        $failed = [];

        foreach ($validated['ids'] as $id) {
            $req = Requisition::query()->find($id);
            if (! $req) {
                $failed[] = ['id' => $id, 'reason' => 'Not found'];

                continue;
            }
            if (! $actor->can('approve', $req)) {
                $failed[] = ['id' => $id, 'reason' => 'Not authorized for current approval stage'];

                continue;
            }

            try {
                $this->workflow->approve($req, $actor, $validated['reason'] ?? 'Bulk approved');
                AuditLog::create([
                    'requisition_id' => (string) $req->getKey(),
                    'user_id' => (string) $actor->getKey(),
                    'user_name' => $actor->name,
                    'ip_address' => $request->ip(),
                    'action' => 'Bulk Approved Request',
                ]);
                $succeeded[] = (string) $req->getKey();
            } catch (DomainException $e) {
                $failed[] = ['id' => $id, 'reason' => $e->getMessage()];
            }
        }

        return response()->json([
            'succeeded' => $succeeded,
            'failed' => $failed,
        ]);
    }

    public function bulkAssignVendor(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'string'],
            'vendor_id' => ['required', 'string', 'exists:vendors,_id'],
        ]);

        $actor = $request->user();
        $vendor = Vendor::query()->findOrFail($validated['vendor_id']);
        $succeeded = [];
        $failed = [];

        foreach ($validated['ids'] as $id) {
            $req = Requisition::query()->find($id);
            if (! $req) {
                $failed[] = ['id' => $id, 'reason' => 'Not found'];

                continue;
            }
            if (! $actor->can('assignVendor', $req)) {
                $failed[] = ['id' => $id, 'reason' => 'Forbidden'];

                continue;
            }

            try {
                $po = $this->purchaseOrders->create($req, $vendor, $actor);
                $succeeded[] = ['requisition_id' => (string) $req->getKey(), 'po_number' => $po->po_number];
            } catch (DomainException $e) {
                $failed[] = ['id' => $id, 'reason' => $e->getMessage()];
            }
        }

        return response()->json(['succeeded' => $succeeded, 'failed' => $failed]);
    }

    public function duplicateRequisition(Request $request, Requisition $requisition): JsonResponse
    {
        $this->authorize('create', Requisition::class);
        $this->authorize('view', $requisition);
        $user = $request->user();

        $copy = Requisition::create([
            'user_id' => (string) $user->getKey(),
            'requester' => $user->name,
            'department' => $user->department,
            'category' => $requisition->category,
            'justification' => $requisition->justification,
            'items' => $requisition->items ?? [],
            'subtotal' => (float) ($requisition->subtotal ?? 0),
            'has_tax' => (bool) $requisition->has_tax,
            'tax_amount' => (float) ($requisition->tax_amount ?? 0),
            'total_price' => (float) ($requisition->total_price ?? 0),
            'total_price_usd' => (float) ($requisition->total_price_usd ?? 0),
            'currency' => $requisition->currency ?: 'USD',
            'exchange_rate' => (float) ($requisition->exchange_rate ?? 1),
            'cost_centers' => $requisition->cost_centers ?? [['department' => $user->department, 'percentage' => 100]],
            'status' => Requisition::STATUS_DRAFT,
            'approval_stage' => null,
            'is_over_budget' => false,
            'amount_paid' => 0,
        ]);

        return response()->json(new RequisitionResource($copy), 201);
    }

    // Templates
    public function listTemplates(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $templates = RequisitionTemplate::query()
            ->where(function ($q) use ($user) {
                $q->where('owner_id', (string) $user->getKey())
                    ->orWhere('scope', 'global')
                    ->orWhere(function ($dept) use ($user) {
                        $dept->where('scope', 'department')->where('department', $user->department);
                    });
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($templates);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'scope' => ['nullable', 'string', 'in:personal,department,global'],
            'category' => ['nullable', 'string', 'max:100'],
            'currency' => ['required', 'string', 'in:USD,IDR'],
            'has_tax' => ['nullable', 'boolean'],
            'justification' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'cost_centers' => ['nullable', 'array'],
        ]);

        $user = $request->user();
        $scope = $validated['scope'] ?? 'personal';
        if ($scope === 'global' && ! $user->isAdmin() && ! $user->isFinance()) {
            $scope = 'department';
        }
        $template = RequisitionTemplate::create([
            'name' => strip_tags((string) $validated['name']),
            'description' => isset($validated['description']) ? strip_tags((string) $validated['description']) : null,
            'scope' => $scope,
            'department' => $user->department,
            'category' => $validated['category'] ?? 'General',
            'owner_id' => (string) $user->getKey(),
            'owner_name' => $user->name,
            'currency' => $validated['currency'],
            'has_tax' => (bool) ($validated['has_tax'] ?? true),
            'justification' => isset($validated['justification']) ? strip_tags((string) $validated['justification']) : '',
            'items' => $validated['items'],
            'cost_centers' => $validated['cost_centers'] ?? [['department' => $user->department, 'percentage' => 100]],
        ]);

        return response()->json($template, 201);
    }

    public function deleteTemplate(Request $request, RequisitionTemplate $template): JsonResponse
    {
        if ((string) $template->owner_id !== (string) $request->user()->getKey() && ! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $template->delete();

        return response()->json(null, 204);
    }

    // Recurring Requisitions
    public function listRecurring(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $q = RecurringRequisition::query()->orderBy('next_run_at');
        if (! $user->isAdmin()) {
            $q->where('user_id', (string) $user->getKey());
        }

        return response()->json($q->get());
    }

    public function storeRecurring(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'frequency' => ['required', 'string', 'in:weekly,monthly,quarterly'],
            'auto_submit' => ['nullable', 'boolean'],
            'next_run_at' => ['required', 'date'],
            'category' => ['nullable', 'string', 'max:100'],
            'payload' => ['required', 'array'],
        ]);

        $user = $request->user();
        $rec = RecurringRequisition::create([
            'name' => strip_tags((string) $validated['name']),
            'user_id' => (string) $user->getKey(),
            'user_name' => $user->name,
            'department' => $user->department,
            'category' => $validated['category'] ?? 'General',
            'frequency' => $validated['frequency'],
            'auto_submit' => (bool) ($validated['auto_submit'] ?? false),
            'is_active' => true,
            'next_run_at' => $validated['next_run_at'],
            'payload' => $validated['payload'],
        ]);

        return response()->json($rec, 201);
    }

    public function deleteRecurring(Request $request, RecurringRequisition $recurring): JsonResponse
    {
        if ((string) $recurring->user_id !== (string) $request->user()->getKey() && ! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $recurring->delete();

        return response()->json(null, 204);
    }

    // Saved Filters
    public function listSavedFilters(Request $request): JsonResponse
    {
        $q = SavedFilter::query()->where('user_id', (string) $request->user()->getKey());
        if ($request->filled('resource')) {
            $q->where('resource', (string) $request->input('resource'));
        }

        return response()->json($q->orderBy('created_at', 'desc')->get());
    }

    public function storeSavedFilter(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'resource' => ['required', 'string', 'in:requisitions,purchase_orders,vendors'],
            'name' => ['required', 'string', 'max:100'],
            'filters' => ['required', 'array'],
        ]);

        $filter = SavedFilter::create([
            'user_id' => (string) $request->user()->getKey(),
            'resource' => $validated['resource'],
            'name' => strip_tags((string) $validated['name']),
            'filters' => $validated['filters'],
            'is_default' => false,
        ]);

        return response()->json($filter, 201);
    }

    public function deleteSavedFilter(Request $request, SavedFilter $savedFilter): JsonResponse
    {
        if ((string) $savedFilter->user_id !== (string) $request->user()->getKey()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $savedFilter->delete();

        return response()->json(null, 204);
    }

    // CSV Imports (Vendors & Products)
    public function importVendorsCsv(Request $request): JsonResponse
    {
        $this->authorize('create', Vendor::class);
        $request->validate([
            'csv' => ['required_without:file', 'nullable', 'string'],
            'file' => ['required_without:csv', 'nullable', 'file', 'mimes:csv,txt', 'max:2048'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $content = $request->hasFile('file')
            ? (string) file_get_contents($request->file('file')->getRealPath())
            : (string) $request->input('csv', '');

        $parsed = $this->csvParser->parseVendors($content);
        if ($request->boolean('dry_run')) {
            return response()->json([
                'dry_run' => true,
                'valid_count' => count($parsed['valid']),
                'error_count' => count($parsed['errors']),
                'preview' => array_slice($parsed['valid'], 0, 20),
                'errors' => $parsed['errors'],
            ]);
        }

        $imported = 0;
        $skipped = [];
        foreach ($parsed['valid'] as $row) {
            $normTax = Vendor::normalizeTaxId($row['tax_id']);
            $dup = Vendor::query()
                ->where('email', $row['email'])
                ->orWhere(fn ($q) => $normTax ? $q->where('tax_id_normalized', $normTax) : $q->where('_id', '__none__'))
                ->exists();
            if ($dup) {
                $skipped[] = ['email' => $row['email'], 'reason' => 'Duplicate email or tax ID'];

                continue;
            }
            Vendor::create($row);
            $imported++;
        }

        return response()->json([
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $parsed['errors'],
        ], 201);
    }

    public function importProductsCsv(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);
        $request->validate([
            'csv' => ['required_without:file', 'nullable', 'string'],
            'file' => ['required_without:csv', 'nullable', 'file', 'mimes:csv,txt', 'max:2048'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $content = $request->hasFile('file')
            ? (string) file_get_contents($request->file('file')->getRealPath())
            : (string) $request->input('csv', '');

        $parsed = $this->csvParser->parseProducts($content);
        if ($request->boolean('dry_run')) {
            return response()->json([
                'dry_run' => true,
                'valid_count' => count($parsed['valid']),
                'error_count' => count($parsed['errors']),
                'preview' => array_slice($parsed['valid'], 0, 20),
                'errors' => $parsed['errors'],
            ]);
        }

        $imported = 0;
        foreach ($parsed['valid'] as $row) {
            Product::updateOrCreate(['sku' => $row['sku']], $row);
            $imported++;
        }

        return response()->json([
            'imported' => $imported,
            'errors' => $parsed['errors'],
        ], 201);
    }

    // Role-Aware Onboarding Checklist
    public function onboarding(Request $request): JsonResponse
    {
        $user = $request->user();
        $prefs = is_array($user->preferences) ? $user->preferences : [];

        if (! empty($prefs['onboarding_dismissed'])) {
            return response()->json(['dismissed' => true, 'steps' => []]);
        }

        if ($user->isAdmin()) {
            $steps = [
                ['key' => 'approval_rules', 'title' => 'Configure Approval Matrix rules', 'route' => '/admin/approval-rules', 'done' => ApprovalRule::query()->exists()],
                ['key' => 'budgets', 'title' => 'Set department budgets & thresholds', 'route' => '/admin/budgets', 'done' => Budget::query()->exists()],
                ['key' => 'vendors', 'title' => 'Register approved vendors', 'route' => '/vendors', 'done' => Vendor::query()->exists()],
                ['key' => 'catalog', 'title' => 'Add catalog products', 'route' => '/admin/products', 'done' => Product::query()->exists()],
            ];
        } else {
            $hasReq = Requisition::query()->where('user_id', (string) $user->getKey())->exists();
            $hasTpl = RequisitionTemplate::query()->where('owner_id', (string) $user->getKey())->exists();
            $steps = [
                ['key' => 'catalog', 'title' => 'Browse the purchasing catalog', 'route' => '/catalog', 'done' => Product::query()->exists()],
                ['key' => 'first_req', 'title' => 'Submit your first purchase requisition', 'route' => '/create', 'done' => $hasReq],
                ['key' => 'template', 'title' => 'Save a reusable purchase template', 'route' => '/create', 'done' => $hasTpl],
            ];
        }

        $completedCount = count(array_filter($steps, fn ($s) => $s['done']));

        return response()->json([
            'dismissed' => false,
            'completed' => $completedCount,
            'total' => count($steps),
            'steps' => $steps,
        ]);
    }

    public function dismissOnboarding(Request $request): JsonResponse
    {
        $user = $request->user();
        $prefs = is_array($user->preferences) ? $user->preferences : [];
        $prefs['onboarding_dismissed'] = true;
        $user->preferences = $prefs;
        $user->save();

        return response()->json(['dismissed' => true]);
    }
}
