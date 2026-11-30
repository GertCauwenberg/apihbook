<?php
/**
 * Unit tests for option/choice presentation on GET /accommodations/{id}
 * (the discovery surface for calculate_price/create_quote option ids).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\OptionsPresenter;
use PHPUnit\Framework\TestCase;

final class OptionsPresenterTest extends TestCase
{
    /**
     * Rows as HbDataBaseActions::get_options_with_choices() returns them
     * (database strings, nested 'choices').
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(): array
    {
        return [
            [
                'id' => '7',
                'name' => 'Breakfast',
                'amount' => '12.00',
                'amount_children' => '6.00',
                'choice_type' => 'single',
                'link' => 'accom',
                'apply_to_type' => 'quantity',
                'quantity_max_option' => '',
                'quantity_max' => '5',
                'quantity_max_child' => '3',
                'all_accom' => '1',
                'choices' => [],
            ],
            [
                'id' => '9',
                'name' => 'Pickup',
                'amount' => '0.00',
                'amount_children' => '0.00',
                'choice_type' => 'multiple',
                'link' => 'booking',
                'apply_to_type' => 'per-accom',
                'quantity_max_option' => '',
                'quantity_max' => '10',
                'quantity_max_child' => '0',
                'all_accom' => '1',
                'choices' => [
                    ['id' => '21', 'name' => 'Airport', 'amount' => '30.00', 'amount_children' => '0.00'],
                    ['id' => '22', 'name' => 'Station', 'amount' => '20.00', 'amount_children' => '10.00'],
                ],
            ],
        ];
    }

    public function testMapsOptionMetadataToTypedStableShape(): void
    {
        $options = OptionsPresenter::present(self::rows());
        $this->assertCount(2, $options);

        $breakfast = $options[0];
        $this->assertSame(7, $breakfast['id']);
        $this->assertSame('Breakfast', $breakfast['name']);
        $this->assertSame('single', $breakfast['choice_type']);
        $this->assertSame('quantity', $breakfast['apply_to_type']);
        $this->assertSame('accom', $breakfast['link']);
        $this->assertSame(12.0, $breakfast['amount']);
        $this->assertSame(6.0, $breakfast['amount_children']);
        $this->assertSame(5, $breakfast['quantity_max']);
        $this->assertSame(3, $breakfast['quantity_max_child']);
    }

    public function testMapsChoices(): void
    {
        $options = OptionsPresenter::present(self::rows());
        $pickup = $options[1];
        $this->assertSame('multiple', $pickup['choice_type']);
        $this->assertCount(2, $pickup['choices']);
        $this->assertSame(
            [
                ['id' => 21, 'name' => 'Airport', 'amount' => 30.0, 'amount_children' => 0.0],
                ['id' => 22, 'name' => 'Station', 'amount' => 20.0, 'amount_children' => 10.0],
            ],
            $pickup['choices']
        );
    }

    public function testInternalFlagsAreNotExposed(): void
    {
        $options = OptionsPresenter::present(self::rows());
        foreach ($options as $option) {
            $this->assertArrayNotHasKey('quantity_max_option', $option);
            $this->assertArrayNotHasKey('all_accom', $option);
        }
    }

    public function testMissingFieldsDegradeSafely(): void
    {
        $options = OptionsPresenter::present([['id' => 3, 'name' => 'Sparse']]);
        $this->assertSame(
            [
                'id' => 3,
                'name' => 'Sparse',
                'choice_type' => '',
                'apply_to_type' => '',
                'link' => '',
                'amount' => 0.0,
                'amount_children' => 0.0,
                'quantity_max' => 0,
                'quantity_max_child' => 0,
                'choices' => [],
            ],
            $options[0]
        );
    }

    public function testEmptyInputYieldsEmptyList(): void
    {
        $this->assertSame([], OptionsPresenter::present([]));
    }
}
