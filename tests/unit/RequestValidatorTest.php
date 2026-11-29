<?php
/**
 * Unit tests for request validation and the stable error-code model.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\RequestValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestValidatorTest extends TestCase
{
    private static function validator(): RequestValidator
    {
        return new RequestValidator('2027-03-01');
    }

    private static function validStay(): array
    {
        return ['check_in' => '2027-04-05', 'check_out' => '2027-04-08'];
    }

    // ------------------------------------------------------------------
    // Dates
    // ------------------------------------------------------------------

    public function testValidStayPasses(): void
    {
        $errors = self::validator()->validateStay(self::validStay(), 2, 0);
        $this->assertSame([], $errors);
    }

    #[DataProvider('badDateProvider')]
    public function testInvalidDates(string $ci, string $co, string $code): void
    {
        $errors = self::validator()->validateStay(['check_in' => $ci, 'check_out' => $co], 2, 0);
        $this->assertContains($code, $errors);
    }

    public static function badDateProvider(): array
    {
        return [
            'malformed check-in' => ['2027-4-5', '2027-04-08', RequestValidator::INVALID_DATE_FORMAT],
            'malformed check-out' => ['2027-04-05', '05-04-2027', RequestValidator::INVALID_DATE_FORMAT],
            'empty check-in' => ['', '2027-04-08', RequestValidator::INVALID_DATE_FORMAT],
            'non-date' => ['soon', '2027-04-08', RequestValidator::INVALID_DATE_FORMAT],
            'reversed' => ['2027-04-08', '2027-04-05', RequestValidator::INVALID_DATE_ORDER],
            'same day' => ['2027-04-05', '2027-04-05', RequestValidator::INVALID_DATE_ORDER],
            'past check-in' => ['2027-02-01', '2027-04-08', RequestValidator::PAST_DATE],
        ];
    }

    public function testTodayIsNotPast(): void
    {
        $errors = self::validator()->validateStay(['check_in' => '2027-03-01', 'check_out' => '2027-03-03'], 2, 0);
        $this->assertSame([], $errors);
    }

    // ------------------------------------------------------------------
    // Occupancy
    // ------------------------------------------------------------------

    #[DataProvider('badOccupancyProvider')]
    public function testInvalidOccupancy($adults, $children, string $code): void
    {
        $errors = self::validator()->validateStay(self::validStay(), $adults, $children);
        $this->assertContains($code, $errors);
    }

    public static function badOccupancyProvider(): array
    {
        return [
            'zero adults' => [0, 0, RequestValidator::INVALID_GUEST_COUNT],
            'negative adults' => [-1, 0, RequestValidator::INVALID_GUEST_COUNT],
            'negative children' => [2, -1, RequestValidator::INVALID_GUEST_COUNT],
            'non-numeric adults' => ['two', 0, RequestValidator::INVALID_GUEST_COUNT],
            'absurd total' => [500, 0, RequestValidator::INVALID_GUEST_COUNT],
        ];
    }

    public function testAdultsWithChildrenPass(): void
    {
        $errors = self::validator()->validateStay(self::validStay(), 1, 3);
        $this->assertSame([], $errors);
    }

    // ------------------------------------------------------------------
    // IDs and options
    // ------------------------------------------------------------------

    #[DataProvider('badIdProvider')]
    public function testInvalidAccommodationId($id, string $code): void
    {
        $errors = self::validator()->validateAccommodationId($id);
        $this->assertContains($code, $errors);
    }

    public static function badIdProvider(): array
    {
        return [
            'zero' => [0, RequestValidator::INVALID_ID],
            'negative' => [-3, RequestValidator::INVALID_ID],
            'string' => ['abc', RequestValidator::INVALID_ID],
            'float' => [1.5, RequestValidator::INVALID_ID],
        ];
    }

    public function testValidAccommodationId(): void
    {
        $this->assertSame([], self::validator()->validateAccommodationId(123));
    }

    public function testOptionWithoutIdRejected(): void
    {
        $errors = self::validator()->validateOptions([['quantity' => 2]]);
        $this->assertContains(RequestValidator::MALFORMED_OPTION, $errors);
    }

    public function testOptionWithUnknownKindRejected(): void
    {
        $errors = self::validator()->validateOptions([
            ['option_id' => 5, 'choice_id' => 'x', 'quantity' => 1],
        ]);
        $this->assertContains(RequestValidator::MALFORMED_OPTION, $errors);
    }

    public function testOptionQuantityOutOfRangeRejected(): void
    {
        $errors = self::validator()->validateOptions([
            ['option_id' => 5, 'quantity' => -1],
        ]);
        $this->assertContains(RequestValidator::INVALID_OPTION_QUANTITY, $errors);
    }

    public function testOptionIdMustBePositive(): void
    {
        $errors = self::validator()->validateOptions([
            ['option_id' => 0, 'quantity' => 1],
        ]);
        $this->assertContains(RequestValidator::MALFORMED_OPTION, $errors);
    }

    public function testDuplicateOptionEntriesRejected(): void
    {
        $errors = self::validator()->validateOptions([
            ['option_id' => 5, 'quantity' => 1],
            ['option_id' => 5, 'quantity' => 2],
        ]);
        $this->assertContains(RequestValidator::MALFORMED_OPTION, $errors);
    }

    public function testValidQuantityOption(): void
    {
        $errors = self::validator()->validateOptions([
            ['option_id' => 5, 'quantity' => 2],
        ]);
        $this->assertSame([], $errors);
    }

    public function testValidChoiceOption(): void
    {
        $errors = self::validator()->validateOptions([
            ['option_id' => 5, 'choice_id' => 9],
        ]);
        $this->assertSame([], $errors);
    }

    public function testCouponCodeSanitization(): void
    {
        $this->assertSame([], self::validator()->validateCouponCode('SUMMER24'));
        $errors = self::validator()->validateCouponCode(str_repeat('x', 200));
        $this->assertContains(RequestValidator::INVALID_COUPON_CODE, $errors);
        $errors = self::validator()->validateCouponCode('<script>x</script>');
        $this->assertContains(RequestValidator::INVALID_COUPON_CODE, $errors);
    }

    // ------------------------------------------------------------------
    // Error-code model stability
    // ------------------------------------------------------------------

    public function testErrorCodesAreStableIdentifiers(): void
    {
        $codes = [
            RequestValidator::INVALID_DATE_FORMAT,
            RequestValidator::INVALID_DATE_ORDER,
            RequestValidator::PAST_DATE,
            RequestValidator::INVALID_GUEST_COUNT,
            RequestValidator::INVALID_ID,
            RequestValidator::MALFORMED_OPTION,
            RequestValidator::INVALID_OPTION_QUANTITY,
            RequestValidator::INVALID_COUPON_CODE,
        ];
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $code);
        }
    }
}
