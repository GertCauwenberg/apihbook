<?php
/**
 * Differential tests for multilingual support (Phase 2 follow-up).
 *
 * Acceptance (Polylang rig, en_US default + fr_FR):
 *   - text resolves through HBook's own translation helper per `lang`
 *     (slug or locale), with ids language-stable and a fallback flag;
 *   - unsupported languages fail with the allowed list;
 *   - `lang` on a quote flows into the booking: resa.lang (which selects
 *     the language of HBook's emails) follows it via the sub-request locale.
 *
 * Runs inside the Docker WordPress install only.
 *
 * @package HBookAiApi\Tests
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use PHPUnit\Framework\TestCase;

final class LanguageDifferentialTest extends TestCase
{
    private static string $readKey = '';
    private static string $quoteKey = '';
    private static string $bookKey = '';
    private static int $accomId = 0;
    private static int $translatedId = 0;
    private static int $untranslatedId = 0;
    private static int $stayCursor = 0;
    private static string $runId = '';

    public static function setUpBeforeClass(): void
    {
        self::$runId = bin2hex(random_bytes(4));
        $spec = FixtureMatrix::all()['single_season_flat_rate'];
        $spec['accoms'] = [
            ['title' => 'Room EN', 'content' => 'English description'],
            ['title' => 'Room EN 2', 'content' => 'English description two'],
        ];
        $builder = new FixtureBuilder();
        $built = $builder->build($spec);
        self::$accomId = (int) $built['resolved_accom_ids'][0];
        self::$untranslatedId = (int) $built['resolved_accom_ids'][1];
        self::$translatedId = $builder->createAccommodationTranslation(
            self::$accomId,
            'fr',
            'Chambre FR',
            'Description française'
        );

        $auth = new ApiKeyAuth();
        self::$readKey = $auth->createKey([ApiKeyAuth::SCOPE_READ], 'lang-client');
        self::$quoteKey = $auth->createKey([ApiKeyAuth::SCOPE_QUOTE], 'lang-client');
        self::$bookKey = $auth->createKey([ApiKeyAuth::SCOPE_BOOK], 'lang-client');
    }

    /**
     * @param array<string, mixed> $params
     */
    private function call(string $method, string $route, array $params = [], ?string $key = null): object
    {
        $request = new \WP_REST_Request($method, '/hbook-ai/v1' . $route);
        foreach ($params as $name => $value) {
            $request->set_param($name, $value);
        }
        $request->set_header('authorization', 'Bearer ' . ($key ?? self::$readKey));
        return rest_do_request($request);
    }

    /**
     * @return array{check_in: string, check_out: string, adults: int, children: int}
     */
    private static function stay(): array
    {
        self::$stayCursor++;
        $start = new \DateTimeImmutable('2027-03-01 +' . (self::$stayCursor * 7) . ' days');
        return [
            'check_in' => $start->format('Y-m-d'),
            'check_out' => $start->modify('+3 days')->format('Y-m-d'),
            'adults' => 2,
            'children' => 0,
        ];
    }

    // ------------------------------------------------------------------
    // Text resolution
    // ------------------------------------------------------------------

    public function testDefaultLanguageIsTheSiteDefault(): void
    {
        $response = $this->call('GET', '/accommodations/' . self::$accomId);
        $this->assertSame(200, $response->get_status());
        $data = (array) $response->get_data();
        $this->assertStringContainsString('Room EN', (string) $data['title']);
        $this->assertSame('en', $data['language']);
        $this->assertFalse((bool) $data['language_fallback']);
    }

    public function testFrenchTranslationResolvesBySlug(): void
    {
        $response = $this->call('GET', '/accommodations/' . self::$accomId, ['lang' => 'fr']);
        $this->assertSame(200, $response->get_status());
        $data = (array) $response->get_data();
        $this->assertSame('Chambre FR', $data['title']);
        $this->assertSame('Description française', $data['content']);
        $this->assertSame('fr', $data['language']);
        $this->assertFalse((bool) $data['language_fallback']);
    }

    public function testIdsAreLanguageStable(): void
    {
        $response = $this->call('GET', '/accommodations/' . self::$accomId, ['lang' => 'fr']);
        $data = (array) $response->get_data();
        // The canonical id survives translation: pricing and booking key
        // off it in every language.
        $this->assertSame(self::$accomId, (int) $data['id']);
    }

    public function testLocaleFormIsAccepted(): void
    {
        $response = $this->call('GET', '/accommodations/' . self::$accomId, ['lang' => 'fr_FR']);
        $data = (array) $response->get_data();
        $this->assertSame('Chambre FR', $data['title']);
        $this->assertSame('fr', $data['language']);
    }

    public function testUntranslatedTextFallsBackWithAFlag(): void
    {
        $response = $this->call('GET', '/accommodations/' . self::$untranslatedId, ['lang' => 'fr']);
        $this->assertSame(200, $response->get_status());
        $data = (array) $response->get_data();
        $this->assertStringContainsString('Room EN 2', (string) $data['title']);
        $this->assertSame('en', $data['language']);
        $this->assertTrue((bool) $data['language_fallback']);
    }

    public function testUnsupportedLanguageIsRejectedWithTheAllowedList(): void
    {
        $response = $this->call('GET', '/accommodations/' . self::$accomId, ['lang' => 'de']);
        $data = (array) $response->get_data();
        $this->assertSame('unsupported_language', (string) $data['code']);
        $this->assertSame(400, (int) (((array) ($data['data'] ?? []))['status'] ?? 0));
        $this->assertEqualsCanonicalizing(['en', 'fr'], (array) (((array) ($data['data'] ?? []))['allowed'] ?? []));
    }

    public function testMalformedLanguageIsRejected(): void
    {
        $response = $this->call('GET', '/accommodations/' . self::$accomId, ['lang' => 'fr; DROP TABLE x']);
        $data = (array) $response->get_data();
        $this->assertSame('validation_failed', (string) $data['code']);
        $this->assertContains('invalid_language', (array) (((array) ($data['data'] ?? []))['details'] ?? []));
    }

    public function testListCarriesTranslationsAndLanguageDiscovery(): void
    {
        $response = $this->call('GET', '/accommodations', ['lang' => 'fr']);
        $data = (array) $response->get_data();
        $this->assertSame('fr', $data['language']);
        $this->assertEqualsCanonicalizing(['en', 'fr'], (array) $data['available_languages']);
        $byId = [];
        foreach ((array) $data['items'] as $item) {
            $byId[(int) $item['id']] = (array) $item;
        }
        $this->assertSame('Chambre FR', $byId[self::$accomId]['title']);
        // Untranslated sibling falls back but stays listed.
        $this->assertTrue((bool) $byId[self::$untranslatedId]['language_fallback']);
    }

    public function testAvailabilityTitlesFollowLang(): void
    {
        $stay = self::stay();
        $response = $this->call('POST', '/availability', array_merge($stay, ['lang' => 'fr']));
        $this->assertSame(200, $response->get_status());
        $results = (array) ((array) $response->get_data())['results'];
        foreach ($results as $row) {
            if ((int) $row['accommodation_id'] === self::$accomId) {
                $this->assertSame('Chambre FR', $row['title']);
                return;
            }
        }
        $this->fail('translated accommodation missing from availability results');
    }

    // ------------------------------------------------------------------
    // Language discovery (GET /languages)
    // ------------------------------------------------------------------

    public function testLanguagesEndpointListsTheActiveLanguages(): void
    {
        $response = $this->call('GET', '/languages');
        $this->assertSame(200, $response->get_status());
        $data = (array) $response->get_data();
        $bySlug = [];
        foreach ((array) $data['languages'] as $language) {
            $bySlug[(string) $language['slug']] = (array) $language;
        }
        $this->assertEqualsCanonicalizing(['en', 'fr'], array_keys($bySlug));
        $this->assertSame('en_US', $bySlug['en']['locale']);
        $this->assertSame('fr_FR', $bySlug['fr']['locale']);
        $this->assertNotEmpty((string) $bySlug['fr']['name']);
        $this->assertTrue((bool) $bySlug['en']['default']);
        $this->assertFalse((bool) $bySlug['fr']['default']);
        $this->assertSame('en', (string) $data['default']);
    }

    public function testEveryDiscoveredSlugIsAcceptedByLang(): void
    {
        $data = (array) $this->call('GET', '/languages')->get_data();
        foreach ((array) $data['languages'] as $language) {
            $slug = (string) $language['slug'];
            $response = $this->call('GET', '/accommodations/' . self::$accomId, ['lang' => $slug]);
            $this->assertSame(200, $response->get_status(), $slug);
            $this->assertSame($slug, (string) ((array) $response->get_data())['language'], $slug);
        }
    }

    public function testLanguagesEndpointDocumentsTheLangParameter(): void
    {
        $data = (array) $this->call('GET', '/languages')->get_data();
        $notes = (array) $data['notes'];
        $this->assertStringContainsString('slug', (string) $notes['lang_parameter']);
        $this->assertStringContainsString('locale', (string) $notes['lang_parameter']);
        $this->assertStringContainsString('language_fallback', (string) $notes['fallback']);
    }

    // ------------------------------------------------------------------
    // Booking language (resa.lang -> email template language)
    // ------------------------------------------------------------------

    public function testQuoteLangBecomesTheReservationLanguage(): void
    {
        $stay = self::stay();
        $quote = (array) $this->call('POST', '/quotes', array_merge($stay, [
            'accommodation_id' => self::$accomId,
            'lang' => 'fr',
        ]), self::$quoteKey)->get_data();
        $this->assertMatchesRegularExpression('/^qt_[0-9a-f]{32}$/', (string) $quote['quote_id']);

        $response = $this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => 'lang-booking-' . self::$stayCursor . '-' . self::$runId,
            'guest_approved' => true,
            'guest' => [
                'email' => 'lang-guest@example.com',
                'fields' => ['first_name' => 'Marie', 'last_name' => 'Curie'],
            ],
        ], self::$bookKey);
        $this->assertSame(201, $response->get_status(), json_encode((array) $response->get_data()));
        $reservation = (array) ((array) $response->get_data())['reservation'];
        $this->assertSame('fr_FR', $reservation['language']);

        // HBook stored it on the row — its email templates match on this.
        $row = (new \HbDataBaseActions())->get_resa_by_alphanum((string) $reservation['reference']);
        $this->assertSame('fr_FR', (string) $row['lang']);
    }

    public function testBookingWithoutLangUsesTheSiteDefault(): void
    {
        $stay = self::stay();
        $quote = (array) $this->call('POST', '/quotes', array_merge($stay, [
            'accommodation_id' => self::$accomId,
        ]), self::$quoteKey)->get_data();
        $response = $this->call('POST', '/reservations', [
            'quote_id' => $quote['quote_id'],
            'idempotency_key' => 'lang-default-' . self::$stayCursor . '-' . self::$runId,
            'guest_approved' => true,
            'guest' => [
                'email' => 'lang-default@example.com',
                'fields' => ['first_name' => 'John', 'last_name' => 'Doe'],
            ],
        ], self::$bookKey);
        $this->assertSame(201, $response->get_status());
        $reservation = (array) ((array) $response->get_data())['reservation'];
        $row = (new \HbDataBaseActions())->get_resa_by_alphanum((string) $reservation['reference']);
        $this->assertSame('en_US', (string) $row['lang']);
    }
}
