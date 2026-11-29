<?php
/**
 * Parallel-create helper for the differential harness (not a test).
 *
 * Boots WordPress in its own process (own DB connection) and issues one
 * POST /hbook-ai/v1/reservations through REST dispatch, so two concurrent
 * runs race on the named lock exactly like real API clients.
 *
 * Usage: php rest-create.php <quote_id> <idempotency_key> <email> <api_key>
 * Output: "<status> <code>"
 */

$wpRoot = getenv('HBOOK_AI_WP_ROOT') ?: '/var/www/html';
define('HBOOK_AI_ENABLE_TEST_SEAMS', true);
require_once $wpRoot . '/wp-load.php';

// Mirror the differential bootstrap environment (containerized loopback).
add_filter('hbook_ai_admin_ajax_url', static function (): string {
    return 'http://wordpress/wp-admin/admin-ajax.php';
});
add_filter('hbook_ai_require_https', '__return_false');
add_filter('hbook_ai_rate_limits', static function (array $limits): array {
    return array_merge($limits, [
        'read' => 1000000,
        'quote' => 1000000,
        'book' => 1000000,
        'ip' => 1000000,
    ]);
});

[$self, $quoteId, $idemKey, $email, $apiKey] = $argv;

$request = new WP_REST_Request('POST', '/hbook-ai/v1/reservations');
$request->set_header('authorization', 'Bearer ' . $apiKey);
$request->set_param('quote_id', $quoteId);
$request->set_param('idempotency_key', $idemKey);
$request->set_param('guest_approved', true);
$request->set_param('guest', [
    'email' => $email,
    'fields' => ['first_name' => 'Par', 'last_name' => 'Allel'],
]);

// rest_get_server() fires rest_api_init (registers both controllers).
rest_get_server();
$response = rest_do_request($request);

if ($response instanceof WP_Error) {
    $data = (array) $response->get_error_data();
    echo $data['status'] ?? 500;
    echo ' ' . $response->get_error_code() . "\n";
} else {
    echo $response->get_status() . " ok\n";
}
