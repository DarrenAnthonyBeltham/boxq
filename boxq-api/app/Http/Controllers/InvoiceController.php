<?php

namespace App\Http\Controllers;

use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Models\Requisition;
use App\Services\InvoiceService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function __construct(private readonly InvoiceService $invoices) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $user = $request->user();
        $query = Invoice::query()->orderBy('created_at', 'desc');

        if ($user->isManager() && ! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp() && ! $user->hasPermission('invoices.view')) {
            $allowedDepts = array_values(array_unique(array_filter(array_merge([$user->department], $user->delegatedDepartments()))));
            $allowedReqIds = Requisition::query()->whereIn('department', $allowedDepts)->pluck('_id')->map(fn ($id) => (string) $id)->all();
            $query->whereIn('requisition_id', $allowedReqIds);
        }

        if ($request->filled('match_status')) {
            $query->where('match_status', (string) $request->input('match_status'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('requisition_id')) {
            $query->where('requisition_id', (string) $request->input('requisition_id'));
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%");
            });
        }

        $perPage = min(
            max((int) ($request->input('per_page') ?: config('boxq.pagination.per_page')), 1),
            (int) config('boxq.pagination.max_per_page')
        );

        return InvoiceResource::collection($query->paginate($perPage));
    }

    public function show(Invoice $invoice): InvoiceResource
    {
        $this->authorize('view', $invoice);

        return new InvoiceResource($invoice);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Invoice::class);

        $validated = $request->validate([
            'requisition_id' => ['required', 'string', 'exists:requisitions,_id'],
            'invoice_number' => ['required', 'string', 'max:100'],
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'total_amount' => ['required', 'numeric', 'gt:0'],
            'vendor_bank_code' => ['nullable', 'string', 'max:50'],
            'vendor_account_number' => ['nullable', 'string', 'max:100'],
            'vendor_account_name' => ['nullable', 'string', 'max:255'],
            'items' => ['nullable', 'array'],
            'items.*.po_line_id' => ['nullable', 'string', 'max:100'],
            'items.*.name' => ['required_with:items', 'string', 'max:255'],
            'items.*.qty' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0'],
            'invoice' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) config('boxq.attachments.max_kb')],
        ]);

        $requisition = Requisition::query()->findOrFail($validated['requisition_id']);
        $this->authorize('view', $requisition);

        try {
            $invoice = $this->invoices->createAndMatch(
                $requisition,
                $request->user(),
                $validated,
                $request->file('invoice')
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new InvoiceResource($invoice), 201);
    }

    public function rematch(Invoice $invoice): JsonResponse
    {
        $this->authorize('create', Invoice::class);

        try {
            $updated = $this->invoices->rematch($invoice);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new InvoiceResource($updated));
    }

    public function override(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('override', $invoice);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        try {
            $updated = $this->invoices->overrideMatch($invoice, $request->user(), (string) $validated['reason'], $request->ip());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new InvoiceResource($updated));
    }
}
