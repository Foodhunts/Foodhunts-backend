<?php

namespace App\Services\WhatsApp;

/**
 * Meta signs webhook deliveries with HMAC-SHA256 over the raw body using the
 * app secret. Anything unsigned — or signed with the wrong secret — is treated
 * as hostile: this endpoint can create orders and move money.
 */
class WebhookSignature
{
    public static function isValid(string $rawBody, ?string $header, ?string $secret): bool
    {
        if (! $secret || ! $header) {
            return false;
        }

        if (! str_starts_with($header, 'sha256=')) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, substr($header, 7));
    }
}
