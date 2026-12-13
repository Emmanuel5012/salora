<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\IntegrationException;

/**
 * Signs and verifies webhook requests (INTEGRATION_API.md section 7).
 *   signature = hex(HMAC_SHA256(secret, t . "." . raw_body));  header = "t=<unix>,v1=<hex>[,v1=<hex>]"
 * A receiver verifies over the RAW body, compares in constant time, and refuses a timestamp outside the tolerance (replay window).
 */
class WebhookSigner
{
    public function sign(string $secret, string $rawBody, ?int $timestamp = null): string
    {
        return $this->header([$secret], $rawBody, $timestamp);
    }

    /** @param array<int, string> $secrets during rotation both secrets sign, so a receiver holding either accepts */
    public function header(array $secrets, string $rawBody, ?int $timestamp = null): string
    {
        $t = $timestamp ?? time();
        $parts = ["t=$t"];
        foreach ($secrets as $secret) {
            $parts[] = 'v1='.hash_hmac('sha256', $t.'.'.$rawBody, $secret);
        }

        return implode(',', $parts);
    }

    /**
     * @param  array<int, string>  $secrets  every secret currently valid for the sender
     *
     * @throws IntegrationException signature_invalid | timestamp_out_of_window
     */
    public function verify(string $header, string $rawBody, array $secrets, ?int $now = null, ?int $tolerance = null): void
    {
        $tolerance ??= (int) config('salora.integration.signature_tolerance_seconds', 300);
        $t = null;
        $candidates = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $t = (int) $v;
            } elseif ($k === 'v1' && $v !== '') {
                $candidates[] = $v;
            }
        }
        if ($t === null || $candidates === []) {
            throw new IntegrationException('signature_invalid', 'The signature header is missing or malformed.', 401);
        }
        $ok = false;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $t.'.'.$rawBody, $secret);
            foreach ($candidates as $c) {
                $ok = hash_equals($expected, $c) || $ok;          // no early exit: the comparison time does not depend on which matched
            }
        }
        if (! $ok) {
            throw new IntegrationException('signature_invalid', 'The signature does not match.', 401);
        }
        if (abs(($now ?? time()) - $t) > $tolerance) {
            throw new IntegrationException('timestamp_out_of_window', 'The request is too old or too far in the future.', 401);
        }
    }
}
