<?php
/**
 * Differential oracles: in-process invocations of HBook's own website paths.
 *
 * Availability oracle: HbAvailableAccom (private methods reached via
 * reflection — the exact composition the website uses, per docs/phase-0/04).
 * Price oracle: HbResaSummary::get_summary() output, parsed at the
 * machine-readable data-*-raw attributes (docs/phase-0/03 §3.2).
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

final class Oracles
{
    /**
     * Website bookable set for a stay: HbAvailableAccom's own pipeline
     * (occupancy+inventory, then accom_observes_opening_and_rules).
     *
     * @return list<int> bookable accommodation ids
     */
    public static function websiteBookableIds(
        int $adults,
        int $children,
        string $checkIn,
        string $checkOut
    ): array {
        $hbdb = self::db();
        $utils = self::utils();
        $availableAccom = self::availableAccom($hbdb, $utils);

        $method = new \ReflectionMethod($availableAccom, 'available_single_accom_per_people_dates');
        $method->setAccessible(true);
        $rows = $method->invoke($availableAccom, $adults, $children, $checkIn, $checkOut);
        if (!$rows) {
            return [];
        }
        // Shape: [['ids' => int[], 'adults' => .., 'children' => ..]] or false.
        $ids = [];
        foreach ($rows as $row) {
            foreach ((array) ($row['ids'] ?? []) as $id) {
                $ids[] = (int) $id;
            }
        }
        return $ids;
    }

    /**
     * HBook's own bookability verdict for one accommodation
     * (accom_observes_opening_and_rules).
     */
    public static function websiteBookable(
        int $accomId,
        string $checkIn,
        string $checkOut
    ): bool {
        $availableAccom = self::availableAccom(self::db(), self::utils());
        $method = new \ReflectionMethod($availableAccom, 'accom_observes_opening_and_rules');
        $method->setAccessible(true);
        return (bool) $method->invoke($availableAccom, $accomId, $checkIn, $checkOut);
    }

    /**
     * Website totals for a stay: HbResaSummary::get_summary() output parsed
     * at the raw data attributes the front-end JS consumes.
     *
     * @param array<string, mixed> $post $_POST values the website form would
     *        send (coupon id, option selections)
     * @return array{total: float, deposit: float}|null null when the summary
     *         exposes no payment data (e.g. price display disabled)
     */
    public static function websiteTotals(
        int $accomId,
        string $checkIn,
        string $checkOut,
        int $adults,
        int $children,
        array $post = []
    ): ?array {
        $hbdb = self::db();
        $utils = self::utils();

        // Mirror hb_get_summary(): accom_total_price comes from HbPriceCalc.
        $priceCalc = self::priceCalc($hbdb, $utils);
        $prices = $priceCalc->get_price($accomId, $checkIn, $checkOut, $adults, $children);
        if (empty($prices['success'])) {
            return null;
        }

        $_POST = array_merge([
            'hb-details-is-admin' => 'no',
            'hb-has-options-form' => '1',
        ], $post);

        $summary = new \HbResaSummary($hbdb, $utils, $utils->get_strings());
        $info = [[
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => $adults,
            'children' => $children,
            'accom_id' => $accomId,
            'accom_num' => 0,
            'accom_total_price' => $prices['prices']['accom_total'],
        ]];
        $html = $summary->get_summary($info);
        $_POST = [];

        if (!preg_match('/data-charged-total-price-raw="([\d.]+)"/', $html, $total)) {
            return null;
        }
        $deposit = 0.0;
        if (preg_match('/data-charged-deposit-raw="([\d.]+)"/', $html, $dep)) {
            $deposit = (float) $dep[1];
        }
        return [
            'total' => (float) $total[1],
            'deposit' => $deposit,
        ];
    }

    // ------------------------------------------------------------------
    // HBook object construction (docs/phase-0/01)
    // ------------------------------------------------------------------

    /** @var object|null */
    private static $hbdb;
    /** @var object|null */
    private static $utils;

    private static function db()
    {
        if (self::$hbdb === null) {
            self::$hbdb = new \HbDataBaseActions();
        }
        return self::$hbdb;
    }

    private static function utils()
    {
        if (self::$utils === null) {
            self::$utils = new \HbUtils(self::db(), \HBookAiApi\HBookBridge::LATEST_TESTED_VERSION);
        }
        return self::$utils;
    }

    private static function priceCalc($hbdb, $utils)
    {
        return new \HbPriceCalc($hbdb, $utils, $utils->get_strings());
    }

    private static function availableAccom($hbdb, $utils)
    {
        $priceCalc = self::priceCalc($hbdb, $utils);
        $optionsForm = new \HbOptionsForm($hbdb, $utils);
        return new \HbAvailableAccom($hbdb, $utils, $utils->get_strings(), $priceCalc, $optionsForm);
    }
}
