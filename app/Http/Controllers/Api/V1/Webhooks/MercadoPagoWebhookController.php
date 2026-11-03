<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\WebhookEvent;
use App\Services\Payments\Gateways\MercadoPagoGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MercadoPagoWebhookController extends Controller
{
    public function handle(Request $request, MercadoPagoGatewayService $gateway): JsonResponse
    {
        $parsed = $gateway->verifyAndParseWebhook($request);

        $existing = WebhookEvent::where('gateway', $parsed['gateway']->value)
            ->where('external_event_id', $parsed['external_event_id'])
            ->first();

        if ($existing) {
            return response()->json(['status' => 'duplicate_ignored'], 200);
        }

        WebhookEvent::create([
            'gateway' => $parsed['gateway']->value,
            'external_event_id' => $parsed['external_event_id'],
            'event_type' => $parsed['event_type'],
            'payload' => $parsed['payload'],
            'processing_status' => 'received',
        ]);

        return response()->json(['status' => 'received'], 200);
    }
}

