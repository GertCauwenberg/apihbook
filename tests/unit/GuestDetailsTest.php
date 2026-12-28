<?php
/**
 * Unit tests for guest-details validation and adapter field mapping.
 *
 * Guest details are collected at POST /reservations (Phase 2 decision) and
 * validated strictly against HBook's configured customer/booking form fields
 * before the loopback adapter sees them (brief v2 §10).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\GuestDetails;
use PHPUnit\Framework\TestCase;

final class GuestDetailsTest extends TestCase
{
    /**
     * Field rows shaped like HbDataBaseActions::get_details_form_fields()
     * output (id, type, required, has_choices, choices).
     *
     * @return array{customer: list<array<string, mixed>>, booking: list<array<string, mixed>>}
     */
    private static function schema(): array
    {
        return [
            'customer' => [
                ['id' => 'first_name', 'type' => 'text', 'required' => 'yes', 'has_choices' => 0, 'choices' => []],
                ['id' => 'last_name', 'type' => 'text', 'required' => 'yes', 'has_choices' => 0, 'choices' => []],
                ['id' => 'email', 'type' => 'email', 'required' => 'yes', 'has_choices' => 0, 'choices' => []],
                ['id' => 'phone', 'type' => 'text', 'required' => 'no', 'has_choices' => 0, 'choices' => []],
                ['id' => 'country_iso', 'type' => 'country_select', 'required' => 'no', 'has_choices' => 0, 'choices' => []],
                ['id' => 'arrival_time', 'type' => 'select', 'required' => 'no', 'has_choices' => 1, 'choices' => [
                    ['id' => 1, 'name' => 'Morning'],
                    ['id' => 2, 'name' => 'Evening'],
                ]],
                ['id' => 'extras', 'type' => 'checkbox', 'required' => 'no', 'has_choices' => 1, 'choices' => [
                    ['id' => 3, 'name' => 'Breakfast'],
                    ['id' => 4, 'name' => 'Parking'],
                ]],
            ],
            'booking' => [
                ['id' => 'arrival_flight', 'type' => 'text', 'required' => 'no', 'has_choices' => 0, 'choices' => []],
                ['id' => 'notes', 'type' => 'textarea', 'required' => 'no', 'has_choices' => 0, 'choices' => []],
            ],
        ];
    }

    private static function validInput(): array
    {
        return [
            'email' => 'guest@example.com',
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
            ],
        ];
    }

    /**
     * @return array{0: ?GuestDetails, 1: list<string>}
     */
    private static function build(array $input, array $locationChoices = []): array
    {
        $schema = self::schema();
        return GuestDetails::fromInput(
            $input,
            $schema['customer'],
            $schema['booking'],
            $locationChoices
        );
    }

    public function testValidInputProducesDetails(): void
    {
        [$details, $errors] = self::build(self::validInput());
        $this->assertSame([], $errors);
        $this->assertNotNull($details);
        $this->assertSame('guest@example.com', $details->email());
    }

    public function testPostFieldsCoverEveryCustomerField(): void
    {
        [$details] = self::build(self::validInput());
        $post = $details->postFields();
        // The email field doubles as the customer upsert key (hb_email).
        $this->assertSame('guest@example.com', $post['hb_email']);
        $this->assertSame('Jane', $post['hb_first_name']);
        $this->assertSame('Doe', $post['hb_last_name']);
        // Absent non-checkbox fields are sent empty: the handler reads them
        // unguarded (docs/phase-0/02 §2.3).
        $this->assertSame('', $post['hb_phone']);
        $this->assertArrayHasKey('hb_country_iso', $post);
        $this->assertArrayNotHasKey('hb_usa_state_iso', $post);
    }

    public function testCheckboxFieldsPostAsArrays(): void
    {
        [$details] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'extras' => ['Breakfast', 'Parking'],
            ],
        ]));
        $post = $details->postFields();
        $this->assertSame(['Breakfast', 'Parking'], $post['hb_extras']);
    }

    public function testBookingInfoFieldsPostOnlyWhenGiven(): void
    {
        [$details] = self::build(array_merge(self::validInput(), [
            'additional_info' => ['arrival_flight' => 'XY123'],
        ]));
        $post = $details->postFields();
        $this->assertSame('XY123', $post['hb_arrival_flight']);
        // Not sent at all when absent: the additional-info reader is
        // isset-guarded (docs/phase-0/02 §2.1).
        $this->assertArrayNotHasKey('hb_notes', $post);
    }

    public function testMissingEmailIsRejected(): void
    {
        [, $errors] = self::build(['fields' => ['first_name' => 'Jane', 'last_name' => 'Doe']]);
        $this->assertContains(GuestDetails::INVALID_EMAIL, $errors);
    }

    public function testMalformedEmailIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), ['email' => 'not-an-email']));
        $this->assertContains(GuestDetails::INVALID_EMAIL, $errors);
    }

    public function testMissingRequiredFieldIsRejected(): void
    {
        [, $errors] = self::build([
            'email' => 'guest@example.com',
            'fields' => ['first_name' => 'Jane'],
        ]);
        $this->assertContains(GuestDetails::MISSING_REQUIRED_FIELD, $errors);
    }

    public function testUnknownFieldIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'admin_comment' => 'hi',
            ],
        ]));
        $this->assertContains(GuestDetails::UNKNOWN_FIELD, $errors);
    }

    public function testConflictingEmailInFieldsIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'email' => 'other@example.com',
            ],
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testMatchingEmailInFieldsIsAccepted(): void
    {
        [$details, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'email' => 'guest@example.com',
            ],
        ]));
        $this->assertSame([], $errors);
        $this->assertSame('guest@example.com', $details->postFields()['hb_email']);
    }

    public function testMarkupInValuesIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => '<b>Jane</b>',
                'last_name' => 'Doe',
            ],
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testOverlongValueIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => str_repeat('a', 1001),
                'last_name' => 'Doe',
            ],
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testSelectValueMustMatchChoice(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'arrival_time' => 'Night',
            ],
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testCheckboxValueMustMatchChoices(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'extras' => ['Breakfast', 'Sauna'],
            ],
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testCountryIsoMustBeTwoLetters(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'USA',
            ],
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testCountryIsoMustBeInHBookCountryList(): void
    {
        $choices = ['country_iso' => ['US', 'CA']];
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'ZZ',
            ],
        ]), $choices);
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);

        [$details, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'US',
            ],
        ]), $choices);
        $this->assertSame([], $errors);
        $this->assertSame('US', $details->postFields()['hb_country_iso']);
    }

    public function testUsaStateMustBeInHBookStateList(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'US',
            ],
            'usa_state_iso' => 'US-ZZ',
        ]), [
            'country_iso' => ['US'],
            'usa_state_iso' => ['US-CA', 'US-NY'],
        ]);
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);

        [$details, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'US',
            ],
            'usa_state_iso' => 'US-CA',
        ]), [
            'country_iso' => ['US'],
            'usa_state_iso' => ['US-CA', 'US-NY'],
        ]);
        $this->assertSame([], $errors);
        $this->assertSame('US-CA', $details->postFields()['hb_usa_state_iso']);
    }

    public function testCanadaProvinceMustBeInHBookProvinceList(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'CA',
            ],
            'canada_province_iso' => 'CA-ZZ',
        ]), [
            'country_iso' => ['CA'],
            'canada_province_iso' => ['CA-ON', 'CA-QC'],
        ]);
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);

        [$details, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'CA',
            ],
            'canada_province_iso' => 'CA-ON',
        ]), [
            'country_iso' => ['CA'],
            'canada_province_iso' => ['CA-ON', 'CA-QC'],
        ]);
        $this->assertSame([], $errors);
        $this->assertSame('CA-ON', $details->postFields()['hb_canada_province_iso']);
    }

    public function testUsaStateRequiresUsCountry(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'usa_state_iso' => 'US-CA',
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testUsaStateAcceptedForUsCountry(): void
    {
        [$details, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'US',
            ],
            'usa_state_iso' => 'US-CA',
        ]));
        $this->assertSame([], $errors);
        $this->assertSame('US-CA', $details->postFields()['hb_usa_state_iso']);
    }

    public function testCanadaProvinceRequiresCaCountry(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'canada_province_iso' => 'CA-ON',
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testRegionCodesMustUseHBookCanonicalFormat(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'country_iso' => 'US',
            ],
            'usa_state_iso' => 'CA',
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testNonScalarValueIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'fields' => [
                'first_name' => ['Jane'],
                'last_name' => 'Doe',
            ],
        ]));
        $this->assertContains(GuestDetails::INVALID_FIELD_VALUE, $errors);
    }

    public function testUnknownTopLevelGuestKeyIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), [
            'manual_discount' => 10,
        ]));
        $this->assertContains(GuestDetails::MALFORMED_GUEST, $errors);
    }

    public function testNonArrayFieldsIsRejected(): void
    {
        [, $errors] = self::build(array_merge(self::validInput(), ['fields' => 'x']));
        $this->assertContains(GuestDetails::MALFORMED_GUEST, $errors);
    }

    public function testFingerprintIsStableAcrossKeyOrder(): void
    {
        [$a] = self::build(self::validInput());
        [$b] = self::build([
            'fields' => ['last_name' => 'Doe', 'first_name' => 'Jane'],
            'email' => 'guest@example.com',
        ]);
        $this->assertSame($a->fingerprintData(), $b->fingerprintData());
    }
}
