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

    public function __construct(ApiKeyAuth $auth, ?RateLimiter $limiter = null)
    {
        $this->auth = $auth;
        $this->limiter = $limiter ?? new RateLimiter();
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

        $identity = $this->identify($request);
        if ($identity === null || !in_array($scope, $identity['scopes'], true)) {
            return new WP_Error(
                self::ERROR_UNAUTHORIZED,
                "A valid API key with the '{$scope}' scope is required.",
                ['status' => 401]
            );
        }

        $limits = $this->rateLimits();
        $perMinute = (int) ($limits[$scope] ?? 60);
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $keyAllowed = $this->limiter->hit('key:' . $identity['id'] . ':' . $scope, $perMinute, 60);
        $ipAllowed = $ip === ''
            || $this->limiter->hit('ip:' . $ip, (int) ($limits['ip'] ?? 240), 60);
        if (!$keyAllowed || !$ipAllowed) {
            return new WP_Error(
                self::ERROR_RATE_LIMITED,
                'Rate limit exceeded. Retry later.',
                ['status' => 429, 'retry_after' => 60]
            );
        }
        return true;
    }

    /**
     * Stable client id (API-key hash) binding quotes/idempotency keys.
     */
    public function clientId(WP_REST_Request $request): string
    {
        $identity = $this->identify($request);
        return $identity['id'] ?? '';
    }

    /**
     * @return array{id: string, scopes: list<string>}|null
     */
    private function identify(WP_REST_Request $request): ?array
    {
        $key = $this->auth->keyFromHeader($request->get_header('authorization'));
        return $this->auth->identify($key);
    }

    private function httpsRequired(): bool
    {
        $required = \wp_get_environment_type() === 'production';
        return (bool) \apply_filters('hbook_ai_require_https', $required);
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
            'ip' => 240,
        ];
        $filtered = (array) \apply_filters('hbook_ai_rate_limits', $defaults);
        return array_merge($defaults, $filtered);
    }
}
