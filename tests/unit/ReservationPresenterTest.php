<?php
/**
 * Unit tests for reservation presentation (brief v2 §9.2).
 *
 * The API returns the actual HBook status verbatim plus a coarse derived
 * state; "confirmed" is never claimed because an insert succeeded.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ReservationPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReservationPresenterTest extends TestCase
{
    private static function row(): array
    {
        return [
            'id' => '42',
            'alphanum_id' => 'AB12CD34',
            'status' => 'new',
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'accom_id' => '7',
            'accom_num' => '2',
            'adults' => '2',
            'children' => '1',
            'price' => '310.00',
            'deposit' => '93.00',
            'paid' => '0',
            'amount_to_pay' => '0',
            'currency' => 'USD',
            'payment_type' => 'offline',
            'coupon' => 'SAVE10',
            'coupon_value' => '20.00',
            'options' => '{"2":{"name":"Breakfast","amount":"25","apply_to_type":"per-accom","quantity":2}}',
            'fees' => '[{"name":"Cleaning","amount":"15","include_in_price":0}]',
            'additional_info' => '{"arrival_flight":"XY123"}',
            'customer_id' => '3',
            'received_on' => '2026-11-25 20:00:00',
        ];
    }

    public function testPresentsCoreReservationData(): void
    {
        $out = ReservationPresenter::present(self::row(), [
            'email' => 'guest@example.com',
            'fields' => ['first_name' => 'Jane'],
        ]);
        $this->assertSame(42, $out['id']);
        $this->assertSame('AB12CD34', $out['reference']);
        $this->assertSame('new', $out['status']);
        $this->assertSame('2027-04-05', $out['check_in']);
        $this->assertSame('2027-04-08', $out['check_out']);
        $this->assertSame(3, $out['nights']);
        $this->assertSame(7, $out['accommodation_id']);
        $this->assertSame(2, $out['accom_num']);
        $this->assertSame(2, $out['adults']);
        $this->assertSame(1, $out['children']);
        $this->assertSame(310.0, $out['price']);
        $this->assertSame(93.0, $out['deposit']);
        $this->assertSame('USD', $out['currency']);
    }

    public function testDecodesJsonColumns(): void
    {
        $out = ReservationPresenter::present(self::row(), []);
        $this->assertSame('SAVE10', $out['coupon']['code']);
        $this->assertSame(20.0, $out['coupon']['value']);
        $this->assertSame(2, $out['options']['2']['quantity']);
        $this->assertSame('Cleaning', $out['fees'][0]['name']);
        $this->assertSame('XY123', $out['additional_info']['arrival_flight']);
    }

    public function testAttachesGuest(): void
    {
        $out = ReservationPresenter::present(self::row(), ['email' => 'g@example.com']);
        $this->assertSame('g@example.com', $out['guest']['email']);
    }

    #[DataProvider('statusProvider')]
    public function testDerivedState(string $hbookStatus, string $derived): void
    {
        $row = self::row();
        $row['status'] = $hbookStatus;
        $out = ReservationPresenter::present($row, []);
        $this->assertSame($hbookStatus, $out['status']);
        $this->assertSame($derived, $out['derived_state']);
    }

    public static function statusProvider(): array
    {
        return [
            'new is a request' => ['new', 'request_received'],
            'confirmed is confirmed' => ['confirmed', 'confirmed'],
            'pending is pending' => ['pending', 'pending'],
            'waiting_payment is awaiting payment' => ['waiting_payment', 'awaiting_payment'],
            'cancelled is cancelled' => ['cancelled', 'cancelled'],
            'transient multi state is a request' => ['multi_resa_pending', 'request_received'],
            'unknown statuses stay unknown' => ['weird_future_status', 'unknown'],
        ];
    }

    public function testDeferredUnitIsZero(): void
    {
        $row = self::row();
        $row['accom_num'] = '0';
        $out = ReservationPresenter::present($row, []);
        $this->assertSame(0, $out['accom_num']);
    }

    public function testMalformedJsonColumnsDegradeGracefully(): void
    {
        $row = self::row();
        $row['options'] = 'not-json';
        $row['fees'] = '';
        $out = ReservationPresenter::present($row, []);
        $this->assertSame([], $out['options']);
        $this->assertSame([], $out['fees']);
    }
}
