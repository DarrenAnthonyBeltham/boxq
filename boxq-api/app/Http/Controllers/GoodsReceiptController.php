<?php

namespace App\Http\Controllers;

use App\Http\Requests\GoodsReceipt\StoreGoodsReceiptRequest;
use App\Http\Resources\GoodsReceiptResource;
use App\Http\Resources\RequisitionResource;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Services\GoodsReceiptService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoodsReceiptController extends Controller
{
    public function __construct(private readonly GoodsReceiptService $grnService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', GoodsReceipt::class);

        $user = $request->user();

        $query = Requisition::query()->whereIn('status', [
            Requisition::STATUS_PO_CREATED,
            Requisition::STATUS_RECEIVED,
        ]);

        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp()) {
            if ($user->isManager()) {
                $departments = array_unique(array_merge([$user->department], $user->delegatedDepartments()));
                $query->whereIn('department', $departments);
            } else {
                $query->where('user_id', (string) $user->getKey());
            }
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('requester', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhere('vendor_account_name', 'like', "%{$search}%");
            });
        }

        return RequisitionResource::collection(
            $query->orderBy('updated_at', 'desc')->paginate((int) config('boxq.pagination.per_page'))
        );
    }

    public function forRequisition(Requisition $requisition): JsonResponse
    {
        $this->authorize('viewAny', GoodsReceipt::class);
        $this->authorize('view', $requisition);

        $po = PurchaseOrder::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
            ->orderBy('created_at', 'desc')
            ->first();
        $receiptsQuery = GoodsReceipt::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->orderBy('created_at', 'desc');
        if ($po) {
            $receiptsQuery->where(function ($q) use ($po) {
                $q->where('purchase_order_id', (string) $po->getKey())
                    ->orWhereNull('purchase_order_id');
            });
        }
        $receipts = $receiptsQuery->get();

        return response()->json([
            'requisition_id' => (string) $requisition->getKey(),
            'purchase_order_id' => $po ? (string) $po->getKey() : null,
            'po_number' => $po?->po_number,
            'po_status' => $po?->status,
            'lines' => $this->grnService->lineReceiptSummary($requisition, $po),
            'receipts' => GoodsReceiptResource::collection($receipts)->resolve(),
        ]);
    }

    public function store(StoreGoodsReceiptRequest $request): GoodsReceiptResource|JsonResponse
    {
        $user = $request->user();
        $requisition = Requisition::query()->findOrFail($request->validated('requisition_id'));

        $this->authorize('view', $requisition);

        try {
            $receipt = $this->grnService->create($requisition, $user, $request->validated());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new GoodsReceiptResource($receipt))
            ->response()
            ->setStatusCode(201);
    }
}
