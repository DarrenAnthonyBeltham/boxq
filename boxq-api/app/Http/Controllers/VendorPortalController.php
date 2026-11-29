<?php

namespace App\Http\Controllers;

use App\Http\Requests\VendorPortal\UploadVendorInvoiceRequest;
use App\Http\Resources\RequisitionResource;
use App\Models\AuditLog;
use App\Models\Requisition;
use App\Services\RequisitionNotifier;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class VendorPortalController extends Controller
{
    public function __construct(private readonly RequisitionNotifier $notifier)
    {
    }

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

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('vendor_account_name', 'like', "%{$search}%")
                    ->orWhere('vendor_email', 'like', "%{$search}%");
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

        if ($requisition->invoice_attachment) {
            Storage::disk(config('boxq.attachments.disk'))->delete($requisition->invoice_attachment);
        }

        $path = $request->file('invoice')->store('invoices', config('boxq.attachments.disk'));

        $requisition->invoice_attachment = $path;
        $requisition->invoice_amount = (float) $request->validated('invoice_amount');
        $requisition->vendor_bank_code = $request->validated('vendor_bank_code');
        $requisition->vendor_account_number = $request->validated('vendor_account_number');
        $requisition->vendor_account_name = $request->validated('vendor_account_name');
        $requisition->save();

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
}
