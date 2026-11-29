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

require_once dirname(__DIR__) . '/api-for-hbook/includes/autoload.php';
