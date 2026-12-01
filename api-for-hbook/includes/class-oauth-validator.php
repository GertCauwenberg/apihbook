<?php
/**
 * OAuth access-token validation (the resource-server side): accept RS256
 * JWTs whose issuer, audience and lifetime match the configured
 * authorization server, and map them onto the API's identity model.
 *
 * Pure PHP (WordPress-free): the JWKS document arrives through an
 * injected fetcher (the WordPress wiring caches it and offers the
 * 'hbook_ai_oauth_jwks' filter for tests). Algorithm policy lives in
 * Jwt (RS256 only); key conversion in Jwks; claim policy here:
 *
 *   iss  must match the configured issuer (trailing slash tolerated)
 *   aud  must contain the configured audience (RFC 8707 resource)
 *   exp  required, with CLOCK_SKEW leeway; iat rejected when far future
 *   sub  the guest; cid/azp the agent (CIMD URL or client id)
 *
 * The identity id is an opaque hash of (agent, guest) — quotes and
 * idempotency keys bind to it, and so do rate budgets, exactly like the
 * API-key path. No PII (emails, client URLs) ever lands in rate-limit or
 * binding columns.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class OAuthValidator
{
    /** Accepted clock skew for exp/iat checks, seconds. */
    public const CLOCK_SKEW = 60;

    private string $issuer;
    private string $audience;

    /** @var callable(): ?array JWKS document (or null when unavailable) */
    private $jwks;

    public function __construct(string $issuer, string $audience, ?callable $jwks = null)
    {
        $this->issuer = trim($issuer);
        $this->audience = trim($audience);
        $this->jwks = $jwks ?? static fn (): ?array => null;
    }

    /**
     * Validate a Bearer token and resolve its identity.
     *
     * @return array{id: string, scopes: list<string>, subject: string, client: string}|null
     */
    public function identify(string $token): ?array
    {
        if ($this->issuer === '' || $this->audience === '' || $token === '') {
            return null;
        }
        $decoded = Jwt::decode($token);
        if ($decoded === null || ($decoded['header']['alg'] ?? null) !== 'RS256') {
            return null;
        }
        $kidClaim = $decoded['header']['kid'] ?? null;
        if ($kidClaim !== null && !is_string($kidClaim)) {
            return null; // malformed header: no guessing around a broken kid
        }
        $kid = (string) $kidClaim;
        $jwks = (array) ($this->jwks)();
        $claims = $this->verifyWith($token, $jwks, $kid);
        if ($claims === null && $kid !== '' && !Jwks::hasKid($jwks, $kid)) {
            // Key rotation: the kid is absent from the cached set — refresh
            // once and retry. Bad signatures against known kids never
            // trigger network access.
            $claims = $this->verifyWith($token, (array) ($this->jwks)(true), $kid);
        }
        return $claims === null ? null : $this->identityFromClaims($claims);
    }

    /**
     * Pick a key from a JWKS document and verify the token with it.
     *
     * @param array<int|string, mixed> $jwks
     * @return array<string, mixed>|null
     */
    private function verifyWith(string $token, array $jwks, string $kid): ?array
    {
        $key = Jwks::findKey($jwks, $kid);
        if ($key === null) {
            return null;
        }
        $pem = Jwks::toPem($key);
        return $pem === null ? null : Jwt::verifyRs256($token, $pem);
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{id: string, scopes: list<string>, subject: string, client: string}|null
     */
    private function identityFromClaims(array $claims): ?array
    {
        $issuer = is_string($claims['iss'] ?? null) ? $claims['iss'] : '';
        if ($issuer === '' || rtrim($issuer, '/') !== rtrim($this->issuer, '/')) {
            return null;
        }
        if (!self::audienceMatches($claims['aud'] ?? null, $this->audience)) {
            return null;
        }

        $now = time();
        $exp = $claims['exp'] ?? null;
        if (!is_int($exp) || $now >= $exp + self::CLOCK_SKEW) {
            return null;
        }
        foreach (['iat', 'nbf'] as $bound) {
            $value = $claims[$bound] ?? null;
            if ($value !== null && (!is_int($value) || $value > $now + self::CLOCK_SKEW)) {
                return null;
            }
        }

        $subject = is_string($claims['sub'] ?? null) ? $claims['sub'] : '';
        $client = '';
        foreach (['cid', 'azp'] as $claim) {
            if (is_string($claims[$claim] ?? null) && $claims[$claim] !== '') {
                $client = $claims[$claim];
                break;
            }
        }
        if ($subject === '' || $client === '') {
            return null;
        }

        return [
            'id' => self::identityId($client, $subject),
            'scopes' => self::scopesFromClaims($claims),
            'subject' => $subject,
            'client' => $client,
        ];
    }

    /**
     * The aud claim (string or array of strings) must contain the
     * configured audience; non-string members are ignored.
     *
     * @param mixed $aud
     */
    public static function audienceMatches($aud, string $audience): bool
    {
        if (is_string($aud)) {
            return $aud === $audience;
        }
        if (is_array($aud)) {
            return in_array($audience, array_values(array_filter($aud, 'is_string')), true);
        }
        return false;
    }

    /**
     * Scopes from the 'scope' (space-separated) and/or 'permissions'
     * (array of strings) claims, reduced to this API's vocabulary in its
     * stable order. Non-string values grant nothing.
     *
     * @param array<string, mixed> $claims
     * @return list<string>
     */
    public static function scopesFromClaims(array $claims): array
    {
        $granted = [];
        if (is_string($claims['scope'] ?? null)) {
            foreach (preg_split('/\s+/', $claims['scope']) ?: [] as $scope) {
                if ($scope !== '') {
                    $granted[] = $scope;
                }
            }
        }
        if (is_array($claims['permissions'] ?? null)) {
            foreach ($claims['permissions'] as $scope) {
                if (is_string($scope)) {
                    $granted[] = $scope;
                }
            }
        }
        $vocabulary = [ApiKeyAuth::SCOPE_READ, ApiKeyAuth::SCOPE_QUOTE, ApiKeyAuth::SCOPE_BOOK];
        return array_values(array_filter($vocabulary, static fn (string $scope): bool => in_array($scope, $granted, true)));
    }

    /**
     * Opaque 64-hex binding id for (agent, guest) — the same shape and
     * length as API-key hashes, so stores and rate buckets treat both
     * paths identically. Length-prefixed so the encoding is injective even
     * for claim values containing NUL bytes.
     */
    public static function identityId(string $client, string $subject): string
    {
        return hash('sha256', "hbook-ai/oauth\x00" . strlen($client) . ':' . $client . "\x00" . $subject);
    }
}
