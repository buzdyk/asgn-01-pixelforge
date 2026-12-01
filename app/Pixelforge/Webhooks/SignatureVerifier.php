<?php

namespace App\Pixelforge\Webhooks;

/**
 * Checks a Pixelforge-Signature header: t=<unix>,v1=<hex>[,v1=<hex>…],
 * where v1 = hex(HMAC-SHA256("<t>.<raw body>", secret)).
 */
class SignatureVerifier
{
    public const TOLERANCE_SECONDS = 300;

    public function verify(string $header, string $payload, string $secret, int $now): bool
    {
        if ($secret === '') {
            return false;
        }

        $parsed = $this->parse($header);

        if ($parsed === null) {
            return false;
        }

        [$timestamp, $signatures] = $parsed;

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        $matched = false;

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                $matched = true;
            }
        }

        return $matched && abs($now - (int) $timestamp) <= self::TOLERANCE_SECONDS;
    }

    /**
     * @return array{0: string, 1: list<string>}|null
     */
    private function parse(string $header): ?array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                return null;
            }

            [$key, $value] = $pair;

            if ($key === 't') {
                if ($timestamp !== null || ! ctype_digit($value) || strlen($value) > 18) {
                    return null;
                }

                $timestamp = $value;
            } elseif ($key === 'v1') {
                if (! ctype_xdigit($value)) {
                    return null;
                }

                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $signatures === []) {
            return null;
        }

        return [$timestamp, $signatures];
    }
}
