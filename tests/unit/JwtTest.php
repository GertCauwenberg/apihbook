<?php
/**
 * Unit tests for the dependency-free RS256 JWT verifier: decode, signature
 * verification and algorithm-confusion rejection.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\Jwt;
use PHPUnit\Framework\TestCase;

final class JwtTest extends TestCase
{
    /** @var \OpenSSLAsymmetricKey|null */
    private static $privateKey = null;

    public static function setUpBeforeClass(): void
    {
        self::$privateKey = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
    }

    private static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     * @param mixed $key signing key (defaults to the class key)
     */
    private static function sign(array $header, array $claims, $key = null): string
    {
        $input = self::b64u((string) json_encode($header)) . '.' . self::b64u((string) json_encode($claims));
        $signature = '';
        openssl_sign($input, $signature, $key ?? self::$privateKey, OPENSSL_ALGO_SHA256);
        return $input . '.' . self::b64u($signature);
    }

    private static function claims(): array
    {
        return ['sub' => 'user-1', 'exp' => time() + 600];
    }

    public function testDecodeReturnsHeaderAndClaims(): void
    {
        $token = self::sign(['alg' => 'RS256', 'kid' => 'k1'], self::claims());
        $decoded = Jwt::decode($token);
        $this->assertIsArray($decoded);
        $this->assertSame('RS256', $decoded['header']['alg']);
        $this->assertSame('k1', $decoded['header']['kid']);
        $this->assertSame('user-1', $decoded['claims']['sub']);
    }

    public function testDecodeRejectsMalformedTokens(): void
    {
        $this->assertNull(Jwt::decode('only.two'));
        $this->assertNull(Jwt::decode('a.b.c.d'));
        $this->assertNull(Jwt::decode('!!!.' . self::b64u('{}') . '.' . self::b64u('x')));
        $this->assertNull(Jwt::decode(self::b64u('{oops') . '.' . self::b64u('{}') . '.' . self::b64u('x')));
        $this->assertNull(Jwt::decode(''));
    }

    public function testDecodeRejectsNonObjectPayloads(): void
    {
        $token = self::b64u('{}') . '.' . self::b64u('[1,2]') . '.' . self::b64u('x');
        $this->assertNull(Jwt::decode($token));
    }

    public function testVerifyRoundTrips(): void
    {
        $token = self::sign(['alg' => 'RS256'], self::claims());
        $pem = (string) openssl_pkey_get_details(self::$privateKey)['key'];
        $this->assertSame('user-1', Jwt::verifyRs256($token, $pem)['sub']);
    }

    public function testVerifyAcceptsUnpaddedBase64Url(): void
    {
        // Tokens are base64url WITHOUT padding; padded input must work too.
        $token = self::sign(['alg' => 'RS256'], self::claims());
        $pem = (string) openssl_pkey_get_details(self::$privateKey)['key'];
        $this->assertIsArray(Jwt::verifyRs256($token . '=', $pem));
    }

    public function testVerifyRejectsTamperedClaims(): void
    {
        $token = self::sign(['alg' => 'RS256'], self::claims());
        $parts = explode('.', $token);
        $forged = $parts[0] . '.' . self::b64u((string) json_encode(['sub' => 'attacker'])) . '.' . $parts[2];
        $pem = (string) openssl_pkey_get_details(self::$privateKey)['key'];
        $this->assertNull(Jwt::verifyRs256($forged, $pem));
    }

    public function testVerifyRejectsWrongKey(): void
    {
        $other = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $token = self::sign(['alg' => 'RS256'], self::claims(), $other);
        $pem = (string) openssl_pkey_get_details(self::$privateKey)['key'];
        $this->assertNull(Jwt::verifyRs256($token, $pem));
    }

    public function testVerifyRejectsAlgorithmConfusion(): void
    {
        // HS256 "signed" with the public key material must never verify:
        // verifyRs256 only ever checks RS256 signatures.
        $token = self::sign(['alg' => 'HS256'], self::claims(), self::$privateKey);
        $pem = (string) openssl_pkey_get_details(self::$privateKey)['key'];
        $this->assertNull(Jwt::verifyRs256($token, $pem));
    }

    public function testVerifyRejectsAlgNone(): void
    {
        $input = self::b64u((string) json_encode(['alg' => 'none']))
            . '.' . self::b64u((string) json_encode(self::claims()));
        $this->assertNull(Jwt::verifyRs256($input . '.', (string) openssl_pkey_get_details(self::$privateKey)['key']));
    }

    public function testVerifyRejectsGarbage(): void
    {
        $this->assertNull(Jwt::verifyRs256('not-a-jwt', 'not-a-key'));
    }
}
