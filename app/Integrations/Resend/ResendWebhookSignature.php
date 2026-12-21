<?php

namespace App\Integrations\Resend;

/**
 * Verifies Resend webhooks, which are signed the Svix way:
 *   svix-signature = "v1,<base64 HMAC-SHA256(secret, "{svix-id}.{svix-timestamp}.{raw body}")>" (space-separated list)
 * The signing secret is shown in the Resend dashboard as "whsec_<base64>".
 */
final class ResendWebhookSignature
{
    /** Reject deliveries whose timestamp is further than this from now (replay protection). */
    public const TOLERANCE_SECONDS = 300;

    public static function verify(string $secret, ?string $id, ?string $timestamp, ?string $signatures, string $body): bool
    {
        if ($secret === '' || ! $id || ! $timestamp || ! $signatures || ! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false || $key === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));

        foreach (explode(' ', $signatures) as $candidate) {
            [$version, $signature] = array_pad(explode(',', $candidate, 2), 2, '');
            if ($version === 'v1' && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
