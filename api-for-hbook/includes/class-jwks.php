<?php
/**
 * JSON Web Key Set handling: pick a key by kid and convert RSA keys (n/e
 * parameters, as published by authorization servers' JWKS endpoints) into
 * PEM public keys for Jwt::verifyRs256. Pure PHP (WordPress-free).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class Jwks
{
    /**
     * The JWK for a kid. Falls back to the only key in the set when the
     * kid is missing/unknown and unambiguous; null when no key fits.
     * Signature keys only: entries marked `use: enc` are never selected.
     *
     * @param array{keys?: array<int, mixed>} $jwks a JWKS document
     * @return array<string, mixed>|null
     */
    public static function findKey(array $jwks, string $kid): ?array
    {
        $keys = $jwks['keys'] ?? [];
        if (!is_array($keys)) {
            return null;
        }
        $candidates = [];
        foreach ($keys as $key) {
            if (!is_array($key)) {
                continue;
            }
            $use = $key['use'] ?? '';
            if ($use !== '' && $use !== 'sig') {
                continue;
            }
            $candidates[] = $key;
        }
        if ($candidates === []) {
            return null;
        }
        if ($kid !== '') {
            foreach ($candidates as $key) {
                if (is_string($key['kid'] ?? null) && $key['kid'] === $kid) {
                    return $key;
                }
            }
        }
        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * Whether the set contains an exact key for the kid (rotation probe:
     * a missing kid justifies one JWKS refresh, a failing signature does
     * not).
     */
    public static function hasKid(array $jwks, string $kid): bool
    {
        if ($kid === '') {
            return false;
        }
        $keys = $jwks['keys'] ?? [];
        if (!is_array($keys)) {
            return false;
        }
        foreach ($keys as $key) {
            if (is_array($key) && is_string($key['kid'] ?? null) && $key['kid'] === $kid) {
                return true;
            }
        }
        return false;
    }

    /**
     * RSA JWK -> SubjectPublicKeyInfo PEM. Null for anything unusable.
     *
     * @param array<string, mixed> $jwk
     */
    public static function toPem(array $jwk): ?string
    {
        if (($jwk['kty'] ?? '') !== 'RSA') {
            return null;
        }
        $n = is_string($jwk['n'] ?? null) ? Jwt::b64uDecode($jwk['n']) : null;
        $e = is_string($jwk['e'] ?? null) ? Jwt::b64uDecode($jwk['e']) : null;
        if ($n === null || $e === null || $n === '' || $e === '') {
            return null;
        }
        // RSAPublicKey ::= SEQUENCE { n INTEGER, e INTEGER }
        $rsaKey = self::der(0x30, self::integer($n) . self::integer($e));
        // AlgorithmIdentifier: rsaEncryption OID + NULL params.
        $algorithm = self::der(0x30, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        // SubjectPublicKeyInfo ::= SEQUENCE { algorithm, BIT STRING { RSAPublicKey } }
        $spki = self::der(0x30, $algorithm . self::der(0x03, "\x00" . $rsaKey));
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function der(int $tag, string $content): string
    {
        return chr($tag) . self::length(strlen($content)) . $content;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    /**
     * Unsigned big-endian bytes as a positive DER INTEGER (leading 0x00
     * when the high bit is set).
     */
    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }
        return self::der(0x02, $bytes);
    }
}
