<?php

declare(strict_types=1);

namespace AlexandreBulete\DddStripeBridge;

/**
 * Checks that a webhook comes from Stripe: the `Stripe-Signature` header is
 * an HMAC SHA-256 of "<timestamp>.<body>" with the endpoint's secret, sent
 * recently enough not to be a replay.
 */
final readonly class StripeSignature
{
    public const int TOLERANCE = 300;

    public static function isValid(string $payload, string $header, #[\SensitiveParameter] string $secret, int $now, int $tolerance = self::TOLERANCE): bool
    {
        if ('' === $secret) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ('t' === $key && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ('v1' === $key && '' !== $value) {
                $signatures[] = $value;
            }
        }
        if (null === $timestamp || [] === $signatures || abs($now - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
