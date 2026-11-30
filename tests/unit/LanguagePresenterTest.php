<?php
/**
 * Unit tests for language presentation on GET /languages (the discovery
 * surface for the `lang` parameter vocabulary).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\LanguagePresenter;
use PHPUnit\Framework\TestCase;

final class LanguagePresenterTest extends TestCase
{
    /**
     * Languages as HBookBridge::getLanguages() returns them under Polylang
     * (en_US default + fr_FR).
     *
     * @return list<array{slug: string, locale: string, name: string, default: bool}>
     */
    private static function languages(): array
    {
        return [
            ['slug' => 'en', 'locale' => 'en_US', 'name' => 'English', 'default' => true],
            ['slug' => 'fr', 'locale' => 'fr_FR', 'name' => 'Français', 'default' => false],
        ];
    }

    public function testDescribesEveryActiveLanguage(): void
    {
        $payload = LanguagePresenter::describe(self::languages());
        $this->assertSame(
            [
                ['slug' => 'en', 'locale' => 'en_US', 'name' => 'English', 'default' => true],
                ['slug' => 'fr', 'locale' => 'fr_FR', 'name' => 'Français', 'default' => false],
            ],
            $payload['languages']
        );
    }

    public function testDefaultIsTheDefaultLanguageSlug(): void
    {
        $payload = LanguagePresenter::describe(self::languages());
        $this->assertSame('en', $payload['default']);
    }

    public function testDefaultFallsBackToTheFirstLanguageWhenNoneFlagged(): void
    {
        $languages = [
            ['slug' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch', 'default' => false],
            ['slug' => 'en', 'locale' => 'en_US', 'name' => 'English', 'default' => false],
        ];
        $this->assertSame('de', LanguagePresenter::describe($languages)['default']);
    }

    public function testNotesDocumentTheLangParameterAndFallback(): void
    {
        $notes = LanguagePresenter::describe(self::languages())['notes'];
        $this->assertStringContainsString('slug', $notes['lang_parameter']);
        $this->assertStringContainsString('locale', $notes['lang_parameter']);
        $this->assertStringContainsString('language_fallback', $notes['fallback']);
    }

    public function testMissingFieldsDegradeSafely(): void
    {
        $payload = LanguagePresenter::describe([['slug' => 'en']]);
        $this->assertSame(
            [['slug' => 'en', 'locale' => '', 'name' => '', 'default' => false]],
            $payload['languages']
        );
    }

    public function testEmptyInputYieldsEmptyList(): void
    {
        $payload = LanguagePresenter::describe([]);
        $this->assertSame([], $payload['languages']);
        $this->assertSame('', $payload['default']);
    }
}
