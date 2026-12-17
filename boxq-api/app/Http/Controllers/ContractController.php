<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ContractPricingService;
use App\Services\DocumentNumberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContractController extends Controller
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly ContractPricingService $pricing
    ) {}

    private function canViewContracts(User $user): bool
    {
        return $user->hasRole(
            User::ROLE_MANAGER,
            User::ROLE_VP,
            User::ROLE_FINANCE,
            User::ROLE_ADMIN
        );
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canViewContracts($request->user())) {
            return response()->json(['message' => 'You do not have permission to view contracts.'], 403);
        }

        $query = Contract::query()->orderBy('created_at', 'desc');

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (string) $request->input('vendor_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('contract_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%");
            });
        }

        return response()->json($query->paginate((int) config('boxq.pagination.per_page')));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance()) {
            return response()->json(['message' => 'Only Finance or Admin can manage contracts.'], 403);
        }

        $validated = $request->validate([
            'vendor_id' => ['required', 'string', 'exists:vendors,_id'],
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'in:'.implode(',', Contract::TYPES)],
            'status' => ['nullable', 'string', 'in:draft,active,expiring,expired,terminated'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'auto_renew' => ['nullable', 'boolean'],
            'currency' => ['required', 'string', 'in:USD,IDR'],
            'committed_spend_cap' => ['nullable', 'numeric', 'min:0'],
            'enforce_prices' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'agreed_prices' => ['nullable', 'array'],
            'agreed_prices.*.sku' => ['nullable', 'string', 'max:100'],
            'agreed_prices.*.product_name' => ['required_with:agreed_prices', 'string', 'max:255'],
            'agreed_prices.*.agreed_unit_price' => ['required_with:agreed_prices', 'numeric', 'min:0'],
            'agreed_prices.*.baseline_unit_price' => ['nullable', 'numeric', 'min:0'],
            'agreed_prices.*.min_qty' => ['nullable', 'numeric', 'min:0'],
            'agreed_prices.*.max_qty' => ['nullable', 'numeric', 'min:0'],
        ]);

        $vendor = Vendor::query()->findOrFail($validated['vendor_id']);

        $contract = Contract::create([
            'contract_number' => $this->numbers->next('contract', 'CTR'),
            'vendor_id' => (string) $vendor->getKey(),
            'vendor_name' => $vendor->name,
            'title' => strip_tags((string) $validated['title']),
            'type' => $validated['type'],
            'status' => $validated['status'] ?? Contract::STATUS_ACTIVE,
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
            'auto_renew' => (bool) ($validated['auto_renew'] ?? false),
            'currency' => $validated['currency'],
            'committed_spend_cap' => (float) ($validated['committed_spend_cap'] ?? 0),
            'utilized_spend' => 0.0,
            'enforce_prices' => (bool) ($validated['enforce_prices'] ?? true),
            'notes' => isset($validated['notes']) ? strip_tags((string) $validated['notes']) : null,
            'agreed_prices' => $validated['agreed_prices'] ?? [],
            'created_by' => (string) $user->getKey(),
        ]);

        return response()->json($contract, 201);
    }

    public function update(Request $request, Contract $contract): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance()) {
            return response()->json(['message' => 'Only Finance or Admin can manage contracts.'], 403);
        }

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'string', 'in:draft,active,expiring,expired,terminated'],
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['sometimes', 'date', 'after_or_equal:starts_at'],
            'auto_renew' => ['sometimes', 'boolean'],
            'committed_spend_cap' => ['sometimes', 'numeric', 'min:0'],
            'enforce_prices' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'agreed_prices' => ['sometimes', 'array'],
            'agreed_prices.*.sku' => ['nullable', 'string', 'max:100'],
            'agreed_prices.*.product_name' => ['required_with:agreed_prices', 'string', 'max:255'],
            'agreed_prices.*.agreed_unit_price' => ['required_with:agreed_prices', 'numeric', 'min:0'],
            'agreed_prices.*.baseline_unit_price' => ['nullable', 'numeric', 'min:0'],
            'agreed_prices.*.min_qty' => ['nullable', 'numeric', 'min:0'],
            'agreed_prices.*.max_qty' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (isset($validated['title'])) {
            $validated['title'] = strip_tags((string) $validated['title']);
        }
        if (array_key_exists('notes', $validated) && $validated['notes'] !== null) {
            $validated['notes'] = strip_tags((string) $validated['notes']);
        }

        $contract->fill($validated);
        $contract->save();

        return response()->json($contract);
    }

    public function destroy(Request $request, Contract $contract): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Only Admin can terminate contracts.'], 403);
        }

        $contract->status = Contract::STATUS_TERMINATED;
        $contract->save();

        return response()->json(null, 204);
    }

    public function checkPrices(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Vendors cannot query internal contract rate cards.'], 403);
        }

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string'],
            'items.*.sku' => ['nullable', 'string'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
        ]);

        return response()->json(
            $this->pricing->evaluateItems($validated['items'], $validated['vendor_id'] ?? null)
        );
    }

    public function savings(Request $request): JsonResponse
    {
        if (! $this->canViewContracts($request->user())) {
            return response()->json(['message' => 'You do not have permission to view savings reports.'], 403);
        }

        return response()->json(
            $this->pricing->savingsSummary($request->filled('department') ? (string) $request->input('department') : null)
        );
    }
}
