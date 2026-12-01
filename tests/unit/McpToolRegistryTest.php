<?php
/**
 * Unit tests for the MCP tool registry: the tool catalogue exposed over
 * tools/list, its scope filtering, and the mapping of tool calls onto the
 * REST routes (thin-layer dispatch).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use HBookAiApi\McpToolRegistry;
use PHPUnit\Framework\TestCase;

final class McpToolRegistryTest extends TestCase
{
    private static function registry(): McpToolRegistry
    {
        return new McpToolRegistry();
    }

    public function testToolsCoverTheWholeRestApiInStableOrder(): void
    {
        $names = array_map(
            static fn (array $tool): string => (string) $tool['name'],
            self::registry()->tools([ApiKeyAuth::SCOPE_READ, ApiKeyAuth::SCOPE_QUOTE, ApiKeyAuth::SCOPE_BOOK])
        );
        $this->assertSame([
            'list_accommodations',
            'get_accommodation',
            'check_availability',
            'calculate_price',
            'validate_coupon',
            'get_languages',
            'get_customer_fields',
            'get_reservation',
            'create_quote',
            'get_quote',
            'create_reservation',
        ], $names);
    }

    public function testToolNamesFollowTheMcpNamingRules(): void
    {
        foreach (self::registry()->tools([ApiKeyAuth::SCOPE_READ]) as $tool) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.-]{1,128}$/', (string) $tool['name']);
        }
    }

    public function testToolsAreFilteredByKeyScopes(): void
    {
        // Catalog tools are public (no scope required); the rest follow
        // the key scopes exactly.
        $read = self::registry()->tools([ApiKeyAuth::SCOPE_READ]);
        $this->assertCount(8, $read);
        foreach ($read as $tool) {
            $this->assertNotSame('create_reservation', $tool['name']);
        }

        $booking = self::registry()->tools([ApiKeyAuth::SCOPE_BOOK]);
        $this->assertSame(
            ['list_accommodations', 'get_accommodation', 'get_languages', 'get_customer_fields', 'create_reservation'],
            array_column($booking, 'name')
        );

        $quoting = self::registry()->tools([ApiKeyAuth::SCOPE_QUOTE]);
        $this->assertSame(
            ['list_accommodations', 'get_accommodation', 'get_languages', 'get_customer_fields', 'create_quote', 'get_quote'],
            array_column($quoting, 'name')
        );
    }

    public function testCatalogToolsNeedNoScope(): void
    {
        // The catalog mirrors the public REST routes: any caller sees it.
        $this->assertSame(
            ['list_accommodations', 'get_accommodation', 'get_languages', 'get_customer_fields'],
            array_column(self::registry()->tools([]), 'name')
        );
    }

    public function testInputSchemasAreDerivedFromTheRestArgumentSchemas(): void
    {
        $tools = [];
        foreach (self::registry()->tools([ApiKeyAuth::SCOPE_READ]) as $tool) {
            $tools[$tool['name']] = $tool;
        }

        $schema = $tools['check_availability']['inputSchema'];
        $this->assertSame('object', $schema['type']);
        $this->assertSame(['check_in', 'check_out', 'adults', 'children', 'lang'], array_keys($schema['properties']));
        $this->assertSame(['check_in', 'check_out', 'adults', 'children'], $schema['required']);
        $this->assertSame('string', $schema['properties']['check_in']['type']);
        $this->assertSame('date', $schema['properties']['check_in']['format']);
        $this->assertFalse($schema['additionalProperties']);
    }

    public function testParameterlessToolsTakeOnlyEmptyObjects(): void
    {
        $tools = [];
        foreach (self::registry()->tools([ApiKeyAuth::SCOPE_READ]) as $tool) {
            $tools[$tool['name']] = $tool;
        }
        $this->assertSame(
            ['type' => 'object', 'additionalProperties' => false],
            $tools['get_languages']['inputSchema']
        );
    }

    public function testGetReservationExposesTheReservationTokenArgument(): void
    {
        $tools = [];
        foreach (self::registry()->tools([ApiKeyAuth::SCOPE_READ]) as $tool) {
            $tools[$tool['name']] = $tool;
        }
        $schema = $tools['get_reservation']['inputSchema'];
        $this->assertSame(['reference', 'reservation_token'], array_keys($schema['properties']));
        $this->assertSame(['reference', 'reservation_token'], $schema['required']);
    }

    public function testEveryToolDescribesItself(): void
    {
        foreach (self::registry()->tools([ApiKeyAuth::SCOPE_READ, ApiKeyAuth::SCOPE_QUOTE, ApiKeyAuth::SCOPE_BOOK]) as $tool) {
            $this->assertNotSame('', trim((string) $tool['description']), (string) $tool['name']);
        }
    }

    // ------------------------------------------------------------------
    // Tool call -> REST request mapping
    // ------------------------------------------------------------------

    public function testMapsBodyArgumentsOntoTheRestRoute(): void
    {
        $request = self::registry()->requestFor('check_availability', [
            'check_in' => '2027-03-01',
            'check_out' => '2027-03-04',
            'adults' => 2,
            'children' => 0,
            'lang' => 'fr',
        ]);
        $this->assertSame('POST', $request['method']);
        $this->assertSame('/hbook-ai/v1/availability', $request['url']);
        $this->assertSame(
            ['check_in' => '2027-03-01', 'check_out' => '2027-03-04', 'adults' => 2, 'children' => 0, 'lang' => 'fr'],
            $request['params']
        );
        $this->assertSame([], $request['headers']);
    }

    public function testInterpolatesPathParametersIntoTheUrl(): void
    {
        $request = self::registry()->requestFor('get_accommodation', ['id' => 42, 'lang' => 'en']);
        $this->assertSame('GET', $request['method']);
        $this->assertSame('/hbook-ai/v1/accommodations/42', $request['url']);
        $this->assertSame(['lang' => 'en'], $request['params']);

        $quote = self::registry()->requestFor('get_quote', ['id' => 'qt_' . str_repeat('a', 32)]);
        $this->assertSame('/hbook-ai/v1/quotes/qt_' . str_repeat('a', 32), $quote['url']);
    }

    public function testMapsTheReservationTokenOntoItsHeader(): void
    {
        $request = self::registry()->requestFor('get_reservation', [
            'reference' => 'AB12CD',
            'reservation_token' => 'tok_secret',
        ]);
        $this->assertSame('GET', $request['method']);
        $this->assertSame('/hbook-ai/v1/reservations/AB12CD', $request['url']);
        $this->assertSame(['x-reservation-token' => 'tok_secret'], $request['headers']);
        $this->assertSame([], $request['params']);
    }

    public function testMissingPathParametersAreRejected(): void
    {
        $this->assertNull(self::registry()->requestFor('get_accommodation', ['lang' => 'en']));
    }

    public function testBooleanAndFractionalPathParametersAreRejected(): void
    {
        $this->assertNull(self::registry()->requestFor('get_accommodation', ['id' => true]));
        $this->assertNull(self::registry()->requestFor('get_accommodation', ['id' => 3.7]));
        // Whole floats from JSON (42.0) are fine.
        $request = self::registry()->requestFor('get_accommodation', ['id' => 42.0]);
        $this->assertSame('/hbook-ai/v1/accommodations/42', $request['url']);
    }

    public function testControlCharactersInHeaderValuesAreRejected(): void
    {
        $this->assertNull(self::registry()->requestFor('get_reservation', [
            'reference' => 'AB12CD',
            'reservation_token' => "tok\r\nX-Injected: 1",
        ]));
    }

    public function testUnknownToolsAreRejected(): void
    {
        $this->assertNull(self::registry()->requestFor('drop_tables', []));
    }
}
