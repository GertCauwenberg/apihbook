<?php
/**
 * Differential test: API availability vs the HBook website pipeline.
 *
 * For every fixture and stay, compares the set of accommodations the API
 * reports available against HBook's own bookable set (HbAvailableAccom via
 * reflection) further gated by priceability — the exact website semantics
 * (docs/phase-0/04, brief v2 §5.1).
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\AvailabilityService;
use HBookAiApi\HBookBridge;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AvailabilityDifferentialTest extends TestCase
{
    private static ?FixtureBuilder $builder = null;

    public static function setUpBeforeClass(): void
    {
        self::$builder = new FixtureBuilder();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fixtureProvider(): array
    {
        $cases = [];
        foreach (array_keys(FixtureMatrix::all()) as $name) {
            $cases[$name] = [$name];
        }
        return $cases;
    }

    #[DataProvider('fixtureProvider')]
    public function testAvailabilityMatchesWebsite(string $fixtureName): void
    {
        $spec = FixtureMatrix::all()[$fixtureName];
        $built = self::$builder->build($spec);

        $bridge = new HBookBridge();
        $service = new AvailabilityService($bridge);

        foreach (($spec['stays'] ?? []) as $i => $stay) {
            $adults = (int) $stay['adults'];
            $children = (int) $stay['children'];
            $checkIn = $stay['check_in'];
            $checkOut = $stay['check_out'];

            $api = $service->search([
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'adults' => $adults,
                'children' => $children,
            ]);

            $apiAvailable = [];
            foreach ($api['results'] as $row) {
                if ($row['available']) {
                    $apiAvailable[] = (int) $row['accommodation_id'];
                }
            }
            sort($apiAvailable);

            // Website semantics: HBook's bookable set, further gated by
            // successful price computation during rendering.
            $website = [];
            foreach (Oracles::websiteBookableIds($adults, $children, $checkIn, $checkOut) as $accomId) {
                $prices = $bridge->getAccomPrice($accomId, $checkIn, $checkOut, $adults, $children);
                if (!empty($prices['success'])) {
                    $website[] = $accomId;
                }
            }
            sort($website);

            $this->assertSame(
                $website,
                $apiAvailable,
                "fixture {$fixtureName} stay #{$i} ({$checkIn}..{$checkOut}, "
                . "{$adults}+{$children}): API availability diverges from website"
            );
        }
    }

    /**
     * Per-accommodation parity of the clean-room BookabilityRules evaluator
     * against HBook's private accom_observes_opening_and_rules.
     */
    #[DataProvider('fixtureProvider')]
    public function testBookabilityRulesMatchWebsite(string $fixtureName): void
    {
        $spec = FixtureMatrix::all()[$fixtureName];
        $built = self::$builder->build($spec);

        $bridge = new HBookBridge();
        $evaluator = new \HBookAiApi\BookabilityRules(
            fn (string $date) => $bridge->getSeason($date)
        );

        foreach (($spec['stays'] ?? []) as $i => $stay) {
            $checkIn = $stay['check_in'];
            $checkOut = $stay['check_out'];
            foreach ($built['resolved_accom_ids'] as $accomId) {
                $ours = $evaluator->isBookable(
                    $bridge->getBookabilityMeta($accomId),
                    $bridge->getBookingRules($accomId),
                    $checkIn,
                    $checkOut
                );
                $theirs = Oracles::websiteBookable($accomId, $checkIn, $checkOut);
                $this->assertSame(
                    $theirs,
                    $ours,
                    "fixture {$fixtureName} stay #{$i}: bookability diverges for "
                    . "accommodation {$accomId} ({$checkIn}..{$checkOut}); "
                    . "website=" . var_export($theirs, true)
                );
            }
        }
    }
}
