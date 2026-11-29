<?php
/**
 * Unit tests for loopback adapter response translation (brief v2 §7.3).
 *
 * The hb_create_resa() handler answers with JSON ({success, resa_id,
 * resa_is_parent, alphanum_id} or {success: false, error_msg}) or dies with
 * an empty body; the translator maps these onto the stable REST error model.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\AdapterResponse;
use PHPUnit\Framework\TestCase;

final class AdapterResponseTest extends TestCase
{
    private static function map(): array
    {
        return [
            'Accommodation no longer available.' => 'sold_out',
            'Error. Could not calculate price.' => 'unpriceable',
            'Error. Could not create customer.' => 'adapter_error',
            'Error. Could not create reservation.' => 'adapter_error',
        ];
    }

    public function testSuccessBodyIsParsed(): void
    {
        $result = AdapterResponse::translate(
            '{"success":true,"resa_id":"42","resa_is_parent":0,"alphanum_id":"AB12CD34"}',
            self::map()
        );
        $this->assertSame('created', $result['outcome']);
        $this->assertSame(42, $result['resa_id']);
        $this->assertSame('AB12CD34', $result['reference']);
    }

    public function testWireShapeFromHbEscIsParsed(): void
    {
        // The handler JSON-encodes through hb_esc()/esc_html: booleans are
        // stringified to "1"/"" (docs/phase-0/03 §3.3).
        $result = AdapterResponse::translate(
            '{"success":"1","resa_id":"42","resa_is_parent":"0","alphanum_id":"AB12CD34"}',
            self::map()
        );
        $this->assertSame('created', $result['outcome']);
        $this->assertSame(42, $result['resa_id']);

        $failure = AdapterResponse::translate(
            '{"success":"","error_msg":"Accommodation no longer available."}',
            self::map()
        );
        $this->assertSame('rejected', $failure['outcome']);
        $this->assertSame('sold_out', $failure['code']);
    }

    public function testEmptyBodyIsInvalid(): void
    {
        foreach ([null, '', '   '] as $body) {
            $result = AdapterResponse::translate($body, self::map());
            $this->assertSame('invalid', $result['outcome']);
        }
    }

    public function testNonJsonBodyIsInvalid(): void
    {
        $result = AdapterResponse::translate('<html>Fatal error</html>', self::map());
        $this->assertSame('invalid', $result['outcome']);
    }

    public function testJsonWithoutSuccessIsInvalid(): void
    {
        $result = AdapterResponse::translate('{"hello":"world"}', self::map());
        $this->assertSame('invalid', $result['outcome']);
    }

    public function testErrorMessageMapsToStableCode(): void
    {
        $result = AdapterResponse::translate(
            '{"success":false,"error_msg":"Accommodation no longer available."}',
            self::map()
        );
        $this->assertSame('rejected', $result['outcome']);
        $this->assertSame('sold_out', $result['code']);
        $this->assertSame(409, $result['status']);
    }

    public function testUnmappedErrorFallsBackToBookingFailed(): void
    {
        $result = AdapterResponse::translate(
            '{"success":false,"error_msg":"Something unexpected."}',
            self::map()
        );
        $this->assertSame('rejected', $result['outcome']);
        $this->assertSame('booking_failed', $result['code']);
        $this->assertSame(422, $result['status']);
        $this->assertSame('Something unexpected.', $result['message']);
    }

    public function testSuccessWithMissingIdIsInvalid(): void
    {
        $result = AdapterResponse::translate('{"success":true}', self::map());
        $this->assertSame('invalid', $result['outcome']);
    }

    public function testUnpriceableMapsTo422(): void
    {
        $result = AdapterResponse::translate(
            '{"success":false,"error_msg":"Error. Could not calculate price."}',
            self::map()
        );
        $this->assertSame('unpriceable', $result['code']);
        $this->assertSame(422, $result['status']);
    }
}
