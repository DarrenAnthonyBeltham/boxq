<?php

namespace App\Http\Controllers;

use App\Http\Requests\Ocr\ScanInvoiceRequest;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Services\Ai\OcrLineMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class OcrController extends Controller
{
    public function __construct(private readonly OcrLineMatcher $lineMatcher) {}

    public function scanInvoice(ScanInvoiceRequest $request): JsonResponse
    {
        $apiKey = (string) config('services.mindee.api_key');
        $modelId = (string) config('services.mindee.model_id');

        if ($apiKey === '' || $modelId === '') {
            return response()->json(['error' => 'OCR_NOT_CONFIGURED'], 503);
        }

        try {
            $response = Http::withHeaders(['Authorization' => $apiKey])
                ->timeout(60)
                ->attach(
                    'file',
                    file_get_contents($request->file('invoice')->getRealPath()),
                    $request->file('invoice')->getClientOriginalName()
                )
                ->post($this->baseUrl().'/v2/products/extraction/enqueue', [
                    'model_id' => $modelId,
                ]);

            if (! $response->successful()) {
                Log::error('OCR enqueue failed.', ['status' => $response->status()]);

                return response()->json(['error' => 'ENQUEUE_FAILED'], 502);
            }

            $jobId = $response->json('job.id');

            if (! $jobId) {
                return response()->json(['error' => 'NO_JOB_ID'], 502);
            }

            return response()->json([
                'status' => 'processing',
                'job_id' => $jobId,
            ], 202);
        } catch (Throwable $exception) {
            Log::error('OCR enqueue crashed.', ['error' => $exception->getMessage()]);

            return response()->json(['error' => 'OCR_UNAVAILABLE'], 502);
        }
    }

    public function pollInvoice(Request $request): JsonResponse
    {
        $apiKey = (string) config('services.mindee.api_key');

        if ($apiKey === '') {
            return response()->json(['error' => 'OCR_NOT_CONFIGURED'], 503);
        }

        $validated = $request->validate([
            'job_id' => ['required', 'string', 'max:255'],
            'requisition_id' => ['nullable', 'string'],
        ]);

        try {
            $poll = Http::withHeaders(['Authorization' => $apiKey])
                ->timeout(30)
                ->get($this->baseUrl().'/v2/jobs/'.$validated['job_id']);

            if (! $poll->successful()) {
                return response()->json(['error' => 'POLL_FAILED'], 502);
            }

            $status = (string) ($poll->json('job.status') ?? 'Processing');

            if ($status === 'Failed') {
                return response()->json(['error' => 'JOB_FAILED'], 422);
            }

            if ($status !== 'Processed') {
                return response()->json(['status' => 'processing'], 202);
            }

            $resultUrl = (string) $poll->json('job.result_url');

            if ($resultUrl === '' || ! $this->isTrustedUrl($resultUrl)) {
                return response()->json(['error' => 'INVALID_RESULT_URL'], 502);
            }

            $result = Http::withHeaders(['Authorization' => $apiKey])
                ->timeout(30)
                ->get($resultUrl);

            if (! $result->successful()) {
                return response()->json(['error' => 'RESULT_FETCH_FAILED'], 502);
            }

            $fields = $result->json('inference.result.fields') ?? [];
            $poLines = [];
            if (! empty($validated['requisition_id'])) {
                $req = Requisition::query()->find($validated['requisition_id']);
                if ($req && $request->user()->can('view', $req)) {
                    $po = PurchaseOrder::query()
                        ->where('requisition_id', (string) $req->getKey())
                        ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
                        ->orderBy('created_at', 'desc')
                        ->first();
                    if ($po && is_array($po->items)) {
                        $poLines = $po->items;
                    } elseif (is_array($req->items)) {
                        $poLines = $req->items;
                    }
                }
            }

            $extracted = $this->lineMatcher->extractAndMatch($fields, $poLines);

            return response()->json([
                'status' => 'done',
                ...$extracted,
            ]);
        } catch (Throwable $exception) {
            Log::error('OCR poll crashed.', ['error' => $exception->getMessage()]);

            return response()->json(['error' => 'POLL_UNAVAILABLE'], 502);
        }
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.mindee.base_url'), '/');
    }

    private function isTrustedUrl(string $url): bool
    {
        $baseHost = parse_url($this->baseUrl(), PHP_URL_HOST);
        $urlHost = parse_url($url, PHP_URL_HOST);

        return is_string($baseHost) && is_string($urlHost) && strcasecmp($baseHost, $urlHost) === 0;
    }
}
