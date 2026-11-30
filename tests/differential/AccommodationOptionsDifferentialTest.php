<?php
/**
 * Differential tests for option/choice-id discovery on GET /accommodations/{id}
 * (the Phase 2 follow-up closing the "options not discoverable" gap).
 *
 * Acceptance: a client that only knows the API can learn valid option and
 * choice ids from the details endpoint and use them in /price — producing
 * the same totals the website composition shows (Oracles::websiteTotals).
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use PHPUnit\Framework\TestCase;

final class AccommodationOptionsDifferentialTest extends TestCase
{
    private static string $readKey = '';
    private static int $accomId = 0;

    public static function setUpBeforeClass(): void
    {
        // Quantity options (Breakfast, Parking) plus a multiple-choice one
        // (Pickup: Airport/Station) — the full discovery matrix.
        $spec = FixtureMatrix::all()['option_quantity'];
        $spec['extras'][] = [
            'name' => 'Pickup',
            'amount' => 0,
            'choice_type' => 'multiple',
            'apply_to_type' => 'per-accom',
            'choices' => [
                ['name' => 'Airport', 'amount' => 30],
                ['name' => 'Station', 'amount' => 20],
            ],
        ];
        $built = (new FixtureBuilder())->build($spec);
        self::$accomId = (int) $built['resolved_accom_ids'][0];
        self::$readKey = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ], 'options-discovery');
    }

    /**
     * @param array<string, mixed> $params
     */
    private function call(string $method, string $route, array $params = []): object
    {
        $request = new \WP_REST_Request($method, '/hbook-ai/v1' . $route);
        foreach ($params as $name => $value) {
            $request->set_param($name, $value);
        }
        $request->set_header('authorization', 'Bearer ' . self::$readKey);
        return rest_do_request($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function details(): array
    {
        $response = $this->call('GET', '/accommodations/' . self::$accomId);
        $this->assertSame(200, $response->get_status());
        return (array) $response->get_data();
    }

    /**
     * @param array<string, mixed> $details
     * @return array<string, array<string, mixed>>
     */
    private static function byName(array $details): array
    {
        $map = [];
        foreach ((array) ($details['options'] ?? []) as $option) {
            $map[(string) $option['name']] = (array) $option;
        }
        return $map;
    }

    public function testDetailsExposeConfiguredExtras(): void
    {
        $details = $this->details();
        $this->assertArrayHasKey('options', $details);
        $options = self::byName($details);
        $this->assertEqualsCanonicalizing(['Breakfast', 'Parking', 'Pickup'], array_keys($options));

        $breakfast = $options['Breakfast'];
        $this->assertSame('quantity', $breakfast['apply_to_type']);
        $this->assertSame('single', $breakfast['choice_type']);
        $this->assertSame(12.0, (float) $breakfast['amount']);
        $this->assertIsInt($breakfast['id']);
        $this->assertGreaterThan(0, $breakfast['id']);

        $parking = $options['Parking'];
        $this->assertSame('quantity-per-day', $parking['apply_to_type']);

        $pickup = $options['Pickup'];
        $this->assertSame('multiple', $pickup['choice_type']);
        $choices = array_column((array) $pickup['choices'], null, 'name');
        $this->assertEqualsCanonicalizing(['Airport', 'Station'], array_keys($choices));
        $this->assertSame(30.0, (float) $choices['Airport']['amount']);
        $this->assertSame(20.0, (float) $choices['Station']['amount']);
        $this->assertIsInt($choices['Station']['id']);
    }

    public function testListStaysLight(): void
    {
        $response = $this->call('GET', '/accommodations');
        $this->assertSame(200, $response->get_status());
        $items = (array) ((array) $response->get_data())['items'];
        $this->assertNotEmpty($items);
        $this->assertArrayNotHasKey('options', $items[0]);
    }

    public function testDiscoveredIdsPriceLikeTheWebsite(): void
    {
        $details = $this->details();
        $options = self::byName($details);
        $breakfastId = (int) $options['Breakfast']['id'];
        $pickupId = (int) $options['Pickup']['id'];
        $stationId = 0;
        foreach ((array) $options['Pickup']['choices'] as $choice) {
            if ((string) $choice['name'] === 'Station') {
                $stationId = (int) $choice['id'];
            }
        }
        $this->assertGreaterThan(0, $stationId);

        // The acceptance round trip: ids learned ONLY from the API.
        $checkIn = '2027-04-05';
        $checkOut = '2027-04-08';
        $apiOptions = [
            ['option_id' => $breakfastId, 'quantity' => 2],
            ['option_id' => $pickupId, 'choice_id' => $stationId],
        ];
        $response = $this->call('POST', '/price', [
            'accommodation_id' => self::$accomId,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => 2,
            'children' => 0,
            'options' => $apiOptions,
        ]);
        $this->assertSame(200, $response->get_status());
        $quote = (array) $response->get_data();

        // The same ids in the $_POST shape the website summary reads.
        $website = Oracles::websiteTotals(
            self::$accomId,
            $checkIn,
            $checkOut,
            2,
            0,
            [
                'hb-option-' . $breakfastId . '-multi-accom-1' => 2,
                'hb-option-' . $pickupId . '-multi-accom-1' => $stationId,
            ]
        );
        $this->assertNotNull($website, 'website summary priced the stay with the discovered ids');

        $this->assertEqualsWithDelta((float) $website['total'], (float) $quote['amount_to_pay'], 0.01);
        $this->assertEqualsWithDelta((float) $website['deposit'], (float) $quote['deposit'], 0.01);
        // And the options actually changed the price vs the plain stay.
        $this->assertGreaterThan(300.0, (float) $quote['total']);
    }

    public function testUnknownOptionIdsAreRejected(): void
    {
        $response = $this->call('POST', '/price', [
            'accommodation_id' => self::$accomId,
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'adults' => 2,
            'children' => 0,
            'options' => [['option_id' => 999999, 'quantity' => 1]],
        ]);
        // Handler WP_Errors surface in either dispatch shape
        // (WP_Error or an error-shaped response body).
        if ($response instanceof \WP_Error) {
            $data = (array) $response->get_error_data();
            $status = (int) ($data['status'] ?? 0);
        } else {
            $body = (array) $response->get_data();
            $status = (int) (((array) ($body['data'] ?? []))['status'] ?? $response->get_status());
        }
        $this->assertSame(422, $status);
    }
}
