<?php
/**
 * Unit tests for the clean-room BookabilityRules evaluator.
 *
 * These tests encode the normative spec in docs/phase-0/04-rules-semantics.md.
 * They run on plain PHP (no WordPress); the differential harness additionally
 * verifies behavioral parity with HBook inside a WordPress install.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use DateTimeImmutable;
use HBookAiApi\BookabilityRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookabilityRulesTest extends TestCase
{
    /**
     * Season resolver: dates in April are season 2, May season 3, else none.
     */
    private static function seasonResolver(): callable
    {
        return static function (string $date) {
            if (str_starts_with($date, '2027-04')) {
                return 2;
            }
            if (str_starts_with($date, '2027-05')) {
                return 3;
            }
            return false;
        };
    }

    private static function rules(
        string $type,
        array $overrides = []
    ): array {
        $rule = array_merge([
            'type' => $type,
            'check_in_days' => '0,1,2,3,4,5,6',
            'check_out_days' => '0,1,2,3,4,5,6',
            'minimum_stay' => '-1',
            'maximum_stay' => '9999',
            'conditional_type' => 'compulsory',
            'seasons' => '',
            'all_seasons' => 1,
        ], $overrides);
        return [$rule];
    }

    private static function evaluator(): BookabilityRules
    {
        // 2027-04-01 is a Thursday (day number 3 under Mon=0..Sun=6).
        return new BookabilityRules(self::seasonResolver(), new DateTimeImmutable('2027-03-01'));
    }

    private static function emptyMeta(): array
    {
        return [
            'min_date_fixed' => '',
            'max_date_fixed' => '',
            'min_date_days' => '',
            'max_date_months' => '',
        ];
    }

    // ------------------------------------------------------------------
    // A. Fixed / relative date bounds
    // ------------------------------------------------------------------

    public function testNoMetaAndNoRulesIsBookable(): void
    {
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), [], '2027-04-05', '2027-04-10'));
    }

    #[DataProvider('fixedBoundProvider')]
    public function testFixedDateBounds(array $meta, string $ci, string $co, bool $expected): void
    {
        $this->assertSame(
            $expected,
            self::evaluator()->isBookable(array_merge(self::emptyMeta(), $meta), [], $ci, $co)
        );
    }

    public static function fixedBoundProvider(): array
    {
        return [
            'min fixed violated' => [['min_date_fixed' => '2027-04-10'], '2027-04-05', '2027-04-08', false],
            'min fixed equal passes' => [['min_date_fixed' => '2027-04-05'], '2027-04-05', '2027-04-08', true],
            'max fixed violated' => [['max_date_fixed' => '2027-04-06'], '2027-04-05', '2027-04-08', false],
            'max fixed equal passes' => [['max_date_fixed' => '2027-04-08'], '2027-04-05', '2027-04-08', true],
            'min and max both ok' => [
                ['min_date_fixed' => '2027-04-01', 'max_date_fixed' => '2027-04-30'],
                '2027-04-05', '2027-04-08', true,
            ],
        ];
    }

    public function testMinDateDaysBound(): void
    {
        // today = 2027-03-01; min_date_days = 40 -> earliest check-in 2027-04-10.
        $meta = ['min_date_days' => '40'];
        $this->assertFalse(self::evaluator()->isBookable($meta, [], '2027-04-09', '2027-04-12'));
        $this->assertTrue(self::evaluator()->isBookable($meta, [], '2027-04-10', '2027-04-12'));
    }

    public function testMaxDateMonthsBound(): void
    {
        // today = 2027-03-01; max_date_months = 1 -> latest check-out 2027-04-01.
        $meta = ['max_date_months' => '1'];
        $this->assertFalse(self::evaluator()->isBookable($meta, [], '2027-03-28', '2027-04-02'));
        $this->assertTrue(self::evaluator()->isBookable($meta, [], '2027-03-28', '2027-04-01'));
    }

    // ------------------------------------------------------------------
    // B. Booking rules
    // ------------------------------------------------------------------

    public function testArrivalDayRuleRejectsDisallowedArrival(): void
    {
        // 2027-04-05 is a Monday (0); 2027-04-07 is a Wednesday (2).
        $rules = self::rules('check_in_days', ['check_in_days' => '2,3']);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-07', '2027-04-10'));
    }

    public function testDepartureDayRuleRejectsDisallowedDeparture(): void
    {
        // Departure 2027-04-08 is a Thursday (3).
        $rules = self::rules('check_out_days', ['check_out_days' => '0,1']);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-06'));
    }

    public function testDayNumberingIsMondayBased(): void
    {
        // Pin the Mon=0..Sun=6 convention on several known dates.
        // 2027-04-04 Sunday (6) may not arrive; 2027-04-05 Monday (0) may.
        $rules = self::rules('check_in_days', ['check_in_days' => '0']);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-04', '2027-04-06'));
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-07'));
    }

    public function testMinimumStayRuleTypeIsEnforcedThroughStayLength(): void
    {
        // Rule type minimum_stay: enforcement flows through the stay-length
        // branch (day lists default to all days; sentinels keep max inert).
        $rules = self::rules('minimum_stay', ['minimum_stay' => '3']);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-07'));
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
    }

    public function testMaximumStayRuleTypeIsEnforcedThroughStayLength(): void
    {
        $rules = self::rules('maximum_stay', ['maximum_stay' => '3']);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-09'));
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
    }

    public function testArrivalDayRuleStayColumnsAreInertViaSentinels(): void
    {
        // A check_in_days rule stores min=-1/max=9999 sentinels; the
        // stay-length branch must not reject any stay because of them.
        $rules = self::rules('check_in_days', ['check_in_days' => '0']);
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-20'));
    }

    public function testConditionalCompulsoryRuleEnforcesDepartureDayAndStay(): void
    {
        // Conditional rule: departure-day check triggers only for type
        // 'conditional' with compulsory/comp_and_rate.
        $rules = self::rules('conditional', [
            'conditional_type' => 'compulsory',
            'check_in_days' => '0,1,2,3,4,5,6',
            'check_out_days' => '0,1',
            'minimum_stay' => '2',
        ]);
        // Departure Wednesday (2) not allowed -> rejected (3 nights still >= 2).
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-07'));
        // Departure Tuesday (1) allowed, 8 nights >= 2 -> ok.
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-13'));
    }

    public function testConditionalCompulsoryMinimumStay(): void
    {
        $rules = self::rules('conditional', [
            'conditional_type' => 'compulsory',
            'minimum_stay' => '3',
        ]);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-07'));
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
    }

    #[DataProvider('inertConditionalTypeProvider')]
    public function testPricingRuleTypesAreInertForBookability(string $conditionalType): void
    {
        // discount / special_rate / coupon rules must never reject a stay,
        // even with impossible day and stay columns.
        $rules = self::rules('conditional', [
            'conditional_type' => $conditionalType,
            'check_in_days' => '',
            'check_out_days' => '',
            'minimum_stay' => '30',
            'maximum_stay' => '1',
        ]);
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-07'));
    }

    public static function inertConditionalTypeProvider(): array
    {
        return [
            ['discount'],
            ['special_rate'],
            ['coupon'],
        ];
    }

    // ------------------------------------------------------------------
    // Seasonal scoping
    // ------------------------------------------------------------------

    public function testSeasonScopedRuleOnlyAppliesInItsSeason(): void
    {
        // Rule scoped to season 2 (April): rejects arrival Monday only in April.
        $rules = self::rules('check_in_days', [
            'check_in_days' => '2',
            'seasons' => '2',
            'all_seasons' => 0,
        ]);
        // April arrival on Monday (0) -> season 2 matches -> rejected.
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
        // May arrival on Monday (0) -> season 3 does not match -> rule inert.
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-05-03', '2027-05-06'));
    }

    public function testAllSeasonsRuleAppliesRegardless(): void
    {
        $rules = self::rules('check_in_days', [
            'check_in_days' => '2',
            'seasons' => '2',
            'all_seasons' => 1,
        ]);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-05-03', '2027-05-06'));
    }

    public function testStayLengthRuleHonoursSeasonScope(): void
    {
        $rules = self::rules('minimum_stay', [
            'minimum_stay' => '5',
            'seasons' => '2',
            'all_seasons' => 0,
        ]);
        // April (season 2): 3 nights < 5 -> rejected.
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
        // May (season 3): rule does not apply -> accepted.
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-05-03', '2027-05-06'));
    }

    // ------------------------------------------------------------------
    // Combined rules: every rule must pass
    // ------------------------------------------------------------------

    public function testAllRulesMustPass(): void
    {
        $rules = array_merge(
            self::rules('check_in_days', ['check_in_days' => '0,1,2,3,4,5,6']),
            self::rules('minimum_stay', ['minimum_stay' => '4'])
        );
        // Arrival ok but stay too short.
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-09'));
    }

    // ------------------------------------------------------------------
    // Compatibility quirks (pinned intentionally)
    // ------------------------------------------------------------------

    public function testEmptyDayListBlocksEveryArrivalOnPhp8(): void
    {
        // explode(',', '') yields ['']; loose in_array never matches 0..6 on
        // PHP 8 (0 == '' is false since PHP 8.0). HBook behaves identically
        // on PHP 8 because the same loose in_array is used; the quirk is
        // preserved deliberately for parity. See docs/phase-0/04.
        if (PHP_MAJOR_VERSION < 8) {
            $this->markTestSkipped('Quirk differs on PHP 7');
        }
        $rules = self::rules('check_in_days', ['check_in_days' => '']);
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
    }

    public function testMultipleRulesFromProviderShape(): void
    {
        // Rows exactly as get_accom_booking_rules() returns them (CSV
        // strings, numeric-ish values).
        $rules = [
            [
                'type' => 'check_in_days',
                'check_in_days' => '1,2,3,4,5',
                'check_out_days' => '0,1,2,3,4,5,6',
                'minimum_stay' => '-1',
                'maximum_stay' => '9999',
                'conditional_type' => 'compulsory',
                'seasons' => '2,3',
                'all_seasons' => '0',
            ],
        ];
        // 2027-04-05 is Monday (0) -> not allowed.
        $this->assertFalse(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-05', '2027-04-08'));
        // 2027-04-06 is Tuesday (1) -> allowed, season 2 scoped rule matches.
        $this->assertTrue(self::evaluator()->isBookable(self::emptyMeta(), $rules, '2027-04-06', '2027-04-09'));
    }
}
