<?php
/**
 * Differential test: QuoteCalculator totals vs HBook's booking summary.
 *
 * For every fixture and stay, compares the API quote (total + deposit)
 * against HbResaSummary::get_summary() — the same composition the website
 * shows the guest — parsed at its machine-readable raw attributes.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\HBookBridge;
use HBookAiApi\QuoteCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceDifferentialTest extends TestCase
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
    public function testQuoteMatchesWebsiteSummary(string $fixtureName): void
    {
        $spec = FixtureMatrix::all()[$fixtureName];
        $built = self::$builder->build($spec);
        $optionIds = $built['resolved_option_ids'];

        $bridge = new HBookBridge();
        $calculator = new QuoteCalculator($bridge);

        foreach (($spec['stays'] ?? []) as $i => $stay) {
            $adults = (int) $stay['adults'];
            $children = (int) $stay['children'];
            $checkIn = $stay['check_in'];
            $checkOut = $stay['check_out'];

            // Translate fixture option references into API request options
            // and the $_POST shape the website summary reads.
            $apiOptions = [];
            $post = [];
            foreach (($stay['options'] ?? []) as $option) {
                $optionId = $optionIds[$option['option_index']];
                $markupId = 'hb-option-' . $optionId . '-multi-accom-1';
                if (isset($option['quantity'])) {
                    $apiOptions[] = ['option_id' => $optionId, 'quantity' => (int) $option['quantity']];
                    $post[$markupId] = (int) $option['quantity'];
                } else {
                    $choices = $this->resolveChoices($built, $option['option_index']);
                    $choiceId = $choices[$option['choice_index']];
                    $apiOptions[] = ['option_id' => $optionId, 'choice_id' => $choiceId];
                    $post[$markupId] = $choiceId;
                }
            }

            $couponCode = (string) ($stay['coupon_code'] ?? '');
            if ($couponCode !== '') {
                // Mirror the real website flow: the form sends a coupon id
                // only after hb_verify_coupon accepted it (is_valid AND
                // is_still_valid, front-end-ajax-actions.php:751). Feeding a
                // stale id straight to the summary would bypass that gate and
                // apply an expired coupon the booking path would reject.
                $coupon = $bridge->resolveCoupon(
                    $couponCode,
                    $built['resolved_accom_ids'][0],
                    $checkIn,
                    $checkOut
                );
                if ($coupon !== null) {
                    $post['hb-pre-validated-coupon-id'] = (int) $coupon['id'];
                }
            }

            try {
                $quote = $calculator->quote([
                    'accommodation_id' => $built['resolved_accom_ids'][0],
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'adults' => $adults,
                    'children' => $children,
                    'options' => $apiOptions,
                    'coupon_code' => $couponCode,
                ]);
            } catch (\RuntimeException | \InvalidArgumentException $error) {
                // API refuses to price (unpriceable/unknown option): the
                // website summary must equally fail to produce totals.
                $website = Oracles::websiteTotals(
                    $built['resolved_accom_ids'][0],
                    $checkIn,
                    $checkOut,
                    $adults,
                    $children,
                    $post
                );
                $this->assertNull(
                    $website,
                    "fixture {$fixtureName} stay #{$i}: API refused to price "
                    . "({$error->getMessage()}) but the website produced totals"
                );
                continue;
            }

            $website = Oracles::websiteTotals(
                $built['resolved_accom_ids'][0],
                $checkIn,
                $checkOut,
                $adults,
                $children,
                $post
            );
            $this->assertNotNull(
                $website,
                "fixture {$fixtureName} stay #{$i}: API priced the stay but "
                . "the website summary produced no totals"
            );

            $context = "fixture {$fixtureName} stay #{$i} ({$checkIn}..{$checkOut})";

            // The summary's raw attributes are computed with
            // HbUtils::round_price (2 decimals unless no_decimals), while
            // hb_create_resa's stored price/amount_to_pay use the currency
            // rule (integer for HUF/JPY/TWD, hb_create_resa:478-485). Where
            // the two HBook paths disagree (HUF/JPY/TWD with decimals
            // precision), the create path is the source of truth per
            // brief v2 §5.3 — re-round the oracle accordingly. Identity for
            // USD and no_decimals fixtures.
            $currencyRounding = in_array((string) get_option('hb_currency'), ['HUF', 'JPY', 'TWD'], true)
                || (string) get_option('hb_price_precision') === 'no_decimals';
            $expectedTotal = $currencyRounding
                ? (float) round($website['total'])
                : (float) round($website['total'], 2);
            $expectedDeposit = $currencyRounding
                ? (float) round($website['deposit'])
                : (float) round($website['deposit'], 2);

            $this->assertEqualsWithDelta(
                $expectedTotal,
                $quote['amount_to_pay'],
                0.01,
                "{$context}: total diverges (website={$website['total']}, "
                . "expected={$expectedTotal}, api={$quote['amount_to_pay']})"
            );
            $this->assertEqualsWithDelta(
                $expectedDeposit,
                $quote['amount_to_pay_deposit'],
                0.01,
                "{$context}: deposit diverges (website={$website['deposit']}, "
                . "expected={$expectedDeposit}, api={$quote['amount_to_pay_deposit']})"
            );
        }
    }

    /**
     * Resolve fixture choice indexes into database choice ids.
     *
     * @return list<int>
     */
    private function resolveChoices(array $built, int $optionIndex): array
    {
        $optionId = $built['resolved_option_ids'][$optionIndex];
        $db = $this->db();
        $rows = $db->get_results(
            $db->prepare(
                "SELECT id FROM {$db->prefix}hb_options_choices
                 WHERE option_id = %d ORDER BY id",
                $optionId
            ),
            ARRAY_A
        );
        return array_map(static function (array $row): int {
            return (int) $row['id'];
        }, $rows ?: []);
    }

    /** @var \wpdb|null */
    private static $db;

    private function db(): \wpdb
    {
        if (self::$db === null) {
            global $wpdb;
            self::$db = $wpdb;
        }
        return self::$db;
    }
}
