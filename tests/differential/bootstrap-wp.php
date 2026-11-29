<?php
/**
 * PHPUnit bootstrap for differential tests (runs inside WordPress).
 *
 * Loads the WordPress installation (and with it the activated HBook and
 * api-for-hbook plugins), then the plugin autoloader for direct class use.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

$wpRoot = getenv('HBOOK_AI_WP_ROOT') ?: '/var/www/html';
if (!is_file($wpRoot . '/wp-load.php')) {
    fwrite(STDERR, "WordPress not found at {$wpRoot}; run docker/scripts/install-wp.sh first\n");
    exit(1);
}

// Differential tests mutate globals ($_POST) between cases; keep WP quiet
// about notices so assertion failures stay readable.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);

require_once $wpRoot . '/wp-load.php';
require_once $wpRoot . '/wp-content/plugins/api-for-hbook/includes/autoload.php';

if (!class_exists('HbPriceCalc')) {
    require_once $wpRoot . '/wp-content/plugins/hbook/utils/price-calc.php';
}
if (!class_exists('HbResaCoupon')) {
    require_once $wpRoot . '/wp-content/plugins/hbook/utils/resa-coupon.php';
}
if (!class_exists('HbAvailableAccom')) {
    require_once $wpRoot . '/wp-content/plugins/hbook/front-end/booking-form/available-accom.php';
}
if (!class_exists('HbOptionsForm')) {
    require_once $wpRoot . '/wp-content/plugins/hbook/utils/resa-options.php';
}
if (!class_exists('HbResaSummary')) {
    require_once $wpRoot . '/wp-content/plugins/hbook/utils/resa-summary.php';
}

// Differential-harness helpers (not plugin classes; loaded explicitly).
require_once __DIR__ . '/FixtureBuilder.php';
require_once __DIR__ . '/FixtureMatrix.php';
require_once __DIR__ . '/Oracles.php';
