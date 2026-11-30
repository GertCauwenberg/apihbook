<?php
/**
 * Unit tests for language normalization (Polylang slug or locale in,
 * canonical locale out).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\LanguageResolver;
use PHPUnit\Framework\TestCase;

final class LanguageResolverTest extends TestCase
{
    /**
     * @return list<array{slug: string, locale: string}>
     */
    private static function languages(): array
    {
        return [
            ['slug' => 'en', 'locale' => 'en_US'],
            ['slug' => 'fr', 'locale' => 'fr_FR'],
            ['slug' => 'nl', 'locale' => 'nl_NL'],
        ];
    }

    public function testResolvesSlugs(): void
    {
        $this->assertSame('fr_FR', LanguageResolver::normalize(self::languages(), 'fr'));
    }

    public function testResolvesLocales(): void
    {
        $this->assertSame('nl_NL', LanguageResolver::normalize(self::languages(), 'nl_NL'));
    }

    public function testLocaleMatchingIsCaseInsensitive(): void
    {
        $this->assertSame('fr_FR', LanguageResolver::normalize(self::languages(), 'fr_fr'));
    }

    public function testUnknownLanguagesResolveToNull(): void
    {
        $this->assertNull(LanguageResolver::normalize(self::languages(), 'de'));
        $this->assertNull(LanguageResolver::normalize(self::languages(), 'de_DE'));
        $this->assertNull(LanguageResolver::normalize(self::languages(), ''));
    }

    public function testSlugForFallsBackToEmpty(): void
    {
        $this->assertSame('fr', LanguageResolver::slugFor(self::languages(), 'fr_FR'));
        $this->assertSame('', LanguageResolver::slugFor(self::languages(), 'de_DE'));
    }
}
