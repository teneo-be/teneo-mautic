<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Webhook;

/**
 * Standard Webhooks signature check for Teneo events.
 *
 * Key: the base64-decoded part after "whsec_". Signed content: "<webhook-id>.<webhook-timestamp>.<raw body>".
 * Signature: "v1," + base64(HMAC-SHA256). The header can hold several signatures separated by spaces (24 hours after
 * Teneo replaced a secret both the new and the old one sign); one match is enough. Comparison is constant time.
 * A timestamp more than 5 minutes from our clock is refused.
 */
final class SignatureVerifier
{
    public const OK         = 'ok';
    public const NO_SECRET  = 'no_secret';
    public const MALFORMED  = 'malformed';
    public const STALE      = 'stale';
    public const MISMATCH   = 'mismatch';

    public const TOLERANCE_SECONDS = 300;
    private const MAX_SIGNATURES   = 10;

    /**
     * @param string[] $secrets whsec_... strings, any one may match (an endpoint can have been replaced)
     *
     * @return self::OK|self::NO_SECRET|self::MALFORMED|self::STALE|self::MISMATCH
     */
    public static function verify(
        string $rawBody,
        string $webhookId,
        string $timestamp,
        string $signatureHeader,
        array $secrets,
        int $now,
    ): string {
        $keys = self::keys($secrets);
        if ([] === $keys) {
            return self::NO_SECRET;
        }

        if ('' === $webhookId || '' === trim($signatureHeader) || 1 !== preg_match('/^[0-9]{1,12}$/', $timestamp)) {
            return self::MALFORMED;
        }

        if (abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return self::STALE;
        }

        $candidates = preg_split('/\s+/', trim($signatureHeader)) ?: [];
        $candidates = array_slice($candidates, 0, self::MAX_SIGNATURES);

        $signed = $webhookId.'.'.$timestamp.'.'.$rawBody;
        $match  = false;
        foreach ($keys as $key) {
            $expected = 'v1,'.base64_encode(hash_hmac('sha256', $signed, $key, true));
            foreach ($candidates as $candidate) {
                // no early exit: every comparison runs, whichever one matches
                $match = hash_equals($expected, (string) $candidate) || $match;
            }
        }

        return $match ? self::OK : self::MISMATCH;
    }

    /**
     * Sign a body the way Teneo does. Used by the tests and by the live test tooling.
     */
    public static function sign(string $secret, string $webhookId, int|string $timestamp, string $rawBody): string
    {
        $key = self::decodeSecret($secret);
        if (null === $key) {
            throw new \InvalidArgumentException('The webhook secret is not valid.');
        }

        return 'v1,'.base64_encode(hash_hmac('sha256', $webhookId.'.'.$timestamp.'.'.$rawBody, $key, true));
    }

    /**
     * @param string[] $secrets
     *
     * @return string[] raw HMAC keys of the secrets that decode
     */
    private static function keys(array $secrets): array
    {
        $keys = [];
        foreach ($secrets as $secret) {
            $key = self::decodeSecret($secret);
            if (null !== $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private static function decodeSecret(string $secret): ?string
    {
        $secret = trim($secret);
        if (str_starts_with($secret, 'whsec_')) {
            $secret = substr($secret, 6);
        }
        if ('' === $secret) {
            return null;
        }
        $key = base64_decode($secret, true);

        return (false === $key || '' === $key) ? null : $key;
    }
}
