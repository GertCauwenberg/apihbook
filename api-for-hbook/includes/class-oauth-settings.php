<?php
/**
 * OAuth authorization-server configuration: the admin settings page
 * (Settings > API for HBook), the stored option and the resource-server
 * wiring (an OAuthValidator for the configured issuer, with a cached
 * JWKS fetcher).
 *
 * The plugin stays the resource server — tokens come from an external
 * authorization server (Auth0 and friends); this only says which one to
 * trust (`issuer`) and which audience tokens must carry. Input
 * sanitation is pure PHP (unit-tested); everything else is WordPress glue.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class OAuthSettings
{
    public const OPTION_NAME = 'hbook_ai_oauth';
    public const JWKS_TRANSIENT = 'hbook_ai_oauth_jwks';
    public const ISSUER_CHECK_TRANSIENT = 'hbook_ai_oauth_issuer_check';
    public const PAGE_SLUG = 'hbook-ai';

    /** JWKS cache lifetime, seconds. */
    private const CACHE_TTL = 3600;
    /** Negative cache after a failed fetch (bounds outbound calls), seconds. */
    private const FAILURE_TTL = 60;
    /** Minimum age of the cache before a forced rotation refresh, seconds. */
    private const REFRESH_DEBOUNCE = 60;

    /**
     * @return array{enabled: bool, issuer: string, audience: string}
     */
    public static function config(): array
    {
        $stored = (array) \get_option(self::OPTION_NAME, []);
        return [
            'enabled' => !empty($stored['enabled']),
            'issuer' => (string) ($stored['issuer'] ?? ''),
            'audience' => (string) ($stored['audience'] ?? ''),
        ];
    }

    /**
     * Whether the plugin acts as an OAuth resource server: enabled, with
     * both an issuer and an audience. The single source of truth for both
     * token validation and the advertised authorization servers, so the
     * metadata never points clients at an issuer whose tokens are refused.
     *
     * @param array{enabled: bool, issuer: string, audience: string}|null $config
     */
    public static function isConfigured(?array $config = null): bool
    {
        $config ??= self::config();
        return $config['enabled'] && $config['issuer'] !== '' && $config['audience'] !== '';
    }

    /**
     * The validator for the configured issuer, or null when OAuth is
     * off/unconfigured (the API-key path keeps working either way).
     */
    public static function validator(): ?OAuthValidator
    {
        $config = self::config();
        if (!self::isConfigured($config)) {
            return null;
        }
        return new OAuthValidator(
            $config['issuer'],
            self::acceptedAudiences($config['audience']),
            self::jwksFetcher($config['issuer']),
            self::rejectionLogger()
        );
    }

    /**
     * Audiences a token may carry: the configured one plus both resource
     * identifiers the protected-resource metadata advertises (the REST
     * base and the MCP endpoint). RFC 8707 clients request a token for
     * whichever resource they are calling, and both URLs name this site,
     * so either is a legitimate audience here.
     *
     * @return list<string>
     */
    public static function acceptedAudiences(string $configured): array
    {
        return array_values(array_unique([
            $configured,
            ProtectedResourceController::apiUrl(),
            ProtectedResourceController::mcpUrl(),
        ]));
    }

    /**
     * Where rejected-token reasons go: error_log (debug.log under
     * WP_DEBUG_LOG) while WP_DEBUG is on, nowhere otherwise. The
     * 'hbook_ai_oauth_debug' filter forces it on or off without touching
     * WP_DEBUG. Reasons never contain the token itself.
     *
     * @return callable(string): void|null
     */
    private static function rejectionLogger(): ?callable
    {
        $enabled = (bool) \apply_filters('hbook_ai_oauth_debug', defined('WP_DEBUG') && \WP_DEBUG);
        if (!$enabled) {
            return null;
        }
        return static function (string $reason): void {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- opt-in diagnostics.
            error_log('[api-for-hbook] OAuth token rejected: ' . $reason);
        };
    }

    /**
     * Strict input sanitation for the settings form. The issuer must be
     * a plain https URL (no query/fragment/userinfo, no control
     * characters) and is otherwise stored VERBATIM: it is an identifier,
     * not a URL to tidy up — RFC 8414 §3.3 requires clients to compare it
     * against the authorization server's metadata byte-for-byte (Auth0
     * publishes its issuer with a trailing slash). The audience is an
     * opaque identifier (RFC 8707 resource / Auth0 API identifier) with
     * control characters stripped.
     *
     * @param mixed $input raw form input
     * @return array{enabled: bool, issuer: string, audience: string}
     */
    public static function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        $issuer = is_string($input['issuer'] ?? null) ? $input['issuer'] : '';
        if (preg_match('/[\x00-\x1f\x7f]/', $issuer) === 1) {
            $issuer = '';
        } else {
            $issuer = trim($issuer);
            if (filter_var($issuer, FILTER_VALIDATE_URL) === false) {
                $issuer = '';
            } else {
                $parts = wp_parse_url($issuer);
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                $dissected = isset($parts['query']) || isset($parts['fragment'])
                    || isset($parts['user']) || isset($parts['pass']);
                if ($scheme !== 'https' || ($parts['host'] ?? '') === '' || $dissected) {
                    $issuer = '';
                }
            }
        }

        $audience = is_string($input['audience'] ?? null) ? $input['audience'] : '';
        $audience = trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', $audience));
        if (strlen($audience) > 255) {
            $audience = '';
        }

        return [
            'enabled' => filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'issuer' => $issuer,
            'audience' => $audience,
        ];
    }

    /**
     * JWKS fetcher for OAuthValidator: cached in a transient (keyed by
     * issuer — switching authorization servers can never leave the old
     * trust anchor in place), refreshed on demand for key rotation with a
     * debounce, and negatively cached after failures so unreachable
     * issuers cannot be used to stall workers. The
     * 'hbook_ai_oauth_jwks' filter overrides the document wholesale
     * (tests, pinned key sets) and is consulted before any network access.
     *
     * @return callable(bool): ?array
     */
    public static function jwksFetcher(string $issuer): callable
    {
        return static function (bool $force = false) use ($issuer): ?array {
            $overridden = \apply_filters('hbook_ai_oauth_jwks', null, $issuer);
            if ($overridden !== null) {
                return is_array($overridden) ? $overridden : null;
            }

            $entry = \get_transient(self::JWKS_TRANSIENT);
            $fresh = is_array($entry)
                && ($entry['issuer'] ?? '') === $issuer
                && array_key_exists('jwks', $entry);
            // A forced rotation refresh is honored only for a working cache
            // not checked within the debounce window — garbage tokens can
            // never pin the fetch loop, and a negative entry expires on its
            // own short TTL.
            $working = $fresh && is_array($entry['jwks'] ?? null);
            $lastCheck = (int) ($entry['checked_at'] ?? $entry['fetched_at'] ?? 0);
            $refreshable = $force && $working && $lastCheck <= time() - self::REFRESH_DEBOUNCE;

            if (!$fresh) {
                $entry = self::fetchJwks($issuer);
                \set_transient(self::JWKS_TRANSIENT, $entry, is_array($entry['jwks']) ? self::CACHE_TTL : self::FAILURE_TTL);
            } elseif ($refreshable) {
                $refreshed = self::fetchJwks($issuer, is_string($entry['jwks_uri'] ?? null) ? $entry['jwks_uri'] : null);
                if (is_array($refreshed['jwks'])) {
                    $entry = $refreshed;
                    \set_transient(self::JWKS_TRANSIENT, $entry, self::CACHE_TTL);
                } else {
                    // A failed refresh never discards working keys (anyone
                    // can force one with an unknown kid): keep them for the
                    // rest of their lifetime and just restart the debounce.
                    $entry['checked_at'] = time();
                    $remaining = self::CACHE_TTL - (time() - (int) ($entry['fetched_at'] ?? 0));
                    \set_transient(self::JWKS_TRANSIENT, $entry, max(self::FAILURE_TTL, $remaining));
                }
            }
            $jwks = $entry['jwks'] ?? null;
            return is_array($jwks) ? $jwks : null;
        };
    }

    /**
     * Discovery-document URLs for an issuer, most specific first: RFC 8414
     * §3.1 inserts the well-known segment between host and path; OpenID
     * Connect Discovery appends it to the issuer. For a path-less issuer
     * that is just the two well-known documents at the root.
     *
     * @return list<string>
     */
    public static function discoveryUrls(string $issuer): array
    {
        $parts = \wp_parse_url($issuer);
        if (!is_array($parts) || ($parts['host'] ?? '') === '') {
            return [];
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        return array_values(array_unique([
            $origin . '/.well-known/oauth-authorization-server' . $path,
            $origin . $path . '/.well-known/openid-configuration',
        ]));
    }

    /**
     * The first discovery document (RFC 8414 / OIDC) the issuer serves,
     * or null when none is reachable.
     *
     * @return array<string, mixed>|null
     */
    private static function discoveryDocument(string $issuer, int $timeout): ?array
    {
        foreach (self::discoveryUrls($issuer) as $url) {
            $response = \wp_remote_get($url, [
                'timeout' => $timeout,
                'redirection' => 2,
                'reject_unsafe_urls' => true,
            ]);
            if (\is_wp_error($response) || (int) \wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }
            $doc = json_decode((string) \wp_remote_retrieve_body($response), true);
            if (is_array($doc)) {
                return $doc;
            }
        }
        return null;
    }

    /**
     * The JWKS location an issuer's discovery document announces —
     * accepted only from a document naming this same issuer (trailing
     * slash tolerated, as in token validation) and only over HTTPS;
     * otherwise the conventional <issuer>/.well-known/jwks.json (Auth0).
     */
    private static function resolveJwksUri(string $issuer): string
    {
        $fallback = rtrim($issuer, '/') . '/.well-known/jwks.json';
        $doc = self::discoveryDocument($issuer, 3);
        if ($doc === null) {
            return $fallback;
        }
        $reported = is_string($doc['issuer'] ?? null) ? $doc['issuer'] : '';
        $uri = is_string($doc['jwks_uri'] ?? null) ? trim($doc['jwks_uri']) : '';
        if ($uri === '' || rtrim($reported, '/') !== rtrim($issuer, '/')) {
            return $fallback;
        }
        $parts = \wp_parse_url($uri);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return $fallback;
        }
        return $uri;
    }

    /**
     * One live JWKS fetch. Never throws; failures cache as null. The JWKS
     * location comes from discovery unless a known one is passed (forced
     * rotation refreshes reuse it: one request, not three).
     *
     * @return array{issuer: string, jwks: array<string, mixed>|null, jwks_uri: string, fetched_at: int}
     */
    private static function fetchJwks(string $issuer, ?string $jwksUri = null): array
    {
        $jwksUri ??= self::resolveJwksUri($issuer);
        $response = \wp_remote_get($jwksUri, [
            'timeout' => 5,
            'redirection' => 2,
            'reject_unsafe_urls' => true,
        ]);
        $jwks = null;
        if (!\is_wp_error($response) && (int) \wp_remote_retrieve_response_code($response) === 200) {
            $decoded = json_decode((string) \wp_remote_retrieve_body($response), true);
            if (is_array($decoded)) {
                $jwks = $decoded;
            }
        }
        return ['issuer' => $issuer, 'jwks' => $jwks, 'jwks_uri' => $jwksUri, 'fetched_at' => time()];
    }

    /**
     * Self-check rendered on the settings page: RFC 8414 §3.3 requires the
     * advertised issuer to match the authorization server's metadata
     * issuer byte-for-byte (Auth0 publishes a trailing slash). Any
     * difference — a missing slash most commonly — makes strict MCP
     * clients reject the metadata during their negotiation probe, so warn
     * about it right where the value is configured. Best-effort and
     * cached; an unreachable authorization server shows no notice.
     *
     * @return void
     */
    public static function renderIssuerNotice(): void
    {
        $config = self::config();
        if (!$config['enabled'] || $config['issuer'] === '') {
            return;
        }
        $reported = self::reportedIssuer($config['issuer']);
        if ($reported === null || $reported === $config['issuer']) {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html'd sprintf below; translator comment kept with the format string.
        echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(
            /* translators: 1: configured issuer URL, 2: issuer reported by the authorization server */
            __('Your authorization server reports its issuer as %2$s, but the Issuer URL field says %1$s. RFC 8414 requires these to match exactly (Auth0 publishes its issuer with a trailing slash) — authorization clients reject the metadata until they do.', 'api-for-hbook'),
            $config['issuer'],
            $reported
        )) . '</p></div>';
    }

    /**
     * The issuer the authorization server's own metadata reports, or null
     * when unreachable. Cached per configured issuer.
     */
    private static function reportedIssuer(string $issuer): ?string
    {
        $cached = \get_transient(self::ISSUER_CHECK_TRANSIENT);
        if (is_array($cached) && ($cached['issuer'] ?? '') === $issuer) {
            return is_string($cached['reported'] ?? null) ? $cached['reported'] : null;
        }
        $doc = self::discoveryDocument($issuer, 3);
        $reported = is_array($doc) && is_string($doc['issuer'] ?? null) ? $doc['issuer'] : null;
        \set_transient(self::ISSUER_CHECK_TRANSIENT, ['issuer' => $issuer, 'reported' => $reported], 3600);
        return $reported;
    }

    /**
     * Settings > API for HBook.
     */
    public static function register(): void
    {
        \add_action('admin_menu', static function (): void {
            \add_options_page(
                'API for HBook',
                'API for HBook',
                'manage_options',
                self::PAGE_SLUG,
                [self::class, 'renderPage']
            );
        });
        \add_action('admin_init', static function (): void {
            \register_setting('hbook_ai', self::OPTION_NAME, [
                'type' => 'array',
                'sanitize_callback' => [self::class, 'sanitize'],
            ]);
        });
    }

    /**
     * @return void
     */
    public static function renderPage(): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }
        self::renderIssuerNotice();
        $config = self::config();
        ?>
        <div class="wrap">
            <h1>API for HBook</h1>
            <form method="post" action="options.php">
                <?php \settings_fields('hbook_ai'); ?>
                <h2>OAuth authorization</h2>
                <p>
                    The API accepts Bearer API keys everywhere. When enabled, it also
                    accepts OAuth access tokens (RS256 JWTs) issued by the authorization
                    server below — that is what lets guests book through their own AI
                    agents without an API key. Tokens must carry this resource's audience
                    and the <code>read</code>, <code>quote</code> and/or <code>book</code>
                    scopes. With Auth0: create an API with those three permissions, then
                    enable <em>Client ID Metadata Document Registration</em> and the
                    <em>Resource Parameter Compatibility Profile</em> in tenant settings.
                </p>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="hbook_ai_oauth_enabled">Enable OAuth tokens</label></th>
                        <td>
                            <input type="checkbox" name="<?php echo esc_attr(self::OPTION_NAME); ?>[enabled]"
                                id="hbook_ai_oauth_enabled" value="1" <?php checked($config['enabled']); ?> />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="hbook_ai_oauth_issuer">Issuer URL</label></th>
                        <td>
                            <input type="url" class="regular-text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[issuer]"
                                id="hbook_ai_oauth_issuer" value="<?php echo esc_attr($config['issuer']); ?>"
                                placeholder="https://your-tenant.eu.auth0.com/" />
                            <p class="description">
                                The authorization server's issuer, EXACTLY as it publishes it —
                                including the trailing slash (Auth0: <code>https://your-tenant.eu.auth0.com/</code>).
                                Its signing keys are located through the issuer's discovery document
                                (<code>jwks_uri</code>), falling back to <code>&lt;issuer&gt;/.well-known/jwks.json</code>.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="hbook_ai_oauth_audience">Audience</label></th>
                        <td>
                            <input type="text" class="regular-text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[audience]"
                                id="hbook_ai_oauth_audience" value="<?php echo esc_attr($config['audience']); ?>"
                                placeholder="https://your-site.example/wp-json/hbook-ai/v1" />
                            <p class="description">
                                The audience (API identifier) tokens must be issued for
                                (RFC 8707 resource indicator). Tokens issued for this site's own
                                resource URLs — the REST base above or its <code>/mcp</code>
                                endpoint — are accepted as well.
                            </p>
                        </td>
                    </tr>
                </table>
                <?php \submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
