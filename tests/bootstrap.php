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
