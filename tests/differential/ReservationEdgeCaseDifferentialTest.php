<?php
/**
 * Differential tests for the reservation edge cases (docs/phase-0/09 §9.3):
 *
 *   #3 unknown-outcome recovery via the capture table (both scenarios),
 *   #4 price drift pre-create (409) and post-create discrepancy parking,
 *   #5 GET_LOCK serialization and parallel creates.
 *
 * Failure seams (brief v2 §7 test hooks):
 *   hbook_ai_loopback_pre_request  -> abort before send (nothing created)
 *   hbook_ai_loopback_response     -> discard the response (created, lost)
 *   hbook_ai_quote_recompute       -> stale recompute (mid-request change)
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use HBookAiApi\ReservationService;
use PHPUnit\Framework\TestCase;

final class ReservationEdgeCaseDifferentialTest extends TestCase
{
    private static string $quoteKey = '';
    private static string $bookKey = '';
    private static string $readKey = '';
    private static int $accomId = 0;
    private static string $runId = '';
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
        (new FixtureBuilder())->build($spec);

        $auth = new ApiKeyAuth();
        self::$readKey = $auth->createKey([ApiKeyAuth::SCOPE_READ], 'edge-client');
        self::$quoteKey = $auth->createKey([ApiKeyAuth::SCOPE_QUOTE], 'edge-client');
        self::$bookKey = $auth->createKey([ApiKeyAuth::SCOPE_BOOK], 'edge-client');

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
    // Helpers (mirror ReservationDifferentialTest)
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
     * @return array<string, mixed>
     */
    private static function stay(): array
    {
        self::$stayCursor++;
        $start = new \DateTimeImmutable('2027-03-01 +' . (self::$stayCursor * 7) . ' days');
        return [
            'accommodation_id' => self::$accomId,
            'check_in' => $start->format('Y-m-d'),
            'check_out' => $start->modify('+3 days')->format('Y-m-d'),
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
            'fields' => ['first_name' => 'Edge', 'last_name' => 'Case'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quote(array $stay): array
    {
        $response = $this->call('POST', '/quotes', $stay, self::$quoteKey);
        $this->assertNull($this->errorFrom($response), 'quote should succeed');
        return (array) $response->get_data();
    }

    /**
     * @return array<string, mixed>
     */
    private function createPayload(array $quote, string $idemKey, array $guest): array
    {
        return [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => $idemKey . '-' . self::$runId,
            'guest_approved' => true,
            'guest' => $guest,
        ];
    }

    private function db(): \wpdb
    {
        global $wpdb;
        return $wpdb;
    }

    private function countReservationsFor(string $email): int
    {
        return (int) $this->db()->get_var($this->db()->prepare(
            "SELECT COUNT(*) FROM {$this->db()->prefix}hb_resa
             WHERE customer_id IN (SELECT id FROM {$this->db()->prefix}hb_customers WHERE email = %s)",
            $email
        ));
    }

    // ------------------------------------------------------------------
    // #4 Price drift
    // ------------------------------------------------------------------

    public function testPreCreateDriftAbortsAndKeyStaysReusable(): void
    {
        $stay = self::stay();
        $guest = self::guest('drift@example.com');
        $quote = $this->quote($stay);
        $payload = $this->createPayload($quote, 'drift-pre', $guest);

        // Config changes after the quote: deposit 30% -> 50%.
        update_option('hb_deposit_amount', '50');
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        $this->assertNotNull($error);
        $this->assertSame('price_drift', $error['code']);
        $this->assertSame(409, $error['status']);
        $this->assertNotEmpty((array) ($error['data']['fields'] ?? []));
        $this->assertArrayHasKey('expected', $error['data']);
        $this->assertArrayHasKey('actual', $error['data']);
        $this->assertSame(0, $this->countReservationsFor('drift@example.com'), 'no reservation on drift abort');

        // Nothing was attempted: the same key works once the guest re-approves
        // (here: the config is restored to the quoted state).
        update_option('hb_deposit_amount', '30');
        $response = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertNull($this->errorFrom($response), 'released key retries successfully');
        $this->assertSame(1, $this->countReservationsFor('drift@example.com'));
    }

    public function testPostCreateDiscrepancyParksReservationPending(): void
    {
        $stay = self::stay();
        $guest = self::guest('discrepancy@example.com');
        $quote = $this->quote($stay);
        $snapshot = (array) $quote['quote'];
        $payload = $this->createPayload($quote, 'drift-post', $guest);

        // Simulate a config change inside the guard's blind window: the
        // recompute sees the stale quote while the loopback sub-request
        // (fresh process) computes the new rates (brief v2 §8.4 edge).
        $recompute = static function () use ($snapshot): array {
            return $snapshot;
        };
        add_filter('hbook_ai_quote_recompute', $recompute, 10, 0);
        $this->db()->query("UPDATE {$this->db()->prefix}hb_rates SET amount = 250");

        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));

        remove_filter('hbook_ai_quote_recompute', $recompute, 10);
        $this->db()->query("UPDATE {$this->db()->prefix}hb_rates SET amount = 100");

        $this->assertNotNull($error);
        $this->assertSame('price_discrepancy', $error['code']);
        $this->assertSame(409, $error['status']);
        $this->assertSame(300.0, (float) $error['data']['quote_totals']['total']);
        $this->assertSame(750.0, (float) $error['data']['actual_totals']['total']);

        // The reservation exists, parked in pending with the blocks kept
        // (docs/phase-0/08 §8.2), and its token still authorizes retrieval.
        $reservation = (array) $error['data']['reservation'];
        $this->assertSame('pending', $reservation['status']);
        $this->assertSame(750.0, (float) $reservation['price']);
        $this->assertSame(1, $this->countReservationsFor('discrepancy@example.com'));

        $get = $this->call(
            'GET',
            '/reservations/' . $reservation['reference'],
            [],
            self::$readKey,
            ['x-reservation-token' => (string) $error['data']['access_token']]
        );
        $this->assertNull($this->errorFrom($get));
        $this->assertSame('pending', ((array) $get->get_data())['status']);

        // The idempotent replay returns the recorded discrepancy verbatim.
        $replay = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        $this->assertNotNull($replay);
        $this->assertSame('price_discrepancy', $replay['code']);
        $this->assertSame(
            json_encode($error['data']),
            json_encode($replay['data']),
            'recorded discrepancy replays identically'
        );

        // Audit trail recorded the parking.
        $this->assertContains('price_discrepancy_parked', $this->allAuditEvents());
    }

    /**
     * @return list<string>
     */
    private function allAuditEvents(): array
    {
        return (array) $this->db()->get_col(
            "SELECT event FROM {$this->db()->prefix}hbook_ai_audit"
        );
    }

    // ------------------------------------------------------------------
    // #3 Unknown outcomes
    // ------------------------------------------------------------------

    public function testUnknownOutcomeWithoutCreationResolvesOnRetry(): void
    {
        $stay = self::stay();
        $guest = self::guest('timeout-none@example.com');
        $quote = $this->quote($stay);
        $payload = $this->createPayload($quote, 'timeout-none', $guest);

        // Transport failure before anything was sent: nothing was created.
        $abort = static function ($pre) {
            return new \WP_Error('http_request_failed', 'Connection timed out');
        };
        add_filter('hbook_ai_loopback_pre_request', $abort, 10, 1);
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        remove_filter('hbook_ai_loopback_pre_request', $abort, 10);

        $this->assertNotNull($error);
        $this->assertSame('outcome_unknown', $error['code']);
        $this->assertSame(504, $error['status']);
        $this->assertTrue((bool) ($error['data']['retryable'] ?? false));
        $this->assertSame(0, $this->countReservationsFor('timeout-none@example.com'));

        // The capture table says "not created": the same key retries safely.
        $response = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertNull($this->errorFrom($response), 'retry resolves the unknown outcome');
        $body = (array) $response->get_data();
        $this->assertSame('created', $body['outcome']);
        $this->assertSame(1, $this->countReservationsFor('timeout-none@example.com'));
    }

    public function testUnknownOutcomeWithCreationResolvesViaCapture(): void
    {
        $stay = self::stay();
        $guest = self::guest('timeout-created@example.com');
        $quote = $this->quote($stay);
        $payload = $this->createPayload($quote, 'timeout-created', $guest);

        // The sub-request runs and creates the reservation, but its response
        // is lost on the way back (brief v2 §7.4).
        $discard = static function (): ?string {
            return null;
        };
        add_filter('hbook_ai_loopback_response', $discard, 10, 0);
        $response = $this->call('POST', '/reservations', $payload, self::$bookKey);
        remove_filter('hbook_ai_loopback_response', $discard, 10);

        $this->assertNull($this->errorFrom($response), 'capture recovery resolves the attempt');
        $body = (array) $response->get_data();
        $this->assertSame('recovered', $body['outcome']);
        $this->assertSame(200, $response->get_status());
        $this->assertSame(1, $this->countReservationsFor('timeout-created@example.com'));

        // Replay: recorded response, still exactly one reservation.
        $replay = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertSame(json_encode($body), json_encode($replay->get_data()));
        $this->assertSame(1, $this->countReservationsFor('timeout-created@example.com'));

        $this->assertContains('outcome_recovered', $this->allAuditEvents());
    }

    // ------------------------------------------------------------------
    // #5 Concurrency
    // ------------------------------------------------------------------

    public function testLockNotAcquiredAbortsBeforeAnyAttempt(): void
    {
        if (!class_exists('mysqli')) {
            $this->markTestSkipped('mysqli unavailable');
        }
        $stay = self::stay();
        $guest = self::guest('locked@example.com');
        $quote = $this->quote($stay);
        $payload = $this->createPayload($quote, 'locked', $guest);

        // Hold the named lock from a second connection (simulating a
        // concurrent create in flight).
        $lockKey = ReservationService::lockKey([
            'accommodation_id' => (int) $stay['accommodation_id'],
            'check_in' => $stay['check_in'],
            'check_out' => $stay['check_out'],
        ]);
        $second = new \mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
        $this->assertSame(1, (int) $second->query("SELECT GET_LOCK('{$lockKey}', 0)")->fetch_row()[0]);

        // Short lock timeout keeps the test fast.
        $shortTimeout = static fn (): int => 2;
        add_filter('hbook_ai_lock_timeout', $shortTimeout, 10, 0);
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        remove_filter('hbook_ai_lock_timeout', $shortTimeout, 10);
        $second->query("SELECT RELEASE_LOCK('{$lockKey}')");
        $second->close();

        $this->assertNotNull($error);
        $this->assertSame('booking_in_progress', $error['code']);
        $this->assertSame(409, $error['status']);
        $this->assertSame(0, $this->countReservationsFor('locked@example.com'), 'nothing attempted');

        // The claim was released: the same key succeeds afterwards.
        $response = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertNull($this->errorFrom($response));
        $this->assertSame(1, $this->countReservationsFor('locked@example.com'));
    }

    public function testParallelCreatesExactlyOneSucceeds(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open unavailable');
        }
        $stay = self::stay();
        $quote = $this->quote($stay);

        // Two real processes racing for the same unit and dates; each holds
        // its own idempotency key and DB connection.
        $runs = [];
        foreach (['par-1', 'par-2'] as $slot) {
            $idemKey = $slot . '-' . self::$runId;
            $cmd = [
                PHP_BINARY,
                '/tests/helpers/rest-create.php',
                (string) $quote['quote_id'],
                $idemKey,
                'parallel-' . $slot . '@example.com',
                self::$bookKey,
            ];
            $runs[] = $this->startProcess($cmd);
        }
        $outputs = array_map(fn ($run) => $this->finishProcess($run), $runs);

        $statuses = array_map(
            fn (string $out) => (int) trim(explode(' ', trim($out), 2)[0]),
            $outputs
        );
        sort($statuses);
        $successes = count(array_filter($statuses, fn (int $s) => $s === 201));
        $this->assertSame(1, $successes, 'exactly one parallel create succeeds: ' . implode(',', $statuses));
        $this->assertCount(2, $statuses);
    }

    /**
     * @param list<string> $cmd
     * @return array{0: resource, 1: string, 2: string}
     */
    private function startProcess(array $cmd): array
    {
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(implode(' ', array_map('escapeshellarg', $cmd)), $spec, $pipes);
        $this->assertIsResource($process);
        return [$process, $pipes[1], $pipes[2]];
    }

    /**
     * @param array{0: resource, 1: string, 2: string} $run
     */
    private function finishProcess(array $run): string
    {
        [$process, $stdout] = $run;
        $out = (string) stream_get_contents($stdout);
        fclose($stdout);
        fclose($run[2]);
        proc_close($process);
        return $out;
    }

    // ------------------------------------------------------------------
    // Unknown-outcome recovery window (crash + delayed retry)
    // ------------------------------------------------------------------

    public function testRecoveryFindsCapturesFromTheOriginalAttemptTime(): void
    {
        $stay = self::stay();
        $guest = self::guest('crash-window@example.com');
        $quote = $this->quote($stay);
        $payload = $this->createPayload($quote, 'crash-window', $guest);

        // Attempt 1 dies before the sub-request runs: outcome unknown.
        $abort = static fn ($pre) => new \WP_Error('http_request_failed', 'process died');
        add_filter('hbook_ai_loopback_pre_request', $abort, 10, 1);
        $error = $this->errorFrom($this->call('POST', '/reservations', $payload, self::$bookKey));
        remove_filter('hbook_ai_loopback_pre_request', $abort, 10);
        $this->assertSame('outcome_unknown', $error['code']);

        // …but the crashed attempt HAD created the reservation an hour ago
        // (capture row written then). The claim row's updated_at is recent
        // (a takeover refreshed it) while created_at is old — recovery must
        // search from the claim's creation time or it misses the capture.
        $db = $this->db();
        $hbdb = new \HbDataBaseActions();
        $email = 'crash-window@example.com';
        $customerId = (int) $hbdb->get_customer_id($email);
        if (!$customerId) {
            $customerId = (int) $hbdb->create_customer($email, ['first_name' => 'Crash']);
        }
        $this->assertGreaterThan(0, $customerId);
        $alphanum = 'CRASHW' . random_int(10, 99);
        $resaId = (int) $hbdb->create_resa([
            'check_in' => $stay['check_in'],
            'check_out' => $stay['check_out'],
            'adults' => 2,
            'children' => 0,
            'accom_id' => (int) $stay['accommodation_id'],
            'accom_num' => 1,
            'accom_price' => 300,
            'discount' => '{"accom":[],"global":[]}',
            'price' => 300,
            'deposit' => 90,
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
            'alphanum_id' => $alphanum,
            'invoice_counter' => 1,
            'status' => 'new',
        ]);
        $this->assertGreaterThan(0, $resaId);

        $nonce = \HBookAiApi\ReservationService::attemptNonce('c:edge-client', (string) $payload['idempotency_key']);
        (new \HBookAiApi\CaptureStore($db))->record($resaId, $alphanum, [
            'customer_id' => $customerId,
            'accom_id' => (int) $stay['accommodation_id'],
            'check_in' => $stay['check_in'],
            'check_out' => $stay['check_out'],
        ], $nonce);

        $hourAgo = gmdate('Y-m-d H:i:s', time() - 3600);
        $db->update($db->prefix . 'hbook_ai_captures', ['captured_at' => $hourAgo], ['alphanum_id' => $alphanum]);
        $db->update($db->prefix . 'hbook_ai_idempotency', ['created_at' => $hourAgo], [
            'client_id' => 'c:edge-client',
            'idem_key' => (string) $payload['idempotency_key'],
        ]);

        // Delayed retry resolves via the capture — not a double booking.
        $retry = $this->call('POST', '/reservations', $payload, self::$bookKey);
        $this->assertNull($this->errorFrom($retry), 'recovery finds the crashed attempt');
        $body = (array) $retry->get_data();
        $this->assertSame('recovered', $body['outcome']);
        $this->assertSame(1, $this->countReservationsFor('crash-window@example.com'));
    }
}
