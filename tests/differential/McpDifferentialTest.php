<?php
/**
 * Differential tests for the MCP endpoint (POST /hbook-ai/v1/mcp): the
 * 2026-07-28 stateless lifecycle over the real REST stack — tools/list,
 * tools/call dispatch into the REST routes, scope filtering, transport
 * validation and the stable error envelope.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use HBookAiApi\McpProtocol;
use PHPUnit\Framework\TestCase;

final class McpDifferentialTest extends TestCase
{
    private static string $readKey = '';
    private static string $quoteKey = '';
    private static string $bookKey = '';
    private static int $accomId = 0;
    private static int $stayCursor = 0;
    private static string $runId = '';

    public static function setUpBeforeClass(): void
    {
        self::$runId = bin2hex(random_bytes(4));
        $spec = FixtureMatrix::all()['single_season_flat_rate'];
        $builder = new FixtureBuilder();
        $built = $builder->build($spec);
        self::$accomId = (int) $built['resolved_accom_ids'][0];

        $auth = new ApiKeyAuth();
        self::$readKey = $auth->createKey([ApiKeyAuth::SCOPE_READ], 'mcp-client');
        self::$quoteKey = $auth->createKey([ApiKeyAuth::SCOPE_QUOTE], 'mcp-client');
        self::$bookKey = $auth->createKey([ApiKeyAuth::SCOPE_BOOK], 'mcp-client');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    private function mcp(
        string $method,
        array $params = [],
        int|string $id = 1,
        array $headers = [],
        ?string $key = null,
        string $version = McpProtocol::PROTOCOL_VERSION
    ): object {
        $message = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => (object) array_merge($params, [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => $version,
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                ],
            ]),
        ];
        return $this->post((string) json_encode($message), $headers + [
            'mcp-protocol-version' => $version,
            'mcp-method' => $method,
        ], $key);
    }

    /**
     * @param array<string, string> $headers
     */
    private function post(string $body, array $headers = [], ?string $key = null): object
    {
        $request = new \WP_REST_Request('POST', '/hbook-ai/v1/mcp');
        $request->set_body($body);
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }
        $request->set_header('authorization', 'Bearer ' . ($key ?? self::$readKey));
        $request->set_header('accept', 'application/json, text/event-stream');
        return rest_do_request($request);
    }

    private function toolCall(
        string $tool,
        array $arguments = [],
        int|string $id = 1,
        ?string $key = null
    ): object {
        return $this->mcp('tools/call', [
            'name' => $tool,
            'arguments' => (object) $arguments,
        ], $id, ['mcp-name' => $tool], $key);
    }

    /**
     * @return array<string, mixed>
     */
    private function resultOf(object $response): array
    {
        $this->assertSame(200, $response->get_status());
        $body = (array) $response->get_data();
        return (array) ($body['result'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private function errorOf(object $response): array
    {
        $body = (array) $response->get_data();
        return (array) ($body['error'] ?? []);
    }

    /**
     * @return array{check_in: string, check_out: string, adults: int, children: int}
     */
    private static function stay(): array
    {
        self::$stayCursor++;
        $start = new \DateTimeImmutable('2027-04-01 +' . (self::$stayCursor * 7) . ' days');
        return [
            'check_in' => $start->format('Y-m-d'),
            'check_out' => $start->modify('+3 days')->format('Y-m-d'),
            'adults' => 2,
            'children' => 0,
        ];
    }

    // ------------------------------------------------------------------
    // Lifecycle
    // ------------------------------------------------------------------

    public function testDiscoverAdvertisesTheServer(): void
    {
        $result = $this->resultOf($this->mcp('server/discover'));
        $this->assertSame('complete', $result['resultType']);
        $this->assertContains('2026-07-28', (array) $result['supportedVersions']);
        $this->assertArrayHasKey('tools', (array) $result['capabilities']);
        $this->assertSame(
            'api-for-hbook',
            $result['_meta']['io.modelcontextprotocol/serverInfo']['name']
        );
    }

    public function testListsAllToolsForAFullScopeKey(): void
    {
        $full = (new ApiKeyAuth())->createKey(
            [ApiKeyAuth::SCOPE_READ, ApiKeyAuth::SCOPE_QUOTE, ApiKeyAuth::SCOPE_BOOK],
            'mcp-full'
        );
        $result = $this->resultOf($this->mcp('tools/list', key: $full));
        $this->assertCount(11, (array) $result['tools']);
        $this->assertSame('private', $result['cacheScope']);
    }

    public function testListsOnlyToolsTheKeyGrants(): void
    {
        // Catalog tools need no scope (mirroring the public REST routes);
        // everything else follows the key scopes.
        $result = $this->resultOf($this->mcp('tools/list', key: self::$quoteKey));
        $this->assertSame(
            [
                'list_accommodations',
                'get_accommodation',
                'get_languages',
                'get_customer_fields',
                'create_quote',
                'get_quote',
            ],
            array_column((array) $result['tools'], 'name')
        );
    }

    public function testCatalogToolCallsWorkForAnyValidKey(): void
    {
        $response = $this->toolCall('list_accommodations', [], key: self::$quoteKey);
        $result = $this->resultOf($response);
        $this->assertFalse($result['isError']);
    }

    // ------------------------------------------------------------------
    // tools/call through the REST stack
    // ------------------------------------------------------------------

    public function testLanguagesToolDeliversTheRestPayload(): void
    {
        $result = $this->resultOf($this->toolCall('get_languages'));
        $this->assertFalse((bool) $result['isError']);
        $payload = (array) $result['structuredContent'];
        $this->assertArrayHasKey('languages', $payload);
    }

    public function testAvailabilityToolRunsTheRealRestEndpoint(): void
    {
        $result = $this->resultOf($this->toolCall('check_availability', self::stay()));
        $this->assertFalse((bool) $result['isError']);
        $this->assertArrayHasKey('results', (array) $result['structuredContent']);
    }

    public function testQuoteAndReservationFlowThroughTools(): void
    {
        $quoteResult = $this->resultOf($this->toolCall(
            'create_quote',
            array_merge(self::stay(), ['accommodation_id' => self::$accomId]),
            key: self::$quoteKey
        ));
        $this->assertFalse((bool) $quoteResult['isError']);
        $quote = (array) $quoteResult['structuredContent'];
        $this->assertMatchesRegularExpression('/^qt_[0-9a-f]{32}$/', (string) $quote['quote_id']);

        $bookingResult = $this->resultOf($this->toolCall('create_reservation', [
            'quote_id' => (string) $quote['quote_id'],
            'idempotency_key' => 'mcp-booking-' . self::$stayCursor . '-' . self::$runId,
            'guest_approved' => true,
            'guest' => [
                'email' => 'mcp-guest@example.com',
                'fields' => ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
            ],
        ], key: self::$bookKey));
        $this->assertFalse((bool) $bookingResult['isError']);
        $booking = (array) $bookingResult['structuredContent'];
        $reservation = (array) $booking['reservation'];
        $reference = (string) $reservation['reference'];

        $readResult = $this->resultOf($this->toolCall('get_reservation', [
            'reference' => $reference,
            'reservation_token' => (string) $booking['access_token'],
        ]));
        $this->assertFalse((bool) $readResult['isError']);
        // GET /reservations/{reference} presents the reservation flat.
        $this->assertSame($reference, (string) ((array) $readResult['structuredContent'])['reference']);
    }

    public function testValidationErrorsAreToolResults(): void
    {
        $result = $this->resultOf($this->toolCall('check_availability', [
            'check_in' => 'yesterday',
            'check_out' => 'someday',
            'adults' => 2,
            'children' => 0,
        ]));
        $this->assertTrue((bool) $result['isError']);
        $envelope = (array) $result['structuredContent'];
        $this->assertSame('validation_failed', (string) $envelope['code']);
        $this->assertNotEmpty((array) ((array) $envelope['data'])['details']);
    }

    public function testRichErrorPayloadsRideAlong(): void
    {
        $result = $this->resultOf($this->toolCall('get_accommodation', [
            'id' => self::$accomId,
            'lang' => 'de',
        ]));
        $this->assertTrue((bool) $result['isError']);
        $envelope = (array) $result['structuredContent'];
        $this->assertSame('unsupported_language', (string) $envelope['code']);
        $this->assertNotEmpty((array) ((array) $envelope['data'])['allowed']);
    }

    public function testUnknownToolIsAProtocolError(): void
    {
        $response = $this->toolCall('drop_tables', [], 9);
        $this->assertSame(400, $response->get_status());
        $error = $this->errorOf($response);
        $this->assertSame(-32602, (int) $error['code']);
        $this->assertSame(9, (int) ((array) $response->get_data())['id']);
    }

    public function testToolsHiddenByScopeAreUnknown(): void
    {
        $response = $this->toolCall('create_reservation', [], 1, self::$readKey);
        $this->assertSame(400, $response->get_status());
        $this->assertSame(-32602, (int) $this->errorOf($response)['code']);
    }

    // ------------------------------------------------------------------
    // Transport validation
    // ------------------------------------------------------------------

    public function testMissingKeyIsRejected(): void
    {
        $request = new \WP_REST_Request('POST', '/hbook-ai/v1/mcp');
        $request->set_body('{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{}}');
        $request->set_header('accept', 'application/json, text/event-stream');
        $response = rest_do_request($request);
        $this->assertSame(401, $response->get_status());
    }

    public function testInvalidOriginIsRejected(): void
    {
        $response = $this->mcp('server/discover', headers: ['origin' => 'https://evil.example']);
        $this->assertSame(403, $response->get_status());
    }

    public function testSameSiteOriginIsAccepted(): void
    {
        $response = $this->mcp(
            'server/discover',
            headers: ['origin' => (string) \home_url('/')]
        );
        $this->assertSame(200, $response->get_status());
    }

    public function testMissingAcceptHeaderIsRejected(): void
    {
        $request = new \WP_REST_Request('POST', '/hbook-ai/v1/mcp');
        $request->set_body('{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{}}');
        $request->set_header('authorization', 'Bearer ' . self::$readKey);
        $request->set_header('mcp-protocol-version', '2026-07-28');
        $request->set_header('mcp-method', 'server/discover');
        $response = rest_do_request($request);
        $this->assertSame(406, $response->get_status());
    }

    public function testMissingRequestMetadataHeadersAreAHeaderMismatch(): void
    {
        $response = $this->post(
            '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{}}'
        );
        $this->assertSame(400, $response->get_status());
        $this->assertSame(-32020, (int) $this->errorOf($response)['code']);
    }

    public function testUnsupportedVersionsAreNamed(): void
    {
        $response = $this->mcp('tools/list', version: '2025-11-25');
        $this->assertSame(400, $response->get_status());
        $error = $this->errorOf($response);
        $this->assertSame(-32022, (int) $error['code']);
        $this->assertSame(['2026-07-28'], (array) ((array) $error['data'])['supported']);
    }

    public function testNotificationsGetAnEmptyAcceptedResponse(): void
    {
        $response = $this->post('{"jsonrpc":"2.0","method":"notifications/cancelled"}');
        $this->assertSame(202, $response->get_status());
        $this->assertNull($response->get_data());
    }

    public function testNotificationsGetAnEmptyBodyOnTheWire(): void
    {
        // rest_do_request never reaches rest_pre_serve_request; only the
        // real serve path proves the 202 goes out body-less.
        $home = (string) \home_url('/');
        $host = (string) parse_url($home, PHP_URL_HOST)
            . (parse_url($home, PHP_URL_PORT) !== null ? ':' . parse_url($home, PHP_URL_PORT) : '');
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Host: ' . $host . "\r\n"
                . 'Authorization: Bearer ' . self::$readKey . "\r\n"
                . 'Content-Type: application/json' . "\r\n"
                . 'Accept: application/json, text/event-stream' . "\r\n"
                . 'MCP-Protocol-Version: 2026-07-28' . "\r\n"
                . 'Mcp-Method: notifications/cancelled' . "\r\n",
            'content' => '{"jsonrpc":"2.0","method":"notifications/cancelled"}',
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $body = @file_get_contents(
            'http://wordpress/index.php?rest_route=/hbook-ai/v1/mcp',
            false,
            $context
        );
        if ($body === false) {
            $this->markTestSkipped('wordpress container not reachable over HTTP from the test container');
        }
        $this->assertStringContainsString('202', (string) ($http_response_header[0] ?? ''));
        $this->assertSame('', $body);
    }

    public function testToolSchemasMatchTheRegisteredRestArguments(): void
    {
        // Drift guard: every non-header tool property must be a real REST
        // argument of the route the tool dispatches to.
        $routes = (array) rest_get_server()->get_routes();
        foreach ((new \HBookAiApi\McpToolRegistry())->entries() as $entry) {
            $candidates = [
                str_replace(['{id}', '{reference}'], ['1', 'AB12'], (string) $entry['route']),
                str_replace(['{id}', '{reference}'], ['qt_' . str_repeat('a', 32), 'AB12'], (string) $entry['route']),
            ];
            $matched = null;
            foreach ($candidates as $url) {
                foreach ($routes as $pattern => $handlers) {
                    if (preg_match('@^' . $pattern . '$@', $url)) {
                        $matched = (array) $handlers;
                        break 2;
                    }
                }
            }
            $this->assertNotNull($matched, 'no REST route matches ' . $entry['name']);
            $argNames = array_keys((array) ($matched[0]['args'] ?? []));
            $headerParams = array_keys((array) $entry['header_params']);
            foreach (array_keys((array) $entry['properties']) as $name) {
                if (in_array($name, $headerParams, true)) {
                    continue;
                }
                $this->assertContains($name, $argNames, $entry['name'] . ': unknown REST argument ' . $name);
            }
            foreach ((array) $entry['path_params'] as $name) {
                $this->assertContains($name, $argNames, $entry['name'] . ': unknown path argument ' . $name);
            }
        }
    }

    public function testMalformedJsonIsAParseError(): void
    {
        $response = $this->post('{not json');
        $this->assertSame(400, $response->get_status());
        $this->assertSame(-32700, (int) $this->errorOf($response)['code']);
    }

    public function testOversizedBodiesAreRejected(): void
    {
        $response = $this->post(str_repeat('x', 70000));
        $this->assertSame(413, $response->get_status());
    }

    public function testGetIsMethodNotAllowed(): void
    {
        $request = new \WP_REST_Request('GET', '/hbook-ai/v1/mcp');
        $request->set_header('authorization', 'Bearer ' . self::$readKey);
        $response = rest_do_request($request);
        $this->assertSame(405, $response->get_status());
    }

    public function testDeleteIsMethodNotAllowed(): void
    {
        $request = new \WP_REST_Request('DELETE', '/hbook-ai/v1/mcp');
        $request->set_header('authorization', 'Bearer ' . self::$readKey);
        $response = rest_do_request($request);
        $this->assertSame(405, $response->get_status());
    }
}
