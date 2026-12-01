<?php
/**
 * Differential tests for the request guard: HTTPS
 * enforcement and fixed-window rate limiting per API key and per IP.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use PHPUnit\Framework\TestCase;

final class RequestGuardDifferentialTest extends TestCase
{
    private function call(string $method, string $route, ?string $key = null): object
    {
        $request = new \WP_REST_Request($method, '/hbook-ai/v1' . $route);
        if ($key !== null) {
            $request->set_header('authorization', 'Bearer ' . $key);
        }
        return rest_do_request($request);
    }

    /**
     * @return array{code: string, status: int}|null
     */
    private function errorFrom(object $response): ?array
    {
        if ($response instanceof \WP_Error) {
            $data = (array) $response->get_error_data();
            return [
                'code' => (string) $response->get_error_code(),
                'status' => (int) ($data['status'] ?? 0),
            ];
        }
        $data = $response->get_data();
        if (is_array($data) && isset($data['code'], $data['message'])) {
            $inner = (array) ($data['data'] ?? []);
            return [
                'code' => (string) $data['code'],
                'status' => (int) ($inner['status'] ?? $response->get_status()),
            ];
        }
        return null;
    }

    public function testRateLimitRejectsAfterLimit(): void
    {
        // Fresh key = fresh bucket; strict limit for this test only.
        $key = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ], 'ratelimit-client-' . bin2hex(random_bytes(4)));
        $strict = static fn (array $limits): array => array_merge($limits, ['read' => 2, 'ip' => 1000000]);
        add_filter('hbook_ai_rate_limits', $strict, 20);

        try {
            $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields', $key)));
            $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields', $key)));
            $error = $this->errorFrom($this->call('GET', '/customer-fields', $key));
        } finally {
            remove_filter('hbook_ai_rate_limits', $strict, 20);
        }

        $this->assertNotNull($error);
        $this->assertSame('rate_limited', $error['code']);
        $this->assertSame(429, $error['status']);
    }

    public function testRateLimitsArePerKey(): void
    {
        $strict = static fn (array $limits): array => array_merge($limits, ['read' => 1, 'ip' => 1000000]);
        add_filter('hbook_ai_rate_limits', $strict, 20);

        try {
            $keyA = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ], 'ratelimit-client-a-' . bin2hex(random_bytes(4)));
            $keyB = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ], 'ratelimit-client-b-' . bin2hex(random_bytes(4)));
            $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields', $keyA)));
            $errorA = $this->errorFrom($this->call('GET', '/customer-fields', $keyA));
            $this->assertNotNull($errorA);
            // A different key has its own budget.
            $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields', $keyB)));
        } finally {
            remove_filter('hbook_ai_rate_limits', $strict, 20);
        }
    }

    public function testHttpsRequiredWhenEnforced(): void
    {
        $enforce = static fn (): bool => true;
        add_filter('hbook_ai_require_https', $enforce, 10, 0);
        try {
            $key = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ], 'https-client-' . bin2hex(random_bytes(4)));
            $error = $this->errorFrom($this->call('GET', '/customer-fields', $key));
        } finally {
            remove_filter('hbook_ai_require_https', $enforce, 10);
        }
        $this->assertNotNull($error);
        $this->assertSame('https_required', $error['code']);
        $this->assertSame(403, $error['status']);
    }

    public function testWriteEndpointsRespectScope(): void
    {
        // A read-only key cannot reach the write path at all.
        $key = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ], 'scope-client-' . bin2hex(random_bytes(4)));
        $quotes = $this->errorFrom($this->call('POST', '/quotes', $key));
        $this->assertNotNull($quotes);
        $this->assertSame('hbook_ai_unauthorized', $quotes['code']);

        $bookings = $this->errorFrom($this->call('POST', '/reservations', $key));
        $this->assertNotNull($bookings);
        $this->assertSame('hbook_ai_unauthorized', $bookings['code']);
    }

    public function testPublicRouteWorksWithoutAKey(): void
    {
        // The catalog routes are public — but the transport policy
        // (HTTPS) and rate limiting still run for them.
        $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields')));
    }

    public function testPublicRouteStillEnforcesHttps(): void
    {
        $enforce = static fn (): bool => true;
        add_filter('hbook_ai_require_https', $enforce, 10, 0);
        try {
            $error = $this->errorFrom($this->call('GET', '/customer-fields'));
        } finally {
            remove_filter('hbook_ai_require_https', $enforce, 10);
        }
        $this->assertNotNull($error);
        $this->assertSame('https_required', $error['code']);
        $this->assertSame(403, $error['status']);
    }

    public function testPublicRouteIgnoresInvalidKeys(): void
    {
        // A bad credential must not shadow public access.
        $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields', 'hai_bogus')));
    }

    public function testPublicRouteHonorsKeysWithoutTheReadScope(): void
    {
        // A quote-only key on a public route is anonymous — allowed, and
        // not charged the read budget it does not carry.
        $key = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_QUOTE], 'noscope-client-' . bin2hex(random_bytes(4)));
        $this->assertNull($this->errorFrom($this->call('GET', '/customer-fields', $key)));
    }

    public function testProtectedRouteRateLimitUsesTheKeyedBudget(): void
    {
        // POST /price stays behind requireRead: its 429 path exercises
        // authorize(), not guardPublic().
        $key = (new ApiKeyAuth())->createKey([ApiKeyAuth::SCOPE_READ], 'ratelimit-protected-' . bin2hex(random_bytes(4)));
        $strict = static fn (array $limits): array => array_merge($limits, ['read' => 2, 'ip' => 1000000]);
        add_filter('hbook_ai_rate_limits', $strict, 20);

        try {
            $first = $this->errorFrom($this->call('POST', '/price', $key));
            $this->assertNotSame('rate_limited', $first['code'] ?? '');
            $second = $this->errorFrom($this->call('POST', '/price', $key));
            $this->assertNotSame('rate_limited', $second['code'] ?? '');
            $third = $this->errorFrom($this->call('POST', '/price', $key));
        } finally {
            remove_filter('hbook_ai_rate_limits', $strict, 20);
        }

        $this->assertNotNull($third);
        $this->assertSame('rate_limited', $third['code']);
        $this->assertSame(429, $third['status']);
    }
}
