<?php
/**
 * Fixture matrix for the differential harness (docs/phase-0/09 §9.1,
 * full matrix minus multilingual per Phase 1 scope decision).
 *
 * Each fixture is a declarative spec consumed by FixtureBuilder plus a set
 * of stay scenarios to evaluate against both the API and the HBook oracle.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

final class FixtureMatrix
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            'single_season_flat_rate' => self::flatRate(),
            'two_season_stay' => self::twoSeasons(),
            'season_gap_unpriceable' => self::seasonGap(),
            'multi_nights_rate' => self::multiNightsRate(),
            'rate_rule_matching' => self::rateRule(),
            'rate_rule_fallback_rule0' => self::rateRuleFallback(),
            'rate_no_rule0_unpriceable' => self::rateNoFallback(),
            'booking_rule_arrival_day' => self::arrivalDayRule(),
            'booking_rule_departure_day' => self::departureDayRule(),
            'booking_rule_minimum_stay' => self::minimumStayRule(),
            'booking_rule_maximum_stay' => self::maximumStayRule(),
            'booking_rule_conditional_compulsory' => self::conditionalRule(),
            'booking_rule_pricing_inert' => self::pricingRuleInert(),
            'booking_rule_season_scoped' => self::seasonScopedRule(),
            'opening_bounds' => self::openingBounds(),
            'occupancy_extra_guests' => self::occupancy(),
            'occupancy_cap' => self::occupancyCap(),
            'multi_unit_quantity' => self::multiUnit(),
            'option_quantity' => self::optionQuantity(),
            'option_choice' => self::optionChoice(),
            'extras_fee_percentage' => self::extrasFee(),
            'coupon_percent' => self::couponPercent(),
            'coupon_fixed' => self::couponFixed(),
            'coupon_expired' => self::couponExpired(),
            'discount_global_percent' => self::discountGlobalPercent(),
            'discount_global_fixed' => self::discountGlobalFixed(),
            'fees_included_and_added' => self::feesIncludedAdded(),
            'fee_final' => self::feeFinal(),
            'charge_per_day' => self::chargePerDay(),
            'rounding_no_decimals' => self::rounding(),
            'rounding_huf_with_decimals' => self::roundingHufWithDecimals(),
            'fixed_coupon_discount_final_fee' => self::couponDiscountFinalFee(),
            'deposit_percentage' => self::deposit(),
            'security_bond' => self::securityBond(),
        ];
    }

    // ------------------------------------------------------------------
    // Fixture specs
    // ------------------------------------------------------------------

    private static function flatRate(): array
    {
        return [
            'options' => ['hb_currency' => 'USD', 'hb_price_precision' => 'decimals', 'hb_charge_per_day' => 'no', 'hb_display_price' => 'yes'],
            'accoms' => [['title' => 'Room A', 'meta' => ['accom_occupancy' => 2, 'accom_max_occupancy' => 2, 'accom_min_occupancy' => 1, 'accom_quantity' => 1]]],
            'seasons' => [
                ['name' => 'All', 'dates' => [['2027-01-01', '2027-12-31']]],
            ],
            'rates' => [['type' => 'accom', 'amount' => 100, 'nights' => 1]],
            'stays' => [
                ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
            ],
        ];
    }

    private static function twoSeasons(): array
    {
        $spec = self::flatRate();
        $spec['seasons'] = [
            ['name' => 'Low', 'dates' => [['2027-01-01', '2027-04-30']]],
            ['name' => 'High', 'dates' => [['2027-05-01', '2027-08-31']]],
        ];
        $spec['rates'] = [
            ['type' => 'accom', 'amount' => 80, 'nights' => 1, 'seasons' => [0]],
            ['type' => 'accom', 'amount' => 150, 'nights' => 1, 'seasons' => [1]],
        ];
        $spec['stays'] = [
            // Entirely in Low.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
            // Spanning both seasons (nights Apr 30 = low, May 1+ = high).
            ['check_in' => '2027-04-30', 'check_out' => '2027-05-03', 'adults' => 2, 'children' => 0],
            // Entirely in High.
            ['check_in' => '2027-05-05', 'check_out' => '2027-05-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function seasonGap(): array
    {
        $spec = self::flatRate();
        $spec['seasons'] = [
            ['name' => 'OnlySpring', 'dates' => [['2027-03-01', '2027-04-30']]],
        ];
        $spec['stays'] = [
            // July night has no season -> error_season_not_defined.
            ['check_in' => '2027-07-05', 'check_out' => '2027-07-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function multiNightsRate(): array
    {
        $spec = self::flatRate();
        $spec['rates'] = [['type' => 'accom', 'amount' => 270, 'nights' => 3]];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-11', 'adults' => 2, 'children' => 0],
            // 2 nights with only a 3-night rate: priced pro-rata per night.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-07', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function rateRule(): array
    {
        $spec = self::flatRate();
        $spec['booking_rules'] = [[
            'id' => 'weekend',
            'type' => 'conditional',
            'conditional_type' => 'special_rate',
            'check_in_days' => '5,6',
            'check_out_days' => '0,1,2,3,4,5,6',
        ]];
        $spec['rates'] = [
            // Rule-bound cheaper rate for weekend arrivals...
            ['type' => 'accom', 'amount' => 70, 'nights' => 1, 'rules' => ['weekend']],
            // ...and a base rate for everything else.
            ['type' => 'accom', 'amount' => 100, 'nights' => 1],
        ];
        $spec['stays'] = [
            // Sunday Apr 4 arrival is day 6 -> rule matches.
            ['check_in' => '2027-04-04', 'check_out' => '2027-04-06', 'adults' => 2, 'children' => 0],
            // Monday Apr 5 arrival is day 0 -> base rate.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-07', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function rateRuleFallback(): array
    {
        $spec = self::flatRate();
        $spec['booking_rules'] = [[
            'id' => 'minstay3',
            'type' => 'conditional',
            'conditional_type' => 'special_rate',
            'minimum_stay' => 3,
        ]];
        $spec['rates'] = [
            ['type' => 'accom', 'amount' => 60, 'nights' => 1, 'rules' => ['minstay3']],
            ['type' => 'accom', 'amount' => 100, 'nights' => 1],
        ];
        $spec['stays'] = [
            // 2 nights: rule does not match -> rule-0 fallback rate.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-07', 'adults' => 2, 'children' => 0],
            // 3 nights: rule matches.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function rateNoFallback(): array
    {
        $spec = self::flatRate();
        $spec['booking_rules'] = [[
            'id' => 'minstay3',
            'type' => 'conditional',
            'conditional_type' => 'special_rate',
            'minimum_stay' => 3,
        ]];
        // Only a rule-bound rate: non-matching stays have no rule-0 bucket.
        $spec['rates'] = [
            ['type' => 'accom', 'amount' => 60, 'nights' => 1, 'rules' => ['minstay3']],
        ];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-07', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function arrivalDayRule(): array
    {
        $spec = self::flatRate();
        // Arrivals allowed Tue (1) and Wed (2) only.
        $spec['booking_rules'] = [[
            'type' => 'check_in_days',
            'check_in_days' => '1,2',
            'check_out_days' => '0,1,2,3,4,5,6',
        ]];
        $spec['stays'] = [
            // Mon Apr 5 -> blocked.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
            // Tue Apr 6 -> allowed.
            ['check_in' => '2027-04-06', 'check_out' => '2027-04-09', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function departureDayRule(): array
    {
        $spec = self::flatRate();
        // Departures allowed Mon (0) and Tue (1) only.
        $spec['booking_rules'] = [[
            'type' => 'check_out_days',
            'check_in_days' => '0,1,2,3,4,5,6',
            'check_out_days' => '0,1',
        ]];
        $spec['stays'] = [
            // Departure Thu Apr 8 -> blocked.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
            // Departure Mon Apr 12 -> allowed.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-12', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function minimumStayRule(): array
    {
        $spec = self::flatRate();
        $spec['booking_rules'] = [[
            'type' => 'minimum_stay',
            'minimum_stay' => 3,
        ]];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-07', 'adults' => 2, 'children' => 0],
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function maximumStayRule(): array
    {
        $spec = self::flatRate();
        $spec['booking_rules'] = [[
            'type' => 'maximum_stay',
            'maximum_stay' => 3,
        ]];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-09', 'adults' => 2, 'children' => 0],
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function conditionalRule(): array
    {
        $spec = self::flatRate();
        $spec['booking_rules'] = [[
            'type' => 'conditional',
            'conditional_type' => 'compulsory',
            'check_in_days' => '0,1,2,3,4,5,6',
            'check_out_days' => '0,1',
            'minimum_stay' => 2,
        ]];
        $spec['stays'] = [
            // Departure Wednesday -> blocked.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-07', 'adults' => 2, 'children' => 0],
            // 1 night, departure Tuesday -> blocked by min stay.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-06', 'adults' => 2, 'children' => 0],
            // 8 nights, departure Tuesday -> allowed.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-13', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function pricingRuleInert(): array
    {
        $spec = self::flatRate();
        // discount/special_rate/coupon conditional types must never block
        // bookability even with impossible day/stay columns.
        foreach (['discount', 'special_rate', 'coupon'] as $i => $ctype) {
            $spec['booking_rules'][] = [
                'type' => 'conditional',
                'conditional_type' => $ctype,
                'check_in_days' => '',
                'check_out_days' => '',
                'minimum_stay' => 30,
                'maximum_stay' => 1,
            ];
        }
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-07', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function seasonScopedRule(): array
    {
        $spec = self::twoSeasons();
        // Min-stay 5 in High season (index 1) only.
        $spec['booking_rules'] = [[
            'type' => 'minimum_stay',
            'minimum_stay' => 5,
            'seasons' => [1],
        ]];
        $spec['stays'] = [
            // High season, 3 nights -> blocked.
            ['check_in' => '2027-05-05', 'check_out' => '2027-05-08', 'adults' => 2, 'children' => 0],
            // Low season, 3 nights -> allowed.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function openingBounds(): array
    {
        $spec = self::flatRate();
        $spec['accoms'][0]['meta']['min_date_fixed'] = '2027-04-10';
        $spec['accoms'][0]['meta']['max_date_fixed'] = '2027-04-20';
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
            ['check_in' => '2027-04-12', 'check_out' => '2027-04-15', 'adults' => 2, 'children' => 0],
            ['check_in' => '2027-04-18', 'check_out' => '2027-04-22', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function occupancy(): array
    {
        $spec = self::flatRate();
        $spec['accoms'][0]['meta']['accom_occupancy'] = 2;
        $spec['accoms'][0]['meta']['accom_max_occupancy'] = 4;
        $spec['rates'][] = ['type' => 'extra_adults', 'amount' => 25, 'nights' => 1];
        $spec['rates'][] = ['type' => 'extra_children', 'amount' => 15, 'nights' => 1];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 3, 'children' => 0],
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 2],
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 1, 'children' => 1],
        ];
        return $spec;
    }

    private static function occupancyCap(): array
    {
        $spec = self::flatRate();
        $spec['accoms'][0]['meta']['accom_max_occupancy'] = 4;
        $spec['accoms'][0]['meta']['accom_max_adults'] = 2;
        $spec['accoms'][0]['meta']['accom_max_children'] = 1;
        $spec['stays'] = [
            // 3 adults exceeds max_adults 2 -> not suitable.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 3, 'children' => 0],
            // 2+2 exceeds max_children -> not suitable.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 2],
            // 2+1 fits.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 1],
        ];
        return $spec;
    }

    private static function multiUnit(): array
    {
        $spec = self::flatRate();
        $spec['accoms'][0]['meta']['accom_quantity'] = 3;
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function optionQuantity(): array
    {
        $spec = self::flatRate();
        $spec['extras'] = [
            ['name' => 'Breakfast', 'amount' => 12, 'apply_to_type' => 'quantity', 'choice_type' => 'single'],
            ['name' => 'Parking', 'amount' => 8, 'apply_to_type' => 'quantity-per-day', 'choice_type' => 'single'],
        ];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0,
                'options' => [['option_index' => 0, 'quantity' => 2], ['option_index' => 1, 'quantity' => 1]]],
        ];
        return $spec;
    }

    private static function optionChoice(): array
    {
        $spec = self::flatRate();
        $spec['extras'] = [
            [
                'name' => 'Pickup', 'amount' => 0, 'choice_type' => 'multiple',
                'apply_to_type' => 'per-accom',
                'choices' => [
                    ['name' => 'Airport', 'amount' => 30],
                    ['name' => 'Station', 'amount' => 20],
                ],
            ],
        ];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0,
                'options' => [['option_index' => 0, 'choice_index' => 1]]],
        ];
        return $spec;
    }

    private static function extrasFee(): array
    {
        $spec = self::optionQuantity();
        // 20% extras fee multiplier over option prices.
        $spec['fees'] = [
            ['name' => 'Service', 'amount' => 20, 'apply_to_type' => 'extras-percentage', 'include_in_price' => 1],
        ];
        return $spec;
    }

    private static function couponPercent(): array
    {
        $spec = self::flatRate();
        $spec['coupons'] = [['code' => 'SAVE10', 'amount' => 10, 'amount_type' => 'percent']];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0, 'coupon_code' => 'SAVE10'],
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0, 'coupon_code' => 'NOPE'],
        ];
        return $spec;
    }

    private static function couponFixed(): array
    {
        $spec = self::flatRate();
        $spec['coupons'] = [['code' => 'BIG500', 'amount' => 500, 'amount_type' => 'fixed']];
        $spec['stays'] = [
            // Fixed 500 on a 300 total -> capped at total.
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0, 'coupon_code' => 'BIG500'],
        ];
        return $spec;
    }

    private static function couponExpired(): array
    {
        $spec = self::flatRate();
        $spec['coupons'] = [['code' => 'OLD', 'amount' => 10, 'amount_type' => 'percent', 'date_limit' => '2020-01-01']];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0, 'coupon_code' => 'OLD'],
        ];
        return $spec;
    }

    private static function discountGlobalPercent(): array
    {
        $spec = self::flatRate();
        $spec['discounts'] = [['apply_to_type' => 'global', 'amount' => 15, 'amount_type' => 'percent']];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function discountGlobalFixed(): array
    {
        $spec = self::flatRate();
        $spec['discounts'] = [['apply_to_type' => 'global', 'amount' => 40, 'amount_type' => 'fixed']];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function feesIncludedAdded(): array
    {
        $spec = self::flatRate();
        // include_in_price 1 = added inside get_price; 2 = included/displayed.
        $spec['fees'] = [
            ['name' => 'VAT', 'amount' => 10, 'apply_to_type' => 'global-percentage', 'include_in_price' => 1],
            ['name' => 'ResortFee', 'amount' => 25, 'apply_to_type' => 'per-accom', 'include_in_price' => 2],
        ];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function feeFinal(): array
    {
        $spec = self::flatRate();
        // include_in_price 0 = "final" fee added after discounts (§5.3 step 6).
        $spec['fees'] = [
            ['name' => 'Cleaning', 'amount' => 25, 'apply_to_type' => 'per-accom', 'include_in_price' => 0],
            ['name' => 'CityTax', 'amount' => 5, 'apply_to_type' => 'per-person', 'include_in_price' => 0],
        ];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function chargePerDay(): array
    {
        $spec = self::flatRate();
        $spec['options']['hb_charge_per_day'] = 'yes';
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function rounding(): array
    {
        $spec = self::flatRate();
        $spec['options']['hb_currency'] = 'HUF';
        $spec['options']['hb_price_precision'] = 'no_decimals';
        $spec['rates'] = [['type' => 'accom', 'amount' => 99.6, 'nights' => 1]];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    /**
     * HUF with decimals precision: HBook's create path rounds the final
     * price/deposit to integers (hb_create_resa:478-485) even though
     * HbUtils::round_price keeps two decimals — the blind spot behind
     * review finding C2. The quote must match the create path.
     */
    private static function roundingHufWithDecimals(): array
    {
        $spec = self::flatRate();
        $spec['options']['hb_currency'] = 'HUF';
        $spec['options']['hb_price_precision'] = 'decimals';
        $spec['rates'] = [['type' => 'accom', 'amount' => 99.6, 'nights' => 1]];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    /**
     * Fixed coupon + global discount exceeding the base, plus a
     * global-percentage final fee: exercises the pre-fee floor on the fee
     * base (review finding I7).
     */
    private static function couponDiscountFinalFee(): array
    {
        $spec = self::flatRate();
        $spec['coupons'] = [['code' => 'BIG500', 'amount' => 500, 'amount_type' => 'fixed']];
        $spec['discounts'] = [['apply_to_type' => 'global', 'amount' => 40, 'amount_type' => 'fixed']];
        $spec['fees'] = [
            ['name' => 'PercentFee', 'amount' => 10, 'apply_to_type' => 'global-percentage', 'include_in_price' => 0],
        ];
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0, 'coupon_code' => 'BIG500'],
        ];
        return $spec;
    }

    private static function deposit(): array
    {
        $spec = self::flatRate();
        $spec['options']['hb_deposit_amount'] = 30;
        $spec['options']['hb_deposit_type'] = 'percentage';
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }

    private static function securityBond(): array
    {
        $spec = self::flatRate();
        $spec['options']['hb_security_bond_online_payment'] = 'yes';
        $spec['options']['hb_security_bond_amount'] = 50;
        $spec['options']['hb_deposit_bond'] = 'yes';
        $spec['options']['hb_deposit_amount'] = 30;
        $spec['options']['hb_deposit_type'] = 'percentage';
        $spec['stays'] = [
            ['check_in' => '2027-04-05', 'check_out' => '2027-04-08', 'adults' => 2, 'children' => 0],
        ];
        return $spec;
    }
}
