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
     * The validator for the configured issuer, or null when OAuth is
     * off/unconfigured (the API-key path keeps working either way).
     */
    public static function validator(): ?OAuthValidator
    {
        $config = self::config();
        if (!$config['enabled'] || $config['issuer'] === '' || $config['audience'] === '') {
            return null;
        }
        return new OAuthValidator($config['issuer'], $config['audience'], self::jwksFetcher($config['issuer']));
    }

    /**
     * Strict input sanitation for the settings form. The issuer must be
     * a plain https URL (no query/fragment/userinfo, no control
     * characters); the audience is an opaque identifier (RFC 8707
     * resource / Auth0 API identifier) with control characters stripped.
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
            $issuer = rtrim(trim($issuer), '/');
            if (filter_var($issuer, FILTER_VALIDATE_URL) === false) {
                $issuer = '';
            } else {
                $parts = parse_url($issuer);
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
            // A forced rotation refresh is honored only for a working,
            // old-enough cache — garbage tokens can never pin the fetch
            // loop, and a negative entry expires on its own short TTL.
            $refreshable = $force
                && $fresh
                && is_array($entry['jwks'] ?? null)
                && (int) ($entry['fetched_at'] ?? 0) <= time() - self::REFRESH_DEBOUNCE;

            if (!$fresh || $refreshable) {
                $entry = self::fetchJwks($issuer);
                \set_transient(
                    self::JWKS_TRANSIENT,
                    $entry,
                    is_array($entry['jwks']) ? self::CACHE_TTL : self::FAILURE_TTL
                );
            }
            $jwks = $entry['jwks'] ?? null;
            return is_array($jwks) ? $jwks : null;
        };
    }

    /**
     * One live JWKS fetch. Never throws; failures cache as null.
     *
     * @return array{issuer: string, jwks: array<string, mixed>|null, fetched_at: int}
     */
    private static function fetchJwks(string $issuer): array
    {
        $response = \wp_remote_get(rtrim($issuer, '/') . '/.well-known/jwks.json', [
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
        return ['issuer' => $issuer, 'jwks' => $jwks, 'fetched_at' => time()];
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
                                placeholder="https://your-tenant.auth0.com" />
                            <p class="description">
                                The authorization server's issuer (https; its JWKS is fetched
                                from <code>&lt;issuer&gt;/.well-known/jwks.json</code>).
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
                                (RFC 8707 resource indicator).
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
