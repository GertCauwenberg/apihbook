<?php
/**
 * Unit tests for the OAuth 2.0 Protected Resource Metadata builder
 * (RFC 9728) and the RFC 6750 WWW-Authenticate challenge that points
 * MCP clients at it.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use HBookAiApi\ProtectedResourceMetadata;
use PHPUnit\Framework\TestCase;

final class ProtectedResourceMetadataTest extends TestCase
{
    private const RESOURCE = 'https://example.com/wp-json/hbook-ai/v1/mcp';

    private static function doc(array $servers = ['https://auth.example.com/']): array
    {
        return ProtectedResourceMetadata::build(self::RESOURCE, $servers);
    }

    public function testDocumentCarriesExactlyTheStandardFields(): void
    {
        $this->assertSame(
            ['resource', 'authorization_servers', 'scopes_supported', 'bearer_methods_supported'],
            array_keys(self::doc())
        );
    }

    public function testResourceIdentifierIsEchoedVerbatim(): void
    {
        $this->assertSame(self::RESOURCE, self::doc()['resource']);
    }

    public function testAuthorizationServersAreEchoedInOrder(): void
    {
        $doc = self::doc(['https://one.example/', 'https://two.example/']);
        $this->assertSame(['https://one.example/', 'https://two.example/'], $doc['authorization_servers']);
    }

    public function testAuthorizationServersAreDeduplicatedAndEmptiesDropped(): void
    {
        $doc = self::doc(['https://one.example/', '', 'https://one.example/', ' ']);
        $this->assertSame(['https://one.example/'], $doc['authorization_servers']);
    }

    public function testDefaultScopesAreTheApiScopeVocabulary(): void
    {
        $this->assertSame(['read', 'quote', 'book'], self::doc()['scopes_supported']);
    }

    public function testScopeVocabularyCannotDriftFromTheKeyScopes(): void
    {
        $this->assertSame(
            [ApiKeyAuth::SCOPE_READ, ApiKeyAuth::SCOPE_QUOTE, ApiKeyAuth::SCOPE_BOOK],
            ProtectedResourceMetadata::SCOPES
        );
    }

    public function testScopeListCanBeOverridden(): void
    {
        $doc = ProtectedResourceMetadata::build(self::RESOURCE, [], ['read']);
        $this->assertSame(['read'], $doc['scopes_supported']);
    }

    public function testBearerTokensTravelInTheAuthorizationHeader(): void
    {
        $this->assertSame(['header'], self::doc()['bearer_methods_supported']);
    }

    public function testChallengePointsAtTheResourceMetadata(): void
    {
        $url = 'https://example.com/wp-json/hbook-ai/v1/oauth-protected-resource.json';
        $this->assertSame(
            'Bearer resource_metadata="' . $url . '"',
            ProtectedResourceMetadata::challenge($url)
        );
    }

    public function testChallengeStripsHeaderBreakingCharactersFromTheUrl(): void
    {
        // Quotes and CR/LF must never reach the response header.
        $this->assertSame(
            'Bearer resource_metadata="https://example.com/meta.json"',
            ProtectedResourceMetadata::challenge('https://example.com/meta"' . "\r\n" . '.json')
        );
    }
}
