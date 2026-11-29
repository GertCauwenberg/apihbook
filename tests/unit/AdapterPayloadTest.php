<?php
/**
 * Unit tests for the loopback adapter payload builder.
 *
 * The payload is the $_POST contract of HbFrontEndAjaxActions::hb_create_resa()
 * (guest path), documented in docs/phase-0/02 and machine-checked against the
 * vendor source by tools/check_field_map.py. Contract highlights:
 *   - every unguarded guest-reachable key is sent on every request;
 *   - admin-only keys are never emitted (docs/phase-0/02 §2.2);
 *   - option fields use the single-accommodation suffix -multi-accom-1;
 *   - booking_form_num is always 0 (docs/phase-0/06).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\AdapterPayload;
use HBookAiApi\GuestDetails;
use PHPUnit\Framework\TestCase;

final class AdapterPayloadTest extends TestCase
{
    private static function guest(): GuestDetails
    {
        [$details] = GuestDetails::fromInput(
            [
                'email' => 'guest@example.com',
                'fields' => ['first_name' => 'Jane', 'last_name' => 'Doe'],
            ],
            [
                ['id' => 'first_name', 'type' => 'text', 'required' => 'yes', 'has_choices' => 0, 'choices' => []],
                ['id' => 'last_name', 'type' => 'text', 'required' => 'yes', 'has_choices' => 0, 'choices' => []],
                ['id' => 'email', 'type' => 'email', 'required' => 'yes', 'has_choices' => 0, 'choices' => []],
            ],
            []
        );
        return $details;
    }

    private static function booking(): array
    {
        return [
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'accommodation_id' => 42,
            'adults' => 2,
            'children' => 1,
        ];
    }

    public function testCoreFieldsMatchHandlerContract(): void
    {
        $post = AdapterPayload::build(self::booking(), self::guest(), '');
        $this->assertSame('2027-04-05', $post['hb-details-check-in']);
        $this->assertSame('2027-04-08', $post['hb-details-check-out']);
        $this->assertSame('42', $post['hb-details-accom-ids']);
        $this->assertSame('2', $post['hb-details-adults']);
        $this->assertSame('1', $post['hb-details-children']);
        $this->assertSame('no', $post['hb-details-is-admin']);
        $this->assertSame('0', $post['hb-details-booking-form-num']);
        $this->assertSame('no', $post['hb-payment-flag']);
        $this->assertSame('offline', $post['hb-payment-type']);
    }

    public function testPaymentGatewayKeyIsSentEmpty(): void
    {
        // Unguarded read at front-end-ajax-actions.php:533 when
        // hb-payment-flag is 'yes'; send it empty on every request.
        $post = AdapterPayload::build(self::booking(), self::guest(), '');
        $this->assertSame('', $post['hb-payment-gateway']);
    }

    public function testCouponIdIsSentEmptyWhenAbsent(): void
    {
        $post = AdapterPayload::build(self::booking(), self::guest(), '');
        $this->assertSame('', $post['hb-pre-validated-coupon-id']);
    }

    public function testCouponIdIsForwarded(): void
    {
        $post = AdapterPayload::build(self::booking(), self::guest(), '17');
        $this->assertSame('17', $post['hb-pre-validated-coupon-id']);
    }

    public function testAdminOnlyKeysAreNeverEmitted(): void
    {
        $post = AdapterPayload::build(self::booking(), self::guest(), '17');
        foreach ([
            'hb_nonce_details_form',
            'hb-admin-customer-type',
            'hb-customer-id',
            'hb-global-discount-amount',
            'hb-global-discount-amount-type',
            'hb-new-resa-status',
            'hb-admin-comment',
            'hb-resa-admin-lang',
        ] as $adminKey) {
            $this->assertArrayNotHasKey($adminKey, $post);
        }
    }

    public function testQuantityOptionMapsToQuantityField(): void
    {
        $booking = self::booking();
        $booking['options'] = [
            ['option_id' => 7, 'quantity' => 2],
        ];
        $post = AdapterPayload::build($booking, self::guest(), '');
        $this->assertSame('2', $post['hb-option-7-multi-accom-1']);
    }

    public function testZeroQuantityOptionIsOmitted(): void
    {
        $booking = self::booking();
        $booking['options'] = [
            ['option_id' => 7, 'quantity' => 0],
        ];
        $post = AdapterPayload::build($booking, self::guest(), '');
        $this->assertArrayNotHasKey('hb-option-7-multi-accom-1', $post);
    }

    public function testChoiceOptionMapsToChoiceId(): void
    {
        $booking = self::booking();
        $booking['options'] = [
            ['option_id' => 9, 'choice_id' => 3],
        ];
        $post = AdapterPayload::build($booking, self::guest(), '');
        $this->assertSame('3', $post['hb-option-9-multi-accom-1']);
    }

    public function testPresenceOptionMapsToOne(): void
    {
        $booking = self::booking();
        $booking['options'] = [
            ['option_id' => 5, 'quantity' => 1],
        ];
        $post = AdapterPayload::build($booking, self::guest(), '');
        $this->assertSame('1', $post['hb-option-5-multi-accom-1']);
    }

    public function testGuestFieldsAreIncluded(): void
    {
        $post = AdapterPayload::build(self::booking(), self::guest(), '');
        $this->assertSame('guest@example.com', $post['hb_email']);
        $this->assertSame('Jane', $post['hb_first_name']);
    }

    public function testSelectAccomNumKeysAreNeverEmitted(): void
    {
        // Unit selection is admin/HBook-UI concern; the adapter lets the
        // handler auto-assign via get_first_available_accom_num().
        $post = AdapterPayload::build(self::booking(), self::guest(), '');
        foreach (array_keys($post) as $key) {
            $this->assertStringNotContainsString('hb-select-accom-num', $key);
        }
    }

    public function testBodyIsAcceptableForHttpBuildQuery(): void
    {
        $booking = self::booking();
        $booking['options'] = [['option_id' => 7, 'quantity' => 2]];
        $post = AdapterPayload::build($booking, self::guest(), '17');
        // The loopback body is form-encoded; arrays must be checkbox values.
        $this->assertNotSame('', http_build_query($post));
    }

    public function testAttemptNonceRidesAlongWhenGiven(): void
    {
        $post = AdapterPayload::build(self::booking(), self::guest(), '', 'abc123');
        $this->assertSame('abc123', $post['hbook-ai-attempt-nonce']);

        $post = AdapterPayload::build(self::booking(), self::guest(), '');
        $this->assertArrayNotHasKey('hbook-ai-attempt-nonce', $post);
    }
}
