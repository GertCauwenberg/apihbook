<?php
/**
 * Differential tests for the quote/commit reservation API (Phase 2).
 *
 * Covers the reservation acceptance matrix (docs/phase-0/09 §9.3): booking
 * side effects vs the website flow (customer, status, unit assignment,
 * blocking, logs, email, counters), idempotent replay and conflicts, quote
 * lifecycle (expiry, single use), reservation access tokens, admin-branch
 * isolation and janitor interplay.
 *
 * All creates run through the real loopback: the sub-request executes
 * HBook's own hb_create_resa() in the WordPress container.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use PHPUnit\Framework\TestCase;

final class ReservationDifferentialTest extends TestCase
{
    private static string $readKey = '';
    private static string $quoteKey = '';
    private static string $bookKey = '';
    private static string $otherClientKey = '';
    private static int $accomId = 0;

    /** Unique per run: idempotency rows survive across runs in the test DB. */
    private static string $runId = '';

    /** @var list<array{0: int, 1: int}> per-test stay start offsets. */
    private static int $stayCursor = 0;

    public static function setUpBeforeClass(): void
    {
        self::$runId = bin2hex(random_bytes(4));
        $spec = FixtureMatrix::all()['single_season_flat_rate'];
        $spec['options'] = array_merge((array) $spec['options'], [
            'hb_deposit_type' => 'percentage',
            'hb_deposit_amount' => '30',
            'hb_resa_website_status' => 'new',
            'hb_resa_unpaid_has_confirmation' => 'no',
            'hb_resa_paid_has_confirmation' => 'no',
        ]);
        $builder = new FixtureBuilder();
        $builder->build($spec);

        // One client with all scopes (per-scope keys share the client id),
        // one read-only client, one different client for binding tests.
        $auth = new ApiKeyAuth();
        self::$readKey = $auth->createKey([ApiKeyAuth::SCOPE_READ], 'test-client-readonly');
        self::$quoteKey = $auth->createKey([ApiKeyAuth::SCOPE_QUOTE], 'test-client-main');
        self::$bookKey = $auth->createKey([ApiKeyAuth::SCOPE_BOOK], 'test-client-main');
        self::$otherClientKey = $auth->createKey([ApiKeyAuth::SCOPE_QUOTE], 'test-client-other');

        $posts = get_posts([
            'post_type' => 'hb_accommodation',
            'post_status' => 'publish',
            'numberposts' => 1,
            'orderby' => 'ID',
            'order' => 'ASC',
        ]);
        self::$accomId = $posts ? (int) $posts[0]->ID : 0;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    private function call(string $method, string $route, array $params = [], ?string $key = null, array $headers = []): object
    {
        $request = new \WP_REST_Request($method, '/hbook-ai/v1' . $route);
        foreach ($params as $name => $value) {
            $request->set_param($name, $value);
        }
        if ($key !== null) {
            $request->set_header('authorization', 'Bearer ' . $key);
        }
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }
        return rest_do_request($request);
    }

    /**
     * @return array{code: string, status: int, data: array<string, mixed>}|null
     */
    private function errorFrom(object $response): ?array
    {
        if ($response instanceof \WP_Error) {
            $data = (array) $response->get_error_data();
            return [
                'code' => (string) $response->get_error_code(),
                'status' => (int) ($data['status'] ?? 0),
                'data' => $data,
            ];
        }
        $data = $response->get_data();
        if (is_array($data) && isset($data['code'], $data['message'])) {
            $inner = (array) ($data['data'] ?? []);
            return [
                'code' => (string) $data['code'],
                'status' => (int) ($inner['status'] ?? $response->get_status()),
                'data' => $inner,
            ];
        }
        return null;
    }

    /**
     * A unique 3-night stay per call so bookings never collide on the
     * single-unit fixture (2 adults, 300 at 100/night).
     *
     * @return array<string, mixed>
     */
    private static function stay(): array
    {
        self::$stayCursor++;
        $start = new \DateTimeImmutable('2027-06-01 +' . (self::$stayCursor * 7) . ' days');
        $end = $start->modify('+3 days');
        return [
            'accommodation_id' => self::$accomId,
            'check_in' => $start->format('Y-m-d'),
            'check_out' => $end->format('Y-m-d'),
            'adults' => 2,
            'children' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function guest(string $email): array
    {
        return [
            'email' => $email,
            'fields' => ['first_name' => 'Jane', 'last_name' => 'Doe'],
        ];
    }

    /**
     * @param array<string, mixed> $stay
     * @return array<string, mixed> quote response data
     */
    private function quote(array $stay, ?string $key = null): array
    {
        $response = $this->call('POST', '/quotes', $stay, $key ?? self::$quoteKey);
        $this->assertNull($this->errorFrom($response), 'quote should succeed');
        return (array) $response->get_data();
    }

    /**
     * Idempotency key unique per run (rows persist across runs in the DB).
     */
    private static function idemKey(string $base): string
    {
        return $base . '-' . self::$runId;
    }

    /**
     * Create a reservation and fail loudly if it did not succeed.
     *
     * @param array<string, mixed> $quote
     * @return array<string, mixed> response body
     */
    private function createReservation(array $quote, string $idemKey, array $guest, ?string $key = null): array
    {
        $response = $this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => $idemKey,
            'guest_approved' => true,
            'guest' => $guest,
        ], $key ?? self::$bookKey);
        $error = $this->errorFrom($response);
        $this->assertNull($error, 'create should succeed, got: ' . json_encode($error));
        return (array) $response->get_data();
    }

    private function db(): \wpdb
    {
        global $wpdb;
        return $wpdb;
    }

    /**
     * Invoice counter value straight from the DB (bypasses WP option caches;
     * absent means the HBook default 1).
     */
    private function invoiceCounter(): string
    {
        $value = $this->db()->get_var(
            "SELECT option_value FROM {$this->db()->options}
             WHERE option_name = 'hb_invoice_counter_next_value'"
        );
        return $value === null ? '1' : (string) $value;
    }

    // ------------------------------------------------------------------
    // Quotes
    // ------------------------------------------------------------------

    public function testQuoteRequiresQuoteScope(): void
    {
        $error = $this->errorFrom($this->call('POST', '/quotes', self::stay(), self::$readKey));
        $this->assertNotNull($error);
        $this->assertSame('hbook_ai_unauthorized', $error['code']);
        $this->assertSame(401, $error['status']);
    }

    public function testQuoteIsCreatedWithTotals(): void
    {
        $quote = $this->quote(self::stay());
        $this->assertMatchesRegularExpression('/^qt_[0-9a-f]{32}$/', $quote['quote_id']);
        $this->assertSame('open', $quote['state']);
        $this->assertSame('USD', $quote['quote']['currency']);
        $this->assertSame(300.0, (float) $quote['quote']['total']);
        $this->assertSame(90.0, (float) $quote['quote']['deposit']);
    }

    public function testQuoteTimestampsCarryTimezoneAndTtlIsSixtyMinutes(): void
    {
        $quote = $this->quote(self::stay());
        $isoUtc = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/';
        $this->assertMatchesRegularExpression($isoUtc, (string) $quote['expires_at']);
        $this->assertMatchesRegularExpression(
            $isoUtc,
            (string) $quote['quote']['availability']['checked_at']
        );
        $this->assertEqualsWithDelta(
            time() + \HBookAiApi\ReservationService::QUOTE_TTL,
            (int) strtotime((string) $quote['expires_at']),
            5,
            'expires_at is 60 minutes after issuance'
        );
    }

    public function testQuoteRejectsUnknownParameter(): void
    {
        $stay = self::stay();
        $stay['manual_discount'] = 10;
        $error = $this->errorFrom($this->call('POST', '/quotes', $stay, self::$quoteKey));
        $this->assertNotNull($error);
        $this->assertSame(400, $error['status']);
        $this->assertContains('unknown_parameter', (array) $error['data']['details']);
    }

    public function testQuoteUnknownAccommodationIs404(): void
    {
        $stay = self::stay();
        $stay['accommodation_id'] = 999999;
        $error = $this->errorFrom($this->call('POST', '/quotes', $stay, self::$quoteKey));
        $this->assertNotNull($error);
        $this->assertSame('not_found', $error['code']);
        $this->assertSame(404, $error['status']);
    }

    public function testQuoteIsBoundToItsClient(): void
    {
        $quote = $this->quote(self::stay());
        $error = $this->errorFrom($this->call('GET', '/quotes/' . $quote['quote_id'], [], self::$otherClientKey));
        $this->assertNotNull($error);
        $this->assertSame('quote_not_found', $error['code']);
        $this->assertSame(404, $error['status']);
    }

    public function testGetQuoteReturnsSnapshot(): void
    {
        $quote = $this->quote(self::stay());
        $response = $this->call('GET', '/quotes/' . $quote['quote_id'], [], self::$quoteKey);
        $this->assertNull($this->errorFrom($response));
        $data = (array) $response->get_data();
        $this->assertSame('open', $data['state']);
        $this->assertSame($quote['quote_id'], $data['quote_id']);
        $this->assertArrayHasKey('expires_at', $data);
        $this->assertSame($quote['expires_at'], $data['expires_at']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
            (string) $data['expires_at']
        );
        $snapshot = (array) $data['quote'];
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
            (string) $snapshot['availability']['checked_at']
        );
    }

    // ------------------------------------------------------------------
    // Reservation creation: happy path and side effects (9.3 #1)
    // ------------------------------------------------------------------

    public function testCreateReservationHappyPath(): void
    {
        update_option('hb_resa_website_status', 'new');
        update_option('hb_resa_unpaid_has_confirmation', 'no');

        $stay = self::stay();
        $guest = self::guest('happy@example.com');
        $quote = $this->quote($stay);
        // Read the counter straight from the DB: WordPress caches negative
        // option lookups per process and the increment happens in the
        // loopback sub-request.
        $invoiceBefore = (int) $this->invoiceCounter();

        $response = $this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('happy-path-1'),
            'guest_approved' => true,
            'guest' => $guest,
        ], self::$bookKey);
        $this->assertNull($this->errorFrom($response), 'create should succeed');
        $body = (array) $response->get_data();
        $this->assertSame(201, $response->get_status());

        $reservation = (array) $body['reservation'];
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $reservation['reference']);
        $this->assertSame('new', $reservation['status']);
        $this->assertSame('request_received', $reservation['derived_state']);
        $this->assertSame(300.0, (float) $reservation['price']);
        $this->assertSame(90.0, (float) $reservation['deposit']);
        $this->assertGreaterThan(0, (int) $reservation['accom_num'], 'unit assigned for immediate confirmation');
        $this->assertStringStartsWith('rv_', (string) $body['access_token']);

        // Side effects (docs/phase-0/03 §3.2) verified against HBook rows.
        $db = $this->db();
        $hbdb = new \HbDataBaseActions();
        $row = $hbdb->get_resa_by_alphanum($reservation['reference']);
        $this->assertIsArray($row);
        $this->assertSame('new', (string) $row['status']);
        $this->assertSame('0', (string) $row['booking_form_num'], 'booking_form_num is always 0 (docs/phase-0/06)');
        $this->assertSame('website', (string) $row['origin'], 'handler hardcodes origin=website (brief v2 §7.3)');
        $this->assertSame(0, (int) $row['paid']);
        $this->assertSame('offline', (string) $row['payment_type']);

        // Customer upsert.
        $customer = $hbdb->get_single('customers', (int) $row['customer_id']);
        $this->assertIsArray($customer);
        $this->assertSame('happy@example.com', (string) $customer['email']);

        // Unit now blocked by the reservation (single-unit fixture).
        $availability = $this->call('POST', '/availability', [
            'check_in' => $stay['check_in'],
            'check_out' => $stay['check_out'],
            'adults' => 2,
            'children' => 0,
        ], self::$readKey);
        $results = (array) ((array) $availability->get_data())['results'];
        $this->assertSame([], array_filter(
            $results,
            fn ($row) => (int) ($row['accommodation_id'] ?? 0) === self::$accomId
                && !empty($row['available'])
        ), 'booked unit is no longer available');

        // Email log for the new_resa template.
        $emails = $hbdb->get_email_logs_by_resa_id((int) $row['id'], 0);
        $this->assertNotEmpty($emails, 'new_resa email sent/logged');

        // Invoice counter incremented.
        $this->assertSame($invoiceBefore + 1, (int) $this->invoiceCounter());

        // Reservation log insert event.
        $logs = $db->get_var($db->prepare(
            "SELECT COUNT(*) FROM {$db->prefix}hb_resa_logs WHERE resa_id = %d AND event = 'insert'",
            (int) $row['id']
        ));
        $this->assertSame(1, (int) $logs);
    }

    public function testStatusPendingDefersUnitWhenConfirmationRequired(): void
    {
        update_option('hb_resa_website_status', 'new');
        update_option('hb_resa_unpaid_has_confirmation', 'yes');

        $stay = self::stay();
        $quote = $this->quote($stay);
        $response = $this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('pending-defer-1'),
            'guest_approved' => true,
            'guest' => self::guest('pending@example.com'),
        ], self::$bookKey);
        $this->assertNull($this->errorFrom($response));
        $reservation = (array) ((array) $response->get_data())['reservation'];

        $this->assertSame('pending', $reservation['status']);
        $this->assertSame('pending', $reservation['derived_state']);
        $this->assertSame(0, (int) $reservation['accom_num'], 'unit assignment deferred');

        // Pending rows do not block availability (docs/phase-0/05 §5.2).
        $availability = $this->call('POST', '/availability', [
            'check_in' => $stay['check_in'],
            'check_out' => $stay['check_out'],
            'adults' => 2,
            'children' => 0,
        ], self::$readKey);
        $results = (array) ((array) $availability->get_data())['results'];
        $this->assertNotEmpty(array_filter(
            $results,
            fn ($row) => (int) ($row['accommodation_id'] ?? 0) === self::$accomId
                && !empty($row['available'])
        ), 'pending reservation does not block the unit');

        update_option('hb_resa_unpaid_has_confirmation', 'no');
    }

    public function testStatusConfirmedWhenConfigured(): void
    {
        update_option('hb_resa_website_status', 'confirmed');
        update_option('hb_resa_unpaid_has_confirmation', 'no');

        $quote = $this->quote(self::stay());
        $response = $this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('confirmed-1'),
            'guest_approved' => true,
            'guest' => self::guest('confirmed@example.com'),
        ], self::$bookKey);
        $this->assertNull($this->errorFrom($response));
        $reservation = (array) ((array) $response->get_data())['reservation'];
        $this->assertSame('confirmed', $reservation['status']);
        $this->assertSame('confirmed', $reservation['derived_state']);

        update_option('hb_resa_website_status', 'new');
    }

    // ------------------------------------------------------------------
    // Idempotency (9.3 #2)
    // ------------------------------------------------------------------

    public function testReplayReturnsRecordedResponseWithoutDuplicate(): void
    {
        $guest = self::guest('replay@example.com');
        $quote = $this->quote(self::stay());
        $payload = [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('replay-1'),
            'guest_approved' => true,
            'guest' => $guest,
        ];
        $first = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertNull($this->errorFrom($first));
        $second = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertNull($this->errorFrom($second));

        // Wire-identical: the recorded response replays verbatim (PHP
        // int/float typing after the JSON round-trip is not part of it).
        $this->assertSame(
            json_encode($first->get_data()),
            json_encode($second->get_data()),
            'replay returns the recorded response'
        );
        $count = $this->db()->get_var(
            "SELECT COUNT(*) FROM {$this->db()->prefix}hb_resa WHERE customer_id IN
             (SELECT id FROM {$this->db()->prefix}hb_customers WHERE email = 'replay@example.com')"
        );
        $this->assertSame(1, (int) $count, 'exactly one reservation');
    }

    public function testReplayWithDifferentPayloadIsConflict(): void
    {
        $guest = self::guest('conflict@example.com');
        $quote = $this->quote(self::stay());
        $payload = [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('conflict-1'),
            'guest_approved' => true,
            'guest' => $guest,
        ];
        $first = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertNull($this->errorFrom($first));

        $payload['guest'] = self::guest('someone-else@example.com');
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('idempotency_key_conflict', $error['code']);
        $this->assertSame(409, $error['status']);
    }

    public function testSoldOutRejectionIsRecordedAndReplayed(): void
    {
        $stay = self::stay();
        $quote = $this->quote($stay);
        // Steal the single unit behind the service's back (website-side race).
        self::stealUnit((int) $stay['accommodation_id'], $stay['check_in'], $stay['check_out']);

        $payload = [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('sold-out-1'),
            'guest_approved' => true,
            'guest' => self::guest('soldout@example.com'),
        ];
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('sold_out', $error['code']);
        $this->assertSame(409, $error['status']);

        // Recorded failure: replay returns the same outcome, no new attempt.
        $replay = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        $this->assertNotNull($replay);
        $this->assertSame('sold_out', $replay['code']);
    }

    /**
     * Occupy the unit with a direct HBook reservation (status new blocks).
     */
    private static function stealUnit(int $accomId, string $checkIn, string $checkOut): void
    {
        $hbdb = new \HbDataBaseActions();
        $customerId = (int) $hbdb->get_customer_id('thief@example.com');
        if (!$customerId) {
            $customerId = (int) $hbdb->create_customer('thief@example.com', ['first_name' => 'Thief']);
        }
        $id = $hbdb->create_resa([
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => 2,
            'children' => 0,
            'accom_id' => $accomId,
            'accom_num' => 1,
            'accom_price' => 300,
            'discount' => '{"accom":[],"global":[]}',
            'price' => 300,
            'deposit' => 0,
            'customer_id' => $customerId,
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
            'alphanum_id' => 'STOLEN' . random_int(10, 99),
            'invoice_counter' => 1,
            'status' => 'new',
        ]);
        if ((int) $id <= 0) {
            throw new \RuntimeException('stealUnit failed: ' . $GLOBALS['wpdb']->last_error);
        }
    }

    // ------------------------------------------------------------------
    // Quote lifecycle
    // ------------------------------------------------------------------

    public function testExpiredQuoteIs410(): void
    {
        $quote = $this->quote(self::stay());
        $this->db()->update(
            $this->db()->prefix . 'hbook_ai_quotes',
            ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)],
            ['quote_id' => $quote['quote_id']]
        );
        $error = $this->errorFrom($this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('expired-1'),
            'guest_approved' => true,
            'guest' => self::guest('expired@example.com'),
        ], self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('quote_expired', $error['code']);
        $this->assertSame(410, $error['status']);
    }

    public function testConsumedQuoteIs409(): void
    {
        $guest = self::guest('single-use@example.com');
        $quote = $this->quote(self::stay());
        $first = $this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('single-use-1'),
            'guest_approved' => true,
            'guest' => $guest,
        ], self::$bookKey);
        $this->assertNull($this->errorFrom($first));

        $error = $this->errorFrom($this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('single-use-2'),
            'guest_approved' => true,
            'guest' => self::guest('another@example.com'),
        ], self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('quote_consumed', $error['code']);
        $this->assertSame(409, $error['status']);
    }

    public function testUnknownQuoteIs404(): void
    {
        $error = $this->errorFrom($this->call('POST', '/reservations', [
            'quote_id' => 'qt_' . str_repeat('a', 32),
            'idempotency_key' => self::idemKey('unknown-quote-1'),
            'guest_approved' => true,
            'guest' => self::guest('unknown@example.com'),
        ], self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('quote_not_found', $error['code']);
        $this->assertSame(404, $error['status']);
    }

    // ------------------------------------------------------------------
    // Approval and input isolation (9.3 #7)
    // ------------------------------------------------------------------

    public function testMissingApprovalIs400(): void
    {
        $quote = $this->quote(self::stay());
        $error = $this->errorFrom($this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('no-approval-1'),
            'guest' => self::guest('noapproval@example.com'),
        ], self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('approval_required', $error['code']);
        $this->assertSame(400, $error['status']);
    }

    public function testAdminOnlyInputsAreRejected(): void
    {
        $quote = $this->quote(self::stay());

        // Arbitrary status / manual discount at the top level.
        $payload = [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('admin-1'),
            'guest_approved' => true,
            'guest' => self::guest('admin@example.com'),
            'hb-new-resa-status' => 'confirmed',
        ];
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame(400, $error['status']);
        $this->assertContains('unknown_parameter', (array) $error['data']['details']);

        // Admin-style fields inside guest details.
        $payload = [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('admin-2'),
            'guest_approved' => true,
            'guest' => array_merge(self::guest('admin@example.com'), [
                'fields' => ['first_name' => 'Jane', 'last_name' => 'Doe', 'hb-admin-comment' => 'x'],
            ]),
        ];
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('validation_failed', $error['code']);
        $this->assertContains('unknown_field', (array) $error['data']['details']);
    }

    public function testLocationCodesAreValidatedAgainstHBookLists(): void
    {
        $quote = $this->quote(self::stay());

        // Unknown country code (valid ISO shape, absent from HBook's list).
        $error = $this->errorFrom($this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('location-bad-country'),
            'guest_approved' => true,
            'guest' => array_merge(self::guest('location@example.com'), [
                'fields' => [
                    'first_name' => 'Jane',
                    'last_name' => 'Doe',
                    'country_iso' => 'ZZ',
                ],
            ]),
        ], self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('validation_failed', $error['code']);
        $this->assertContains('invalid_field_value', (array) $error['data']['details']);

        // HBook stores region codes in US-XX / CA-XX form, not two-letter form.
        $error = $this->errorFrom($this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => self::idemKey('location-short-state'),
            'guest_approved' => true,
            'guest' => array_merge(self::guest('location@example.com'), [
                'fields' => [
                    'first_name' => 'Jane',
                    'last_name' => 'Doe',
                    'country_iso' => 'US',
                ],
                'usa_state_iso' => 'CA',
            ]),
        ], self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('validation_failed', $error['code']);
        $this->assertContains('invalid_field_value', (array) $error['data']['details']);

        // Canonical codes pass validation and are stored as submitted.
        $created = $this->createReservation($quote, self::idemKey('location-ok'), [
            'email' => 'location@example.com',
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'US',
            ],
            'usa_state_iso' => 'US-CA',
        ]);
        $hbdb = new \HbDataBaseActions();
        $row = $hbdb->get_resa_by_alphanum((string) $created['reservation']['reference']);
        $this->assertIsArray($row);
        $customer = $hbdb->get_single('customers', (int) $row['customer_id']);
        $info = json_decode((string) $customer['info'], true);
        $this->assertSame('US', $info['country_iso']);
        $this->assertSame('US-CA', $info['usa_state_iso']);
    }

    public function testMultiAccommodationInputIsRejected(): void
    {
        $stay = self::stay();
        $stay['accommodation_ids'] = [self::$accomId, self::$accomId];
        $error = $this->errorFrom($this->call('POST', '/quotes', $stay, self::$quoteKey));
        $this->assertNotNull($error);
        $this->assertSame(400, $error['status']);
        $this->assertContains('unknown_parameter', (array) $error['data']['details']);
    }

    public function testBookScopeRequiredForCreate(): void
    {
        $error = $this->errorFrom($this->call('POST', '/reservations', [], self::$quoteKey));
        $this->assertNotNull($error);
        $this->assertSame('hbook_ai_unauthorized', $error['code']);
        $this->assertSame(401, $error['status']);
    }

    // ------------------------------------------------------------------
    // Reservation access tokens (9.3 #6)
    // ------------------------------------------------------------------

    public function testReservationRequiresAccessToken(): void
    {
        $guest = self::guest('tokens@example.com');
        $quote = $this->quote(self::stay());
        $created = $this->createReservation($quote, self::idemKey('tokens-1'), $guest);
        $reference = (string) $created['reservation']['reference'];
        $token = (string) $created['access_token'];

        // Reference alone (alphanum_id) is never sufficient.
        $error = $this->errorFrom($this->call('GET', '/reservations/' . $reference, [], self::$readKey));
        $this->assertNotNull($error);
        $this->assertSame('invalid_access_token', $error['code']);
        $this->assertSame(401, $error['status']);

        // Wrong token is rejected.
        $error = $this->errorFrom($this->call(
            'GET',
            '/reservations/' . $reference,
            [],
            self::$readKey,
            ['x-reservation-token' => 'rv_wrong']
        ));
        $this->assertNotNull($error);
        $this->assertSame('invalid_access_token', $error['code']);

        // The issued token retrieves the reservation.
        $response = $this->call(
            'GET',
            '/reservations/' . $reference,
            [],
            self::$readKey,
            ['x-reservation-token' => $token]
        );
        $this->assertNull($this->errorFrom($response));
        $data = (array) $response->get_data();
        $this->assertSame($reference, $data['reference']);
        $this->assertSame('tokens@example.com', $data['guest']['email']);
    }

    public function testRevokedTokenIs403(): void
    {
        $quote = $this->quote(self::stay());
        $created = $this->createReservation($quote, self::idemKey('revoked-1'), self::guest('revoked@example.com'));
        $reference = (string) $created['reservation']['reference'];

        (new \HBookAiApi\TokenStore($this->db()))->revoke((int) $created['reservation']['id']);
        $error = $this->errorFrom($this->call(
            'GET',
            '/reservations/' . $reference,
            [],
            self::$readKey,
            ['x-reservation-token' => (string) $created['access_token']]
        ));
        $this->assertNotNull($error);
        $this->assertSame('access_token_revoked', $error['code']);
        $this->assertSame(403, $error['status']);
    }

    // ------------------------------------------------------------------
    // Guest schema discovery + janitor interplay (9.3 #9)
    // ------------------------------------------------------------------

    public function testCustomerFieldsExposeSchema(): void
    {
        $response = $this->call('GET', '/customer-fields', [], self::$readKey);
        $this->assertNull($this->errorFrom($response));
        $data = (array) $response->get_data();
        $ids = array_column((array) $data['customer_fields'], 'id');
        $this->assertContains('email', $ids);
        $this->assertContains('first_name', $ids);
        $this->assertSame('email', $data['notes']['email_field']);
    }

    public function testOfflineBookingSurvivesJanitor(): void
    {
        $quote = $this->quote(self::stay());
        $created = $this->createReservation($quote, self::idemKey('janitor-1'), self::guest('janitor@example.com'));

        // HBook's own cleanup runs on init (brief v2 §7.4); offline bookings
        // must survive it (docs/phase-0/09 §9.3 #9).
        $utils = new \HbUtils(new \HbDataBaseActions(), \HBookAiApi\HBookBridge::LATEST_TESTED_VERSION);
        $utils->check_delete_uncompleted_resa();

        $row = (new \HbDataBaseActions())->get_resa_by_alphanum((string) $created['reservation']['reference']);
        $this->assertIsArray($row, 'offline reservation survives the janitor');
    }
}
