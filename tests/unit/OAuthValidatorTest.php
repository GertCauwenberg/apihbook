<?php
/**
 * Unit tests for the OAuth access-token validator: claim policy
 * (issuer, audience, expiry), scope mapping and identity derivation.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use HBookAiApi\OAuthValidator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../helpers/TokenMint.php';

final class OAuthValidatorTest extends TestCase
{
    private const ISSUER = 'https://auth.example.test/'; // Auth0-style trailing slash
    private const AUDIENCE = 'https://example.test/wp-json/hbook-ai/v1';

    private TokenMint $mint;

    protected function setUp(): void
    {
        $this->mint = new TokenMint();
    }

    private function validator(?callable $jwks = null): OAuthValidator
    {
        return new OAuthValidator(
            self::ISSUER,
            self::AUDIENCE,
            $jwks ?? fn (): ?array => $this->mint->jwks()
        );
    }

    public function testValidTokenResolvesToAnIdentity(): void
    {
        $identity = $this->validator()->identify($this->mint->token($this->mint->claims()));
        $this->assertIsArray($identity);
        $this->assertSame('user-1', $identity['subject']);
        $this->assertSame('client-1', $identity['client']);
        $this->assertSame(['read'], $identity['scopes']);
        $this->assertSame(OAuthValidator::identityId('client-1', 'user-1'), $identity['id']);
    }

    public function testIdentityIdIsStableOpaqueAndUniquePerAgentAndGuest(): void
    {
        $id = OAuthValidator::identityId('client-1', 'user-1');
        $this->assertSame($id, OAuthValidator::identityId('client-1', 'user-1'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $id);
        $this->assertNotSame($id, OAuthValidator::identityId('client-1', 'user-2'));
        $this->assertNotSame($id, OAuthValidator::identityId('client-2', 'user-1'));
    }

    public function testIssuerComparisonToleratesTrailingSlashOnly(): void
    {
        $token = $this->mint->token($this->mint->claims(['iss' => 'https://auth.example.test']));
        $this->assertIsArray($this->validator()->identify($token));

        $token = $this->mint->token($this->mint->claims(['iss' => 'https://evil.example.test/']));
        $this->assertNull($this->validator()->identify($token));
    }

    public function testAudienceMustMatchTheConfiguredOne(): void
    {
        $stringForm = $this->mint->token($this->mint->claims(['aud' => self::AUDIENCE]));
        $this->assertIsArray($this->validator()->identify($stringForm));

        $arrayForm = $this->mint->token($this->mint->claims(['aud' => ['other', self::AUDIENCE]]));
        $this->assertIsArray($this->validator()->identify($arrayForm));

        $wrong = $this->mint->token($this->mint->claims(['aud' => 'https://other.example/']));
        $this->assertNull($this->validator()->identify($wrong));

        $claims = $this->mint->claims();
        unset($claims['aud']);
        $this->assertNull($this->validator()->identify($this->mint->token($claims)));
    }

    public function testExpiryIsEnforcedWithClockSkew(): void
    {
        $expired = $this->mint->token($this->mint->claims(['exp' => time() - 3600]));
        $this->assertNull($this->validator()->identify($expired));

        $withinSkew = $this->mint->token($this->mint->claims(['exp' => time() - 30]));
        $this->assertIsArray($this->validator()->identify($withinSkew));

        $claims = $this->mint->claims();
        unset($claims['exp']);
        $this->assertNull($this->validator()->identify($this->mint->token($claims)));
    }

    public function testFutureIssuedAtIsRejected(): void
    {
        $token = $this->mint->token($this->mint->claims(['iat' => time() + 3600]));
        $this->assertNull($this->validator()->identify($token));
    }

    public function testSubjectAndClientAreRequired(): void
    {
        $claims = $this->mint->claims(['sub' => '']);
        $this->assertNull($this->validator()->identify($this->mint->token($claims)));

        $claims = $this->mint->claims();
        unset($claims['cid']);
        $this->assertNull($this->validator()->identify($this->mint->token($claims)));

        // azp is the standard fallback for the client id.
        $claims = $this->mint->claims(['azp' => 'client-azp']);
        unset($claims['cid']);
        $identity = $this->validator()->identify($this->mint->token($claims));
        $this->assertSame('client-azp', $identity['client']);
    }

    public function testScopesComeFromScopeAndPermissionsClaims(): void
    {
        $fromScope = $this->mint->token($this->mint->claims(['scope' => 'read quote extra:ignored']));
        $this->assertSame(['read', 'quote'], $this->validator()->identify($fromScope)['scopes']);

        $claims = $this->mint->claims(['permissions' => ['book', 'other']]);
        unset($claims['scope']);
        $fromPermissions = $this->mint->token($claims);
        $this->assertSame(['book'], $this->validator()->identify($fromPermissions)['scopes']);

        $both = $this->mint->token($this->mint->claims([
            'scope' => 'quote',
            'permissions' => ['book', 'read'],
        ]));
        $this->assertSame(
            [ApiKeyAuth::SCOPE_READ, ApiKeyAuth::SCOPE_QUOTE, ApiKeyAuth::SCOPE_BOOK],
            $this->validator()->identify($both)['scopes']
        );

        $claims = $this->mint->claims();
        unset($claims['scope']);
        $identity = $this->validator()->identify($this->mint->token($claims));
        $this->assertSame([], $identity['scopes']);
    }

    public function testBadSignaturesAndAlgorithmsAreRejected(): void
    {
        $other = new TokenMint();
        $foreign = $other->token($this->mint->claims());
        $this->assertNull($this->validator()->identify($foreign));

        $hs256 = $this->mint->token($this->mint->claims(), [], 'k1', 'HS256');
        $this->assertNull($this->validator()->identify($hs256));

        $none = $this->mint->token($this->mint->claims(), [], 'k1', 'none', false);
        $this->assertNull($this->validator()->identify($none));

        $this->assertNull($this->validator()->identify('garbage'));
        $this->assertNull($this->validator()->identify(''));
    }

    public function testKidSelectsTheVerificationKey(): void
    {
        $two = fn (): ?array => $this->mint->jwks(['k1', 'k2']);
        $token = $this->mint->token($this->mint->claims(), [], 'k2');
        $this->assertIsArray($this->validator($two)->identify($token));

        $unknown = $this->mint->token($this->mint->claims(), [], 'k9');
        $this->assertNull($this->validator($two)->identify($unknown));

        // Unknown kid against a single-key set falls back to that key.
        $this->assertIsArray($this->validator()->identify($unknown));
    }

    public function testUnknownKidForcesAJwksRefresh(): void
    {
        // Rotated keys publish a NEW kid: absent from the cached document,
        // it justifies exactly one refresh before giving up.
        $stale = new TokenMint();
        $fresh = $this->mint;
        $calls = [];
        $fetcher = static function (bool $force = false) use (&$calls, $stale, $fresh): ?array {
            $calls[] = $force;
            return $force ? $fresh->jwks(['k2']) : $stale->jwks(['k1']);
        };
        $token = $this->mint->token($this->mint->claims(), [], 'k2');
        $this->assertIsArray($this->validator($fetcher)->identify($token));
        $this->assertSame([false, true], $calls);
    }

    public function testBadSignaturesAgainstKnownKidsNeverRefresh(): void
    {
        // Anti-amplification: a failing signature on a known kid must not
        // trigger network access (no forced refresh).
        $stale = new TokenMint();
        $calls = [];
        $fetcher = static function (bool $force = false) use (&$calls, $stale): ?array {
            $calls[] = $force;
            return $stale->jwks(['k1']);
        };
        $token = $this->mint->token($this->mint->claims(), [], 'k1');
        $this->assertNull($this->validator($fetcher)->identify($token));
        $this->assertSame([false], $calls);
    }

    public function testMissingJwksYieldsNoIdentity(): void
    {
        $this->assertNull($this->validator(fn (): ?array => null)->identify($this->mint->token($this->mint->claims())));
    }

    public function testNonStringHeadersAndClaimsAreRejectedNotFatal(): void
    {
        $validator = $this->validator();

        $objectKid = $this->mint->token($this->mint->claims(), ['kid' => new \stdClass()]);
        $this->assertNull($validator->identify($objectKid));

        $this->assertNull($validator->identify($this->mint->token($this->mint->claims(['iss' => ['x']]))));
        $this->assertNull($validator->identify($this->mint->token($this->mint->claims(['sub' => ['x']]))));
        $this->assertNull($validator->identify($this->mint->token($this->mint->claims(['cid' => new \stdClass()]))));
        $this->assertNull($validator->identify($this->mint->token($this->mint->claims(['aud' => new \stdClass()]))));
        $this->assertNull($validator->identify($this->mint->token($this->mint->claims(['exp' => 'soon']))));

        // A non-string scope claim grants nothing but does not invalidate
        // an otherwise valid token.
        $identity = $validator->identify($this->mint->token($this->mint->claims(['scope' => ['read']])));
        $this->assertSame([], $identity['scopes']);
    }

    public function testAudienceArraysIgnoreNonStringMembers(): void
    {
        $token = $this->mint->token($this->mint->claims(['aud' => [new \stdClass(), self::AUDIENCE]]));
        $this->assertIsArray($this->validator()->identify($token));
    }

    public function testNonStringPermissionsGrantNothingButDoNotFatal(): void
    {
        $claims = $this->mint->claims(['permissions' => ['read', new \stdClass()]]);
        unset($claims['scope']);
        $identity = $this->validator()->identify($this->mint->token($claims));
        $this->assertSame(['read'], $identity['scopes']);
    }

    public function testScalarPermissionsClaimGrantsNothing(): void
    {
        $claims = $this->mint->claims(['permissions' => 'read']);
        unset($claims['scope']);
        $identity = $this->validator()->identify($this->mint->token($claims));
        $this->assertSame([], $identity['scopes']);
    }

    public function testNbfInTheFutureIsRejected(): void
    {
        $token = $this->mint->token($this->mint->claims(['nbf' => time() + 3600]));
        $this->assertNull($this->validator()->identify($token));
    }

    public function testIdentityIdIsInjectiveEvenWithNulBytes(): void
    {
        $this->assertNotSame(
            OAuthValidator::identityId("a\0b", 'c'),
            OAuthValidator::identityId('a', "b\0c")
        );
    }

    /**
     * @return array{0: OAuthValidator, 1: \ArrayObject<int, string>}
     */
    private function loggingValidator(?callable $jwks = null): array
    {
        $log = new \ArrayObject();
        $validator = new OAuthValidator(
            self::ISSUER,
            self::AUDIENCE,
            $jwks ?? fn (): ?array => $this->mint->jwks(),
            static function (string $reason) use ($log): void {
                $log[] = $reason;
            }
        );
        return [$validator, $log];
    }

    public function testAcceptedTokensLogNothing(): void
    {
        [$validator, $log] = $this->loggingValidator();
        $this->assertIsArray($validator->identify($this->mint->token($this->mint->claims())));
        $this->assertSame([], $log->getArrayCopy());
    }

    public function testEachRejectionLogsOneReasonNamingTheFailedCheck(): void
    {
        $cases = [
            'not a decodable JWT' => 'opaque-token',
            'iss is "https://evil.example.test/"' => $this->mint->token($this->mint->claims(['iss' => 'https://evil.example.test/'])),
            'aud is "https://other.example/"' => $this->mint->token($this->mint->claims(['aud' => 'https://other.example/'])),
            'token expired' => $this->mint->token($this->mint->claims(['exp' => time() - 3600])),
            'iat is' => $this->mint->token($this->mint->claims(['iat' => time() + 3600])),
            'sub claim missing' => $this->mint->token($this->mint->claims(['sub' => ''])),
        ];
        foreach ($cases as $expected => $token) {
            [$validator, $log] = $this->loggingValidator();
            $this->assertNull($validator->identify($token), $expected);
            $this->assertCount(1, $log, $expected);
            $this->assertStringContainsString($expected, $log[0]);
            $this->assertStringNotContainsString($token, $log[0], 'the token itself is never logged');
        }
    }

    public function testKeyProblemsAreDistinguished(): void
    {
        $token = $this->mint->token($this->mint->claims());

        [$validator, $log] = $this->loggingValidator(static fn (): ?array => null);
        $this->assertNull($validator->identify($token));
        $this->assertStringContainsString('JWKS unavailable', $log[0]);

        [$validator, $log] = $this->loggingValidator(fn (): ?array => $this->mint->jwks(['other-1', 'other-2']));
        $this->assertNull($validator->identify($token));
        $this->assertStringContainsString('no usable key for kid', $log[0]);

        $parts = explode('.', $token);
        $parts[2] = strrev($parts[2]);
        [$validator, $log] = $this->loggingValidator();
        $this->assertNull($validator->identify(implode('.', $parts)));
        $this->assertStringContainsString('signature verification failed', $log[0]);
    }

    public function testAnyOfSeveralAudiencesIsAccepted(): void
    {
        $validator = new OAuthValidator(
            self::ISSUER,
            [self::AUDIENCE, self::AUDIENCE . '/mcp', ''],
            fn (): ?array => $this->mint->jwks()
        );
        foreach ([self::AUDIENCE, self::AUDIENCE . '/mcp', ['x', self::AUDIENCE . '/mcp']] as $aud) {
            $this->assertIsArray($validator->identify($this->mint->token($this->mint->claims(['aud' => $aud]))));
        }
        $this->assertNull($validator->identify($this->mint->token($this->mint->claims(['aud' => 'https://other.example/']))));

        $none = new OAuthValidator(self::ISSUER, ['', ' '], fn (): ?array => $this->mint->jwks());
        $this->assertNull($none->identify($this->mint->token($this->mint->claims())));
    }
}
