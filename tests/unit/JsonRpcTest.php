<?php
/**
 * Unit tests for the JSON-RPC 2.0 message layer of the MCP endpoint
 * (MCP 2026-07-28: single message per POST, no batches, ids are
 * string|integer and never null).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\JsonRpc;
use PHPUnit\Framework\TestCase;

final class JsonRpcTest extends TestCase
{
    // ------------------------------------------------------------------
    // decode
    // ------------------------------------------------------------------

    public function testDecodeReturnsTheJsonObject(): void
    {
        $decoded = JsonRpc::decode('{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        $this->assertInstanceOf(\stdClass::class, $decoded);
        $this->assertSame('tools/list', $decoded->method);
    }

    public function testDecodeRejectsMalformedJson(): void
    {
        $this->assertNull(JsonRpc::decode('{oops'));
        $this->assertNull(JsonRpc::decode(''));
    }

    public function testEmptyBodiesAlwaysParseAsParseErrors(): void
    {
        // No dependence on ambient json_last_error() state: the same input
        // yields the same stable code whatever happened before.
        json_decode('["cleared"]');
        $first = JsonRpc::parse(JsonRpc::decode(''));
        json_decode('{still cleared');
        $second = JsonRpc::parse(JsonRpc::decode(''));
        $this->assertSame(JsonRpc::PARSE_ERROR, $first['error']['code']);
        $this->assertSame(JsonRpc::PARSE_ERROR, $second['error']['code']);
    }

    public function testDecodeEnforcesDepthLimit(): void
    {
        $deep = str_repeat('{"a":', 40) . '1' . str_repeat('}', 40);
        $this->assertNull(JsonRpc::decode($deep));
    }

    // ------------------------------------------------------------------
    // parse
    // ------------------------------------------------------------------

    public function testParsesARequest(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode(
            '{"jsonrpc":"2.0","id":"r1","method":"tools/call","params":{"name":"get_languages"}}'
        ));
        $this->assertSame('request', $parsed['type']);
        $this->assertSame('r1', $parsed['id']);
        $this->assertSame('tools/call', $parsed['method']);
        $this->assertInstanceOf(\stdClass::class, $parsed['params']);
    }

    public function testParsesANotification(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode(
            '{"jsonrpc":"2.0","method":"notifications/whatever"}'
        ));
        $this->assertSame('notification', $parsed['type']);
        $this->assertNull($parsed['id']);
    }

    public function testRejectsWrongJsonRpcVersion(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode('{"jsonrpc":"1.0","id":1,"method":"x"}'));
        $this->assertSame('invalid', $parsed['type']);
        $this->assertSame(JsonRpc::INVALID_REQUEST, $parsed['error']['code']);
    }

    public function testRejectsNullId(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode('{"jsonrpc":"2.0","id":null,"method":"x"}'));
        $this->assertSame('invalid', $parsed['type']);
        $this->assertSame(JsonRpc::INVALID_REQUEST, $parsed['error']['code']);
    }

    public function testRejectsNonIntegerIds(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode('{"jsonrpc":"2.0","id":1.5,"method":"x"}'));
        $this->assertSame('invalid', $parsed['type']);
    }

    public function testRejectsMissingMethod(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode('{"jsonrpc":"2.0","id":1}'));
        $this->assertSame('invalid', $parsed['type']);
    }

    public function testRejectsNonObjectParams(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode('{"jsonrpc":"2.0","id":1,"method":"x","params":[1]}'));
        $this->assertSame('invalid', $parsed['type']);
        $this->assertSame(JsonRpc::INVALID_REQUEST, $parsed['error']['code']);
    }

    public function testRejectsExplicitNullParams(): void
    {
        $parsed = JsonRpc::parse(JsonRpc::decode('{"jsonrpc":"2.0","id":1,"method":"x","params":null}'));
        $this->assertSame('invalid', $parsed['type']);
        $this->assertSame(JsonRpc::INVALID_REQUEST, $parsed['error']['code']);
    }

    public function testRejectsBatchesAndScalars(): void
    {
        $batch = JsonRpc::parse(JsonRpc::decode('[{"jsonrpc":"2.0","id":1,"method":"x"}]'));
        $this->assertSame('invalid', $batch['type']);
        $this->assertStringContainsString('batch', (string) $batch['error']['message']);

        $scalar = JsonRpc::parse(JsonRpc::decode('42'));
        $this->assertSame('invalid', $scalar['type']);
    }

    // ------------------------------------------------------------------
    // builders
    // ------------------------------------------------------------------

    public function testResponseBuilder(): void
    {
        $this->assertSame(
            ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['resultType' => 'complete']],
            JsonRpc::response(7, ['resultType' => 'complete'])
        );
    }

    public function testErrorBuilderOmitsEmptyData(): void
    {
        $this->assertSame(
            ['jsonrpc' => '2.0', 'id' => 7, 'error' => ['code' => -32601, 'message' => 'nope']],
            JsonRpc::error(7, JsonRpc::METHOD_NOT_FOUND, 'nope')
        );
    }

    public function testErrorBuilderKeepsData(): void
    {
        $error = JsonRpc::error(7, -32022, 'Unsupported protocol version', ['supported' => ['2026-07-28']]);
        $this->assertSame(['supported' => ['2026-07-28']], $error['error']['data']);
    }

    public function testErrorBuilderToleratesUnreadableId(): void
    {
        $error = JsonRpc::error(null, JsonRpc::PARSE_ERROR, 'Parse error');
        $this->assertNull($error['id']);
    }

    // ------------------------------------------------------------------
    // Mcp-Name value encoding (base64 sentinel)
    // ------------------------------------------------------------------

    public function testHeaderValuePassesThroughPlainValues(): void
    {
        $this->assertSame('get_languages', JsonRpc::decodeHeaderValue('get_languages'));
    }

    public function testHeaderValueDecodesTheBase64Sentinel(): void
    {
        $this->assertSame('Hello, 世界', JsonRpc::decodeHeaderValue('=?base64?SGVsbG8sIOS4lueVjA==?='));
    }

    public function testHeaderValueDecodesSentinelLookingPlainValues(): void
    {
        $encoded = '=?base64?' . base64_encode('=?base64?literal?=') . '?=';
        $this->assertSame('=?base64?literal?=', JsonRpc::decodeHeaderValue($encoded));
    }

    public function testHeaderValueRejectsBrokenSentinelPayloads(): void
    {
        $this->assertSame('', JsonRpc::decodeHeaderValue('=?base64?not-base64!!?='));
    }
}
