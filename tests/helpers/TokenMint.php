<?php
/**
 * Test helper: RSA keys, JWKS documents and RS256 tokens for the OAuth
 * unit and differential suites.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

final class TokenMint
{
    /** @var \OpenSSLAsymmetricKey */
    private $privateKey;

    /** @var string */
    private string $pem;

    public function __construct()
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($key === false) {
            throw new \RuntimeException('cannot generate RSA key');
        }
        $this->privateKey = $key;
        $details = openssl_pkey_get_details($key);
        $this->pem = (string) ($details['key'] ?? '');
    }

    public function pem(): string
    {
        return $this->pem;
    }

    /**
     * @return array<string, mixed> the JWK for this key
     */
    public function jwk(string $kid = 'k1'): array
    {
        $details = openssl_pkey_get_details($this->privateKey);
        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => self::b64u((string) $details['rsa']['n']),
            'e' => self::b64u((string) $details['rsa']['e']),
        ];
    }

    /**
     * @param list<string> $kids
     * @return array{keys: list<array<string, mixed>>}
     */
    public function jwks(array $kids = ['k1']): array
    {
        return ['keys' => array_map(fn (string $kid): array => $this->jwk($kid), $kids)];
    }

    /**
     * Mint an RS256 token. $alg/'none'/custom signatures exist to test
     * rejection paths.
     *
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $extraHeader appended to the header
     */
    public function token(
        array $claims,
        array $extraHeader = [],
        string $kid = 'k1',
        string $alg = 'RS256',
        bool $sign = true
    ): string {
        $header = array_merge(['alg' => $alg, 'kid' => $kid, 'typ' => 'JWT'], $extraHeader);
        $input = self::b64u((string) json_encode($header)) . '.' . self::b64u((string) json_encode($claims));
        if (!$sign) {
            return $input . '.';
        }
        $signature = '';
        openssl_sign($input, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
        return $input . '.' . self::b64u($signature);
    }

    /**
     * Claims for a token that passes every check (audience/issuer filled
     * in by the caller).
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function claims(array $overrides = []): array
    {
        return array_merge([
            'iss' => 'https://auth.example.test/',
            'aud' => 'https://example.test/wp-json/hbook-ai/v1',
            'sub' => 'user-1',
            'cid' => 'client-1',
            'iat' => time(),
            'exp' => time() + 600,
            'scope' => 'read',
        ], $overrides);
    }

    public static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
