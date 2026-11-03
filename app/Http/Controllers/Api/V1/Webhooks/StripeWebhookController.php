<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessStripeWebhookJob;
use App\Models\WebhookEvent;
use App\Services\Payments\Gateways\StripeGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class StripeWebhookController extends Controller
{
    public function handle(Request $request, StripeGatewayService $gateway): JsonResponse
    {
        try {
            $parsed = $gateway->verifyAndParseWebhook($request);

            // Verificación estricta de idempotencia
            $existing = WebhookEvent::where('gateway', $parsed['gateway']->value)
                ->where('external_event_id', $parsed['external_event_id'])
                ->first();

            if ($existing) {
                return response()->json(['status' => 'duplicate_ignored'], 200);
            }

            $webhookEvent = WebhookEvent::create([
                'gateway' => $parsed['gateway']->value,
                'external_event_id' => $parsed['external_event_id'],
                'event_type' => $parsed['event_type'],
                'payload' => $parsed['payload'],
                'processing_status' => 'received',
            ]);

            // Despachar a la cola de trabajo asíncrona (o sincrónica para tests)
            ProcessStripeWebhookJob::dispatch($webhookEvent->id);

            return response()->json(['status' => 'queued'], 200);
        } catch (\Throwable $e) {
            Log::error('Error procesando Stripe Webhook: ' . $e->getMessage());

            return response()->json([
                'error' => 'webhook_error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }
}

