<?php

namespace App\Http\Controllers;

use App\Http\Resources\PaymentResource;
use App\Models\BankStatementLine;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\Requisition;
use App\Services\PaymentOperationsService;
use DomainException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentOperationsService $ops) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Payment::class);

        $query = Payment::query()->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('requisition_id')) {
            $query->where('requisition_id', (string) $request->input('requisition_id'));
        }

        if ($request->filled('batch_id')) {
            $query->where('batch_id', (string) $request->input('batch_id'));
        }

        $perPage = min(
            max((int) ($request->input('per_page') ?: config('boxq.pagination.per_page')), 1),
            (int) config('boxq.pagination.max_per_page')
        );

        return PaymentResource::collection($query->paginate($perPage));
    }

    public function schedule(Request $request): JsonResponse
    {
        $this->authorize('manage', Payment::class);

        $validated = $request->validate([
            'requisition_id' => ['required', 'string', 'exists:requisitions,_id'],
            'invoice_id' => ['nullable', 'string'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['nullable', 'string', 'in:USD,IDR'],
            'due_date' => ['nullable', 'date'],
            'scheduled_for' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', 'in:xendit,bank_transfer,manual'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $requisition = Requisition::query()->findOrFail($validated['requisition_id']);

        try {
            $payment = $this->ops->schedule($requisition, $request->user(), $validated);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PaymentResource($payment), 201);
    }

    public function retry(Request $request, Payment $payment): JsonResponse
    {
        $this->authorize('manage', Payment::class);

        try {
            $retried = $this->ops->retry($payment, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(new PaymentResource($retried), 201);
    }

    public function remittancePdf(Payment $payment)
    {
        $this->authorize('viewAny', Payment::class);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('boxq.attachments.disk'));
        $path = $payment->remittance_pdf_path;

        if (! $path || ! $disk->exists($path)) {
            $path = $this->ops->generateRemittancePdf($payment);
        }

        return $disk->download($path, 'Remittance-'.strtoupper(substr((string) $payment->getKey(), -8)).'.pdf');
    }

    public function batches(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        $batches = PaymentBatch::query()->orderBy('created_at', 'desc')->limit(50)->get();

        return response()->json($batches);
    }

    public function createBatch(Request $request): JsonResponse
    {
        $this->authorize('manage', Payment::class);

        $validated = $request->validate([
            'payment_ids' => ['required', 'array', 'min:1'],
            'payment_ids.*' => ['required', 'string'],
            'scheduled_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $batch = $this->ops->createBatch(
                $validated['payment_ids'],
                $request->user(),
                $validated['scheduled_date'] ?? null,
                $validated['notes'] ?? null
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($batch, 201);
    }

    public function approveBatch(Request $request, PaymentBatch $batch): JsonResponse
    {
        $this->authorize('manage', Payment::class);

        try {
            $updated = $this->ops->approveBatch($batch, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($updated);
    }

    public function executeBatch(Request $request, PaymentBatch $batch): JsonResponse
    {
        $this->authorize('manage', Payment::class);

        try {
            $updated = $this->ops->executeBatch($batch, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($updated);
    }

    public function reconciliationLines(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        $query = BankStatementLine::query()->orderBy('transaction_date', 'desc');
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return response()->json($query->limit(100)->get());
    }

    public function importBankStatement(Request $request): JsonResponse
    {
        $this->authorize('manage', Payment::class);

        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.transaction_date' => ['required', 'date'],
            'lines.*.reference' => ['nullable', 'string', 'max:200'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0'],
            'lines.*.currency' => ['nullable', 'string', 'in:USD,IDR'],
        ]);

        $result = $this->ops->importBankStatement($validated['lines'], $request->user());

        return response()->json($result, 201);
    }

    public function matchBankLine(Request $request): JsonResponse
    {
        $this->authorize('manage', Payment::class);

        $validated = $request->validate([
            'line_id' => ['required', 'string'],
            'payment_id' => ['required', 'string'],
        ]);

        $line = BankStatementLine::query()->findOrFail($validated['line_id']);
        $payment = Payment::query()->findOrFail($validated['payment_id']);

        try {
            $updated = $this->ops->reconcileLine($line, $payment, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($updated);
    }

    public function cashFlowForecast(): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        return response()->json($this->ops->cashFlowForecast());
    }
}
