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
        $this->assertTrue($store->consume($id, 'attempt-1'));
        $this->assertSame('consumed', $store->get($id)['state']);
        // Second consume is a no-op, whoever tries.
        $this->assertFalse($store->consume($id, 'attempt-2'));
    }

    public function testOnlyTheOwningAttemptCanReopenAQuote(): void
    {
        $store = new QuoteStore(self::db());
        $id = $store->create('client-a', ['x' => 1], ['total' => 1.0], 1200);
        $store->consume($id, 'attempt-1');

        $this->assertFalse($store->reopen($id, 'attempt-2'), 'foreign attempts cannot reopen');
        $this->assertSame('consumed', $store->get($id)['state']);
        $this->assertTrue($store->reopen($id, 'attempt-1'));
        $this->assertSame('open', $store->get($id)['state']);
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
        $this->assertSame('in_flight', $takeover['existing']['state']);
    }

    public function testUnknownRowsAreTakenOverExactlyOnce(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-unknown', 'fp1', 3600);
        $store->mark('client-a', 'key-unknown', IdempotencyStore::STATE_UNKNOWN, null, null);

        $first = $store->claim('client-a', 'key-unknown', 'fp1', 3600);
        $this->assertTrue($first['claimed'], 'unknown rows are claimable for recovery');
        $second = $store->claim('client-a', 'key-unknown', 'fp1', 3600);
        $this->assertFalse($second['claimed'], 'the takeover is exclusive');
        $this->assertSame('in_flight', $second['existing']['state']);
    }

    public function testMarkAndReleaseNeverTouchRecordedOutcomes(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-guarded', 'fp1', 3600);
        $store->mark('client-a', 'key-guarded', IdempotencyStore::STATE_DONE, 7, ['status' => 201, 'body' => ['x' => 1]]);

        // A late loser cannot destroy or overwrite the recorded outcome.
        $this->assertFalse($store->mark('client-a', 'key-guarded', IdempotencyStore::STATE_FAILED, null, null));
        $store->release('client-a', 'key-guarded');
        $row = $store->get('client-a', 'key-guarded');
        $this->assertNotNull($row);
        $this->assertSame('done', $row['state']);
        $this->assertSame(7, $row['resa_id']);
    }

    public function testRecordedResponsesAreEncryptedAtRest(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-secret', 'fp1', 3600);
        $store->mark('client-a', 'key-secret', IdempotencyStore::STATE_DONE, 9, [
            'status' => 201,
            'body' => ['access_token' => 'rv_super_secret_token_value'],
        ]);

        $raw = self::db()->get_var(self::db()->prepare(
            "SELECT response FROM {$this->db()->prefix}hbook_ai_idempotency
             WHERE client_id = %s AND idem_key = %s",
            'client-a',
            'key-secret'
        ));
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('rv_super_secret_token_value', $raw, 'token is not stored in plaintext');
        // …but the replay decodes it verbatim.
        $this->assertSame(
            'rv_super_secret_token_value',
            $store->get('client-a', 'key-secret')['response']['body']['access_token']
        );
    }

    public function testExpiredRowsAreInvisibleBeforePurge(): void
    {
        $store = new IdempotencyStore(self::db());
        $store->claim('client-a', 'key-invisible', 'fp1', -10);
        $this->assertNull($store->get('client-a', 'key-invisible'), 'TTL is enforced at read time');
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

    public function testCaptureListenerRecordsApiBookings(): void
    {
        $store = new CaptureStore(self::db());
        $store->hookReservations();

        $resaId = self::createHBookReservation('CAPTR001', 'aa100001');
        $this->assertIsInt($resaId);

        $captured = $store->findByAlphanum('CAPTR001');
        $this->assertNotNull($captured);
        $this->assertSame($resaId, $captured['resa_id']);
        $this->assertSame(7, (int) $captured['resa_info']['accom_id']);
        $this->assertSame('aa100001', $captured['attempt_nonce']);
    }

    public function testWebsiteBookingsAreNotCaptured(): void
    {
        // Website/admin inserts carry no attempt nonce: they live in HBook's
        // own resa table and can never match nonce-bound recovery, so the
        // capture listener skips them (docs/phase-2 §3).
        $store = new CaptureStore(self::db());
        $store->hookReservations();

        self::createHBookReservation('WEB00001', null, '2027-05-10', '2027-05-13');
        $this->assertNull($store->findByAlphanum('WEB00001'));
        $this->assertNull($store->findSince(
            gmdate('Y-m-d H:i:s', time() - 300),
            self::ensureCustomer(),
            7,
            '2027-05-10',
            '2027-05-13',
            null
        ));
    }

    public function testCaptureFingerprintSearchFindsRecentRows(): void
    {
        $store = new CaptureStore(self::db());
        $store->hookReservations();
        self::createHBookReservation('CAPTR002', 'aa100002', '2027-06-05', '2027-06-08');

        $found = $store->findSince(
            gmdate('Y-m-d H:i:s', time() - 300),
            self::ensureCustomer(),
            7,
            '2027-06-05',
            '2027-06-08',
            'aa100002'
        );
        $this->assertNotNull($found);
        $this->assertSame('CAPTR002', $found['alphanum_id']);

        $miss = $store->findSince(
            gmdate('Y-m-d H:i:s', time() - 300),
            self::ensureCustomer(),
            7,
            '2027-06-05',
            '2027-06-09',
            'aa100002'
        );
        $this->assertNull($miss);
    }

    public function testCaptureNonceBindsRecoveryToTheAttempt(): void
    {
        $store = new CaptureStore(self::db());
        $store->hookReservations();

        // The loopback body carries the attempt nonce; the capture listener
        // stores it from $_POST (the sub-request's form body).
        self::createHBookReservation('CAPTR003', 'abc123', '2027-07-05', '2027-07-08');

        $found = $store->findSince(
            gmdate('Y-m-d H:i:s', time() - 300),
            self::ensureCustomer(),
            7,
            '2027-07-05',
            '2027-07-08',
            'abc123'
        );
        $this->assertNotNull($found);
        $this->assertSame('CAPTR003', $found['alphanum_id']);

        // A foreign attempt (or website booking) is never adopted.
        $foreign = $store->findSince(
            gmdate('Y-m-d H:i:s', time() - 300),
            self::ensureCustomer(),
            7,
            '2027-07-05',
            '2027-07-08',
            'fff999'
        );
        $this->assertNull($foreign);
    }

    /**
     * Create one reservation through HBook's own HbDataBaseActions::create_resa()
     * (which fires hb_create_reservation — the hook the capture listener uses).
     */
    private static function createHBookReservation(
        string $alphanum,
        ?string $attemptNonce = null,
        string $checkIn = '2027-04-05',
        string $checkOut = '2027-04-08'
    ): int {
        $hbdb = new \HbDataBaseActions();
        if ($attemptNonce !== null) {
            // Mirror the loopback body: the capture listener reads the nonce
            // from $_POST of the request that created the reservation.
            $_POST['hbook-ai-attempt-nonce'] = $attemptNonce;
        }
        try {
            $id = $hbdb->create_resa([
            'check_in' => $checkIn,
            'check_out' => $checkOut,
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
        } finally {
            unset($_POST['hbook-ai-attempt-nonce']);
        }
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
