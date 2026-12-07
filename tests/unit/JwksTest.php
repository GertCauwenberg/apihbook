<?php
/**
 * Unit tests for JWKS handling: RSA public keys from JSON Web Key sets
 * (n/e parameters) to PEM, and key selection by kid.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\Jwks;
use HBookAiApi\Jwt;
use PHPUnit\Framework\TestCase;

final class JwksTest extends TestCase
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
     * @return array<string, mixed> a JWK for the class key
     */
    private static function jwk(string $kid = 'k1'): array
    {
        $details = openssl_pkey_get_details(self::$privateKey);
        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => self::b64u((string) $details['rsa']['n']),
            'e' => self::b64u((string) $details['rsa']['e']),
        ];
    }

    public function testToPemProducesAUsablePublicKey(): void
    {
        $token = self::sign(['alg' => 'RS256', 'kid' => 'k1'], ['sub' => 'u']);
        $pem = Jwks::toPem(self::jwk());
        $this->assertIsString($pem);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', (string) $pem);
        $this->assertSame('u', Jwt::verifyRs256($token, (string) $pem)['sub']);
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     */
    private static function sign(array $header, array $claims): string
    {
        $input = self::b64u((string) json_encode($header)) . '.' . self::b64u((string) json_encode($claims));
        $signature = '';
        openssl_sign($input, $signature, self::$privateKey, OPENSSL_ALGO_SHA256);
        return $input . '.' . self::b64u($signature);
    }

    public function testToPemRejectsNonRsaKeys(): void
    {
        $jwk = self::jwk();
        $jwk['kty'] = 'EC';
        $this->assertNull(Jwks::toPem($jwk));
    }

    public function testToPemRejectsMissingParameters(): void
    {
        $jwk = self::jwk();
        unset($jwk['n']);
        $this->assertNull(Jwks::toPem($jwk));

        $jwk = self::jwk();
        unset($jwk['e']);
        $this->assertNull(Jwks::toPem($jwk));
    }

    public function testFindKeySelectsByKid(): void
    {
        $other = self::jwk('k2');
        $jwks = ['keys' => [self::jwk('k1'), $other]];
        $this->assertSame('k2', Jwks::findKey($jwks, 'k2')['kid']);
    }

    public function testFindKeyFallsBackToTheOnlyKey(): void
    {
        $jwks = ['keys' => [self::jwk('k1')]];
        $this->assertSame('k1', Jwks::findKey($jwks, '')['kid']);
        $this->assertSame('k1', Jwks::findKey($jwks, 'unknown')['kid']);
    }

    public function testFindKeyRejectsUnknownKidAmongMany(): void
    {
        $jwks = ['keys' => [self::jwk('k1'), self::jwk('k2')]];
        $this->assertNull(Jwks::findKey($jwks, 'unknown'));
    }

    public function testFindKeyRejectsEmptySets(): void
    {
        $this->assertNull(Jwks::findKey([], 'k1'));
        $this->assertNull(Jwks::findKey(['keys' => []], 'k1'));
        $this->assertNull(Jwks::findKey(['keys' => 'nonsense'], 'k1'));
    }

    public function testFindKeySkipsEncryptionOnlyKeys(): void
    {
        $enc = self::jwk('k1');
        $enc['use'] = 'enc';
        $this->assertNull(Jwks::findKey(['keys' => [$enc]], 'k1'));

        $jwks = ['keys' => [$enc, self::jwk('k2')]];
        $this->assertSame('k2', Jwks::findKey($jwks, '')['kid']);
    }

    public function testFindKeyIgnoresNonStringKids(): void
    {
        $weird = self::jwk('k1');
        $weird['kid'] = ['k1'];
        $this->assertNull(Jwks::findKey(['keys' => [$weird, self::jwk('k2')]], 'k1'));
    }

    public function testHasKidMatchesExactStringKidsOnly(): void
    {
        $this->assertTrue(Jwks::hasKid(['keys' => [self::jwk('k1')]], 'k1'));
        $this->assertFalse(Jwks::hasKid(['keys' => [self::jwk('k1')]], 'k2'));
        $this->assertFalse(Jwks::hasKid(['keys' => [self::jwk('k1')]], ''));

        $weird = self::jwk('k1');
        $weird['kid'] = ['k1'];
        $this->assertFalse(Jwks::hasKid(['keys' => [$weird]], 'k1'));
    }
}
