<?php
/**
 * Differential tests for the OAuth resource-server path: Bearer JWTs
 * accepted next to API keys, claim policy enforced end-to-end through
 * WordPress routing, MCP tool visibility driven by token scopes, and the
 * discovery surface carrying the configured issuer.
 *
 * Tokens are minted locally against a test JWKS (the
 * 'hbook_ai_oauth_jwks' filter) — no external authorization server is
 * involved.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\OAuthSettings;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../helpers/TokenMint.php';

final class OAuthDifferentialTest extends TestCase
{
    private const ISSUER = 'https://auth.example.test/';
    private const AUDIENCE = 'hbook-ai-test-audience';

    private static ?TokenMint $mint = null;

    public static function setUpBeforeClass(): void
    {
        self::$mint = new TokenMint();
        \update_option(OAuthSettings::OPTION_NAME, self::config(true));
        \add_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
    }

    public static function tearDownAfterClass(): void
    {
        \remove_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
        \delete_option(OAuthSettings::OPTION_NAME);
    }

    /**
     * @param bool $enabled
     * @return array{enabled: bool, issuer: string, audience: string}
     */
    private static function config(bool $enabled): array
    {
        return ['enabled' => $enabled, 'issuer' => self::ISSUER, 'audience' => self::AUDIENCE];
    }

    /**
     * @return array{keys: list<array<string, mixed>>}
     */
    public static function provideJwks(): array
    {
        return self::$mint->jwks();
    }

    /**
     * @param array<string, mixed> $overrides claim overrides
     */
    private function token(array $overrides = [], string $kid = 'k1', string $alg = 'RS256', bool $sign = true): string
    {
        return self::$mint->token(self::$mint->claims(array_merge([
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'cid' => 'https://agent.example/metadata.json',
            'scope' => 'read',
        ], $overrides)), [], $kid, $alg, $sign);
    }

    private function call(string $method, string $route, array $params = [], ?string $token = null): object
    {
        $request = new \WP_REST_Request($method, '/hbook-ai/v1' . $route);
        foreach ($params as $name => $value) {
            $request->set_param($name, $value);
        }
        if ($token !== null) {
            $request->set_header('authorization', 'Bearer ' . $token);
        }
        return rest_do_request($request);
    }

    /**
     * @return array{code: string, status: int}|null
     */
    private function errorFrom(object $response): ?array
    {
        if ($response instanceof \WP_Error) {
            $data = (array) $response->get_error_data();
            return [
                'code' => (string) $response->get_error_code(),
                'status' => (int) ($data['status'] ?? 0),
            ];
        }
        $data = $response->get_data();
        if (is_array($data) && isset($data['code'], $data['message'])) {
            $inner = (array) ($data['data'] ?? []);
            return [
                'code' => (string) $data['code'],
                'status' => (int) ($inner['status'] ?? $response->get_status()),
            ];
        }
        return null;
    }

    public function testValidReadTokenOpensTheReadSurface(): void
    {
        // POST /price is auth-gated with validation after the gate: a token
        // that authenticates fails validation, never authorization.
        $error = $this->errorFrom($this->call('POST', '/price', [], $this->token()));
        $this->assertNotNull($error);
        $this->assertSame('validation_failed', $error['code']);
    }

    public function testTokenScopesGateTheSurface(): void
    {
        $read = $this->errorFrom($this->call('POST', '/quotes', [], $this->token()));
        $this->assertSame('hbook_ai_unauthorized', $read['code']);
        $this->assertSame(401, $read['status']);

        $quote = $this->errorFrom($this->call('POST', '/quotes', [], $this->token(['scope' => 'quote'])));
        $this->assertSame('validation_failed', $quote['code']);

        $book = $this->errorFrom($this->call('POST', '/reservations', [], $this->token(['scope' => 'book'])));
        $this->assertSame('validation_failed', $book['code']);
    }

    public function testInvalidTokensAreUnauthorized(): void
    {
        $foreign = new TokenMint();
        $bad = [
            'foreign signature' => $foreign->token($foreign->claims([
                'iss' => self::ISSUER,
                'aud' => self::AUDIENCE,
            ])),
            'expired' => $this->token(['exp' => time() - 3600]),
            'wrong audience' => $this->token(['aud' => 'other-audience']),
            'wrong issuer' => $this->token(['iss' => 'https://other.example/']),
            'alg none' => $this->token([], 'k1', 'none', false),
            'alg HS256' => $this->token([], 'k1', 'HS256'),
            'garbage' => 'garbage',
        ];
        foreach ($bad as $case => $token) {
            $error = $this->errorFrom($this->call('POST', '/price', [], $token));
            $this->assertNotNull($error, $case);
            $this->assertSame('hbook_ai_unauthorized', $error['code'], $case);
            $this->assertSame(401, $error['status'], $case);
        }
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $token): array
    {
        $body = (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ]],
        ]);
        $request = new \WP_REST_Request('POST', '/hbook-ai/v1/mcp');
        $request->set_body($body);
        $request->set_header('authorization', 'Bearer ' . $token);
        $request->set_header('accept', 'application/json, text/event-stream');
        $request->set_header('mcp-protocol-version', '2026-07-28');
        $request->set_header('mcp-method', 'tools/list');
        $response = rest_do_request($request);
        $this->assertSame(200, $response->get_status());
        $payload = (array) $response->get_data();
        $result = (array) ($payload['result'] ?? []);
        return array_column((array) ($result['tools'] ?? []), 'name');
    }

    public function testMcpToolVisibilityFollowsTokenScopes(): void
    {
        $this->assertSame(
            ['list_accommodations', 'get_accommodation', 'get_languages', 'get_customer_fields', 'create_quote', 'get_quote'],
            $this->toolNames($this->token(['scope' => 'quote']))
        );

        $read = $this->toolNames($this->token(['scope' => 'read']));
        $this->assertCount(8, $read);
        $this->assertContains('check_availability', $read);
        $this->assertNotContains('create_reservation', $read);
    }

    public function testMetadataAdvertisesTheConfiguredIssuer(): void
    {
        $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1/oauth-protected-resource.json'));
        $this->assertSame(200, $response->get_status());
        $doc = (array) $response->get_data();
        // Verbatim, trailing slash included: RFC 8414 §3.3 has clients
        // compare this identifier byte-for-byte against AS metadata.
        $this->assertSame([self::ISSUER], (array) ($doc['authorization_servers'] ?? []));
    }

    public function testMetadataAdvertisesNoIssuerUnlessOAuthIsFullyConfigured(): void
    {
        // Regression: an issuer with OAuth disabled (or no audience) was
        // still advertised, so clients signed in and every token was then
        // refused without being checked.
        $incomplete = [
            'disabled' => self::config(false),
            'no audience' => ['enabled' => true, 'issuer' => self::ISSUER, 'audience' => ''],
        ];
        try {
            foreach ($incomplete as $label => $config) {
                \update_option(OAuthSettings::OPTION_NAME, $config);
                $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1/oauth-protected-resource.json'));
                $this->assertSame(200, $response->get_status(), $label);
                $doc = (array) $response->get_data();
                $this->assertSame([], (array) ($doc['authorization_servers'] ?? []), $label);
            }
        } finally {
            \update_option(OAuthSettings::OPTION_NAME, self::config(true));
        }
    }

    public function testDiscoveryEndpointsRespectTheHttpsPolicy(): void
    {
        $enforce = static fn (): bool => true;
        \add_filter('hbook_ai_require_https', $enforce, 10, 0);
        try {
            $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1/oauth-protected-resource.json'));
            $this->assertSame(403, $response->get_status());
        } finally {
            \remove_filter('hbook_ai_require_https', $enforce, 10);
        }
    }

    public function testDisabledOAuthRejectsTokens(): void
    {
        \update_option(OAuthSettings::OPTION_NAME, self::config(false));
        try {
            $error = $this->errorFrom($this->call('POST', '/price', [], $this->token()));
            $this->assertNotNull($error);
            $this->assertSame('hbook_ai_unauthorized', $error['code']);
        } finally {
            \update_option(OAuthSettings::OPTION_NAME, self::config(true));
        }
    }

    public function testSwitchingIssuersInvalidatesTheCachedKeys(): void
    {
        // Regression: the JWKS cache is keyed by issuer, so a migrated
        // authorization server loses its token-minting power immediately —
        // the old keys can never verify tokens claiming the new issuer.
        \remove_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
        $old = new TokenMint();
        $new = new TokenMint();
        $interceptor = static function ($preempt, $args, $url) use ($old, $new) {
            $body = strpos((string) $url, 'https://old.example.test') === 0
                ? (string) json_encode($old->jwks())
                : (string) json_encode($new->jwks());
            return [
                'headers' => [],
                'body' => $body,
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies' => [],
                'filename' => null,
            ];
        };
        \add_filter('pre_http_request', $interceptor, 10, 3);

        $claim = static fn (string $issuer): array => [
            'iss' => $issuer,
            'aud' => self::AUDIENCE,
            'sub' => 'guest-1',
            'cid' => 'client-1',
            'iat' => time(),
            'exp' => time() + 600,
            'scope' => 'read',
        ];

        try {
            \update_option(OAuthSettings::OPTION_NAME, [
                'enabled' => true,
                'issuer' => 'https://old.example.test',
                'audience' => self::AUDIENCE,
            ]);
            $accepted = $this->errorFrom($this->call('POST', '/price', [], $old->token($claim('https://old.example.test'))));
            $this->assertSame('validation_failed', $accepted['code']);

            // Migrate: the old AS now mints tokens claiming the NEW issuer.
            \update_option(OAuthSettings::OPTION_NAME, [
                'enabled' => true,
                'issuer' => 'https://new.example.test',
                'audience' => self::AUDIENCE,
            ]);
            $forged = $this->errorFrom($this->call('POST', '/price', [], $old->token($claim('https://new.example.test'))));
            $this->assertSame('hbook_ai_unauthorized', $forged['code']);

            $fresh = $this->errorFrom($this->call('POST', '/price', [], $new->token($claim('https://new.example.test'))));
            $this->assertSame('validation_failed', $fresh['code']);
        } finally {
            \remove_filter('pre_http_request', $interceptor, 10);
            \add_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
            \delete_transient(OAuthSettings::JWKS_TRANSIENT);
            \update_option(OAuthSettings::OPTION_NAME, self::config(true));
        }
    }

    /**
     * pre_http_request stub: discovery documents 404 (so the fetcher falls
     * back to <issuer>/.well-known/jwks.json) and JWKS requests are counted
     * and fail while $down is set.
     */
    private static function jwksStub(int &$fetched, bool &$down): callable
    {
        $mint = self::$mint;
        return static function ($preempt, $args, $url) use (&$fetched, &$down, $mint) {
            if (strpos((string) $url, '/.well-known/jwks.json') === false) {
                return ['headers' => [], 'body' => '', 'response' => ['code' => 404, 'message' => 'Not Found'], 'cookies' => [], 'filename' => null];
            }
            $fetched++;
            if ($down) {
                return new \WP_Error('http_request_failed', 'simulated outage');
            }
            return [
                'headers' => [],
                'body' => (string) json_encode($mint->jwks()),
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies' => [],
                'filename' => null,
            ];
        };
    }

    public function testJwksFetchingIsDebouncedAndNegativelyCached(): void
    {
        // The fetcher state machine: cached reads, debounced rotation
        // refreshes, and a negative cache that keeps an unreachable issuer
        // from stalling workers.
        \remove_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
        $fetched = 0;
        $down = false;
        $interceptor = self::jwksStub($fetched, $down);
        \add_filter('pre_http_request', $interceptor, 10, 3);
        $fetcher = OAuthSettings::jwksFetcher('https://cache.example.test');

        try {
            $this->assertIsArray($fetcher(false));
            $this->assertSame(1, $fetched);

            // Fresh cache: a forced rotation refresh is debounced away.
            $this->assertIsArray($fetcher(true));
            $this->assertSame(1, $fetched);

            // Past the debounce window the forced refresh goes through.
            self::ageCache(61);
            $this->assertIsArray($fetcher(true));
            $this->assertSame(2, $fetched);

            // Outage with no working cache: the fetch fails and negatively
            // caches — no further network access while that entry lives.
            $down = true;
            \delete_transient(OAuthSettings::JWKS_TRANSIENT);
            $this->assertNull($fetcher(false));
            $this->assertSame(3, $fetched);
            $this->assertNull($fetcher(true));
            $this->assertNull($fetcher(false));
            $this->assertSame(3, $fetched);
        } finally {
            \remove_filter('pre_http_request', $interceptor, 10);
            \add_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
            \delete_transient(OAuthSettings::JWKS_TRANSIENT);
        }
    }

    public function testFailedRotationRefreshKeepsTheWorkingKeys(): void
    {
        // Regression: anyone can force a refresh with an unknown kid; when
        // that refresh failed, the working keys were replaced by a negative
        // entry and every valid token was refused for a minute.
        \remove_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
        $fetched = 0;
        $down = false;
        $interceptor = self::jwksStub($fetched, $down);
        \add_filter('pre_http_request', $interceptor, 10, 3);
        $fetcher = OAuthSettings::jwksFetcher('https://cache.example.test');

        try {
            $this->assertIsArray($fetcher(false));
            $down = true;
            self::ageCache(61);
            $this->assertIsArray($fetcher(true), 'keys survive a failed refresh');
            $this->assertSame(2, $fetched);

            // The failed attempt restarts the debounce: no refetch storm.
            $this->assertIsArray($fetcher(true));
            $this->assertIsArray($fetcher(false));
            $this->assertSame(2, $fetched);
        } finally {
            \remove_filter('pre_http_request', $interceptor, 10);
            \add_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
            \delete_transient(OAuthSettings::JWKS_TRANSIENT);
        }
    }

    public function testJwksLocationComesFromDiscovery(): void
    {
        // Keycloak-style issuer with a path: keys live wherever jwks_uri
        // says, not at <issuer>/.well-known/jwks.json.
        \remove_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
        $issuer = 'https://kc.example.test/realms/hotel';
        $certs = 'https://kc.example.test/realms/hotel/protocol/openid-connect/certs';
        $mint = self::$mint;
        $requested = [];
        $respond = static fn (int $code, $body): array => [
            'headers' => [],
            'body' => (string) json_encode($body),
            'response' => ['code' => $code, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
        $interceptor = static function ($preempt, $args, $url) use (&$requested, $issuer, $certs, $mint, $respond) {
            $requested[] = (string) $url;
            if ($url === $issuer . '/.well-known/openid-configuration') {
                return $respond(200, ['issuer' => $issuer, 'jwks_uri' => $certs]);
            }
            return $url === $certs ? $respond(200, $mint->jwks()) : $respond(404, []);
        };
        \add_filter('pre_http_request', $interceptor, 10, 3);

        try {
            $this->assertIsArray(OAuthSettings::jwksFetcher($issuer)(false));
            $this->assertSame([
                'https://kc.example.test/.well-known/oauth-authorization-server/realms/hotel',
                $issuer . '/.well-known/openid-configuration',
                $certs,
            ], $requested);

            // A forced refresh reuses the discovered location: one request.
            $requested = [];
            self::ageCache(61);
            $this->assertIsArray(OAuthSettings::jwksFetcher($issuer)(true));
            $this->assertSame([$certs], $requested);
        } finally {
            \remove_filter('pre_http_request', $interceptor, 10);
            \add_filter('hbook_ai_oauth_jwks', [self::class, 'provideJwks']);
            \delete_transient(OAuthSettings::JWKS_TRANSIENT);
        }
    }

    public function testTokensForEitherAdvertisedResourceAreAccepted(): void
    {
        // RFC 8707 clients ask for a token for the resource they call: the
        // MCP endpoint or the REST base — both advertised, both accepted,
        // next to the configured audience.
        $api = rtrim((string) \rest_url('hbook-ai/v1'), '/');
        foreach ([$api, $api . '/mcp', self::AUDIENCE] as $aud) {
            $error = $this->errorFrom($this->call('POST', '/price', [], $this->token(['aud' => $aud])));
            $this->assertSame('validation_failed', $error['code'] ?? null, $aud);
        }
        $error = $this->errorFrom($this->call('POST', '/price', [], $this->token(['aud' => 'https://elsewhere.example/wp-json/hbook-ai/v1'])));
        $this->assertSame('hbook_ai_unauthorized', $error['code'] ?? null);
    }

    private static function ageCache(int $seconds): void
    {
        $entry = (array) \get_transient(OAuthSettings::JWKS_TRANSIENT);
        $entry['fetched_at'] = time() - $seconds;
        \set_transient(OAuthSettings::JWKS_TRANSIENT, $entry, 3600);
    }

    public function testSettingsPageWarnsWhenTheIssuerDoesNotMatchTheReportedOne(): void
    {
        // RFC 8414 §3.3 regression: a missing trailing slash must surface
        // as a settings-page warning, not as a client-side probe failure.
        // The settings page renders with wp-admin template helpers loaded.
        require_once ABSPATH . 'wp-admin/includes/template.php';
        $interceptor = static function () {
            return [
                'headers' => [],
                'body' => (string) json_encode(['issuer' => 'https://auth.example.test/']),
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies' => [],
                'filename' => null,
            ];
        };
        \add_filter('pre_http_request', $interceptor, 10, 3);
        $previousUser = \wp_get_current_user();
        \wp_set_current_user(1);

        try {
            \update_option(OAuthSettings::OPTION_NAME, [
                'enabled' => true,
                'issuer' => 'https://auth.example.test', // no trailing slash
                'audience' => self::AUDIENCE,
            ]);
            \delete_transient(OAuthSettings::ISSUER_CHECK_TRANSIENT);
            ob_start();
            OAuthSettings::renderPage();
            $page = (string) ob_get_clean();
            $this->assertStringContainsString('notice-warning', $page);
            $this->assertStringContainsString('reports its issuer as', $page);

            \update_option(OAuthSettings::OPTION_NAME, self::config(true));
            \delete_transient(OAuthSettings::ISSUER_CHECK_TRANSIENT);
            ob_start();
            OAuthSettings::renderPage();
            $page = (string) ob_get_clean();
            $this->assertStringNotContainsString('notice-warning', $page);
        } finally {
            \remove_filter('pre_http_request', $interceptor, 10);
            \delete_transient(OAuthSettings::ISSUER_CHECK_TRANSIENT);
            \update_option(OAuthSettings::OPTION_NAME, self::config(true));
            \wp_set_current_user($previousUser instanceof \WP_User ? (int) $previousUser->ID : 0);
        }
    }
}
