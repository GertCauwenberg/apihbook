<?php
/**
 * Request guard: HTTPS enforcement and fixed-window rate limiting
 * (brief v2 §6, §10) for REST permission callbacks.
 *
 * Limits are per API key (per scope) and per IP; /quotes and /reservations
 * are stricter. All limits are filterable ('hbook_ai_rate_limits'); the
 * HTTPS requirement is filterable ('hbook_ai_require_https') and defaults to
 * required outside local/development environments.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use WP_Error;
use WP_REST_Request;

final class RequestGuard
{
    public const ERROR_UNAUTHORIZED = 'hbook_ai_unauthorized';
    public const ERROR_HTTPS_REQUIRED = 'https_required';
    public const ERROR_RATE_LIMITED = 'rate_limited';

    private ApiKeyAuth $auth;
    private RateLimiter $limiter;

    /** @var array{id: string, scopes: list<string>}|null per-request memo */
    private ?array $identity = null;

    public function __construct(ApiKeyAuth $auth, ?RateLimiter $limiter = null)
    {
        $this->auth = $auth;
        $this->limiter = $limiter ?? new RateLimiter();
    }

    private function rateLimited(): WP_Error
    {
        return new WP_Error(
            self::ERROR_RATE_LIMITED,
            'Rate limit exceeded. Retry later.',
            ['status' => 429, 'retry_after' => 60]
        );
    }

    /**
     * Permission callback body: transport policy, scope check, rate limits.
     */
    public function authorize(WP_REST_Request $request, string $scope): bool|WP_Error
    {
        if ($this->httpsRequired() && !\is_ssl()) {
            return new WP_Error(
                self::ERROR_HTTPS_REQUIRED,
                'HTTPS is required for this API.',
                ['status' => 403]
            );
        }

        // Per-IP budget is charged even for unauthenticated traffic so key
        // brute force is bounded (brief v2 §10).
        $limits = $this->rateLimits();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip !== '' && !$this->limiter->hit('ip:' . $ip, (int) ($limits['ip'] ?? 240), 60)) {
            return $this->rateLimited();
        }

        $identity = $this->identify($request);
        $this->identity = $identity;
        if ($identity === null || !in_array($scope, $identity['scopes'], true)) {
            return new WP_Error(
                self::ERROR_UNAUTHORIZED,
                "A valid API key with the '{$scope}' scope is required.",
                ['status' => 401]
            );
        }

        $perMinute = (int) ($limits[$scope] ?? 60);
        if (!$this->limiter->hit('key:' . $identity['id'] . ':' . $scope, $perMinute, 60)) {
            return $this->rateLimited();
        }
        return true;
    }

    /**
     * Permission callback body for endpoints that accept any valid key
     * regardless of scope (the MCP endpoint: per-tool scopes are enforced
     * by the REST routes each tool call dispatches to). Same transport
     * policy and rate limits as authorize(), charged on the 'mcp' budget.
     */
    public function authorizeAny(WP_REST_Request $request): bool|WP_Error
    {
        if ($this->httpsRequired() && !\is_ssl()) {
            return new WP_Error(
                self::ERROR_HTTPS_REQUIRED,
                'HTTPS is required for this API.',
                ['status' => 403]
            );
        }

        $limits = $this->rateLimits();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip !== '' && !$this->limiter->hit('ip:' . $ip, (int) ($limits['ip'] ?? 240), 60)) {
            return $this->rateLimited();
        }

        $identity = $this->identify($request);
        $this->identity = $identity;
        if ($identity === null) {
            return new WP_Error(
                self::ERROR_UNAUTHORIZED,
                'A valid API key is required.',
                ['status' => 401]
            );
        }

        $perMinute = (int) ($limits['mcp'] ?? 120);
        if (!$this->limiter->hit('key:' . $identity['id'] . ':mcp', $perMinute, 60)) {
            return $this->rateLimited();
        }
        return true;
    }

    /**
     * Stable client id (API-key hash or client label) binding quotes and
     * idempotency keys.
     */
    public function clientId(WP_REST_Request $request): string
    {
        if ($this->identity === null) {
            $this->identity = $this->identify($request);
        }
        return $this->identity['id'] ?? '';
    }

    /**
     * @return array{id: string, scopes: list<string>}|null
     */
    private function identify(WP_REST_Request $request): ?array
    {
        $key = $this->auth->keyFromHeader($request->get_header('authorization'));
        return $this->auth->identify($key);
    }

    /**
     * HTTPS is required everywhere except explicitly local/development
     * environments (brief v2 §6: all routes HTTPS-only).
     */
    private function httpsRequired(): bool
    {
        $env = \wp_get_environment_type();
        return (bool) \apply_filters(
            'hbook_ai_require_https',
            !in_array($env, ['local', 'development'], true)
        );
    }

    /**
     * @return array<string, int> requests per minute per scope and per IP
     */
    private function rateLimits(): array
    {
        $defaults = [
            'read' => 120,
            'quote' => 10,
            'book' => 5,
            'mcp' => 120,
            'ip' => 240,
        ];
        $filtered = (array) \apply_filters('hbook_ai_rate_limits', $defaults);
        return array_merge($defaults, $filtered);
    }
}
