<?php

namespace App\Http\Controllers;

use App\Services\PaymentService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class XenditWebhookController extends Controller
{
    public function handleDisbursement(Request $request, PaymentService $payments): JsonResponse
    {
        try {
            $payments->handleCallback($request->all());
        } catch (DomainException $exception) {
            Log::warning('Rejected Xendit webhook payload.', [
                'error' => $exception->getMessage(),
                'external_id' => $request->input('external_id'),
            ]);

            return response()->json(['success' => false, 'message' => $exception->getMessage()], 400);
        } catch (Throwable $exception) {
            Log::error('Failed to process Xendit webhook.', [
                'error' => $exception->getMessage(),
                'external_id' => $request->input('external_id'),
            ]);

            return response()->json(['success' => false], 500);
        }

        return response()->json(['success' => true]);
    }
}
