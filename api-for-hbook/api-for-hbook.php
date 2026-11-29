<?php
/**
 * Plugin Name: API for HBook
 * Description: Read-only AI-facing REST API over HBook (availability, pricing, accommodations, coupons).
 * Version: 0.1.0
 * Requires PHP: 8.0
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Phase 1 of the hbook-ai integration (brief v2 §12). Write endpoints are
 * intentionally absent; they arrive in Phase 2 behind the quote/commit flow.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit; // Direct access not allowed.
}

require_once __DIR__ . '/includes/autoload.php';

/**
 * Run the HBook compatibility check early so the failure reason can be
 * surfaced on wp-admin screens (admin_notices never fires during REST
 * requests, so the check must not live inside rest_api_init).
 */
add_action('plugins_loaded', static function (): void {
    $bridge = new \HBookAiApi\HBookBridge();
    try {
        $bridge->assertCompatible();
    } catch (\RuntimeException $error) {
        // Fail safe: register no REST routes (brief v2 §14); tell the admin.
        add_action('admin_notices', static function () use ($error): void {
            echo '<div class="notice notice-error"><p>HBook AI API disabled: '
                . esc_html($error->getMessage())
                . '</p></div>';
        });
        return;
    }

    add_action('rest_api_init', static function () use ($bridge): void {
        $controller = new \HBookAiApi\RestController($bridge, new \HBookAiApi\ApiKeyAuth());
        $controller->registerRoutes();
    });
});

// CLI helper for issuing read keys: `wp hbook-ai-key create`.
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('hbook-ai-key', new class {
        /**
         * Create a read-scope API key.
         *
         * ## OPTIONS
         *
         * [--scope=<scope>]
         * : Key scope (read|quote|book). Default read.
         *
         * ## EXAMPLES
         *
         *     wp hbook-ai-key create
         *
         * @param array<int, string> $args
         * @param array<string, string> $assoc
         */
        public function create(array $args, array $assoc): void
        {
            $auth = new \HBookAiApi\ApiKeyAuth();
            $scope = $assoc['scope'] ?? \HBookAiApi\ApiKeyAuth::SCOPE_READ;
            try {
                \WP_CLI::line($auth->createKey([$scope]));
            } catch (\InvalidArgumentException $error) {
                \WP_CLI::error($error->getMessage());
            }
        }
    });
}
