<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Unauthenticated by design (providers call it); every request is authenticated by the gateway's own signature check. */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentService $payments, string $gateway): JsonResponse
    {
        $outcome = $payments->handleWebhook($gateway, $request->getContent(), $request->headers->all());

        if ($outcome === 'ignored') {                                   // not a bill: perhaps money paid with an online booking
            $outcome = app(\App\Modules\PatientPortal\Services\BookingPaymentService::class)->handleWebhook($gateway, $request->getContent(), $request->headers->all());
        }

        // Always 200 for a verified event so the provider stops retrying.
        return response()->json(['received' => true, 'outcome' => in_array($outcome, ['paid', 'duplicate', 'failed', 'needs_review'], true) ? $outcome : 'ignored']);
    }
}
