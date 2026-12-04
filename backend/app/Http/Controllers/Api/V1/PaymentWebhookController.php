<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Payment\Services\PaymentLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        string $provider,
        PaymentLifecycleService $lifecycle
    ): JsonResponse {
        $event = $lifecycle->handleWebhook($provider, $request);

        return response()->json([
            'received' => true,
            'event_id' => $event->event_id,
            'status' => $event->processing_status,
        ]);
    }
}
