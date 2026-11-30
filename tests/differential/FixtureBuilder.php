<?php
/**
 * Fixture builder for the differential harness.
 *
 * Seeds HBook data (accommodations, seasons, rates, booking rules, options,
 * fees, coupons, discounts) by writing rows through the WordPress database,
 * mirroring the shapes HBook's own queries expect. No vendor code is copied;
 * row shapes come from HBook's schema (docs/phase-0 references).
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

final class FixtureBuilder
{
    /** @var \wpdb */
    private $db;

    /** Prefix marking fixture posts for cleanup. */
    public const TITLE_PREFIX = 'AI-FIXTURE: ';

    public function __construct()
    {
        global $wpdb;
        $this->db = $wpdb;
    }

    /**
     * Remove all fixture data (posts, meta, HBook rows, options).
     */
    public function reset(): void
    {
        $posts = $this->db->get_col(
            $this->db->prepare(
                "SELECT ID FROM {$this->db->posts} WHERE post_type = %s",
                'hb_accommodation'
            )
        );
        foreach ($posts as $postId) {
            wp_delete_post((int) $postId, true);
        }
        foreach ([
            'rates', 'rates_accom', 'rates_seasons', 'rates_rules',
            'booking_rules', 'booking_rules_accom', 'booking_rules_seasons',
            'seasons', 'seasons_dates',
            'options', 'options_choices', 'options_accom',
            'fees', 'fees_accom',
            'coupons', 'coupons_accom', 'coupons_rules', 'coupons_seasons',
            'discounts', 'discounts_accom', 'discounts_rules', 'discounts_seasons',
            'resa', 'parents_resa', 'accom_blocked', 'accom_num_name',
        ] as $suffix) {
            $this->db->query("DELETE FROM {$this->db->prefix}hb_{$suffix}");
        }
        // Composition-relevant wp_options leak across fixtures otherwise.
        foreach ([
            'hb_currency', 'hb_price_precision', 'hb_charge_per_day',
            'hb_display_price', 'hb_deposit_amount', 'hb_deposit_type',
            'hb_deposit_check_in_min_days', 'hb_security_bond_online_payment',
            'hb_security_bond_amount', 'hb_deposit_bond',
        ] as $option) {
            delete_option($option);
        }
    }

    /**
     * @param array<string, mixed> $spec fixture spec (see FixtureMatrix)
     * @return array<string, mixed> resolved spec (ids filled in)
     */
    public function build(array $spec): array
    {
        $this->reset();

        foreach (($spec['options'] ?? []) as $key => $value) {
            update_option((string) $key, $value);
        }

        $accomIds = [];
        foreach (($spec['accoms'] ?? []) as $accomSpec) {
            $accomIds[] = $this->createAccommodation($accomSpec);
        }

        $seasonIds = [];
        foreach (($spec['seasons'] ?? []) as $seasonSpec) {
            $seasonIds[] = $this->createSeason($seasonSpec);
        }

        // Booking rules before rates: rate rows may reference rule ids.
        foreach (($spec['booking_rules'] ?? []) as $ruleSpec) {
            $this->createBookingRule($ruleSpec, $accomIds, $seasonIds);
        }

        foreach (($spec['rates'] ?? []) as $rateSpec) {
            $this->createRate($rateSpec, $accomIds, $seasonIds);
        }

        $optionIds = [];
        foreach (($spec['extras'] ?? []) as $optionSpec) {
            $optionIds[] = $this->createOption($optionSpec, $accomIds);
        }

        foreach (($spec['fees'] ?? []) as $feeSpec) {
            $this->createFee($feeSpec, $accomIds);
        }

        foreach (($spec['coupons'] ?? []) as $couponSpec) {
            $this->createCoupon($couponSpec, $accomIds, $seasonIds);
        }

        foreach (($spec['discounts'] ?? []) as $discountSpec) {
            $this->createDiscount($discountSpec, $accomIds, $seasonIds);
        }

        $spec['resolved_accom_ids'] = $accomIds;
        $spec['resolved_option_ids'] = $optionIds;
        return $spec;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function createAccommodation(array $spec): int
    {
        $postId = wp_insert_post([
            'post_title' => self::TITLE_PREFIX . ($spec['title'] ?? 'Accommodation'),
            'post_type' => 'hb_accommodation',
            'post_status' => 'publish',
            'post_content' => $spec['content'] ?? '',
        ]);
        // Polylang keeps only default-language posts as canonical ids
        // (HBook's get_all_accom_ids) — fixtures must speak that convention.
        if (function_exists('pll_set_post_language')) {
            pll_set_post_language($postId, (string) pll_default_language());
        }
        $defaults = [
            'accom_occupancy' => 2,
            'accom_max_occupancy' => 2,
            'accom_min_occupancy' => 1,
            'accom_quantity' => 1,
        ];
        $meta = array_merge($defaults, $spec['meta'] ?? []);
        foreach ($meta as $key => $value) {
            update_post_meta($postId, (string) $key, $value);
        }

        // Unit-name rows: HBook's admin writes one per unit on save, and
        // get_first_available_accom_num() iterates them for unit assignment
        // (database-actions.php:840) — without rows nothing is bookable.
        $quantity = (int) ($meta['accom_quantity'] ?: 1);
        for ($unit = 1; $unit <= $quantity; $unit++) {
            $this->db->insert($this->db->prefix . 'hb_accom_num_name', [
                'accom_id' => $postId,
                'accom_num' => $unit,
                'num_name' => 'Unit ' . $unit,
            ]);
        }
        return (int) $postId;
    }

    /**
     * Create a translation of an accommodation and link the pair (Polylang).
     * Returns the translated post id, or 0 when Polylang is absent.
     */
    public function createAccommodationTranslation(int $postId, string $language, string $title, string $content = ''): int
    {
        if (!function_exists('pll_save_post_translations')) {
            return 0;
        }
        $translatedId = (int) wp_insert_post([
            'post_title' => $title,
            'post_type' => 'hb_accommodation',
            'post_status' => 'publish',
            'post_content' => $content,
        ]);
        pll_set_post_language($translatedId, $language);
        $translations = pll_get_post_translations($postId);
        $translations[$language] = $translatedId;
        pll_save_post_translations($translations);
        // Mirror the canonical accommodation's HBook configuration.
        foreach (self::TRANSLATED_META as $metaKey) {
            $value = get_post_meta($postId, $metaKey, true);
            if ($value !== '') {
                update_post_meta($translatedId, $metaKey, $value);
            }
        }
        return $translatedId;
    }

    /** Post meta a translated sibling needs to behave like its canonical. */
    private const TRANSLATED_META = [
        'accom_occupancy',
        'accom_max_occupancy',
        'accom_min_occupancy',
        'accom_quantity',
    ];

    /**
     * @param array<string, mixed> $spec
     */
    private function createSeason(array $spec): int
    {
        $this->db->insert($this->db->prefix . 'hb_seasons', [
            'name' => $spec['name'] ?? 'Season',
            'priority' => $spec['priority'] ?? '',
        ]);
        $seasonId = (int) $this->db->insert_id;
        foreach (($spec['dates'] ?? []) as $range) {
            // $range = [start, end, days-csv]
            $this->db->insert($this->db->prefix . 'hb_seasons_dates', [
                'season_id' => $seasonId,
                'start_date' => $range[0],
                'end_date' => $range[1],
                'days' => $range[2] ?? '0,1,2,3,4,5,6',
            ]);
        }
        return $seasonId;
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<int> $accomIds
     * @param list<int> $seasonIds
     */
    private function createRate(array $spec, array $accomIds, array $seasonIds): void
    {
        $this->db->insert($this->db->prefix . 'hb_rates', [
            'type' => $spec['type'] ?? 'accom',
            'all_accom' => 1,
            'all_seasons' => 1,
            'amount' => $spec['amount'] ?? 0,
            'nights' => $spec['nights'] ?? 1,
        ]);
        $rateId = (int) $this->db->insert_id;

        // Junction rows are mandatory: HbPriceCalc skips rates without
        // both accommodation and season rows (price-calc.php:45).
        $rateAccom = $spec['accom'] ?? 'all';
        $rateAccomIds = $rateAccom === 'all' ? $accomIds : (array) $rateAccom;
        foreach ($rateAccomIds as $accomId) {
            $this->db->insert($this->db->prefix . 'hb_rates_accom', [
                'rate_id' => $rateId,
                'accom_id' => $accomId,
            ]);
        }
        $rateSeasons = $spec['seasons'] ?? 'all';
        $rateSeasonIds = $rateSeasons === 'all' ? $seasonIds : (array) $rateSeasons;
        foreach ($rateSeasonIds as $seasonId) {
            $this->db->insert($this->db->prefix . 'hb_rates_seasons', [
                'rate_id' => $rateId,
                'season_id' => $seasonId,
            ]);
        }
        foreach ((array) ($spec['rules'] ?? []) as $ruleKey) {
            if (!isset($this->ruleIds[$ruleKey])) {
                throw new \InvalidArgumentException("unknown booking rule reference: {$ruleKey}");
            }
            $this->db->insert($this->db->prefix . 'hb_rates_rules', [
                'rate_id' => $rateId,
                'rule_id' => $this->ruleIds[$ruleKey],
            ]);
        }
    }

    /** @var array<string, int> */
    private array $ruleIds = [];

    /**
     * @param array<string, mixed> $spec
     * @param list<int> $accomIds
     * @param list<int> $seasonIds
     */
    private function createBookingRule(array $spec, array $accomIds, array $seasonIds): void
    {
        $type = $spec['type'] ?? 'minimum_stay';
        // Sentinels exactly as update_hb_setting stores them
        // (database-actions.php:339-344): empty min -> -1, empty max -> 9999.
        $min = trim((string) ($spec['minimum_stay'] ?? '')) === '' ? -1 : (int) $spec['minimum_stay'];
        $max = trim((string) ($spec['maximum_stay'] ?? '')) === '' ? 9999 : (int) $spec['maximum_stay'];

        $this->db->insert($this->db->prefix . 'hb_booking_rules', [
            'type' => $type,
            'name' => $spec['name'] ?? $type,
            'check_in_days' => (string) ($spec['check_in_days'] ?? '0,1,2,3,4,5,6'),
            'check_out_days' => (string) ($spec['check_out_days'] ?? '0,1,2,3,4,5,6'),
            'minimum_stay' => $min,
            'maximum_stay' => $max,
            'all_accom' => 1,
            'all_seasons' => empty($spec['seasons']) ? 1 : 0,
            'conditional_type' => (string) ($spec['conditional_type'] ?? 'compulsory'),
        ]);
        $ruleId = (int) $this->db->insert_id;
        $this->ruleIds[$spec['id'] ?? ('rule' . $ruleId)] = $ruleId;

        $ruleAccom = $spec['accom'] ?? 'all';
        foreach (($ruleAccom === 'all' ? $accomIds : (array) $ruleAccom) as $accomId) {
            $this->db->insert($this->db->prefix . 'hb_booking_rules_accom', [
                'rule_id' => $ruleId,
                'accom_id' => $accomId,
            ]);
        }
        // get_accom_booking_rules INNER JOINs the seasons junction: rows are
        // required even for all-season rules.
        $ruleSeasons = $spec['seasons'] ?? 'all';
        $ruleSeasonIds = $ruleSeasons === 'all' ? $seasonIds : (array) $ruleSeasons;
        foreach ($ruleSeasonIds as $seasonId) {
            $this->db->insert($this->db->prefix . 'hb_booking_rules_seasons', [
                'rule_id' => $ruleId,
                'season_id' => $seasonId,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<int> $accomIds
     */
    private function createOption(array $spec, array $accomIds): int
    {
        $this->db->insert($this->db->prefix . 'hb_options', [
            'name' => $spec['name'] ?? 'Extra',
            'amount' => $spec['amount'] ?? 0,
            'amount_children' => $spec['amount_children'] ?? 0,
            'choice_type' => $spec['choice_type'] ?? 'single',
            'link' => $spec['link'] ?? 'accom',
            'apply_to_type' => $spec['apply_to_type'] ?? 'per-accom',
            'quantity_max_option' => '',
            'quantity_max' => $spec['quantity_max'] ?? 10,
            'quantity_max_child' => 0,
            'all_accom' => 1,
        ]);
        $optionId = (int) $this->db->insert_id;
        foreach ($accomIds as $accomId) {
            $this->db->insert($this->db->prefix . 'hb_options_accom', [
                'option_id' => $optionId,
                'accom_id' => $accomId,
            ]);
        }
        foreach (($spec['choices'] ?? []) as $choice) {
            $this->db->insert($this->db->prefix . 'hb_options_choices', [
                'option_id' => $optionId,
                'name' => $choice['name'] ?? 'Choice',
                'amount' => $choice['amount'] ?? 0,
                'amount_children' => $choice['amount_children'] ?? 0,
            ]);
        }
        return $optionId;
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<int> $accomIds
     */
    private function createFee(array $spec, array $accomIds): void
    {
        $this->db->insert($this->db->prefix . 'hb_fees', [
            'name' => $spec['name'] ?? 'Fee',
            'amount' => $spec['amount'] ?? 0,
            'amount_children' => $spec['amount_children'] ?? 0,
            'apply_to_type' => $spec['apply_to_type'] ?? 'per-accom',
            'all_accom' => 1,
            'global' => ($spec['apply_to_type'] ?? '') === 'global-fixed' ? 1 : 0,
            'accom_price_per_person_per_night' => 0,
            'include_in_price' => $spec['include_in_price'] ?? 0,
            'minimum_amount' => 0,
            'maximum_amount' => 0,
            'multiply_per' => '',
        ]);
        $feeId = (int) $this->db->insert_id;
        foreach ($accomIds as $accomId) {
            $this->db->insert($this->db->prefix . 'hb_fees_accom', [
                'fee_id' => $feeId,
                'accom_id' => $accomId,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<int> $accomIds
     * @param list<int> $seasonIds
     */
    private function createCoupon(array $spec, array $accomIds, array $seasonIds): void
    {
        $this->db->insert($this->db->prefix . 'hb_coupons', [
            'code' => $spec['code'] ?? 'CODE',
            'amount' => $spec['amount'] ?? 0,
            'amount_type' => $spec['amount_type'] ?? 'percent',
            'all_accom' => 1,
            'all_seasons' => empty($spec['seasons']) ? 1 : 0,
            'use_count' => 0,
            'max_use_count' => $spec['max_use_count'] ?? 100,
            'date_limit' => $spec['date_limit'] ?? '2099-12-31',
            'multiple_use_per_customer' => 'yes',
        ]);
        $couponId = (int) $this->db->insert_id;
        foreach ($accomIds as $accomId) {
            $this->db->insert($this->db->prefix . 'hb_coupons_accom', [
                'coupon_id' => $couponId,
                'accom_id' => $accomId,
            ]);
        }
        $couponSeasons = $spec['seasons'] ?? 'all';
        foreach (($couponSeasons === 'all' ? $seasonIds : (array) $couponSeasons) as $seasonId) {
            $this->db->insert($this->db->prefix . 'hb_coupons_seasons', [
                'coupon_id' => $couponId,
                'season_id' => $seasonId,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<int> $accomIds
     * @param list<int> $seasonIds
     */
    private function createDiscount(array $spec, array $accomIds, array $seasonIds): void
    {
        $this->db->insert($this->db->prefix . 'hb_discounts', [
            'apply_to_type' => $spec['apply_to_type'] ?? 'global',
            'amount' => $spec['amount'] ?? 0,
            'amount_type' => $spec['amount_type'] ?? 'percent',
            'all_accom' => 1,
            'all_seasons' => empty($spec['seasons']) ? 1 : 0,
        ]);
        $discountId = (int) $this->db->insert_id;
        foreach ($accomIds as $accomId) {
            $this->db->insert($this->db->prefix . 'hb_discounts_accom', [
                'discount_id' => $discountId,
                'accom_id' => $accomId,
            ]);
        }
        $discountSeasons = $spec['seasons'] ?? 'all';
        foreach (($discountSeasons === 'all' ? $seasonIds : (array) $discountSeasons) as $seasonId) {
            $this->db->insert($this->db->prefix . 'hb_discounts_seasons', [
                'discount_id' => $discountId,
                'season_id' => $seasonId,
            ]);
        }
    }
}
