<?php
/**
 * PHPUnit bootstrap for host-run unit tests.
 *
 * Loads the plugin's autoloader only; no WordPress required. Differential
 * tests use a separate bootstrap (tests/differential/bootstrap-wp.php).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

// The autoloader carries a direct-access guard; pretend WordPress context for
// the host-run unit tests (the differential suite runs under real WordPress).
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

// Minimal WordPress shims for code paths exercised without WordPress.
// Mirrors wp-includes/formatting.php; skipped when real WordPress is loaded.
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1)
    {
        return parse_url((string) $url, $component);
    }
}

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $string, bool $remove_breaks = false): string
    {
        $string = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $string);
        $string = strip_tags($string);
        if ($remove_breaks) {
            $string = (string) preg_replace('/[\r\n\t ]+/', ' ', $string);
        }
        return trim($string);
    }
}

// Resolve the plugin includes directory both on the host (repo layout) and
// inside the Docker test container (WordPress plugin mount).
$candidates = [
    getenv('HBOOK_AI_PLUGIN_DIR') ?: '',
    dirname(__DIR__) . '/api-for-hbook/includes',
    '/var/www/html/wp-content/plugins/api-for-hbook/includes',
];
foreach ($candidates as $candidate) {
    if ($candidate !== '' && is_file($candidate . '/autoload.php')) {
        require_once $candidate . '/autoload.php';
        return;
    }
}

fwrite(STDERR, "api-for-hbook includes not found; set HBOOK_AI_PLUGIN_DIR\n");
exit(1);
