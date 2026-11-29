<?php
/**
 * Idempotency store for POST /reservations (brief v2 §7.4).
 *
 * State machine keyed (client, idem_key):
 *   in_flight  attempt claimed; a crash leaves the outcome unknown
 *   unknown    transport failure/timeout: recovery (capture scan) required
 *   done       a reservation was created; response recorded for replay
 *   failed     terminal failure without a reservation; response recorded
 *
 * Replays return the recorded response; a different payload for the same key
 * is a conflict (the service compares fingerprints). Rows are authoritative
 * and carry a TTL (24 h at the service layer) — never HBook rows.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class IdempotencyStore
{
    public const STATE_IN_FLIGHT = 'in_flight';
    public const STATE_UNKNOWN = 'unknown';
    public const STATE_DONE = 'done';
    public const STATE_FAILED = 'failed';

    /** An in_flight row untouched this long is considered crashed. */
    public const STALE_SECONDS = 120;

    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        $this->db = $db ?? $GLOBALS['wpdb'];
    }

    /**
     * Canonical fingerprint of a request payload (key-order independent).
     *
     * @param array<string, mixed> $payload
     */
    public static function fingerprint(array $payload): string
    {
        $canonical = self::canonicalize($payload);
        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Claim an attempt. Returns the claim outcome:
     *   claimed=true   a fresh claim (existing=null) or takeover of a stale
     *                  in_flight row (existing=row): the caller owns the
     *                  attempt and must resolve the outcome via mark().
     *   claimed=false  a live row exists: existing carries its state so the
     *                  caller can replay, conflict-check or recover.
     *
     * @return array{claimed: bool, existing: array<string, mixed>|null}
     */
    public function claim(string $clientId, string $key, string $fingerprint, int $ttlSeconds): array
    {
        $existing = $this->get($clientId, $key);
        if ($existing === null) {
            $this->db->insert($this->table(), [
                'client_id' => $clientId,
                'idem_key' => $key,
                'state' => self::STATE_IN_FLIGHT,
                'fingerprint' => $fingerprint,
                'created_at' => (string) \current_time('mysql', 1),
                'updated_at' => (string) \current_time('mysql', 1),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttlSeconds),
            ]);
            return ['claimed' => true, 'existing' => null];
        }
        if ($existing['state'] === self::STATE_IN_FLIGHT && $this->isStale((string) $existing['updated_at'])) {
            $this->db->query($this->db->prepare(
                "UPDATE {$this->table()} SET updated_at = %s
                 WHERE client_id = %s AND idem_key = %s AND state = 'in_flight'",
                \current_time('mysql', 1),
                $clientId,
                $key
            ));
            return ['claimed' => true, 'existing' => $existing];
        }
        return ['claimed' => false, 'existing' => $existing];
    }

    /**
     * @return array<string, mixed>|null {state, fingerprint, resa_id,
     *         response, updated_at, ...}
     */
    public function get(string $clientId, string $key): ?array
    {
        $row = $this->db->get_row($this->db->prepare(
            "SELECT * FROM {$this->table()} WHERE client_id = %s AND idem_key = %s",
            $clientId,
            $key
        ), ARRAY_A);
        if (!is_array($row)) {
            return null;
        }
        return [
            'client_id' => (string) $row['client_id'],
            'idem_key' => (string) $row['idem_key'],
            'state' => (string) $row['state'],
            'fingerprint' => (string) $row['fingerprint'],
            'resa_id' => $row['resa_id'] === null ? null : (int) $row['resa_id'],
            'response' => $row['response'] === null
                ? null
                : json_decode((string) $row['response'], true),
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Record the terminal (or recovering) outcome of a claimed attempt.
     *
     * @param array<string, mixed>|null $response recorded REST response body
     */
    public function mark(string $clientId, string $key, string $state, ?int $resaId, ?array $response): void
    {
        $this->db->update($this->table(), [
            'state' => $state,
            'resa_id' => $resaId,
            'response' => $response === null ? null : (string) wp_json_encode($response),
            'updated_at' => (string) \current_time('mysql', 1),
        ], [
            'client_id' => $clientId,
            'idem_key' => $key,
        ]);
    }

    /**
     * Drop a claim whose attempt never started (e.g. lock not acquired), so
     * the same key stays reusable.
     */
    public function release(string $clientId, string $key): void
    {
        $this->db->delete($this->table(), [
            'client_id' => $clientId,
            'idem_key' => $key,
        ]);
    }

    public function purgeExpired(): int
    {
        $this->db->query($this->db->prepare(
            "DELETE FROM {$this->table()} WHERE expires_at < %s",
            \current_time('mysql', 1)
        ));
        return (int) $this->db->rows_affected;
    }

    /**
     * @param string $updatedAt UTC MySQL datetime
     */
    private function isStale(string $updatedAt): bool
    {
        $updated = strtotime($updatedAt);
        return $updated === false || (time() - $updated) > self::STALE_SECONDS;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function canonicalize(array $data): array
    {
        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::canonicalize($value);
            }
        }
        return $data;
    }

    private function table(): string
    {
        return $this->db->prefix . 'hbook_ai_idempotency';
    }
}
