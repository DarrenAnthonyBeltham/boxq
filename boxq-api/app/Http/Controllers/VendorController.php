<?php

namespace App\Http\Controllers;

use App\Http\Requests\Vendor\StoreVendorRequest;
use App\Http\Requests\Vendor\UpdateVendorRequest;
use App\Http\Resources\VendorResource;
use App\Models\Vendor;
use App\Models\VendorDispute;
use App\Services\VendorComplianceEvaluator;
use App\Services\VendorComplianceService;
use App\Services\VendorScorecardService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VendorController extends Controller
{
    public function __construct(
        private readonly VendorComplianceService $compliance,
        private readonly VendorComplianceEvaluator $complianceEvaluator,
        private readonly VendorScorecardService $scorecards
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Vendor::class);

        $query = Vendor::query()->orderBy('name');

        if (! $request->boolean('include_inactive')) {
            $query->where('is_active', '!=', false);
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('compliance_status')) {
            $query->where('compliance_status', (string) $request->input('compliance_status'));
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('tax_id', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('all')) {
            return VendorResource::collection($query->get())->resolve();
        }

        $perPage = min(
            max((int) ($request->input('per_page') ?: config('boxq.pagination.per_page')), 1),
            (int) config('boxq.pagination.max_per_page')
        );

        return VendorResource::collection($query->paginate($perPage));
    }

    public function store(StoreVendorRequest $request): JsonResponse
    {
        $extra = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Vendor::STATUSES)],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'max:100'],
            'bank_accounts' => ['nullable', 'array'],
            'bank_accounts.*.bank_code' => ['required_with:bank_accounts', 'string', 'max:50'],
            'bank_accounts.*.account_number' => ['required_with:bank_accounts', 'string', 'max:100'],
            'bank_accounts.*.account_name' => ['required_with:bank_accounts', 'string', 'max:255'],
        ]);

        $vendor = Vendor::create([
            ...$request->validated(),
            'is_active' => $request->validated('is_active') ?? true,
            'status' => $extra['status'] ?? Vendor::STATUS_APPROVED,
            'compliance_status' => Vendor::COMPLIANCE_INCOMPLETE,
            'categories' => array_map('strip_tags', $extra['categories'] ?? []),
            'bank_accounts' => $extra['bank_accounts'] ?? [],
            'kyc_documents' => [],
        ]);

        return response()->json(new VendorResource($vendor), 201);
    }

    public function show(Vendor $vendor): JsonResponse
    {
        $this->authorize('view', $vendor);

        $complianceReport = $this->complianceEvaluator->evaluate((array) ($vendor->kyc_documents ?? []));
        $disputes = VendorDispute::query()
            ->where('vendor_id', (string) $vendor->getKey())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            ...(new VendorResource($vendor))->resolve(),
            'compliance_report' => $complianceReport,
            'disputes' => $disputes,
        ]);
    }

    public function update(UpdateVendorRequest $request, Vendor $vendor): VendorResource
    {
        $extra = $request->validate([
            'categories' => ['sometimes', 'array'],
            'categories.*' => ['string', 'max:100'],
            'bank_accounts' => ['sometimes', 'array'],
            'bank_accounts.*.bank_code' => ['required_with:bank_accounts', 'string', 'max:50'],
            'bank_accounts.*.account_number' => ['required_with:bank_accounts', 'string', 'max:100'],
            'bank_accounts.*.account_name' => ['required_with:bank_accounts', 'string', 'max:255'],
        ]);

        $vendor->fill($request->validated());
        if (array_key_exists('categories', $extra)) {
            $vendor->categories = array_map('strip_tags', $extra['categories']);
        }
        if (array_key_exists('bank_accounts', $extra)) {
            $vendor->bank_accounts = $extra['bank_accounts'];
        }
        $vendor->save();

        return new VendorResource($vendor);
    }

    public function destroy(Vendor $vendor)
    {
        $this->authorize('delete', $vendor);

        $vendor->is_active = false;
        $vendor->status = Vendor::STATUS_SUSPENDED;
        $vendor->save();

        return response()->json(null, 204);
    }

    public function uploadKyc(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorize('update', $vendor);

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:npwp,siup,nib,bank_letter,tax_clearance,other'],
            'document_number' => ['nullable', 'string', 'max:120'],
            'issued_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) config('boxq.attachments.max_kb')],
        ]);

        $updated = $this->compliance->uploadKycDocument($vendor, $validated, $request->file('file'), $request->user());

        return response()->json(new VendorResource($updated), 201);
    }

    public function reviewKyc(Request $request, Vendor $vendor, string $docId): JsonResponse
    {
        $this->authorize('update', $vendor);

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:verified,rejected'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->compliance->reviewKycDocument($vendor, $docId, (string) $validated['decision'], $request->user(), $validated['notes'] ?? null);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new VendorResource($updated));
    }

    public function updateStatus(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorize('update', $vendor);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', Vendor::STATUSES)],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->compliance->setStatus($vendor, (string) $validated['status'], $request->user(), $validated['reason'] ?? null);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new VendorResource($updated));
    }

    public function scorecard(Vendor $vendor): JsonResponse
    {
        $this->authorize('view', $vendor);

        return response()->json($this->scorecards->recompute($vendor));
    }

    public function storeDispute(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorize('update', $vendor);

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', VendorDispute::TYPES)],
            'severity' => ['nullable', 'string', 'in:low,medium,high'],
            'purchase_order_id' => ['nullable', 'string'],
            'invoice_id' => ['nullable', 'string'],
            'description' => ['required', 'string', 'min:10', 'max:1500'],
        ]);

        $dispute = VendorDispute::create([
            'vendor_id' => (string) $vendor->getKey(),
            'purchase_order_id' => $validated['purchase_order_id'] ?? null,
            'invoice_id' => $validated['invoice_id'] ?? null,
            'type' => $validated['type'],
            'severity' => $validated['severity'] ?? 'medium',
            'status' => VendorDispute::STATUS_OPEN,
            'description' => strip_tags((string) $validated['description']),
            'opened_by' => (string) $request->user()->getKey(),
            'opened_by_name' => $request->user()->name,
            'opened_at' => now(),
        ]);

        $this->scorecards->recompute($vendor);

        return response()->json($dispute, 201);
    }

    public function resolveDispute(Request $request, Vendor $vendor, VendorDispute $dispute): JsonResponse
    {
        $this->authorize('update', $vendor);

        if ((string) $dispute->vendor_id !== (string) $vendor->getKey()) {
            return response()->json(['message' => 'Dispute does not belong to this vendor.'], 404);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:investigating,resolved'],
            'resolution' => ['nullable', 'string', 'max:1500'],
        ]);

        $dispute->status = $validated['status'];
        if (isset($validated['resolution'])) {
            $dispute->resolution = strip_tags((string) $validated['resolution']);
        }
        if ($validated['status'] === VendorDispute::STATUS_RESOLVED) {
            $dispute->resolved_by = $request->user()->name;
            $dispute->resolved_at = now();
        }
        $dispute->save();

        $this->scorecards->recompute($vendor);

        return response()->json($dispute);
    }

    public function checkDuplicates(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Vendor::class);

        $flags = $this->compliance->detectDuplicates(
            $request->only(['email', 'tax_id', 'account_number']),
            $request->input('exclude_vendor_id')
        );

        return response()->json(['duplicates' => $flags]);
    }

    public function checkKycExpiry(): JsonResponse
    {
        $this->authorize('create', Vendor::class);

        $alerts = $this->compliance->processExpiryReminders(30);

        return response()->json([
            'alerts_count' => count($alerts),
            'alerts' => $alerts,
        ]);
    }
}
