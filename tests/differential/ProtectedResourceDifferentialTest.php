<?php
/**
 * Differential tests for OAuth 2.0 Protected Resource Metadata discovery
 * (RFC 9728): the REST fallback document, the /.well-known lookup and the
 * RFC 6750 WWW-Authenticate challenges that point MCP clients at them.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use PHPUnit\Framework\TestCase;

final class ProtectedResourceDifferentialTest extends TestCase
{
    private const WELL_KNOWN_RULE = '^\.well-known/oauth-protected-resource(?:/(.*))?$';

    private static string $originalPermalinks = '';

    public static function setUpBeforeClass(): void
    {
        self::$originalPermalinks = (string) \get_option('permalink_structure');
        // Pretty permalinks materialize the well-known rewrite (see the
        // ARD suite for the same dance); restored in teardown.
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure('/%postname%/');
        \HBookAiApi\ProtectedResourceController::registerRewriteRules();
        $wp_rewrite->flush_rules(true);
    }

    public static function tearDownAfterClass(): void
    {
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure(self::$originalPermalinks);
        $wp_rewrite->flush_rules(true);
    }

    private static function apiUrl(): string
    {
        return rtrim((string) \rest_url('hbook-ai/v1'), '/');
    }

    private static function mcpUrl(): string
    {
        return self::apiUrl() . '/mcp';
    }

    /**
     * @param array<string, string> $query
     */
    private function metadata(array $query = []): object
    {
        $request = new \WP_REST_Request('GET', '/hbook-ai/v1/oauth-protected-resource.json');
        foreach ($query as $name => $value) {
            $request->set_param($name, $value);
        }
        return rest_do_request($request);
    }

    public function testFallbackServesTheApiResourceMetadata(): void
    {
        $response = $this->metadata();
        $this->assertSame(200, $response->get_status());
        $doc = (array) $response->get_data();
        $this->assertSame(self::apiUrl(), (string) $doc['resource']);
        $this->assertSame(['read', 'quote', 'book'], (array) $doc['scopes_supported']);
        $this->assertSame(['header'], (array) $doc['bearer_methods_supported']);
        $this->assertIsArray($doc['authorization_servers']);
        $this->assertSame('*', (string) ($response->get_headers()['Access-Control-Allow-Origin'] ?? ''));
    }

    public function testResourceParamSelectsTheMcpResource(): void
    {
        $response = $this->metadata(['resource' => self::mcpUrl()]);
        $this->assertSame(200, $response->get_status());
        $doc = (array) $response->get_data();
        $this->assertSame(self::mcpUrl(), (string) $doc['resource']);
    }

    public function testUnknownResourceIdentifierIs404(): void
    {
        $response = $this->metadata(['resource' => 'https://evil.example/steal']);
        $this->assertSame(404, $response->get_status());
    }

    public function testAuthorizationServersComeFromTheFilterOnceOAuthIsConfigured(): void
    {
        $servers = static fn (array $list): array => array_merge($list, ['https://auth.example/']);
        $configured = ['enabled' => true, 'issuer' => 'https://issuer.example/', 'audience' => self::apiUrl()];
        $previous = \get_option(\HBookAiApi\OAuthSettings::OPTION_NAME, null);
        \add_filter('hbook_ai_authorization_servers', $servers, 20);
        try {
            \update_option(\HBookAiApi\OAuthSettings::OPTION_NAME, $configured);
            $doc = (array) $this->metadata()->get_data();
            $this->assertSame(['https://issuer.example/', 'https://auth.example/'], (array) $doc['authorization_servers']);

            // Unconfigured OAuth advertises nothing, whatever the filter adds:
            // every token would be refused.
            \update_option(\HBookAiApi\OAuthSettings::OPTION_NAME, ['enabled' => false] + $configured);
            $doc = (array) $this->metadata()->get_data();
            $this->assertSame([], (array) $doc['authorization_servers']);
        } finally {
            \remove_filter('hbook_ai_authorization_servers', $servers, 20);
            if ($previous === null) {
                \delete_option(\HBookAiApi\OAuthSettings::OPTION_NAME);
            } else {
                \update_option(\HBookAiApi\OAuthSettings::OPTION_NAME, $previous);
            }
        }
    }

    public function testMetadataEndpointsArePublic(): void
    {
        // Agents discover the authorization path before authenticating.
        $this->assertSame(200, $this->metadata()->get_status());
    }

    private function challengeFrom(object $response): string
    {
        $headers = $response->get_headers();
        return (string) ($headers['WWW-Authenticate'] ?? '');
    }

    public function testUnauthorizedRestResponseCarriesTheChallenge(): void
    {
        $response = rest_do_request(new \WP_REST_Request('POST', '/hbook-ai/v1/price'));
        $this->assertSame(401, $response->get_status());
        $challenge = $this->challengeFrom($response);
        $this->assertStringStartsWith('Bearer resource_metadata="', $challenge);
        $this->assertStringContainsString('oauth-protected-resource.json', $challenge);
        $this->assertStringContainsString('resource=' . rawurlencode(self::apiUrl()), $challenge);
    }

    public function testUnauthorizedMcpResponsePointsAtTheMcpResource(): void
    {
        $response = rest_do_request(new \WP_REST_Request('POST', '/hbook-ai/v1/mcp'));
        $this->assertSame(401, $response->get_status());
        $challenge = $this->challengeFrom($response);
        $this->assertStringStartsWith('Bearer resource_metadata="', $challenge);
        $this->assertStringContainsString('resource=' . rawurlencode(self::mcpUrl()), $challenge);
    }

    public function testSuccessfulResponsesCarryNoChallenge(): void
    {
        $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1/accommodations'));
        $this->assertSame(200, $response->get_status());
        $this->assertSame('', $this->challengeFrom($response));
    }

    public function testWellKnownRuleIsRegistered(): void
    {
        \HBookAiApi\ProtectedResourceController::registerRewriteRules();
        global $wp_rewrite;
        $wp_rewrite->flush_rules(true);
        $rules = (array) \get_option('rewrite_rules');
        $this->assertArrayHasKey(self::WELL_KNOWN_RULE, $rules);
    }

    /**
     * @return array{status: int, json: array<string, mixed>|null}
     */
    private function wellKnownOverHttp(string $path): array
    {
        $context = stream_context_create(['http' => [
            'header' => 'Host: ' . (string) parse_url((string) \home_url('/'), PHP_URL_HOST)
                . ((string) parse_url((string) \home_url('/'), PHP_URL_PORT) !== ''
                    ? ':' . parse_url((string) \home_url('/'), PHP_URL_PORT)
                    : '')
                . "\r\n",
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $body = @file_get_contents('http://wordpress' . $path, false, $context);
        $status = 0;
        foreach ((array) ($http_response_header ?? []) as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $matches)) {
                $status = (int) $matches[1];
            }
        }
        return [
            'status' => $status,
            'json' => $body === false ? null : json_decode((string) $body, true),
        ];
    }

    public function testWellKnownPathServesPerResourceMetadataOverHttp(): void
    {
        $mcp = $this->wellKnownOverHttp('/.well-known/oauth-protected-resource/wp-json/hbook-ai/v1/mcp');
        if ($mcp['status'] === 0) {
            $this->markTestSkipped('web server not reachable from the test container');
        }
        $this->assertSame(200, $mcp['status']);
        $this->assertSame(self::mcpUrl(), (string) ($mcp['json']['resource'] ?? ''));

        $api = $this->wellKnownOverHttp('/.well-known/oauth-protected-resource/wp-json/hbook-ai/v1');
        $this->assertSame(200, $api['status']);
        $this->assertSame(self::apiUrl(), (string) ($api['json']['resource'] ?? ''));

        $bare = $this->wellKnownOverHttp('/.well-known/oauth-protected-resource');
        $this->assertSame(200, $bare['status']);
        $this->assertSame(self::apiUrl(), (string) ($bare['json']['resource'] ?? ''));
    }

    public function testWellKnownUnknownSuffixIs404(): void
    {
        $response = $this->wellKnownOverHttp('/.well-known/oauth-protected-resource/nope');
        if ($response['status'] === 0) {
            $this->markTestSkipped('web server not reachable from the test container');
        }
        $this->assertSame(404, $response['status']);
        $this->assertSame('not_found', (string) ($response['json']['code'] ?? ''));
    }

    public function testWellKnownRuleSelfHealsAfterUpdates(): void
    {
        // Plugin *updates* fire no activation hook: the persisted rules can
        // lack our rule until the admin_init self-heal runs.
        $rules = (array) \get_option('rewrite_rules');
        unset($rules[self::WELL_KNOWN_RULE]);
        \update_option('rewrite_rules', $rules);
        \update_option('hbook_ai_rules_version', 'stale');

        \do_action('admin_init');

        $this->assertArrayHasKey(self::WELL_KNOWN_RULE, (array) \get_option('rewrite_rules'));
    }
}
