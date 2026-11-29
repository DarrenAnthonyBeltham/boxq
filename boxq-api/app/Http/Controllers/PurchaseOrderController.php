<?php

namespace App\Http\Controllers;

use App\Http\Requests\PurchaseOrder\StorePurchaseOrderRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\Vendor;
use App\Services\PurchaseOrderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PurchaseOrderController extends Controller
{
    public function __construct(private readonly PurchaseOrderService $purchaseOrders)
    {
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', PurchaseOrder::class);

        $user = $request->user();
        $query = PurchaseOrder::query()->orderBy('created_at', 'desc');

        if (! $user->isAdmin() && ! $user->isFinance()) {
            if ($user->isManager()) {
                $query->where('department', $user->department);
            } else {
                return [];
            }
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('po_number', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%");
            });
        }

        return PurchaseOrderResource::collection($query->get())->resolve();
    }

    public function store(StorePurchaseOrderRequest $request)
    {
        $requisition = Requisition::query()->findOrFail($request->validated('requisition_id'));
        $vendor = Vendor::query()->findOrFail($request->validated('vendor_id'));

        $this->authorize('assignVendor', $requisition);

        if ($requisition->status !== Requisition::STATUS_APPROVED) {
            return response()->json(['message' => 'The requisition must be approved before generating a purchase order.'], 422);
        }

        $purchaseOrder = $this->purchaseOrders->create($requisition, $vendor, $request->user());

        return response()->json(new PurchaseOrderResource($purchaseOrder), 201);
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
                'payment_terms' => $vendor?->payment_terms ?? 'N/A',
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
