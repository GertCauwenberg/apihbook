<?php
/**
 * Unit tests for the QuoteCalculator price composition.
 *
 * Composition order follows docs/phase-0/05 §5.3 (mirroring the verified
 * hb_create_resa ordering). HBook primitives are stubbed via the gateway
 * interface; parity with real HBook is covered by the differential harness.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\HBookGateway;
use HBookAiApi\QuoteCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Stub gateway with configurable primitive results and call recording.
 */
final class StubGateway implements HBookGateway
{
    public array $accomPrice = ['success' => true, 'prices' => ['accom' => 100.0, 'accom_total' => 100.0, 'discount' => []]];
    public array $optionsWithChoices = [];
    public array $optionsPriceMap = [];
    public array $extrasFeePercentages = [];
    public array $fees = [];
    public array $globalDiscount = ['amount' => 0.0, 'breakdown' => []];
    public ?array $coupon = null;
    public float $depositValue = 0.0;
    /** Mirrors hb_price_precision == 'no_decimals' (HbUtils::round_price). */
    public bool $noDecimalPrecision = false;
    /** Mirrors a HUF/JPY/TWD currency (hb_create_resa final rounding). */
    public bool $integerCurrency = false;
    public bool $chargePerDay = false;
    public string $currency = 'USD';
    public array $securityBond = ['amount' => 0.0, 'in_deposit' => false, 'online_payment' => false];
    public array $calls = [];
    public ?int $lastOptionsNbNights = null;
    /** @var array<string, float>|null last prices state seen by a fee call */
    public ?array $lastFeePrices = null;
    public ?float $lastDepositInput = null;

    public function getAccomPrice(int $accomId, string $checkIn, string $checkOut, int $adults, int $children): array
    {
        $this->calls[] = __FUNCTION__;
        return $this->accomPrice;
    }

    public function getOptionsWithChoices(int $accomId): array
    {
        $this->calls[] = __FUNCTION__;
        return $this->optionsWithChoices;
    }

    public function calculateOptionsPrice(
        int $adults,
        int $children,
        int $nbNights,
        int $nbAccom,
        array $options
    ): array {
        $this->calls[] = __FUNCTION__;
        $this->lastOptionsNbNights = $nbNights;
        return $this->optionsPriceMap;
    }

    public function getExtrasFeesPercentages(): array
    {
        $this->calls[] = __FUNCTION__;
        return $this->extrasFeePercentages;
    }

    public function getFees(int $accomId): array
    {
        $this->calls[] = __FUNCTION__;
        return $this->fees;
    }

    public function calculateFeesExtrasValues(array $resaInfo, array $prices, array $fee): array
    {
        $this->calls[] = __FUNCTION__;
        $this->lastFeePrices = $prices;
        return ['price' => (float) $fee['stub_price']];
    }

    public function getGlobalDiscount(int $accomId, string $checkIn, string $checkOut, float $price): array
    {
        $this->calls[] = __FUNCTION__;
        return $this->globalDiscount;
    }

    public function resolveCoupon(string $code, int $accomId, string $checkIn, string $checkOut): ?array
    {
        $this->calls[] = __FUNCTION__;
        return $this->coupon;
    }

    public function deposit(string $checkIn, string $checkOut, float $total): float
    {
        $this->calls[] = __FUNCTION__;
        $this->lastDepositInput = $total;
        return $this->depositValue;
    }

    /**
     * Mirrors HbUtils::round_price: only hb_price_precision controls it.
     */
    public function roundPrice(float $price): float
    {
        return $this->noDecimalPrecision ? round($price) : round($price, 2);
    }

    /**
     * Mirrors hb_create_resa:478-485: integer rounding also applies to
     * HUF/JPY/TWD currencies even with decimal precision.
     */
    public function usesIntegerRounding(): bool
    {
        return $this->integerCurrency || $this->noDecimalPrecision;
    }

    public function chargePerDay(): bool
    {
        return $this->chargePerDay;
    }

    public function getSecurityBond(): array
    {
        return $this->securityBond;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }
}

final class QuoteCalculatorTest extends TestCase
{
    private function calculator(StubGateway $gateway): QuoteCalculator
    {
        return new QuoteCalculator($gateway);
    }

    private static function request(array $overrides = []): array
    {
        return array_merge([
            'accommodation_id' => 123,
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'adults' => 2,
            'children' => 0,
            'options' => [],
            'coupon_code' => '',
        ], $overrides);
    }

    public function testBasePriceWithoutExtras(): void
    {
        $gw = new StubGateway();
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(100.0, $quote['accommodation_subtotal']);
        $this->assertSame(0.0, $quote['options_subtotal']);
        $this->assertSame(100.0, $quote['total']);
    }

    public function testQuantityOptionPriceIncludesExtrasFeeMultiplier(): void
    {
        $gw = new StubGateway();
        $gw->optionsWithChoices = [
            ['id' => 5, 'name' => 'Breakfast', 'apply_to_type' => 'quantity', 'choice_type' => 'single', 'choices' => []],
        ];
        $gw->optionsPriceMap = ['option_5' => 10.0];
        $gw->extrasFeePercentages = [20.0]; // multiplier 1.2
        $req = self::request(['options' => [['option_id' => 5, 'quantity' => 2]]]);
        $quote = $this->calculator($gw)->quote($req);
        // 2 * 10 * 1.2 = 24
        $this->assertSame(24.0, $quote['options_subtotal']);
        $this->assertSame(124.0, $quote['total']);
    }

    public function testChoiceOptionPrice(): void
    {
        $gw = new StubGateway();
        $gw->optionsWithChoices = [
            [
                'id' => 7,
                'name' => 'Pickup',
                'apply_to_type' => 'per-accom',
                'choice_type' => 'multiple',
                'choices' => [['id' => 3, 'name' => 'Airport', 'amount' => 30.0]],
            ],
        ];
        $gw->optionsPriceMap = ['option_choice_3' => 30.0];
        $req = self::request(['options' => [['option_id' => 7, 'choice_id' => 3]]]);
        $quote = $this->calculator($gw)->quote($req);
        $this->assertSame(30.0, $quote['options_subtotal']);
    }

    public function testUnknownOptionRejected(): void
    {
        $gw = new StubGateway();
        $gw->optionsWithChoices = [];
        $req = self::request(['options' => [['option_id' => 99, 'quantity' => 1]]]);
        $this->expectException(\InvalidArgumentException::class);
        $this->calculator($gw)->quote($req);
    }

    public function testQuantityOptionWithChoicePayloadRejected(): void
    {
        // Payload kind must match the option type; a mismatch is a client
        // error, not a silent zero-price omission.
        $gw = new StubGateway();
        $gw->optionsWithChoices = [
            ['id' => 5, 'name' => 'Breakfast', 'apply_to_type' => 'quantity', 'choice_type' => 'single', 'choices' => []],
        ];
        $gw->optionsPriceMap = ['option_5' => 10.0];
        $req = self::request(['options' => [['option_id' => 5, 'choice_id' => 3]]]);
        $this->expectException(\InvalidArgumentException::class);
        $this->calculator($gw)->quote($req);
    }

    public function testChoiceOptionWithQuantityPayloadRejected(): void
    {
        $gw = new StubGateway();
        $gw->optionsWithChoices = [
            [
                'id' => 7,
                'name' => 'Pickup',
                'apply_to_type' => 'per-accom',
                'choice_type' => 'multiple',
                'choices' => [['id' => 3, 'name' => 'Airport', 'amount' => 30.0]],
            ],
        ];
        $gw->optionsPriceMap = ['option_choice_3' => 30.0];
        $req = self::request(['options' => [['option_id' => 7, 'quantity' => 1]]]);
        $this->expectException(\InvalidArgumentException::class);
        $this->calculator($gw)->quote($req);
    }

    public function testPresenceOptionWithChoicePayloadRejected(): void
    {
        $gw = new StubGateway();
        $gw->optionsWithChoices = [
            ['id' => 9, 'name' => 'Crib', 'apply_to_type' => 'per-accom', 'choice_type' => 'single', 'choices' => []],
        ];
        $gw->optionsPriceMap = ['option_9' => 15.0];
        $req = self::request(['options' => [['option_id' => 9, 'choice_id' => 1]]]);
        $this->expectException(\InvalidArgumentException::class);
        $this->calculator($gw)->quote($req);
    }

    public function testDuplicateOptionEntriesRejected(): void
    {
        // HBook prices each option once; duplicate entries would double-charge.
        $gw = new StubGateway();
        $gw->optionsWithChoices = [
            ['id' => 5, 'name' => 'Breakfast', 'apply_to_type' => 'quantity', 'choice_type' => 'single', 'choices' => []],
        ];
        $gw->optionsPriceMap = ['option_5' => 10.0];
        $req = self::request(['options' => [
            ['option_id' => 5, 'quantity' => 1],
            ['option_id' => 5, 'quantity' => 1],
        ]]);
        $this->expectException(\InvalidArgumentException::class);
        $this->calculator($gw)->quote($req);
    }

    public function testPercentCouponComputedOnPreDiscountBase(): void
    {
        $gw = new StubGateway();
        $gw->coupon = ['id' => 1, 'code' => 'SAVE10', 'amount' => 10, 'amount_type' => 'percent'];
        $quote = $this->calculator($gw)->quote(self::request(['coupon_code' => 'SAVE10']));
        $this->assertSame(10.0, $quote['coupon']['value']);
        $this->assertSame(90.0, $quote['total']);
    }

    public function testFixedCouponCappedAtBasePrice(): void
    {
        $gw = new StubGateway();
        $gw->coupon = ['id' => 2, 'code' => 'BIG', 'amount' => 500, 'amount_type' => 'fixed'];
        $quote = $this->calculator($gw)->quote(self::request(['coupon_code' => 'BIG']));
        $this->assertSame(100.0, $quote['coupon']['value']);
        $this->assertSame(0.0, $quote['total']);
    }

    public function testCouponAndGlobalDiscountShareTheSameBase(): void
    {
        // base = 100; coupon 10% = 10; global discount 20 (fixed).
        // Both computed on base (options+accom) per docs/phase-0/05 §5.3 step 4-5.
        $gw = new StubGateway();
        $gw->coupon = ['id' => 1, 'code' => 'SAVE10', 'amount' => 10, 'amount_type' => 'percent'];
        $gw->globalDiscount = ['amount' => 20.0, 'breakdown' => ['amount_type' => 'fixed', 'amount' => '20']];
        $quote = $this->calculator($gw)->quote(self::request(['coupon_code' => 'SAVE10']));
        $this->assertSame(70.0, $quote['total']);
    }

    public function testFinalFeesAreAddedAfterDiscounts(): void
    {
        $gw = new StubGateway();
        $gw->fees = [
            ['id' => 1, 'name' => 'Cleaning', 'include_in_price' => 0, 'apply_to_type' => 'per-accom', 'stub_price' => 25.0],
        ];
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(25.0, $quote['fees_total']);
        $this->assertSame(125.0, $quote['total']);
    }

    public function testIncludedAndAddedFeesAreNotAddedTwice(): void
    {
        // include_in_price 1 (added) and 2 (included) are handled inside
        // HbPriceCalc::get_price; the composition must not add them again.
        $gw = new StubGateway();
        $gw->fees = [
            ['id' => 1, 'name' => 'VAT', 'include_in_price' => 1, 'apply_to_type' => 'global-fixed', 'stub_price' => 5.0],
            ['id' => 2, 'name' => 'Resort', 'include_in_price' => 2, 'apply_to_type' => 'global-fixed', 'stub_price' => 7.0],
        ];
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(0.0, $quote['fees_total']);
        $this->assertSame(100.0, $quote['total']);
    }

    public function testTotalFlooredAtZeroAfterFees(): void
    {
        $gw = new StubGateway();
        $gw->coupon = ['id' => 1, 'code' => 'BIG', 'amount' => 100, 'amount_type' => 'fixed'];
        $gw->fees = [
            ['id' => 1, 'name' => 'Weird', 'include_in_price' => 0, 'apply_to_type' => 'per-accom', 'stub_price' => -50.0],
        ];
        $quote = $this->calculator($gw)->quote(self::request(['coupon_code' => 'BIG']));
        $this->assertSame(0.0, $quote['total']);
    }

    public function testDepositIsComputedOnFinalTotal(): void
    {
        $gw = new StubGateway();
        $gw->depositValue = 30.0;
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(30.0, $quote['deposit']);
    }

    public function testSecurityBondAffectsAmountToPayOnly(): void
    {
        $gw = new StubGateway();
        $gw->securityBond = ['amount' => 50.0, 'in_deposit' => false, 'online_payment' => true];
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(100.0, $quote['total']);
        $this->assertSame(150.0, $quote['amount_to_pay']);
    }

    public function testSecurityBondDepositPart(): void
    {
        $gw = new StubGateway();
        $gw->depositValue = 30.0;
        $gw->securityBond = ['amount' => 50.0, 'in_deposit' => true, 'online_payment' => true];
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(80.0, $quote['amount_to_pay_deposit']);
    }

    public function testIntegerRoundingForNoDecimalCurrencies(): void
    {
        $gw = new StubGateway();
        $gw->noDecimalPrecision = true;
        $gw->accomPrice = ['success' => true, 'prices' => ['accom' => 99.6, 'accom_total' => 99.6, 'discount' => []]];
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(100.0, $quote['total']);
    }

    public function testIntegerCurrencyRoundingAppliesEvenWithDecimals(): void
    {
        // hb_create_resa:478-485 rounds HUF/JPY/TWD to integers even when
        // hb_price_precision keeps decimals (HbUtils::round_price would NOT).
        $gw = new StubGateway();
        $gw->integerCurrency = true;
        $gw->noDecimalPrecision = false;
        $gw->accomPrice = ['success' => true, 'prices' => ['accom' => 99.6, 'accom_total' => 99.6, 'discount' => []]];
        $gw->depositValue = 29.4;
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(100.0, $quote['total']);
        $this->assertSame(29.0, $quote['deposit']);
    }

    public function testDecimalCurrencyKeepsTwoDecimals(): void
    {
        $gw = new StubGateway();
        $gw->accomPrice = ['success' => true, 'prices' => ['accom' => 99.666, 'accom_total' => 99.666, 'discount' => []]];
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertSame(99.67, $quote['total']);
    }

    public function testDepositReceivesFlooredUnroundedTotal(): void
    {
        // hb_create_resa computes deposit on the floored total before the
        // final rounding (docs/phase-0/05 §5.3 step 7-8).
        $gw = new StubGateway();
        $gw->integerCurrency = true;
        $gw->accomPrice = ['success' => true, 'prices' => ['accom' => 99.6, 'accom_total' => 99.6, 'discount' => []]];
        $gw->depositValue = 30.0;
        $this->calculator($gw)->quote(self::request());
        $this->assertSame(99.6, $gw->lastDepositInput);
    }

    public function testFeeBaseIsFlooredBeforeFeeComputation(): void
    {
        // When coupon + discount exceed the base, HBook floors prices['total']
        // at 0 before the fee loop (front-end-ajax-actions.php:408-410).
        $gw = new StubGateway();
        $gw->coupon = ['id' => 1, 'code' => 'BIG', 'amount' => 500, 'amount_type' => 'fixed'];
        $gw->globalDiscount = ['amount' => 40.0, 'breakdown' => []];
        $gw->fees = [
            ['id' => 1, 'name' => 'PercentFee', 'include_in_price' => 0, 'apply_to_type' => 'global-percentage', 'stub_price' => 0.0],
        ];
        $this->calculator($gw)->quote(self::request(['coupon_code' => 'BIG']));
        $this->assertSame(0.0, $gw->lastFeePrices['total']);
    }

    public function testChargePerDayAddsANightToOptionsPricing(): void
    {
        $gw = new StubGateway();
        $gw->chargePerDay = true;
        $gw->optionsWithChoices = [
            ['id' => 5, 'name' => 'Breakfast', 'apply_to_type' => 'quantity-per-day', 'choice_type' => 'single', 'choices' => []],
        ];
        $gw->optionsPriceMap = ['option_5' => 10.0];
        $req = self::request(['options' => [['option_id' => 5, 'quantity' => 1]]]);
        $this->calculator($gw)->quote($req);
        // 2027-04-05..2027-04-08 = 3 nights; charge_per_day -> 4.
        $this->assertSame(4, $gw->lastOptionsNbNights);
    }

    public function testAccomPriceFailurePropagates(): void
    {
        $gw = new StubGateway();
        $gw->accomPrice = ['success' => false, 'error' => 'error_rate_not_defined'];
        $this->expectException(\RuntimeException::class);
        $this->calculator($gw)->quote(self::request());
    }

    public function testQuoteExposesCurrencyAndRounding(): void
    {
        $gw = new StubGateway();
        $quote = $this->calculator($gw)->quote(self::request());
        $this->assertArrayHasKey('currency', $quote);
        $this->assertArrayHasKey('rounding', $quote);
        $this->assertArrayHasKey('nights', $quote);
        $this->assertSame(3, $quote['nights']);
    }
}
