<?php
/**
 * Unit tests for the quote drift guard comparator (brief v2 §8.4).
 *
 * The reservation flow recomputes the quote immediately before the loopback
 * call and aborts with 409 when the stored snapshot no longer matches; the
 * post-create edge compares HBook's authoritative totals the same way.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\QuoteComparator;
use PHPUnit\Framework\TestCase;

final class QuoteComparatorTest extends TestCase
{
    private static function snapshot(): array
    {
        return [
            'nights' => 3,
            'currency' => 'USD',
            'accommodation_subtotal' => 300.0,
            'options_subtotal' => 25.0,
            'fees_total' => 15.0,
            'coupon' => ['code' => 'X', 'value' => 20.0, 'applied' => true],
            'discount' => ['amount' => 10.0, 'breakdown' => []],
            'total' => 310.0,
            'deposit' => 93.0,
            'amount_to_pay' => 310.0,
            'amount_to_pay_deposit' => 93.0,
        ];
    }

    public function testIdenticalQuotesMatch(): void
    {
        $this->assertSame([], QuoteComparator::diff(self::snapshot(), self::snapshot()));
        $this->assertTrue(QuoteComparator::matches(self::snapshot(), self::snapshot()));
    }

    public function testFloatingNoiseWithinToleranceMatches(): void
    {
        $current = self::snapshot();
        $current['total'] = 310.001;
        $current['deposit'] = 92.999;
        $this->assertTrue(QuoteComparator::matches(self::snapshot(), $current));
    }

    public function testTotalDriftIsDetected(): void
    {
        $current = self::snapshot();
        $current['total'] = 330.0;
        $this->assertFalse(QuoteComparator::matches(self::snapshot(), $current));
        $this->assertContains('total', QuoteComparator::diff(self::snapshot(), $current));
    }

    public function testCouponDisappearingIsDetected(): void
    {
        $current = self::snapshot();
        $current['coupon'] = ['code' => 'X', 'value' => 0.0, 'applied' => false];
        $current['total'] = 330.0;
        $diff = QuoteComparator::diff(self::snapshot(), $current);
        $this->assertContains('coupon.value', $diff);
        $this->assertContains('coupon.applied', $diff);
    }

    public function testCouponValueChangeIsDetected(): void
    {
        $current = self::snapshot();
        $current['coupon'] = ['code' => 'X', 'value' => 30.0, 'applied' => true];
        $diff = QuoteComparator::diff(self::snapshot(), $current);
        $this->assertContains('coupon.value', $diff);
    }

    public function testDiscountDriftIsDetected(): void
    {
        $current = self::snapshot();
        $current['discount'] = ['amount' => 0.0, 'breakdown' => []];
        $this->assertContains('discount.amount', QuoteComparator::diff(self::snapshot(), $current));
    }

    public function testSubtotalDriftIsDetectedEvenWhenTotalPadded(): void
    {
        $current = self::snapshot();
        $current['accommodation_subtotal'] = 280.0;
        $current['fees_total'] = 35.0;
        $this->assertContains('accommodation_subtotal', QuoteComparator::diff(self::snapshot(), $current));
        $this->assertContains('fees_total', QuoteComparator::diff(self::snapshot(), $current));
    }

    public function testMissingKeysAreReported(): void
    {
        $current = self::snapshot();
        unset($current['deposit']);
        $this->assertContains('deposit', QuoteComparator::diff(self::snapshot(), $current));
    }

    public function testDepositDriftAloneIsDetected(): void
    {
        $current = self::snapshot();
        $current['deposit'] = 155.0;
        $diff = QuoteComparator::diff(self::snapshot(), $current);
        $this->assertSame(['deposit'], $diff);
    }
}
