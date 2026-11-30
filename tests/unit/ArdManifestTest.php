<?php
/**
 * Unit tests for the ARD manifest builder (Agentic Resource Discovery,
 * /.well-known/ard.json): domain-anchored urn:air entries for the MCP
 * server and the OpenAPI-described REST API.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ArdManifest;
use PHPUnit\Framework\TestCase;

final class ArdManifestTest extends TestCase
{
    private const TOOLS = ['check_availability', 'calculate_price', 'create_reservation'];

    private static function manifest(): array
    {
        return ArdManifest::build('https://example.com', 'HBook Demo', self::TOOLS);
    }

    public function testManifestCarriesOnlyEntries(): void
    {
        $this->assertSame(['entries'], array_keys(self::manifest()));
    }

    public function testAdvertisesTheMcpServer(): void
    {
        $entry = self::manifest()['entries'][0];
        $this->assertSame('urn:air:example.com:hbook-ai/mcp', $entry['identifier']);
        $this->assertSame('application/mcp-server-card+json', $entry['type']);
        $this->assertSame('https://example.com/wp-json/hbook-ai/v1/mcp', $entry['url']);
        $this->assertSame(self::TOOLS, $entry['capabilities']);
        $this->assertStringContainsString('HBook Demo', (string) $entry['displayName']);
    }

    public function testAdvertisesTheRestApi(): void
    {
        $entry = self::manifest()['entries'][1];
        $this->assertSame('urn:air:example.com:hbook-ai/rest-api', $entry['identifier']);
        $this->assertSame('application/openapi+json', $entry['type']);
        $this->assertSame('https://example.com/wp-json/hbook-ai/v1/openapi.json', $entry['url']);
    }

    public function testIdentifiersFollowTheUrnAirGrammar(): void
    {
        foreach (self::manifest()['entries'] as $entry) {
            $this->assertMatchesRegularExpression(
                '/^urn:air:[a-z0-9][a-z0-9.-]*:[A-Za-z0-9._\/-]+$/',
                (string) $entry['identifier']
            );
        }
    }

    public function testEntriesCarryDiscoverySignals(): void
    {
        foreach (self::manifest()['entries'] as $entry) {
            $this->assertNotSame('', trim((string) $entry['description']));
            $queries = (array) $entry['representativeQueries'];
            $this->assertGreaterThanOrEqual(2, count($queries));
            $this->assertLessThanOrEqual(5, count($queries));
            foreach ($queries as $query) {
                $this->assertIsString($query);
                $this->assertNotSame('', trim((string) $query));
            }
        }
    }

    public function testPublisherDomainIsLowercased(): void
    {
        $entry = ArdManifest::build('https://Example.COM', 'Site', [])['entries'][0];
        $this->assertSame('urn:air:example.com:hbook-ai/mcp', $entry['identifier']);
    }

    public function testSubdirectoryInstallsKeepTheirPath(): void
    {
        $entry = ArdManifest::build('https://example.com/shop', 'Shop', [])['entries'][0];
        $this->assertSame('https://example.com/shop/wp-json/hbook-ai/v1/mcp', $entry['url']);
    }
}
