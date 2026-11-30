<?php
/**
 * Differential tests for REST index self-documentation (Phase 2 follow-up).
 *
 * Every endpoint declares its argument schema so GET /hbook-ai/v1 (and
 * OPTIONS) describe the API accurately and Phase 3 can derive MCP tool
 * schemas from it. The schemas are documentation-only: no validate_callback,
 * no sanitize_callback, no required flags — enforcement stays in the
 * validation layer so error responses keep the stable code + details[]
 * envelope (brief v2 §6).
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use PHPUnit\Framework\TestCase;

final class RouteSchemaDifferentialTest extends TestCase
{
    /**
     * @return array<string, array<string, mixed>> route => registered handlers
     */
    private static function routes(): array
    {
        return (array) rest_get_server()->get_routes();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function handlersFor(string $route): array
    {
        $routes = self::routes();
        $this->assertArrayHasKey($route, $routes);
        return array_values((array) $routes[$route]);
    }

    public function testEveryEndpointDeclaresItsArguments(): void
    {
        $expected = [
            '/hbook-ai/v1/accommodations' => ['page', 'per_page', 'lang'],
            '/hbook-ai/v1/accommodations/(?P<id>\d+)' => ['id', 'lang'],
            '/hbook-ai/v1/availability' => ['check_in', 'check_out', 'adults', 'children', 'lang'],
            '/hbook-ai/v1/price' => ['accommodation_id', 'check_in', 'check_out', 'adults', 'children', 'options', 'coupon_code'],
            '/hbook-ai/v1/coupons/validate' => ['coupon_code', 'accommodation_id', 'check_in', 'check_out'],
            '/hbook-ai/v1/quotes' => ['accommodation_id', 'check_in', 'check_out', 'adults', 'children', 'options', 'coupon_code', 'lang'],
            '/hbook-ai/v1/quotes/(?P<id>qt_[0-9a-f]{32})' => ['id'],
            '/hbook-ai/v1/reservations' => ['quote_id', 'idempotency_key', 'guest_approved', 'guest'],
            '/hbook-ai/v1/reservations/(?P<reference>[A-Za-z0-9]{4,16})' => ['reference'],
            '/hbook-ai/v1/customer-fields' => [],
            '/hbook-ai/v1/languages' => [],
        ];
        foreach ($expected as $route => $argNames) {
            $handlers = $this->handlersFor($route);
            foreach ($handlers as $handler) {
                $this->assertSame(
                    $argNames,
                    array_keys((array) ($handler['args'] ?? [])),
                    "args of {$route}"
                );
            }
        }
    }

    public function testSchemasAreDocumentationOnly(): void
    {
        foreach (array_keys(self::routes()) as $route) {
            if (strpos($route, '/hbook-ai/v1') !== 0) {
                continue;
            }
            foreach ($this->handlersFor($route) as $handler) {
                foreach ((array) ($handler['args'] ?? []) as $name => $arg) {
                    $this->assertArrayNotHasKey('validate_callback', $arg, "{$route} arg {$name}");
                    $this->assertArrayNotHasKey('sanitize_callback', $arg, "{$route} arg {$name}");
                    $this->assertNotSame(true, $arg['required'] ?? false, "{$route} arg {$name}");
                }
            }
        }
    }

    public function testNamespaceIndexCarriesArgumentSchemas(): void
    {
        // The exact view the API consumer sees: GET /wp-json/hbook-ai/v1
        // returns {"namespace", "routes": {<route>: {endpoints: [{args}]}}}.
        $response = rest_do_request(new \WP_REST_Request('GET', '/hbook-ai/v1'));
        $this->assertSame(200, $response->get_status());
        $data = (array) $response->get_data();
        $routes = (array) ($data['routes'] ?? $data);

        $this->assertArrayHasKey('/hbook-ai/v1/quotes', $routes);
        $endpoints = (array) $routes['/hbook-ai/v1/quotes']['endpoints'];
        $this->assertNotEmpty($endpoints);
        $args = (array) $endpoints[0]['args'];
        $this->assertSame(
            ['accommodation_id', 'check_in', 'check_out', 'adults', 'children', 'options', 'coupon_code', 'lang'],
            array_keys($args)
        );
        $this->assertSame('integer', $args['accommodation_id']['type']);
        $this->assertSame('date', $args['check_in']['format']);
        $this->assertNotEmpty((string) $args['accommodation_id']['description']);

        // Nested schemas survive the index rendering (Phase 3 input modeling).
        $guest = (array) ((array) ((array) $routes['/hbook-ai/v1/reservations']['endpoints'])[0]['args'])['guest'];
        $this->assertSame('object', $guest['type']);
        $this->assertArrayHasKey('email', (array) $guest['properties']);
    }
}
