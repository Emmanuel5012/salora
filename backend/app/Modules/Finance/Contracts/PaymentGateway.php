<?php

namespace App\Modules\Finance\Contracts;

/**
 * Port to an online payment provider. Nothing real is connected: each provider (Paystack, Flutterwave, ...) needs its
 * own adapter written against its documentation and verified in its sandbox with the organization's own keys.
 */
interface PaymentGateway
{
    public function name(): string;

    /** @return array{checkout_url: ?string} */
    public function initialize(string $reference, int $amountMinor, string $currency, string $invoiceNumber): array;

    /** Verify authenticity (signature) and parse. MUST throw FinanceException('invalid_signature', ..., 401) when unauthentic. */
    public function parseWebhook(string $rawBody, array $headers): GatewayEvent;
}
