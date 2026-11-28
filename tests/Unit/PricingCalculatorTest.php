<?php

namespace Tests\Unit;

use App\Services\PricingCalculator;
use InvalidArgumentException;
use Tests\TestCase;

class PricingCalculatorTest extends TestCase
{
    public function test_it_calculates_exact_provider_cost_and_twenty_five_percent_markup(): void
    {
        $actual = (new PricingCalculator)->calculateActual([
            'input_text_tokens' => 115,
            'input_image_tokens' => 1530,
            'output_tokens' => 6450,
            'reasoning_tokens' => 8000,
            'total_tokens' => 16095,
        ], [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ]);

        $this->assertSame('0.373875000', $actual['provider_cost']);
        $this->assertSame('0.4673437500', $actual['user_charge']);
    }

    public function test_it_rejects_a_provider_total_that_does_not_match_its_token_categories(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PricingCalculator)->calculateActual([
            'input_text_tokens' => 115,
            'input_image_tokens' => 1530,
            'output_tokens' => 6450,
            'reasoning_tokens' => 8000,
            'total_tokens' => 16094,
        ], [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ]);
    }
}
