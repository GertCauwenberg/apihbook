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

    /** @var callable(): (?OAuthValidator)|null lazy: options read per new credential */
    private $oauth;

    /** @var array{id: string, scopes: list<string>}|null credential resolution memo */
    private ?array $resolved = null;
    /** @var string|null Authorization header the memo was resolved for */
    private ?string $resolvedFor = null;

    /** @var array{id: string, scopes: list<string>}|null identity accepted by the route */
    private ?array $identity = null;
    /** @var string|null Authorization header the accepted identity came with */
    private ?string $identityFor = null;

    public function __construct(ApiKeyAuth $auth, ?RateLimiter $limiter = null, ?callable $oauth = null)
    {
        $this->auth = $auth;
        $this->limiter = $limiter ?? new RateLimiter();
        $this->oauth = $oauth;
    }

    private function rateLimited(): WP_Error
    {
        return new WP_Error(
            self::ERROR_RATE_LIMITED,
            'Rate limit exceeded. Retry later.',
            ['status' => 429, 'retry_after' => 60, 'details' => []]
        );
    }

    /**
     * Permission callback body: transport policy, scope check, rate limits.
     */
    public function authorize(WP_REST_Request $request, string $scope): bool|WP_Error
    {
        $transport = $this->transportGuard();
        if ($transport !== null) {
            return $transport;
        }

        $identity = $this->resolve($request);
        if ($identity === null || !in_array($scope, $identity['scopes'], true)) {
            return new WP_Error(
                self::ERROR_UNAUTHORIZED,
                "A valid API key or OAuth token with the '{$scope}' scope is required.",
                ['status' => 401, 'details' => []]
            );
        }
        $this->accept($request, $identity);

        $limits = $this->rateLimits();
        $perMinute = (int) ($limits[$scope] ?? 60);
        if (!$this->limiter->hit('key:' . $identity['id'] . ':' . $scope, $perMinute, 60)) {
            return $this->rateLimited();
        }
        return true;
    }

    /**
     * Permission callback body for public routes (the catalog): transport
     * policy and rate limits, no credential required. A presented credential
     * that carries the scope is honored — validated and charged its own
     * scope budget (authenticated quota). Anything else (no credential, an
     * invalid one, or one without the scope) is treated as anonymous and
     * draws on the per-IP budget alone.
     */
    public function guardPublic(WP_REST_Request $request, string $scope = ApiKeyAuth::SCOPE_READ): bool|WP_Error
    {
        $transport = $this->transportGuard();
        if ($transport !== null) {
            return $transport;
        }

        $identity = $this->resolve($request);
        if ($identity === null || !in_array($scope, $identity['scopes'], true)) {
            // Anonymous on this route: disown any earlier acceptance for
            // this same credential — clientId() must not resolve to an
            // identity the route never accepted.
            if ($this->identityFor === (string) $request->get_header('authorization')) {
                $this->identity = null;
                $this->identityFor = null;
            }
            return true;
        }
        $this->accept($request, $identity);

        $limits = $this->rateLimits();
        $perMinute = (int) ($limits[$scope] ?? 60);
        if (!$this->limiter->hit('key:' . $identity['id'] . ':' . $scope, $perMinute, 60)) {
            return $this->rateLimited();
        }
        return true;
    }

    /**
     * Permission callback body for endpoints that accept any valid
     * credential regardless of scope (the MCP endpoint: per-tool scopes are
     * enforced by the REST routes each tool call dispatches to). Same
     * transport policy and rate limits as authorize(), charged on the
     * 'mcp' budget.
     */
    public function authorizeAny(WP_REST_Request $request): bool|WP_Error
    {
        $transport = $this->transportGuard();
        if ($transport !== null) {
            return $transport;
        }

        $identity = $this->resolve($request);
        if ($identity === null) {
            return new WP_Error(
                self::ERROR_UNAUTHORIZED,
                'A valid API key or OAuth token is required.',
                ['status' => 401, 'details' => []]
            );
        }
        $this->accept($request, $identity);

        $limits = $this->rateLimits();
        $perMinute = (int) ($limits['mcp'] ?? 120);
        if (!$this->limiter->hit('key:' . $identity['id'] . ':mcp', $perMinute, 60)) {
            return $this->rateLimited();
        }
        return true;
    }

    /**
     * Shared transport policy for every permission callback: HTTPS
     * enforcement and the per-IP budget (charged even for unauthenticated
     * traffic so key brute force is bounded — brief v2 §10).
     */
    private function transportGuard(): ?WP_Error
    {
        if (self::httpsRequired() && !\is_ssl()) {
            return new WP_Error(
                self::ERROR_HTTPS_REQUIRED,
                'HTTPS is required for this API.',
                ['status' => 403, 'details' => []]
            );
        }

        $limits = $this->rateLimits();
        $ip = sanitize_text_field(wp_unslash((string) ($_SERVER['REMOTE_ADDR'] ?? '')));
        if ($ip !== '' && !$this->limiter->hit('ip:' . $ip, (int) ($limits['ip'] ?? 240), 60)) {
            return $this->rateLimited();
        }
        return null;
    }

    /**
     * Stable client id (API-key hash or client label; for OAuth tokens an
     * opaque (agent, guest) hash) binding quotes and idempotency keys.
     * Empty unless the route accepted the presented credential — with the
     * caller's own credential, never another request's.
     */
    public function clientId(WP_REST_Request $request): string
    {
        if ((string) $request->get_header('authorization') !== $this->identityFor) {
            return '';
        }
        return $this->identity['id'] ?? '';
    }

    /**
     * Scopes the presented credential grants (MCP tools/list visibility).
     *
     * @return list<string>
     */
    public function scopes(WP_REST_Request $request): array
    {
        return $this->resolve($request)['scopes'] ?? [];
    }

    /**
     * Resolve the presented credential (API keys first, then OAuth tokens
     * when configured). Memoized per Authorization header value: one
     * process can serve several requests with different credentials (batch
     * dispatch, tests) and one request never inherits another's identity.
     *
     * @return array{id: string, scopes: list<string>}|null
     */
    private function resolve(WP_REST_Request $request): ?array
    {
        $header = (string) $request->get_header('authorization');
        if ($this->resolvedFor !== $header) {
            $key = $this->auth->keyFromHeader($header);
            $identity = $this->auth->identify($key);
            if ($identity === null && $key !== '' && $this->oauth !== null) {
                $validator = ($this->oauth)();
                $identity = $validator !== null ? $validator->identify($key) : null;
            }
            $this->resolved = $identity;
            $this->resolvedFor = $header;
        }
        return $this->resolved;
    }

    /**
     * Remember the identity a route accepted, for clientId().
     *
     * @param array{id: string, scopes: list<string>} $identity
     */
    private function accept(WP_REST_Request $request, array $identity): void
    {
        $this->identity = $identity;
        $this->identityFor = (string) $request->get_header('authorization');
    }

    /**
     * HTTPS is required everywhere except explicitly local/development
     * environments (brief v2 §6: all routes HTTPS-only).
     */
    public static function httpsRequired(): bool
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
