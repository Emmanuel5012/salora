<?php

namespace App\Modules\Finance\Gateways;

use App\Modules\Finance\Contracts\BookingCheckout;
use App\Modules\Finance\Contracts\GatewayEvent;
use App\Modules\Finance\Contracts\PaymentGateway;
use App\Modules\Finance\Exceptions\FinanceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Paystack, for payments made with an online booking. NOT YET RUN AGAINST PAYSTACK: it needs the owner's keys (PAYSTACK_SECRET_KEY) and a run in test mode.
 *
 * Initialise and verify follow Paystack's published OpenAPI file. The callback signature (x-paystack-signature: HMAC-SHA512 of the body with the secret key) could not
 * be confirmed there, so a callback is only ever a hint: the booking is marked paid from verify(), which asks Paystack directly.
 *
 * Each hospital is a Paystack subaccount; the money settles to it, and `bearer: subaccount` means the hospital carries Paystack's fee.
 */
class PaystackGateway implements BookingCheckout, PaymentGateway
{
    private const BASE = 'https://api.paystack.co';

    public function name(): string
    {
        return 'paystack';
    }

    public function ready(): bool
    {
        return (string) config('salora.finance.paystack_secret') !== '';
    }

    public function initialize(string $reference, int $amountMinor, string $currency, string $invoiceNumber): array
    {
        throw new FinanceException('not_supported', 'Online payment of an invoice is not connected yet. Take this payment at the counter.', 422);
    }

    public function checkout(string $reference, int $amountMinor, string $currency, string $email, string $settlementAccount, ?string $returnUrl): string
    {
        $reply = $this->send('post', '/transaction/initialize', array_filter(['reference' => $reference, 'amount' => $amountMinor, 'currency' => $currency, 'email' => $email,
            'subaccount' => $settlementAccount, 'bearer' => 'subaccount', 'callback_url' => $returnUrl], fn ($v) => $v !== null));
        $url = $reply['data']['authorization_url'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw $this->unavailable();
        }

        return $url;
    }

    public function verify(string $reference): ?GatewayEvent
    {
        $d = $this->send('get', '/transaction/verify/'.rawurlencode($reference))['data'] ?? null;
        if (! is_array($d) || ! in_array($d['status'] ?? null, ['success', 'failed'], true) || ($d['reference'] ?? null) !== $reference || ! is_int($d['amount'] ?? null)) {
            return null;                                                  // abandoned, still going, or an answer we do not understand: not paid
        }

        return new GatewayEvent((string) ($d['id'] ?? ''), $reference, $d['status'], $d['amount'], strtoupper((string) ($d['currency'] ?? '')));
    }

    public function parseWebhook(string $rawBody, array $headers): GatewayEvent
    {
        $given = $headers['x-paystack-signature'] ?? '';
        $given = (string) (is_array($given) ? ($given[0] ?? '') : $given);
        if (! $this->ready()) {
            throw new FinanceException('gateway_not_configured', 'Payment callbacks are not configured.', 503);
        }
        if ($given === '' || ! hash_equals(hash_hmac('sha512', $rawBody, (string) config('salora.finance.paystack_secret')), $given)) {
            throw new FinanceException('invalid_signature', 'Signature check failed.', 401);
        }
        $d = json_decode($rawBody, true)['data'] ?? null;
        if (! is_array($d) || ! is_string($d['reference'] ?? null)) {
            return new GatewayEvent('', '', 'failed', 0, '');              // really from Paystack, but about something other than a payment (a transfer, a customer): nothing to do
        }

        return new GatewayEvent((string) ($d['id'] ?? ''), $d['reference'], ($d['status'] ?? '') === 'success' ? 'success' : 'failed', (int) ($d['amount'] ?? 0), strtoupper((string) ($d['currency'] ?? '')));
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, array $body = []): array
    {
        try {
            $r = Http::withToken((string) config('salora.finance.paystack_secret'))->acceptJson()->timeout(15)->{$method}(self::BASE.$path, $body);
        } catch (ConnectionException) {
            throw $this->unavailable();
        }
        if ($method === 'get' && ($r->status() === 404 || ($r->status() === 400 && ($r->json('code') === 'transaction_not_found' || str_contains(strtolower((string) $r->json('message')), 'reference not found'))))) {
            return [];                                                    // Paystack has no such payment: the person never got to the page
        }
        if (! $r->successful() || ! is_array($r->json())) {
            report(new \RuntimeException("Paystack {$method} {$path} answered {$r->status()}"));   // status only: no keys, no personal details

            throw $this->unavailable();
        }

        return $r->json();
    }

    private function unavailable(): FinanceException
    {
        return new FinanceException('payment_unavailable', 'The payment page could not be reached. Please try again in a few minutes.', 503);
    }
}
