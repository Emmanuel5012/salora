<?php

namespace App\Modules\Finance\Gateways;

use App\Modules\Finance\Contracts\GatewayEvent;
use App\Modules\Finance\Contracts\PaymentGateway;
use App\Modules\Finance\Exceptions\FinanceException;

/**
 * A generic reference gateway: it does not talk to any provider. It authenticates callbacks with an HMAC-SHA256 of the
 * raw body (header X-Signature) using FINANCE_WEBHOOK_SECRET, which is what most providers do in some form.
 * It exists so the callback pipeline (signature, idempotency, amount checks, ledger posting) is real and testable;
 * a provider adapter implements the same contract.
 */
class SignedWebhookGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'generic';
    }

    public function initialize(string $reference, int $amountMinor, string $currency, string $invoiceNumber): array
    {
        return ['checkout_url' => null];
    }

    public function parseWebhook(string $rawBody, array $headers): GatewayEvent
    {
        $secret = (string) config('salora.finance.webhook_secret');
        if ($secret === '') {
            throw new FinanceException('gateway_not_configured', 'Payment callbacks are not configured.', 503);
        }
        $given = (string) ($headers['x-signature'][0] ?? $headers['x-signature'] ?? '');
        if ($given === '' || ! hash_equals(hash_hmac('sha256', $rawBody, $secret), $given)) {
            throw new FinanceException('invalid_signature', 'Signature check failed.', 401);
        }
        $d = json_decode($rawBody, true);
        if (! is_array($d) || ! is_string($d['event_id'] ?? null) || ! is_string($d['reference'] ?? null) || ! in_array($d['status'] ?? null, ['success', 'failed'], true)
            || ! is_int($d['amount_minor'] ?? null) || ! is_string($d['currency'] ?? null)) {
            throw new FinanceException('invalid_payload', 'Malformed callback.', 422);
        }

        return new GatewayEvent($d['event_id'], $d['reference'], $d['status'], $d['amount_minor'], strtoupper($d['currency']));
    }
}
