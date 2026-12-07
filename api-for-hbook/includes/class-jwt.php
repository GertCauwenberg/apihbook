<?php
/**
 * Dependency-free JWT handling (RS256 only) for OAuth access-token
 * verification. Pure PHP (WordPress-free) on top of the openssl extension.
 *
 * Deliberately narrow: only RS256 signatures verify (no HMAC, no "none"),
 * which kills algorithm-confusion by construction. JWK conversion lives
 * in Jwks; claim policy lives in OAuthValidator.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class Jwt
{
    /**
     * Parse a token without verifying its signature (for the header's
     * kid/alg). Segments must be base64url JSON objects.
     *
     * @return array{header: array<string, mixed>, claims: array<string, mixed>}|null
     */
    public static function decode(string $jwt): ?array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3) {
            return null;
        }
        $header = self::jsonObject($parts[0]);
        $claims = self::jsonObject($parts[1]);
        if ($header === null || $claims === null) {
            return null;
        }
        return ['header' => $header, 'claims' => $claims];
    }

    /**
     * Verify an RS256 signature against a PEM public key and return the
     * claims. Null on anything else: malformed tokens, other algorithms,
     * unparseable keys, bad signatures.
     *
     * @return array<string, mixed>|null
     */
    public static function verifyRs256(string $jwt, string $pemPublicKey): ?array
    {
        $decoded = self::decode($jwt);
        if ($decoded === null || ($decoded['header']['alg'] ?? null) !== 'RS256') {
            return null;
        }
        $parts = explode('.', trim($jwt));
        $signature = self::b64uDecode($parts[2]);
        if ($signature === null || $signature === '') {
            return null;
        }
        $key = \openssl_pkey_get_public($pemPublicKey);
        if ($key === false) {
            return null;
        }
        $verified = \openssl_verify($parts[0] . '.' . $parts[1], $signature, $key, OPENSSL_ALGO_SHA256);
        return $verified === 1 ? $decoded['claims'] : null;
    }

    /**
     * base64url decode; tolerates padding both ways, rejects garbage.
     */
    public static function b64uDecode(string $value): ?string
    {
        $value = strtr(trim($value), '-_', '+/');
        $remainder = strlen($value) % 4;
        if ($remainder === 1) {
            return null;
        }
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode($value, true);
        return $decoded === false ? null : $decoded;
    }

    public static function b64uEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function jsonObject(string $segment): ?array
    {
        $raw = self::b64uDecode($segment);
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw);
        return $decoded instanceof \stdClass ? (array) $decoded : null;
    }
}
