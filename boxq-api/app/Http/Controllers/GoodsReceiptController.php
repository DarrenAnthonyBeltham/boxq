<?php

namespace App\Http\Controllers;

use App\Http\Requests\GoodsReceipt\StoreGoodsReceiptRequest;
use App\Http\Resources\GoodsReceiptResource;
use App\Http\Resources\RequisitionResource;
use App\Models\GoodsReceipt;
use App\Models\Notification;
use App\Models\Requisition;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Http\Request;

class GoodsReceiptController extends Controller
{
    public function __construct(private readonly DocumentNumberService $numbers)
    {
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', GoodsReceipt::class);

        $user = $request->user();

        $query = Requisition::query()->whereIn('status', [
            Requisition::STATUS_PO_CREATED,
            Requisition::STATUS_RECEIVED,
        ]);

        if (! $user->isAdmin() && ! $user->isFinance()) {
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

    public function store(StoreGoodsReceiptRequest $request): GoodsReceiptResource
    {
        $user = $request->user();
        $requisition = Requisition::query()->findOrFail($request->validated('requisition_id'));

        $this->authorize('view', $requisition);

        if ($requisition->status !== Requisition::STATUS_PO_CREATED) {
            abort(422, 'Goods can only be received after a purchase order is created.');
        }

        $notes = strip_tags((string) ($request->validated('delivery_notes') ?? ''));

        $receipt = GoodsReceipt::create([
            'grn_number' => $this->numbers->next('goods_receipt', 'GRN'),
            'requisition_id' => (string) $requisition->getKey(),
            'received_by' => $user->name,
            'notes' => $notes ?: null,
            'status' => 'Received',
        ]);

        $requisition->status = Requisition::STATUS_RECEIVED;
        if ($notes !== '') {
            $requisition->reason = $notes;
        }
        $requisition->save();

        Notification::create([
            'user_id' => (string) $requisition->user_id,
            'title' => 'Items Received',
            'message' => 'Delivery has been confirmed. Finance can now match the invoice.',
            'type' => 'success',
            'link' => '/requisition/'.$requisition->getKey(),
            'is_read' => false,
        ]);

        foreach (User::query()->where('role', User::ROLE_FINANCE)->where('is_active', '!=', false)->get() as $finance) {
            Notification::create([
                'user_id' => (string) $finance->getKey(),
                'title' => 'Safe to Pay: GRN Confirmed',
                'message' => "{$requisition->requester} confirmed receipt of goods. Ready for invoice matching.",
                'type' => 'info',
                'link' => '/requisition/'.$requisition->getKey(),
                'is_read' => false,
            ]);
        }

        return new GoodsReceiptResource($receipt);
    }
}
