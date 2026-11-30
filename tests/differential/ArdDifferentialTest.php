<?php
/**
 * Differential tests for agentic discovery: the ARD manifest
 * (/.well-known/ard.json + REST fallback) and the OpenAPI document the
 * manifest advertises.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use PHPUnit\Framework\TestCase;

final class ArdDifferentialTest extends TestCase
{
    private static string $originalPermalinks = '';

    public static function setUpBeforeClass(): void
    {
        self::$originalPermalinks = (string) \get_option('permalink_structure');
        // Rewrite rules only materialize under pretty permalinks, and the
        // flush must go through the in-memory WP_Rewrite (an option-only
        // change would leave its permalink_structure stale).
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure('/%postname%/');
        \HBookAiApi\ArdController::registerRewriteRules();
        $wp_rewrite->flush_rules(true);
    }

    public static function tearDownAfterClass(): void
    {
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure(self::$originalPermalinks);
        $wp_rewrite->flush_rules(true);
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1/ard.json'));
        $this->assertSame(200, $response->get_status());
        return (array) $response->get_data();
    }

    public function testManifestAdvertisesBothResources(): void
    {
        $entries = (array) $this->manifest()['entries'];
        $this->assertCount(2, $entries);
        $this->assertSame('application/mcp-server-card+json', (string) $entries[0]['type']);
        $this->assertSame('application/openapi+json', (string) $entries[1]['type']);
    }

    public function testIdentifiersAreAnchoredOnTheSiteDomain(): void
    {
        $host = strtolower((string) parse_url((string) \home_url('/'), PHP_URL_HOST));
        foreach ((array) $this->manifest()['entries'] as $entry) {
            $this->assertMatchesRegularExpression(
                '/^urn:air:' . preg_quote($host, '/') . ':hbook-ai\/[a-z0-9-]+$/',
                (string) $entry['identifier']
            );
        }
    }

    public function testMcpEntryUrlPointsAtTheMcpEndpoint(): void
    {
        $entry = (array) ((array) $this->manifest()['entries'])[0];
        $this->assertSame(
            (string) \home_url('/wp-json/hbook-ai/v1/mcp'),
            (string) $entry['url']
        );
        $this->assertNotEmpty((array) $entry['capabilities']);
    }

    public function testManifestIsPubliclyReadable(): void
    {
        // Discovery crawlers arrive without an API key.
        $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1/ard.json'));
        $this->assertSame(200, $response->get_status());
        $this->assertSame('*', (string) ($response->get_headers()['Access-Control-Allow-Origin'] ?? ''));
    }

    public function testOpenApiDocumentIsServedAndCoversTheMcpEndpoint(): void
    {
        $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1/openapi.json'));
        $this->assertSame(200, $response->get_status());
        $doc = (array) $response->get_data();
        $this->assertSame('3.0.3', (string) $doc['openapi']);
        $paths = (array) $doc['paths'];
        $this->assertArrayHasKey('/hbook-ai/v1/mcp', $paths);
        $this->assertArrayHasKey('/hbook-ai/v1/languages', $paths);
    }

    public function testWellKnownRuleIsRegistered(): void
    {
        \HBookAiApi\ArdController::registerRewriteRules();
        global $wp_rewrite;
        $wp_rewrite->flush_rules(true);
        $rules = (array) \get_option('rewrite_rules');
        $this->assertArrayHasKey('^\.well-known/ard\.json$', $rules);
    }

    public function testWellKnownRuleSelfHealsAfterUpdates(): void
    {
        // Plugin *updates* fire no activation hook: the persisted rules can
        // lack our rule until the admin_init self-heal runs.
        $rules = (array) \get_option('rewrite_rules');
        unset($rules['^\.well-known/ard\.json$']);
        \update_option('rewrite_rules', $rules);
        \update_option('hbook_ai_rules_version', 'stale');

        \do_action('admin_init');

        $this->assertArrayHasKey('^\.well-known/ard\.json$', (array) \get_option('rewrite_rules'));
        $this->assertSame(
            \HBookAiApi\McpProtocol::SERVER_VERSION,
            (string) \get_option('hbook_ai_rules_version')
        );
    }

    public function testWellKnownPathServesTheManifestOverHttp(): void
    {
        // End-to-end through Apache + WordPress rewrites (pretty permalinks
        // are enabled in setup and restored in teardown).
        $context = stream_context_create(['http' => [
            'header' => 'Host: ' . (string) parse_url((string) \home_url('/'), PHP_URL_HOST)
                . ((string) parse_url((string) \home_url('/'), PHP_URL_PORT) !== ''
                    ? ':' . parse_url((string) \home_url('/'), PHP_URL_PORT)
                    : '')
                . "\r\n",
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $body = @file_get_contents('http://wordpress/.well-known/ard.json', false, $context);
        if ($body === false) {
            $this->markTestSkipped('wordpress container not reachable over HTTP from the test container');
        }
        $headers = (string) ($http_response_header[0] ?? '');
        $this->assertStringContainsString('200', $headers);
        $joined = implode("\n", (array) ($http_response_header ?? []));
        $this->assertStringContainsStringIgnoringCase('content-type: application/json', $joined);
        $this->assertStringContainsStringIgnoringCase('access-control-allow-origin: *', $joined);
        $doc = (array) json_decode($body, true);
        $this->assertCount(2, (array) $doc['entries']);
    }
}
