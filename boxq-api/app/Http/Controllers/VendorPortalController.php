<?php

namespace App\Http\Controllers;

use App\Http\Requests\VendorPortal\UploadVendorInvoiceRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Http\Resources\RequisitionResource;
use App\Models\AuditLog;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\Vendor;
use App\Services\PurchaseOrderService;
use App\Services\RequisitionNotifier;
use App\Services\RfqService;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class VendorPortalController extends Controller
{
    public function __construct(
        private readonly RequisitionNotifier $notifier,
        private readonly PurchaseOrderService $purchaseOrders,
        private readonly RfqService $rfqs
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        if (! $user->isVendor()) {
            return response()->json(['message' => 'Vendor access only.'], 403);
        }

        $query = Requisition::query()
            ->where('vendor_email', 'regexp', '/^'.preg_quote((string) $user->email, '/').'$/i')
            ->whereIn('status', [
                Requisition::STATUS_PO_CREATED,
                Requisition::STATUS_RECEIVED,
                Requisition::STATUS_PROCESSING_PAYMENT,
                Requisition::STATUS_PARTIALLY_PAID,
                Requisition::STATUS_PAID,
                Requisition::STATUS_PAYMENT_FAILED,
                Requisition::STATUS_RECONCILED,
            ]);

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
                    ->orWhere('vendor_account_name', 'like', "%{$search}%")
                    ->orWhere('vendor_email', 'like', "%{$search}%")
                    ->orWhere('tracking_number', 'like', "%{$search}%");
            });
        }

        return RequisitionResource::collection(
            $query->orderBy('updated_at', 'desc')->paginate(10)
        );
    }

    public function show(Request $request, Requisition $requisition): RequisitionResource
    {
        $this->authorize('view', $requisition);

        return new RequisitionResource($requisition);
    }

    public function uploadInvoice(UploadVendorInvoiceRequest $request, Requisition $requisition): RequisitionResource|JsonResponse
    {
        $this->authorize('view', $requisition);

        if (! in_array($requisition->status, [
            Requisition::STATUS_PO_CREATED,
            Requisition::STATUS_RECEIVED,
            Requisition::STATUS_PAYMENT_FAILED,
        ], true)) {
            return response()->json(['message' => 'An invoice can only be submitted for an active purchase order.'], 422);
        }

        $validated = $request->validated();

        try {
            app(\App\Services\InvoiceService::class)->createAndMatch(
                $requisition,
                $request->user(),
                [
                    'invoice_number' => $request->input('invoice_number') ?: ('VINV-'.strtoupper(substr((string) $requisition->getKey(), -6)).'-'.now()->format('ymdHis')),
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

        $requisition->refresh();

        AuditLog::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => (string) $request->user()->getKey(),
            'user_name' => $request->user()->name.' (Vendor)',
            'ip_address' => $request->ip(),
            'action' => 'Vendor Uploaded Invoice',
            'changes' => [
                'invoice_amount' => ['old' => null, 'new' => $requisition->invoice_amount],
            ],
        ]);

        $this->notifier->invoiceUploaded($requisition, (string) $request->user()->name);

        return new RequisitionResource($requisition);
    }

    public function downloadInvoice(Request $request, Requisition $requisition)
    {
        $this->authorize('view', $requisition);

        if (! $requisition->invoice_attachment) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('boxq.attachments.disk'));

        if (! $disk->exists($requisition->invoice_attachment)) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        return $disk->download($requisition->invoice_attachment);
    }

    public function purchaseOrders(Request $request)
    {
        $user = $request->user();

        if (! $user->isVendor()) {
            return response()->json(['message' => 'Vendor access only.'], 403);
        }

        $query = PurchaseOrder::query()
            ->where('vendor_email', 'regexp', '/^'.preg_quote((string) $user->email, '/').'$/i')
            ->orderBy('updated_at', 'desc');

        return PurchaseOrderResource::collection($query->paginate(15));
    }

    public function acknowledgePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $user = $request->user();

        if (! $user->isVendor()) {
            return response()->json(['message' => 'Vendor access only.'], 403);
        }

        $validated = $request->validate([
            'signer_name' => ['required', 'string', 'min:2', 'max:150'],
            'signer_title' => ['nullable', 'string', 'max:150'],
            'signature_data' => ['nullable', 'string', 'max:500000'],
        ]);

        try {
            $updated = $this->purchaseOrders->acknowledge(
                $purchaseOrder,
                $user,
                $validated,
                $request->ip(),
                $request->userAgent()
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($updated));
    }

    public function updateFulfillment(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $user = $request->user();

        if (! $user->isVendor()) {
            return response()->json(['message' => 'Vendor access only.'], 403);
        }

        $validated = $request->validate([
            'fulfillment_status' => ['required', 'string', 'in:Preparing,Shipped'],
            'shipping_carrier' => ['nullable', 'string', 'max:100', 'required_if:fulfillment_status,Shipped'],
            'tracking_number' => ['nullable', 'string', 'max:120', 'required_if:fulfillment_status,Shipped'],
            'expected_delivery_date' => ['nullable', 'date'],
            'fulfillment_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->purchaseOrders->updateFulfillment(
                $purchaseOrder,
                $user,
                $validated,
                $request->ip()
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PurchaseOrderResource($updated));
    }

    public function downloadPurchaseOrderPdf(Request $request, PurchaseOrder $purchaseOrder)
    {
        $user = $request->user();

        if (! $user->isVendor()) {
            return response()->json(['message' => 'Vendor access only.'], 403);
        }

        $poEmail = (string) ($purchaseOrder->vendor_email ?? '');
        if ($poEmail === '') {
            $req = Requisition::query()->find($purchaseOrder->requisition_id);
            $poEmail = (string) ($req?->vendor_email ?? '');
        }

        if ($poEmail === '' || strcasecmp($poEmail, (string) $user->email) !== 0) {
            return response()->json(['message' => 'You do not have permission to download this PO.'], 403);
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('boxq.attachments.disk'));

        if ($purchaseOrder->pdf_path && $disk->exists($purchaseOrder->pdf_path)) {
            return $disk->download($purchaseOrder->pdf_path, $purchaseOrder->po_number.'.pdf');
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

    public function rfqs(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isVendor()) {
            return response()->json(['message' => 'Vendor access only.'], 403);
        }

        $vendor = Vendor::query()
            ->where('email', 'regexp', '/^'.preg_quote((string) $user->email, '/').'$/i')
            ->first();

        if (! $vendor) {
            return response()->json([]);
        }

        $quotes = RfqQuote::query()
            ->where('vendor_id', (string) $vendor->getKey())
            ->orderBy('created_at', 'desc')
            ->get();

        $rfqIds = $quotes->pluck('rfq_id')->unique()->values()->all();
        $rfqs = Rfq::query()->whereIn('_id', $rfqIds)->get()->keyBy(fn (Rfq $r) => (string) $r->getKey());

        $result = $quotes->map(function (RfqQuote $quote) use ($rfqs) {
            $rfq = $rfqs->get((string) $quote->rfq_id);

            return [
                'rfq' => $rfq,
                'quote' => $quote,
            ];
        })->filter(fn ($row) => $row['rfq'] !== null)->values()->all();

        return response()->json($result);
    }

    public function submitRfqQuote(Request $request, Rfq $rfq): JsonResponse
    {
        $user = $request->user();
        if (! $user->isVendor()) {
            return response()->json(['message' => 'Vendor access only.'], 403);
        }

        $vendor = Vendor::query()
            ->where('email', 'regexp', '/^'.preg_quote((string) $user->email, '/').'$/i')
            ->first();

        if (! $vendor) {
            return response()->json(['message' => 'No vendor profile matched your email.'], 404);
        }

        $validated = $request->validate([
            'lead_time_days' => ['required', 'integer', 'min:1', 'max:365'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'valid_until' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.rfq_line_id' => ['nullable', 'string', 'max:100'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $quote = $this->rfqs->submitQuote($rfq, $vendor, $validated);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($quote, 201);
    }
}
