<?php

namespace App\Http\Controllers;

use App\Http\Resources\PurchaseOrderResource;
use App\Http\Resources\RequisitionResource;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\User;
use App\Models\Vendor;
use App\Services\RfqService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RfqController extends Controller
{
    public function __construct(private readonly RfqService $rfqs) {}

    private function canManageSourcing(User $user): bool
    {
        return $user->hasRole(
            User::ROLE_MANAGER,
            User::ROLE_VP,
            User::ROLE_FINANCE,
            User::ROLE_ADMIN
        );
    }

    private function canAwardSourcing(User $user): bool
    {
        return $user->hasRole(
            User::ROLE_VP,
            User::ROLE_FINANCE,
            User::ROLE_ADMIN
        );
    }

    public function index(Request $request)
    {
        $user = $request->user();
        if ($user->isVendor()) {
            return response()->json(['message' => 'Use vendor portal endpoints.'], 403);
        }
        if (! $this->canManageSourcing($user)) {
            return response()->json(['message' => 'You do not have permission to access RFQs.'], 403);
        }

        $query = Rfq::query()->orderBy('created_at', 'desc');
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('rfq_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%");
            });
        }

        return response()->json($query->paginate((int) config('boxq.pagination.per_page')));
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageSourcing($request->user())) {
            return response()->json(['message' => 'Only Managers, VPs, Finance, or Admins can create RFQs.'], 403);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'department' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'currency' => ['required', 'string', 'in:USD,IDR'],
            'submission_deadline' => ['nullable', 'date'],
            'invited_vendor_ids' => ['nullable', 'array'],
            'invited_vendor_ids.*' => ['string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.specs' => ['nullable', 'string', 'max:500'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.unit' => ['nullable', 'string', 'max:50'],
            'items.*.baseline_unit_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $rfq = $this->rfqs->create($request->user(), $validated);

        return response()->json($rfq, 201);
    }

    public function show(Request $request, Rfq $rfq): JsonResponse
    {
        if (! $this->canManageSourcing($request->user())) {
            return response()->json(['message' => 'You do not have permission to view this RFQ.'], 403);
        }

        $quotes = RfqQuote::query()
            ->where('rfq_id', (string) $rfq->getKey())
            ->orderBy('total_amount')
            ->get();

        return response()->json([
            'rfq' => $rfq,
            'quotes' => $quotes,
            'comparison' => $this->rfqs->compare($rfq),
        ]);
    }

    public function publish(Request $request, Rfq $rfq): JsonResponse
    {
        if (! $this->canManageSourcing($request->user())) {
            return response()->json(['message' => 'You do not have permission to publish RFQs.'], 403);
        }

        try {
            $updated = $this->rfqs->publish($rfq, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($updated);
    }

    public function submitQuote(Request $request, Rfq $rfq): JsonResponse
    {
        if (! $this->canManageSourcing($request->user())) {
            return response()->json(['message' => 'You do not have permission to submit quotes on behalf of vendors.'], 403);
        }

        $validated = $request->validate([
            'vendor_id' => ['required', 'string', 'exists:vendors,_id'],
            'lead_time_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'valid_until' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.rfq_line_id' => ['nullable', 'string', 'max:100'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'gt:0'],
        ]);

        $vendor = Vendor::query()->findOrFail($validated['vendor_id']);

        try {
            $quote = $this->rfqs->submitQuote($rfq, $vendor, $validated);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($quote, 201);
    }

    public function award(Request $request, Rfq $rfq, RfqQuote $quote): JsonResponse
    {
        if (! $this->canAwardSourcing($request->user())) {
            return response()->json(['message' => 'Only VP, Finance, or Admin can award an RFQ.'], 403);
        }

        $createPo = $request->boolean('create_po');

        try {
            $result = $this->rfqs->award($rfq, $quote, $request->user(), $createPo);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'rfq' => $result['rfq'],
            'quote' => $result['quote'],
            'requisition' => (new RequisitionResource($result['requisition']))->resolve(),
            'purchase_order' => $result['purchase_order'] ? (new PurchaseOrderResource($result['purchase_order']))->resolve() : null,
            'savings' => $result['savings'],
        ]);
    }
}
