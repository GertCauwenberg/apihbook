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
 *   aud  must contain one of the accepted audiences (RFC 8707 resource:
 *        the configured audience and this API's own resource URLs)
 *   exp  required, with CLOCK_SKEW leeway; iat rejected when far future
 *   sub  the guest; cid/azp the agent (CIMD URL or client id)
 *
 * The identity id is an opaque hash of (agent, guest) — quotes and
 * idempotency keys bind to it, and so do rate budgets, exactly like the
 * API-key path. No PII (emails, client URLs) ever lands in rate-limit or
 * binding columns.
 *
 * Every rejection carries a short reason that goes to an optional
 * injected logger (wired to error_log under WP_DEBUG). Reasons name the
 * failed check and, for iss/aud, the presented value — never the token,
 * the subject or any other claim.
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

    /** @var list<string> any one of these in aud is accepted */
    private array $audiences;

    /** @var callable(): ?array JWKS document (or null when unavailable) */
    private $jwks;

    /** @var callable(string): void|null receives the reason a token was rejected */
    private $logger;

    /**
     * @param string|list<string> $audience accepted audience(s); empty
     *        strings are ignored, and none at all accepts no token
     */
    public function __construct(string $issuer, $audience, ?callable $jwks = null, ?callable $logger = null)
    {
        $this->issuer = trim($issuer);
        $audiences = [];
        foreach ((array) $audience as $candidate) {
            $candidate = is_string($candidate) ? trim($candidate) : '';
            if ($candidate !== '' && !in_array($candidate, $audiences, true)) {
                $audiences[] = $candidate;
            }
        }
        $this->audiences = $audiences;
        $this->jwks = $jwks ?? static fn (): ?array => null;
        $this->logger = $logger;
    }

    /**
     * Validate a Bearer token and resolve its identity.
     *
     * @return array{id: string, scopes: list<string>, subject: string, client: string}|null
     */
    public function identify(string $token): ?array
    {
        if ($this->issuer === '' || $this->audiences === []) {
            return $this->reject('issuer or audience not configured');
        }
        if ($token === '') {
            return null; // no credential presented: nothing to diagnose
        }
        $decoded = Jwt::decode($token);
        if ($decoded === null) {
            return $this->reject('not a decodable JWT (opaque or encrypted token?)');
        }
        $alg = $decoded['header']['alg'] ?? null;
        if ($alg !== 'RS256') {
            return $this->reject('alg is ' . self::describe($alg) . ', expected RS256');
        }
        $kidClaim = $decoded['header']['kid'] ?? null;
        if ($kidClaim !== null && !is_string($kidClaim)) {
            return $this->reject('malformed kid header'); // no guessing around a broken kid
        }
        $kid = (string) $kidClaim;
        $jwks = (array) ($this->jwks)();
        [$claims, $reason] = $this->verifyWith($token, $jwks, $kid);
        if ($claims === null && $kid !== '' && !Jwks::hasKid($jwks, $kid)) {
            // Key rotation: the kid is absent from the cached set — refresh
            // once and retry. Bad signatures against known kids never
            // trigger network access.
            [$claims, $reason] = $this->verifyWith($token, (array) ($this->jwks)(true), $kid);
        }
        return $claims === null ? $this->reject($reason) : $this->identityFromClaims($claims);
    }

    /**
     * Pick a key from a JWKS document and verify the token with it.
     *
     * @param array<int|string, mixed> $jwks
     * @return array{0: array<string, mixed>|null, 1: string} claims, or null and the reason
     */
    private function verifyWith(string $token, array $jwks, string $kid): array
    {
        if ($jwks === []) {
            return [null, 'JWKS unavailable (fetch failed or empty key set)'];
        }
        $key = Jwks::findKey($jwks, $kid);
        if ($key === null) {
            return [null, 'no usable key for kid ' . self::describe($kid) . ' in JWKS'];
        }
        $pem = Jwks::toPem($key);
        if ($pem === null) {
            return [null, 'JWKS key for kid ' . self::describe($kid) . ' cannot be converted to PEM'];
        }
        $claims = Jwt::verifyRs256($token, $pem);
        return $claims === null ? [null, 'signature verification failed'] : [$claims, ''];
    }

    /**
     * Report why a token was rejected and return null for identify().
     */
    private function reject(string $reason): ?array
    {
        if ($this->logger !== null) {
            ($this->logger)($reason);
        }
        return null;
    }

    /**
     * Short, log-safe rendering of a claim/header value.
     *
     * @param mixed $value
     */
    private static function describe($value): string
    {
        if (is_string($value)) {
            $clean = (string) preg_replace('/[\x00-\x1f\x7f]/', '?', $value);
            return '"' . (strlen($clean) > 200 ? substr($clean, 0, 200) . '…' : $clean) . '"';
        }
        if (is_array($value)) {
            return '[' . implode(', ', array_map([self::class, 'describe'], array_slice($value, 0, 5))) . (count($value) > 5 ? ', …' : '') . ']';
        }
        return $value === null ? 'missing' : gettype($value);
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{id: string, scopes: list<string>, subject: string, client: string}|null
     */
    private function identityFromClaims(array $claims): ?array
    {
        $issuer = is_string($claims['iss'] ?? null) ? $claims['iss'] : '';
        if ($issuer === '' || rtrim($issuer, '/') !== rtrim($this->issuer, '/')) {
            return $this->reject('iss is ' . self::describe($claims['iss'] ?? null) . ', expected ' . self::describe($this->issuer));
        }
        $aud = $claims['aud'] ?? null;
        $matched = false;
        foreach ($this->audiences as $audience) {
            if (self::audienceMatches($aud, $audience)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return $this->reject('aud is ' . self::describe($aud) . ', expected one of ' . self::describe($this->audiences));
        }

        $now = time();
        $exp = $claims['exp'] ?? null;
        if (!is_int($exp)) {
            return $this->reject('exp is ' . self::describe($exp) . ', expected an integer');
        }
        if ($now >= $exp + self::CLOCK_SKEW) {
            return $this->reject('token expired ' . ($now - $exp) . 's ago');
        }
        foreach (['iat', 'nbf'] as $bound) {
            $value = $claims[$bound] ?? null;
            if ($value !== null && !is_int($value)) {
                return $this->reject($bound . ' is ' . self::describe($value) . ', expected an integer');
            }
            if ($value !== null && $value > $now + self::CLOCK_SKEW) {
                return $this->reject($bound . ' is ' . ($value - $now) . 's in the future (server clock skew?)');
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
            return $this->reject($subject === '' ? 'sub claim missing' : 'no cid/azp claim identifying the client');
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
