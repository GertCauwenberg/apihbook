<?php
/**
 * Differential test: the REST layer end-to-end through WordPress routing.
 *
 * Covers the security-critical surface (permission callbacks, error codes,
 * validation mapping) and the /price bookability gate (docs/phase-0/04 §4.2),
 * which service-level tests cannot reach.
 *
 * Error shape note: WordPress REST dispatches encode handler/permission
 * WP_Errors as WP_REST_Response objects carrying {code, message, data} —
 * the documented error envelope (class-rest-controller.php header).
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use PHPUnit\Framework\TestCase;

final class RestApiDifferentialTest extends TestCase
{
    private static ?FixtureBuilder $builder = null;
    private static string $apiKey = '';
    private static int $accomId = 0;

    /**
     * One fixture for the whole suite: the REST controller caches
     * HbPriceCalc (a rates snapshot) per request-dispatch, so rebuilding
     * fixture state mid-suite would price against stale data. The fixture
     * covers every case via request variation: a minimum-stay-3 rule and a
     * season limited to 2027.
     */
    public static function setUpBeforeClass(): void
    {
        $spec = FixtureMatrix::all()['single_season_flat_rate'];
        $spec['booking_rules'] = [[
            'type' => 'minimum_stay',
            'minimum_stay' => 3,
        ]];
        self::$builder = new FixtureBuilder();
        self::$builder->build($spec);
        self::$apiKey = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ]);
        $posts = get_posts([
            'post_type' => 'hb_accommodation',
            'post_status' => 'publish',
            'numberposts' => 1,
            'orderby' => 'ID',
            'order' => 'ASC',
        ]);
        self::$accomId = $posts ? (int) $posts[0]->ID : 0;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function call(string $method, string $route, array $params = [], ?string $key = null): object
    {
        $request = new \WP_REST_Request($method, '/hbook-ai/v1' . $route);
        foreach ($params as $name => $value) {
            $request->set_param($name, $value);
        }
        if ($key !== null) {
            $request->set_header('authorization', 'Bearer ' . $key);
        }
        return rest_do_request($request);
    }

    /**
     * Normalize the two shapes WordPress error dispatch can take.
     *
     * @return array{code: string, status: int, details: list<string>}|null
     */
    private function errorFrom(object $response): ?array
    {
        if ($response instanceof \WP_Error) {
            $data = (array) $response->get_error_data();
            return [
                'code' => (string) $response->get_error_code(),
                'status' => (int) ($data['status'] ?? 0),
                'details' => array_values((array) ($data['details'] ?? [])),
            ];
        }
        $data = $response->get_data();
        if (is_array($data) && isset($data['code'], $data['message'])) {
            $inner = (array) ($data['data'] ?? []);
            return [
                'code' => (string) $data['code'],
                'status' => (int) ($inner['status'] ?? $response->get_status()),
                'details' => array_values((array) ($inner['details'] ?? [])),
            ];
        }
        return null;
    }

    public function testMissingKeyIsRejectedWith401(): void
    {
        // /price stays behind the read scope; the catalog is public.
        $error = $this->errorFrom($this->call('POST', '/price'));
        $this->assertNotNull($error);
        $this->assertSame('hbook_ai_unauthorized', $error['code']);
        $this->assertSame(401, $error['status']);
    }

    public function testInvalidKeyIsRejected(): void
    {
        $error = $this->errorFrom($this->call('POST', '/price', [], 'hai_bogus'));
        $this->assertNotNull($error);
        $this->assertSame('hbook_ai_unauthorized', $error['code']);
        $this->assertSame(401, $error['status']);
    }

    public function testCatalogIsPubliclyReadableWithoutAKey(): void
    {
        // Discovery crawlers and guests arrive without credentials; the
        // catalog is already public on the site itself (via HBook's UI).
        $list = $this->call('GET', '/accommodations');
        $this->assertNull($this->errorFrom($list));
        $data = (array) $list->get_data();
        $this->assertArrayHasKey('items', $data);
        $this->assertNotEmpty((array) $data['items']);

        $single = $this->call('GET', '/accommodations/' . self::$accomId);
        $this->assertNull($this->errorFrom($single));

        $this->assertNull($this->errorFrom($this->call('GET', '/languages')));
        $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields')));
    }

    public function testPublicRoutesIgnoreInvalidKeys(): void
    {
        // A bad credential must not shadow public access.
        $response = $this->call('GET', '/accommodations', [], 'hai_bogus');
        $this->assertNull($this->errorFrom($response));
    }

    public function testListAccommodationsReturnsItems(): void
    {
        $response = $this->call('GET', '/accommodations', [], self::$apiKey);
        $this->assertNull($this->errorFrom($response));
        $data = $response->get_data();
        $this->assertNotEmpty($data['items']);
        $this->assertArrayHasKey('total', $data);
    }

    public function testUnknownAccommodationIs404WithStableCode(): void
    {
        $error = $this->errorFrom($this->call('GET', '/accommodations/999999', [], self::$apiKey));
        $this->assertNotNull($error);
        $this->assertSame('not_found', $error['code']);
        $this->assertSame(404, $error['status']);
    }

    public function testMalformedDatesRejectedWithStableCodes(): void
    {
        $error = $this->errorFrom($this->call('POST', '/price', [
            'accommodation_id' => 1,
            'check_in' => 'not-a-date',
            'check_out' => '2027-04-08',
            'adults' => 2,
            'children' => 0,
        ], self::$apiKey));
        $this->assertNotNull($error);
        $this->assertSame(400, $error['status']);
        $this->assertContains('invalid_date_format', $error['details']);
    }

    public function testPriceRuleViolationReturns422(): void
    {
        // Minimum-stay-3 fixture: a 2-night stay must be rejected even though
        // HBook's get_price() would return a number (docs/phase-0/04 §4.2).
        $error = $this->errorFrom($this->call('POST', '/price', [
            'accommodation_id' => self::$accomId,
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-07',
            'adults' => 2,
            'children' => 0,
        ], self::$apiKey));
        $this->assertNotNull($error);
        $this->assertSame('rule_violation', $error['code']);
        $this->assertSame(422, $error['status']);
    }

    public function testPriceUnpriceableStayReturns422(): void
    {
        // The fixture season covers 2027 only: a 2028 stay is bookable
        // (min-stay rule satisfied) but has no season -> unpriceable.
        $error = $this->errorFrom($this->call('POST', '/price', [
            'accommodation_id' => self::$accomId,
            'check_in' => '2028-01-05',
            'check_out' => '2028-01-08',
            'adults' => 2,
            'children' => 0,
        ], self::$apiKey));
        $this->assertNotNull($error);
        $this->assertSame('unpriceable', $error['code']);
        $this->assertSame(422, $error['status']);
    }

    public function testPriceUnknownAccommodationReturns404(): void
    {
        // Unknown reference/id must be a 404, never a 500 from the pricing
        // primitives (brief v2 §6 error model).
        $error = $this->errorFrom($this->call('POST', '/price', [
            'accommodation_id' => 999999,
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'adults' => 2,
            'children' => 0,
        ], self::$apiKey));
        $this->assertNotNull($error);
        $this->assertSame('not_found', $error['code']);
        $this->assertSame(404, $error['status']);
    }

    public function testValidPriceRequestSucceeds(): void
    {
        $response = $this->call('POST', '/price', [
            'accommodation_id' => self::$accomId,
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'adults' => 2,
            'children' => 0,
        ], self::$apiKey);
        $this->assertNull($this->errorFrom($response));
        $data = $response->get_data();
        $this->assertSame('USD', $data['currency']);
        $this->assertGreaterThan(0, $data['total']);
    }

    public function testAvailabilityRequestSucceeds(): void
    {
        $response = $this->call('POST', '/availability', [
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'adults' => 2,
            'children' => 0,
        ], self::$apiKey);
        $this->assertNull($this->errorFrom($response));
        $data = $response->get_data();
        $this->assertNotEmpty($data['results']);
    }
}
