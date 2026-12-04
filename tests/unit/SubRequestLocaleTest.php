<?php
/**
 * Unit tests for the sub-request locale override: scope to the loopback
 * create sub-request, active-language whitelist, and — the regression at
 * hand — no recursion when resolution itself calls get_locale() (and so
 * the 'locale' filter) again.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\SubRequestLocale;
use PHPUnit\Framework\TestCase;

final class SubRequestLocaleTest extends TestCase
{
    /**
     * Resolver standing in for HBookBridge::resolveLocale: knows 'fr'/'fr_FR'
     * and counts its calls.
     */
    private static function resolver(int &$calls): callable
    {
        return static function (string $lang) use (&$calls): ?string {
            $calls++;
            if ($lang === 'fr' || strcasecmp($lang, 'fr_FR') === 0) {
                return 'fr_FR';
            }
            return null;
        };
    }

    public function testPassesThroughWhenNoParameterIsGiven(): void
    {
        $calls = 0;
        $locale = new SubRequestLocale(self::resolver($calls));

        $this->assertSame('en_US', $locale->filter('en_US', '', true));
        $this->assertSame(0, $calls, 'no parameter, no resolution');
    }

    public function testIgnoresParameterOutsideTheLoopbackCreateSubRequest(): void
    {
        // The remark's front-end request: ?hbook-ai-locale=fr_FR on any
        // page load must be inert — no resolution work at all.
        $calls = 0;
        $locale = new SubRequestLocale(self::resolver($calls));

        $this->assertSame('en_US', $locale->filter('en_US', 'fr_FR', false));
        $this->assertSame(0, $calls);
    }

    public function testIgnoresMalformedParameters(): void
    {
        $calls = 0;
        $locale = new SubRequestLocale(self::resolver($calls));

        foreach (['../fr_FR', 'fr_FR;--', '<script>', "fr_FR\n", 'a b'] as $requested) {
            $this->assertSame('en_US', $locale->filter('en_US', $requested, true));
        }
        $this->assertSame(0, $calls);
    }

    public function testOverridesLocaleForAnActiveLanguage(): void
    {
        $calls = 0;
        $locale = new SubRequestLocale(self::resolver($calls));

        $this->assertSame('fr_FR', $locale->filter('en_US', 'fr', true));
        $this->assertSame(1, $calls);
    }

    public function testKeepsLocaleForAnInactiveLanguage(): void
    {
        $calls = 0;
        $locale = new SubRequestLocale(self::resolver($calls));

        $this->assertSame('en_US', $locale->filter('en_US', 'de_DE', true));
        $this->assertSame(1, $calls);
    }

    public function testResolvesOncePerRequest(): void
    {
        // get_locale() runs often per request; the active languages do not
        // change mid-request, so resolution happens exactly once.
        $calls = 0;
        $locale = new SubRequestLocale(self::resolver($calls));

        $this->assertSame('fr_FR', $locale->filter('en_US', 'fr', true));
        $this->assertSame('fr_FR', $locale->filter('en_US', 'fr', true));
        $this->assertSame('fr_FR', $locale->filter('en_GB', 'fr', true));
        $this->assertSame(1, $calls);
    }

    public function testMemoizesFailedResolutionToo(): void
    {
        $calls = 0;
        $locale = new SubRequestLocale(self::resolver($calls));

        $this->assertSame('en_US', $locale->filter('en_US', 'de_DE', true));
        $this->assertSame('en_US', $locale->filter('en_US', 'de_DE', true));
        $this->assertSame(1, $calls);
    }

    public function testReentrantGetLocaleDuringResolutionDoesNotRecurse(): void
    {
        // HBookBridge::getLanguages() falls back to get_locale() when no
        // multilingual plugin is active, and get_locale() re-applies the
        // 'locale' filter on every call. The resolver therefore re-enters
        // filter() with the same request — which must return the unfiltered
        // locale instead of resolving again (formerly: infinite recursion,
        // stack exhaustion / timeout on any request carrying the parameter).
        $calls = 0;
        $subRequestLocale = null;
        $resolver = static function (string $lang) use (&$calls, &$subRequestLocale): ?string {
            $calls++;
            // getLanguages() -> get_locale() -> 'locale' filter -> filter():
            $nested = $subRequestLocale->filter('en_US', $lang, true);
            if ($nested !== 'en_US') {
                return 'unexpected:' . $nested;
            }
            return strcasecmp($lang, 'fr_FR') === 0 ? 'fr_FR' : null;
        };
        $subRequestLocale = new SubRequestLocale($resolver);

        $this->assertSame('fr_FR', $subRequestLocale->filter('en_US', 'fr_FR', true));
        $this->assertSame(1, $calls, 'the resolver must run exactly once');
    }
}
