<?php

namespace App\Http\Controllers;

use App\Http\Requests\PurchaseOrder\StorePurchaseOrderRequest;
use App\Http\Resources\GoodsReceiptResource;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\GoodsReceipt;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\Vendor;
use App\Services\PurchaseOrderService;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PurchaseOrderController extends Controller
{
    public function __construct(private readonly PurchaseOrderService $purchaseOrders) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', PurchaseOrder::class);

        $user = $request->user();
        $query = PurchaseOrder::query()->orderBy('created_at', 'desc');

        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp()) {
            if ($user->isManager()) {
                $departments = array_values(array_unique(array_merge(
                    [$user->department],
                    $user->delegatedDepartments()
                )));
                $query->whereIn('department', $departments);
            } else {
                return PurchaseOrderResource::collection(collect());
            }
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('fulfillment_status')) {
            $query->where('fulfillment_status', (string) $request->input('fulfillment_status'));
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('po_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhere('tracking_number', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('all')) {
            return PurchaseOrderResource::collection($query->get())->resolve();
        }

        $perPage = min(
            max((int) ($request->input('per_page') ?: config('boxq.pagination.per_page')), 1),
            (int) config('boxq.pagination.max_per_page')
        );

        return PurchaseOrderResource::collection($query->paginate($perPage));
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('view', $purchaseOrder);

        $receipts = GoodsReceipt::query()
            ->where('requisition_id', (string) $purchaseOrder->requisition_id)
            ->orderBy('created_at', 'desc')
            ->get();

        $invoices = Invoice::query()
            ->where('requisition_id', (string) $purchaseOrder->requisition_id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            ...(new PurchaseOrderResource($purchaseOrder))->resolve(),
            'goods_receipts' => GoodsReceiptResource::collection($receipts)->resolve(),
            'invoices' => InvoiceResource::collection($invoices)->resolve(),
        ]);
    }

    public function store(StorePurchaseOrderRequest $request)
    {
        $requisition = Requisition::query()->findOrFail($request->validated('requisition_id'));
        $vendor = Vendor::query()->findOrFail($request->validated('vendor_id'));

        $this->authorize('assignVendor', $requisition);

        if ($requisition->status !== Requisition::STATUS_APPROVED) {
            return response()->json(['message' => 'The requisition must be approved before generating a purchase order.'], 422);
        }

        try {
            $purchaseOrder = $this->purchaseOrders->create($requisition, $vendor, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($purchaseOrder), 201);
    }

    public function send(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('create', PurchaseOrder::class);

        try {
            $updated = $this->purchaseOrders->send($purchaseOrder, $request->user(), $request->ip());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($updated));
    }

    public function amend(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('create', PurchaseOrder::class);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'delivery_date' => ['nullable', 'date'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'shipping_address' => ['nullable', 'string', 'max:500'],
            'terms_and_conditions' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.line_id' => ['nullable', 'string', 'max:100'],
            'items.*.name' => ['required_with:items', 'string', 'max:255'],
            'items.*.qty' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0'],
        ]);

        try {
            $updated = $this->purchaseOrders->amend(
                $purchaseOrder,
                $validated,
                $request->user(),
                (string) $validated['reason'],
                $request->ip()
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($updated));
    }

    public function updateFulfillment(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('create', PurchaseOrder::class);

        $validated = $request->validate([
            'fulfillment_status' => ['required', 'string', 'in:Pending,Acknowledged,Preparing,Shipped,Partially Delivered,Delivered'],
            'shipping_carrier' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'expected_delivery_date' => ['nullable', 'date'],
            'fulfillment_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->purchaseOrders->updateFulfillment(
                $purchaseOrder,
                $request->user(),
                $validated,
                $request->ip()
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($updated));
    }

    public function close(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('create', PurchaseOrder::class);

        try {
            $updated = $this->purchaseOrders->close($purchaseOrder, $request->user(), $request->ip());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($updated));
    }

    public function cancel(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('create', PurchaseOrder::class);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $updated = $this->purchaseOrders->cancel(
                $purchaseOrder,
                $request->user(),
                (string) $validated['reason'],
                $request->ip()
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($updated));
    }

    public function downloadPdf(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('view', $purchaseOrder);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('boxq.attachments.disk'));

        if ($purchaseOrder->pdf_path && $disk->exists($purchaseOrder->pdf_path)) {
            return $disk->download(
                $purchaseOrder->pdf_path,
                $purchaseOrder->po_number.'.pdf'
            );
        }

        $requisition = Requisition::query()->findOrFail($purchaseOrder->requisition_id);
        $vendor = Vendor::query()->find($purchaseOrder->vendor_id);

        $pdf = Pdf::loadView('pdf.po', [
            'requisition' => $requisition,
            'po' => $purchaseOrder,
            'vendor' => (object) [
                'name' => $vendor?->name ?? $purchaseOrder->vendor_name,
                'address' => $vendor?->address ?? 'N/A',
                'email' => $vendor?->email ?? 'N/A',
                'tax_id' => $vendor?->tax_id ?? 'N/A',
                'payment_terms' => $purchaseOrder->payment_terms ?? $vendor?->payment_terms ?? 'N/A',
            ],
        ]);

        return response()->streamDownload(
            function () use ($pdf) {
                echo $pdf->output();
            },
            $purchaseOrder->po_number.'.pdf',
            ['Content-Type' => 'application/pdf']
        );
    }
}
