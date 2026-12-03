<?php
/**
 * Unit tests for the OAuth settings sanitizer: what the admin form may
 * store is a strict subset of what looks like configuration.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\OAuthSettings;
use PHPUnit\Framework\TestCase;

final class OAuthSettingsTest extends TestCase
{
    /**
     * @param array<string, mixed> $input
     * @return array{enabled: bool, issuer: string, audience: string}
     */
    private function sanitize(array $input): array
    {
        return OAuthSettings::sanitize($input);
    }

    public function testValidInputIsKept(): void
    {
        $clean = $this->sanitize([
            'enabled' => '1',
            'issuer' => 'https://auth.example.test/',
            'audience' => 'https://example.test/wp-json/hbook-ai/v1',
        ]);
        $this->assertSame(
            ['enabled' => true, 'issuer' => 'https://auth.example.test/', 'audience' => 'https://example.test/wp-json/hbook-ai/v1'],
            $clean
        );
    }

    public function testIssuerIsStoredVerbatim(): void
    {
        // RFC 8414 §3.3: clients compare the issuer byte-for-byte against
        // the authorization server's metadata — the trailing slash (Auth0
        // publishes one) must survive storage untouched.
        $this->assertSame(
            'https://auth.example.test/',
            $this->sanitize(['issuer' => '  https://auth.example.test/  '])['issuer']
        );
        $this->assertSame(
            'https://auth.example.test',
            $this->sanitize(['issuer' => 'https://auth.example.test'])['issuer']
        );
    }

    public function testIssuerIsNormalizedAndValidated(): void
    {
        $this->assertSame('', $this->sanitize(['issuer' => 'not a url'])['issuer']);
        $this->assertSame('', $this->sanitize(['issuer' => 'http://auth.example.test'])['issuer']);
        $this->assertSame('', $this->sanitize(['issuer' => 'https://auth.example.test/with?query=1'])['issuer']);
        $this->assertSame('', $this->sanitize(['issuer' => "https://auth.example.test/\n"])['issuer']);
    }

    public function testAudienceIsTrimmedAndStrippedOfControlCharacters(): void
    {
        $this->assertSame('hbook-ai', $this->sanitize(['audience' => " hbook-ai \n"])['audience']);
        $this->assertSame('', $this->sanitize(['audience' => '   '])['audience']);
        $this->assertSame(
            'https://example.test/api',
            $this->sanitize(['audience' => "https://example.\x00test/api"])['audience']
        );
    }

    public function testEnabledIsCoercedToBoolean(): void
    {
        $this->assertTrue($this->sanitize(['enabled' => 'on'])['enabled']);
        $this->assertTrue($this->sanitize(['enabled' => 1])['enabled']);
        $this->assertFalse($this->sanitize(['enabled' => ''])['enabled']);
        $this->assertFalse($this->sanitize(['enabled' => 0])['enabled']);
    }

    public function testGarbageInputYieldsDisabledDefaults(): void
    {
        $this->assertSame(
            ['enabled' => false, 'issuer' => '', 'audience' => ''],
            $this->sanitize(['enabled' => [], 'issuer' => [], 'audience' => []])
        );
    }

    public function testUnknownKeysAreDropped(): void
    {
        $clean = $this->sanitize(['issuer' => 'https://a.example', 'evil' => 'x', 'audience' => 'aud']);
        $this->assertSame(['enabled', 'issuer', 'audience'], array_keys($clean));
    }
}
