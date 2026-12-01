<?php
/**
 * Unit tests for the MCP protocol core (2026-07-28 stateless revision):
 * server/discover, tools/list, tools/call, per-request version + header
 * validation, and the result/error envelopes.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\JsonRpc;
use HBookAiApi\McpProtocol;
use HBookAiApi\McpToolRegistry;
use PHPUnit\Framework\TestCase;

final class McpProtocolTest extends TestCase
{
    /** @var list<array{tool: string, args: array<string, mixed>}> */
    private static array $calls = [];

    private static function protocol(?callable $executor = null): McpProtocol
    {
        self::$calls = [];
        return new McpProtocol(
            new McpToolRegistry(),
            $executor ?? static function (string $tool, array $args): array {
                self::$calls[] = ['tool' => $tool, 'args' => $args];
                return ['ok' => true, 'data' => ['fine' => true]];
            }
        );
    }

    private static function body(
        string $method,
        array $params = [],
        int|string $id = 1,
        string $version = '2026-07-28',
        bool $withMeta = true
    ): string {
        if ($withMeta) {
            $params['_meta'] = [
                'io.modelcontextprotocol/protocolVersion' => $version,
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ];
        }
        return (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => (object) $params,
        ]);
    }

    private static function headers(
        string $method,
        string $version = '2026-07-28',
        ?string $name = null
    ): array {
        $headers = ['mcp-protocol-version' => $version, 'mcp-method' => $method];
        if ($name !== null) {
            $headers['mcp-name'] = $name;
        }
        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private static function resultOf(array $response): array
    {
        return (array) ((array) $response['body'])['result'];
    }

    // ------------------------------------------------------------------
    // server/discover
    // ------------------------------------------------------------------

    public function testDiscoverAdvertisesVersionsCapabilitiesAndIdentity(): void
    {
        $response = self::protocol()->handle(
            self::body('server/discover'),
            self::headers('server/discover'),
            ['read']
        );
        $this->assertSame(200, $response['http']);
        $result = self::resultOf($response);
        $this->assertSame('complete', $result['resultType']);
        $this->assertSame(['2026-07-28'], $result['supportedVersions']);
        $this->assertArrayHasKey('tools', (array) $result['capabilities']);
        $this->assertNotEmpty((string) $result['instructions']);
        $this->assertSame(
            'api-for-hbook',
            $result['_meta']['io.modelcontextprotocol/serverInfo']['name']
        );
        $this->assertIsInt($result['ttlMs']);
        $this->assertSame('private', $result['cacheScope']);
    }

    // ------------------------------------------------------------------
    // tools/list
    // ------------------------------------------------------------------

    public function testListsToolsWithCacheHints(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/list'),
            self::headers('tools/list'),
            ['read', 'quote', 'book']
        );
        $result = self::resultOf($response);
        $this->assertSame('complete', $result['resultType']);
        $this->assertCount(11, (array) $result['tools']);
        $this->assertIsInt($result['ttlMs']);
        $this->assertSame('private', $result['cacheScope']);
    }

    public function testListIsFilteredByTheCallerScopes(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/list'),
            self::headers('tools/list'),
            ['quote']
        );
        $this->assertSame(
            [
                'list_accommodations',
                'get_accommodation',
                'get_languages',
                'get_customer_fields',
                'create_quote',
                'get_quote',
            ],
            array_column((array) self::resultOf($response)['tools'], 'name')
        );
    }

    public function testCatalogToolsNeedNoScope(): void
    {
        // The catalog mirrors the public REST routes: no scope required.
        $response = self::protocol()->handle(
            self::body('tools/list'),
            self::headers('tools/list'),
            []
        );
        $this->assertSame(
            ['list_accommodations', 'get_accommodation', 'get_languages', 'get_customer_fields'],
            array_column((array) self::resultOf($response)['tools'], 'name')
        );
    }

    public function testCatalogToolCallsNeedNoScope(): void
    {
        self::protocol()->handle(
            self::body('tools/call', ['name' => 'get_languages', 'arguments' => new \stdClass()], 5),
            self::headers('tools/call', name: 'get_languages'),
            []
        );
        $this->assertSame('get_languages', self::$calls[0]['tool']);
    }

    public function testScopedToolCallsStillNeedTheirScope(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/call', ['name' => 'check_availability', 'arguments' => new \stdClass()]),
            self::headers('tools/call', name: 'check_availability'),
            ['quote']
        );
        $this->assertSame(400, $response['http']);
        $this->assertSame(-32602, ((array) $response['body'])['error']['code']);
        $this->assertEmpty(self::$calls);
    }

    // ------------------------------------------------------------------
    // tools/call
    // ------------------------------------------------------------------

    public function testToolCallReturnsStructuredContentAndText(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/call', ['name' => 'get_languages', 'arguments' => new \stdClass()], 5),
            self::headers('tools/call', name: 'get_languages'),
            ['read']
        );
        $this->assertSame(200, $response['http']);
        $this->assertSame(5, ((array) $response['body'])['id']);
        $result = self::resultOf($response);
        $this->assertSame('complete', $result['resultType']);
        $this->assertFalse($result['isError']);
        $this->assertSame(['fine' => true], $result['structuredContent']);
        $this->assertSame(
            (string) json_encode(['fine' => true]),
            $result['content'][0]['text']
        );
        $this->assertSame(
            'api-for-hbook',
            $result['_meta']['io.modelcontextprotocol/serverInfo']['name']
        );
    }

    public function testToolCallPassesArgumentsToTheExecutor(): void
    {
        self::protocol()->handle(
            self::body('tools/call', [
                'name' => 'check_availability',
                'arguments' => ['check_in' => '2027-03-01', 'check_out' => '2027-03-04', 'adults' => 2, 'children' => 0],
            ]),
            self::headers('tools/call', name: 'check_availability'),
            ['read']
        );
        $this->assertSame('check_availability', self::$calls[0]['tool']);
        $this->assertSame('2027-03-01', self::$calls[0]['args']['check_in']);
    }

    public function testToolExecutionErrorsBecomeToolResults(): void
    {
        $response = self::protocol(static fn (): array => [
            'ok' => false,
            'code' => 'unsupported_language',
            'message' => 'Unsupported language.',
            'status' => 400,
            'details' => [],
            'extra' => ['allowed' => ['en', 'fr']],
        ])->handle(
            self::body('tools/call', ['name' => 'get_languages', 'arguments' => new \stdClass()]),
            self::headers('tools/call', name: 'get_languages'),
            ['read']
        );
        $this->assertSame(200, $response['http']);
        $result = self::resultOf($response);
        $this->assertTrue($result['isError']);
        $this->assertSame('unsupported_language', $result['structuredContent']['code']);
        $this->assertSame([], $result['structuredContent']['data']['details']);
        // Rich error payloads ride along in the envelope data.
        $this->assertSame(['en', 'fr'], $result['structuredContent']['data']['allowed']);
    }

    public function testUnknownToolIsAnInvalidParamsError(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/call', ['name' => 'drop_tables', 'arguments' => new \stdClass()]),
            self::headers('tools/call', name: 'drop_tables'),
            ['read']
        );
        $this->assertSame(400, $response['http']);
        $error = (array) ((array) $response['body'])['error'];
        $this->assertSame(-32602, $error['code']);
        $this->assertStringContainsString('drop_tables', (string) $error['message']);
    }

    public function testMissingArgumentsDefaultToEmpty(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/call', ['name' => 'get_languages']),
            self::headers('tools/call', name: 'get_languages'),
            ['read']
        );
        $this->assertSame(200, $response['http']);
        $this->assertSame([], self::$calls[0]['args']);
    }

    public function testNonObjectArgumentsAreRejected(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/call', ['name' => 'get_languages', 'arguments' => [1]]),
            self::headers('tools/call', name: 'get_languages'),
            ['read']
        );
        $this->assertSame(400, $response['http']);
        $this->assertSame(-32602, ((array) $response['body'])['error']['code']);
    }

    // ------------------------------------------------------------------
    // Lifecycle and transport validation
    // ------------------------------------------------------------------

    public function testInitializeIsRejectedNamingTheSupportedVersions(): void
    {
        $response = self::protocol()->handle(
            self::body('initialize', version: '2025-11-25', withMeta: false),
            ['mcp-protocol-version' => '2025-11-25', 'mcp-method' => 'initialize'],
            []
        );
        $this->assertSame(404, $response['http']);
        $error = (array) ((array) $response['body'])['error'];
        $this->assertSame(-32601, $error['code']);
        $this->assertSame(['2026-07-28'], $error['data']['supported']);
    }

    public function testUnknownMethodsAreNotFound(): void
    {
        $response = self::protocol()->handle(
            self::body('resources/list'),
            self::headers('resources/list'),
            ['read']
        );
        $this->assertSame(404, $response['http']);
        $this->assertSame(-32601, ((array) $response['body'])['error']['code']);
    }

    public function testMissingMetaFieldsAreInvalidParams(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/list', withMeta: false),
            self::headers('tools/list'),
            ['read']
        );
        $this->assertSame(400, $response['http']);
        $this->assertSame(-32602, ((array) $response['body'])['error']['code']);
    }

    public function testMissingHeadersAreAHeaderMismatch(): void
    {
        $response = self::protocol()->handle(self::body('tools/list'), [], ['read']);
        $this->assertSame(400, $response['http']);
        $this->assertSame(-32020, ((array) $response['body'])['error']['code']);
    }

    public function testHeaderBodyMismatchesAreAHeaderMismatch(): void
    {
        $wrongMethod = self::protocol()->handle(
            self::body('tools/list'),
            self::headers('tools/call'),
            ['read']
        );
        $this->assertSame(-32020, ((array) $wrongMethod['body'])['error']['code']);

        $wrongVersion = self::protocol()->handle(
            self::body('tools/list', version: '2026-07-28'),
            self::headers('tools/list', version: '2025-11-25'),
            ['read']
        );
        $this->assertSame(-32020, ((array) $wrongVersion['body'])['error']['code']);

        $wrongName = self::protocol()->handle(
            self::body('tools/call', ['name' => 'get_languages', 'arguments' => new \stdClass()]),
            self::headers('tools/call', name: 'get_quote'),
            ['read']
        );
        $this->assertSame(-32020, ((array) $wrongName['body'])['error']['code']);
    }

    public function testUnsupportedVersionsListWhatIsSupported(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/list', version: '2025-11-25'),
            self::headers('tools/list', version: '2025-11-25'),
            ['read']
        );
        $this->assertSame(400, $response['http']);
        $error = (array) ((array) $response['body'])['error'];
        $this->assertSame(-32022, $error['code']);
        $this->assertSame(['2026-07-28'], $error['data']['supported']);
        $this->assertSame('2025-11-25', $error['data']['requested']);
    }

    public function testBase64SentinelNameMatchesTheBodyValue(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/call', ['name' => 'get_languages', 'arguments' => new \stdClass()]),
            self::headers('tools/call', name: '=?base64?' . base64_encode('get_languages') . '?='),
            ['read']
        );
        $this->assertSame(200, $response['http']);
    }

    public function testNotificationsAreAcceptedWithoutABody(): void
    {
        $response = self::protocol()->handle(
            '{"jsonrpc":"2.0","method":"notifications/cancelled"}',
            [],
            ['read']
        );
        $this->assertSame(202, $response['http']);
        $this->assertNull($response['body']);
    }

    public function testIdlessToolCallsAreRejected(): void
    {
        // A notification must never carry side effects: an id-less
        // tools/call is rejected, not silently dropped behind a 202.
        $response = self::protocol()->handle(
            '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"get_languages","arguments":{}}}',
            [],
            ['read']
        );
        $this->assertSame(400, $response['http']);
        $this->assertSame(JsonRpc::INVALID_REQUEST, ((array) $response['body'])['error']['code']);
    }

    public function testHeaderValuesTolerateSurroundingWhitespace(): void
    {
        $response = self::protocol()->handle(
            self::body('tools/list'),
            ['mcp-protocol-version' => ' 2026-07-28', 'mcp-method' => " tools/list\t"],
            ['read']
        );
        $this->assertSame(200, $response['http']);
    }

    public function testMalformedJsonIsAParseError(): void
    {
        $response = self::protocol()->handle('{not json', [], ['read']);
        $this->assertSame(400, $response['http']);
        $this->assertSame(-32700, ((array) $response['body'])['error']['code']);
    }
}
