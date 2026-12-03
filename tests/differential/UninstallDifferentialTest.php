<?php
/**
 * Differential tests for plugin uninstall (data hygiene on deletion).
 *
 * Deleting the plugin must leave nothing behind: the wp_hbook_ai_* tables,
 * the plugin options (API keys included) and the cleanup cron event.
 * HBook's own rows are out of scope and never touched.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use HBookAiApi\Schema;
use PHPUnit\Framework\TestCase;

final class UninstallDifferentialTest extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        // This suite removes the schema; restore it for later test files.
        Schema::install();
    }

    public function testUninstallDropsTablesOptionsAndCron(): void
    {
        Schema::install();
        $db = self::db();

        // Seed state across every store surface.
        (new \HBookAiApi\QuoteStore($db))->create('client-a', ['x' => 1], ['total' => 1.0], 3600);
        (new ApiKeyAuth())->createKey(['read'], 'uninstall-test');
        \update_option(\HBookAiApi\OAuthSettings::OPTION_NAME, [
            'enabled' => true,
            'issuer' => 'https://auth.example.test',
            'audience' => 'aud',
        ]);
        \set_transient(\HBookAiApi\OAuthSettings::JWKS_TRANSIENT, ['keys' => []], 60);
        \set_transient(\HBookAiApi\OAuthSettings::ISSUER_CHECK_TRANSIENT, ['issuer' => 'x'], 60);
        $this->assertNotEmpty($db->get_col("SHOW TABLES LIKE '{$db->prefix}hbook_ai_%'"));
        $this->assertNotFalse(get_option('hbook_ai_api_keys'));
        $this->assertTrue((bool) wp_next_scheduled(Schema::CRON_HOOK));

        Schema::uninstall();

        $this->assertSame([], $db->get_col("SHOW TABLES LIKE '{$db->prefix}hbook_ai_%'"));
        $this->assertFalse(get_option('hbook_ai_api_keys'));
        $this->assertFalse(get_option('hbook_ai_loopback_status'));
        $this->assertFalse(get_option(\HBookAiApi\OAuthSettings::OPTION_NAME));
        $this->assertFalse(get_transient(\HBookAiApi\OAuthSettings::JWKS_TRANSIENT));
        $this->assertFalse(get_transient(\HBookAiApi\OAuthSettings::ISSUER_CHECK_TRANSIENT));
        $this->assertFalse(get_option(Schema::OPTION_DB_VERSION));
        $this->assertFalse(wp_next_scheduled(Schema::CRON_HOOK));
    }

    public function testUninstallFileIsWiredUp(): void
    {
        // The behavior lives in Schema::uninstall(); the shim must actually
        // invoke it on deletion and refuse to run outside an uninstall.
        $file = WP_PLUGIN_DIR . '/api-for-hbook/uninstall.php';
        $this->assertFileExists($file);
        $source = (string) file_get_contents($file);
        $this->assertStringContainsString("defined('WP_UNINSTALL_PLUGIN')", $source);
        $this->assertStringContainsString('\HBookAiApi\Schema::uninstall()', $source);
    }

    public function testDeactivatingKeepsEverything(): void
    {
        // Deactivation must never clean up (only deletion does).
        Schema::install();
        $db = self::db();
        $this->assertNotEmpty($db->get_col("SHOW TABLES LIKE '{$db->prefix}hbook_ai_%'"));
        // Nothing in the plugin registers deactivation-time deletion: the
        // only uninstall entry point is uninstall.php (asserted above).
        $main = (string) file_get_contents(
            WP_PLUGIN_DIR . '/api-for-hbook/api-for-hbook.php'
        );
        $this->assertStringNotContainsString('register_deactivation_hook', $main);
    }

    private static function db(): \wpdb
    {
        global $wpdb;
        return $wpdb;
    }
}
