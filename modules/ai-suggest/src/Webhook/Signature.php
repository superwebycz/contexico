<?php

namespace AiSuggest\Webhook;

/**
 * Verifies X-Contexico-Signature: "t=<unix time>,v1=<hex HMAC-SHA256 of '<t>.<body>' with the webhook secret>"
 * (docs/modules.md). Constant-time comparison; older than five minutes (or from the future) is refused.
 */
final class Signature
{
    public const TOLERANCE = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function valid(?string $header, string $body, string $secret, int $now): bool
    {
        if ($secret === '' || $header === null || preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', $header, $match) !== 1) {
            return false;
        }

        $timestamp = (int) $match[1];
        if (abs($now - $timestamp) > self::TOLERANCE) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$body, $secret), $match[2]);
    }
}
