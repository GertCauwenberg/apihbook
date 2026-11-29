<?php
/**
 * Differential tests for the Phase 2 persistence layer (plugin tables).
 *
 * Covers the schema, quote store, idempotency store, capture hook, token
 * store, audit log and rate limiter against the real WordPress database.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\AuditLog;
use HBookAiApi\CaptureStore;
use HBookAiApi\IdempotencyStore;
use HBookAiApi\QuoteStore;
use HBookAiApi\RateLimiter;
use HBookAiApi\Schema;
use HBookAiApi\TokenStore;
use PHPUnit\Framework\TestCase;

final class StoreDifferentialTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Schema::install();
        $db = self::db();
        foreach ([
            'hbook_ai_quotes', 'hbook_ai_idempotency', 'hbook_ai_captures',
            'hbook_ai_tokens', 'hbook_ai_audit', 'hbook_ai_rate',
        ] as $table) {
            $db->query("DELETE FROM {$db->prefix}{$table}");
        }
    }

    /** @return \wpdb */
    private static function db()
    {
        global $wpdb;
        return $wpdb;
    }

    public function testInstallCreatesAllTables(): void
    {
        $db = self::db();
        $tables = $db->get_col("SHOW TABLES LIKE '{$db->prefix}hbook_ai_%'");
        $this->assertCount(6, $tables);
    }

    // ------------------------------------------------------------------
    // Quote store
    // ------------------------------------------------------------------

    public function testQuoteRoundTrip(): void
    {
        $store = new QuoteStore(self::db());
        $id = $store->create(
            'client-a',
            ['accommodation_id' => 7, 'check_in' => '2027-04-05'],
            ['total' => 310.0],
            1200
        );
        $this->assertStringStartsWith('qt_', $id);

        $row = $store->get($id);
        $this->assertNotNull($row);
        $this->assertSame('client-a', $row['client_id']);
        $this->assertSame('open', $row['state']);
        // JSON round-trips whole floats as ints; compare numerically.
        $this->assertSame(310.0, (float) $row['snapshot']['total']);
        $this->assertSame(7, (int) $row['request']['accommodation_id']);
    }

    public function testQuoteIsSingleUse(): void
    {
        $store = new QuoteStore(self::db());
        $id = $store->create('client-a', ['x' => 1], ['total' => 1.0], 1200);
        $this->assertTrue($store->consume($id));
        $this->assertSame('consumed', $store->get($id)['state']);
        // Second consume is a no-op.
        $this->assertFalse($store->consume($id));
    }

    public function testUnknownQuoteReturnsNull(): void
    {
        $store = new QuoteStore(self::db());
        $this->assertNull($store->get('qt_does_not_exist'));
    }

    public function testExpiredQuotesArePurged(): void
    {
        $store = new QuoteStore(self::db());
        $id = $store->create('client-a', ['x' => 1], ['total' => 1.0], -10);
        $this->assertNotNull($store->get($id));
        $this->assertGreaterThan(0, $store->purgeExpired());
        $this->assertNull($store->get($id));
    }

    // ------------------------------------------------------------------
    // Idempotency store
    // ------------------------------------------------------------------

    public function testClaimIsFirstComeFirstServed(): void
    {
        $store = new IdempotencyStore(self::db());
        $first = $store->claim('client-a', 'key-1', 'fp1', 3600);
        $this->assertTrue($first['claimed']);

        $second = $store->claim('client-a', 'key-1', 'fp2', 3600);
        $this->assertFalse($second['claimed']);
        $this->assertSame('in_flight', $second['existing']['state']);
        $this->assertSame('fp1', $second['existing']['fingerprint']);
    }

    public function testKeysAreScopedPerClient(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-2', 'fp1', 3600);
        $other = $store->claim('client-b', 'key-2', 'fp9', 3600);
        $this->assertTrue($other['claimed']);
    }

    public function testMarkRecordsResponseForReplay(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-3', 'fp1', 3600);
        $store->mark('client-a', 'key-3', 'done', 42, ['reservation' => ['id' => 42]]);

        $row = $store->get('client-a', 'key-3');
        $this->assertSame('done', $row['state']);
        $this->assertSame(42, $row['resa_id']);
        $this->assertSame(['reservation' => ['id' => 42]], $row['response']);
    }

    public function testReleaseDeletesTheRow(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-4', 'fp1', 3600);
        $store->release('client-a', 'key-4');
        $this->assertNull($store->get('client-a', 'key-4'));
    }

    public function testStaleInFlightRowsCanBetakenOver(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-5', 'fp1', 3600);
        // Simulate a crashed attempt: updated_at far in the past.
        self::db()->update(
            self::db()->prefix . 'hbook_ai_idempotency',
            ['updated_at' => gmdate('Y-m-d H:i:s', time() - 3600)],
            ['client_id' => 'client-a', 'idem_key' => 'key-5']
        );
        $takeover = $store->claim('client-a', 'key-5', 'fp1', 3600);
        $this->assertTrue($takeover['claimed']);
    }

    public function testExpiredIdempotencyRowsArePurged(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-6', 'fp1', -10);
        $this->assertGreaterThan(0, $store->purgeExpired());
        $this->assertNull($store->get('client-a', 'key-6'));
    }

    public function testFingerprintIsCanonicalAndStable(): void
    {
        $a = IdempotencyStore::fingerprint(['b' => 1, 'a' => ['y' => 2, 'x' => 1]]);
        $b = IdempotencyStore::fingerprint(['a' => ['x' => 1, 'y' => 2], 'b' => 1]);
        $this->assertSame($a, $b);
        $this->assertNotSame($a, IdempotencyStore::fingerprint(['a' => 1]));
    }

    // ------------------------------------------------------------------
    // Capture hook (brief v2 §7.4)
    // ------------------------------------------------------------------

    public function testCaptureListenerRecordsBookings(): void
    {
        $store = new CaptureStore(self::db());
        $store->hookReservations();

        $resaId = self::createHBookReservation('CAPTR001');
        $this->assertIsInt($resaId);

        $captured = $store->findByAlphanum('CAPTR001');
        $this->assertNotNull($captured);
        $this->assertSame($resaId, $captured['resa_id']);
        $this->assertSame(7, (int) $captured['resa_info']['accom_id']);
    }

    public function testCaptureFingerprintSearchFindsRecentRows(): void
    {
        $store = new CaptureStore(self::db());
        $store->hookReservations();
        self::createHBookReservation('CAPTR002');

        $found = $store->findSince(
            gmdate('Y-m-d H:i:s', time() - 300),
            self::ensureCustomer(),
            7,
            '2027-04-05',
            '2027-04-08'
        );
        $this->assertNotNull($found);
        $this->assertSame('CAPTR002', $found['alphanum_id']);

        $miss = $store->findSince(
            gmdate('Y-m-d H:i:s', time() - 300),
            self::ensureCustomer(),
            7,
            '2027-04-05',
            '2027-04-09'
        );
        $this->assertNull($miss);
    }

    /**
     * Create one reservation through HBook's own HbDataBaseActions::create_resa()
     * (which fires hb_create_reservation — the hook the capture listener uses).
     */
    private static function createHBookReservation(string $alphanum): int
    {
        $hbdb = new \HbDataBaseActions();
        $id = $hbdb->create_resa([
            'check_in' => '2027-04-05',
            'check_out' => '2027-04-08',
            'adults' => 2,
            'children' => 0,
            'accom_id' => 7,
            'accom_num' => 1,
            'accom_price' => 300,
            'discount' => '{"accom":[],"global":[]}',
            'price' => 310,
            'deposit' => 93,
            'customer_id' => self::ensureCustomer(),
            'additional_info' => [],
            'options' => '{}',
            'fees' => '[]',
            'coupon' => '',
            'coupon_value' => 0,
            'booking_form_num' => 0,
            'payment_type' => 'offline',
            'paid' => 0,
            'payment_token' => '',
            'payment_gateway' => '',
            'amount_to_pay' => 0,
            'payment_info' => '',
            'alphanum_id' => $alphanum,
            'invoice_counter' => 1,
            'status' => 'new',
        ]);
        if ((int) $id <= 0) {
            throw new \RuntimeException('HBook create_resa failed: ' . self::db()->last_error);
        }
        return (int) $id;
    }

    private static function ensureCustomer(): int
    {
        $hbdb = new \HbDataBaseActions();
        $email = 'capture-test@example.com';
        $id = (int) $hbdb->get_customer_id($email);
        if ($id) {
            return $id;
        }
        return (int) $hbdb->create_customer($email, ['first_name' => 'Capture']);
    }

    // ------------------------------------------------------------------
    // Token store (brief v2 §10)
    // ------------------------------------------------------------------

    public function testTokenRoundTrip(): void
    {
        $store = new TokenStore(self::db());
        $plain = $store->issue(42, 'AB12CD34');
        $this->assertStringStartsWith('rv_', $plain);

        $row = $store->verify('AB12CD34', $plain);
        $this->assertNotNull($row);
        $this->assertSame(42, $row['resa_id']);
    }

    public function testWrongTokenIsRejected(): void
    {
        $store = new TokenStore(self::db());
        $store->issue(43, 'AB12CD35');
        $this->assertNull($store->verify('AB12CD35', 'rv_bogus'));
    }

    public function testRevokedTokenIsDistinguished(): void
    {
        $store = new TokenStore(self::db());
        $plain = $store->issue(44, 'AB12CD36');
        $store->revoke(44);
        $row = $store->verify('AB12CD36', $plain);
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row['revoked']);
    }

    // ------------------------------------------------------------------
    // Audit log
    // ------------------------------------------------------------------

    public function testAuditRecordsAndFindsEvents(): void
    {
        $log = new AuditLog(self::db());
        $log->record('booking_created', 'corr-1', 'client-a', 42, 'key-1', ['total' => 310.0]);
        $log->record('booking_failed', 'corr-1', 'client-a', 0, 'key-1', []);

        $rows = $log->find('corr-1');
        $this->assertCount(2, $rows);
        $this->assertSame('booking_created', $rows[0]['event']);
        $this->assertSame(310.0, (float) $rows[0]['payload']['total']);
    }

    // ------------------------------------------------------------------
    // Rate limiter (brief v2 §10)
    // ------------------------------------------------------------------

    public function testRateLimiterAllowsUpToLimit(): void
    {
        $limiter = new RateLimiter(self::db());
        $bucket = 'test-bucket-' . bin2hex(random_bytes(4));
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($limiter->hit($bucket, 3, 60));
        }
        $this->assertFalse($limiter->hit($bucket, 3, 60));
    }

    public function testRateLimiterBucketsAreIndependent(): void
    {
        $limiter = new RateLimiter(self::db());
        $a = 'test-bucket-' . bin2hex(random_bytes(4));
        $b = 'test-bucket-' . bin2hex(random_bytes(4));
        $this->assertTrue($limiter->hit($a, 1, 60));
        $this->assertFalse($limiter->hit($a, 1, 60));
        $this->assertTrue($limiter->hit($b, 1, 60));
    }
}
