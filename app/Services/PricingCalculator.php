<?php

namespace App\Services;

use InvalidArgumentException;
use LogicException;
use OverflowException;

final class PricingCalculator
{
    private const TOKEN_RATES = [
        'input_text_tokens' => 'input_text_tokens',
        'input_image_tokens' => 'input_image_tokens',
        'output_tokens' => 'output_tokens',
        'reasoning_tokens' => 'reasoning_tokens',
    ];

    /**
     * @param  array<string, mixed>  $pricing
     * @return array{
     *     usage: array<string, mixed>,
     *     provider_cost: array{min: string, max: string},
     *     user_charge: array{min: string, max: string}
     * }
     */
    public function estimate(
        string $prompt,
        int $referenceCount,
        string $size,
        string $quality,
        array $pricing,
    ): array {
        if ($referenceCount < 0 || $referenceCount > 4) {
            throw new InvalidArgumentException('Reference image count must be between zero and four.');
        }

        $pricingTokens = $pricing['tokens'] ?? null;
        $tokenRates = $pricing['rates'] ?? null;

        if (! is_array($pricingTokens) || ! is_array($tokenRates)) {
            throw new InvalidArgumentException('Pixelforge pricing response is missing tokens or rates.');
        }

        $charactersPerToken = $this->nonNegativeInteger(
            $pricingTokens['characters_per_text_token'] ?? null,
            'characters_per_text_token',
        );

        if ($charactersPerToken < 1) {
            throw new InvalidArgumentException('Characters per text token must be greater than zero.');
        }

        $textTokenVarianceBasisPoints = $this->basisPoints($pricingTokens['text_token_variance'] ?? null);
        $estimatedTextTokens = intdiv(mb_strlen($prompt, 'UTF-8') + $charactersPerToken - 1, $charactersPerToken);
        $minimumTextTokens = intdiv($estimatedTextTokens * (10_000 - $textTokenVarianceBasisPoints), 10_000);
        $maximumTextTokens = intdiv(
            ($estimatedTextTokens * (10_000 + $textTokenVarianceBasisPoints)) + 9_999,
            10_000,
        );

        $imageTokensPerReference = $this->nonNegativeInteger(
            $pricingTokens['per_reference_image'] ?? null,
            'per_reference_image',
        );

        $outputTokens = $this->nonNegativeInteger(
            $pricingTokens['output'][$quality][$size] ?? null,
            "output.{$quality}.{$size}",
        );

        $reasoningTokenRange = $pricingTokens['reasoning'][$quality] ?? null;

        if (! is_array($reasoningTokenRange)) {
            throw new InvalidArgumentException("Missing reasoning token range for quality {$quality}.");
        }

        $minimumReasoningTokens = $this->nonNegativeInteger($reasoningTokenRange['min'] ?? null, 'reasoning.min');
        $maximumReasoningTokens = $this->nonNegativeInteger($reasoningTokenRange['max'] ?? null, 'reasoning.max');

        if ($minimumReasoningTokens > $maximumReasoningTokens) {
            throw new InvalidArgumentException('Minimum reasoning tokens exceed maximum reasoning tokens.');
        }

        return $this->estimateFromSnapshot([
            'input_text_tokens' => [
                'min' => $minimumTextTokens,
                'estimated' => $estimatedTextTokens,
                'max' => $maximumTextTokens,
            ],
            'input_image_tokens' => $imageTokensPerReference * $referenceCount,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => [
                'min' => $minimumReasoningTokens,
                'max' => $maximumReasoningTokens,
            ],
        ], $tokenRates);
    }

    /**
     * @param  array<string, mixed>  $usageSnapshot
     * @param  array<string, mixed>  $tokenRates
     * @return array{
     *     usage: array<string, mixed>,
     *     provider_cost: array{min: string, max: string},
     *     user_charge: array{min: string, max: string}
     * }
     */
    public function estimateFromSnapshot(array $usageSnapshot, array $tokenRates): array
    {
        $minimumUsage = $this->estimateUsageBound($usageSnapshot, 'min');
        $maximumUsage = $this->estimateUsageBound($usageSnapshot, 'max');

        $minimumProviderCost = $this->providerCostNanos($minimumUsage, $tokenRates);
        $maximumProviderCost = $this->providerCostNanos($maximumUsage, $tokenRates);

        if ($minimumProviderCost > $maximumProviderCost) {
            throw new InvalidArgumentException('Minimum estimated cost exceeds maximum estimated cost.');
        }

        return [
            'usage' => $usageSnapshot,
            'provider_cost' => [
                'min' => $this->formatAmount($minimumProviderCost, 9),
                'max' => $this->formatAmount($maximumProviderCost, 9),
            ],
            'user_charge' => [
                'min' => $this->formatAmount($this->userChargeSubunits($minimumProviderCost), 10),
                'max' => $this->formatAmount($this->userChargeSubunits($maximumProviderCost), 10),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $providerUsage
     * @param  array<string, mixed>  $tokenRates
     * @return array{provider_cost: string, user_charge: string}
     */
    public function calculateActual(array $providerUsage, array $tokenRates): array
    {
        $tokenCounts = [];
        $totalTokens = 0;

        foreach (self::TOKEN_RATES as $usageKey => $_rateKey) {
            $tokenCounts[$usageKey] = $this->nonNegativeInteger($providerUsage[$usageKey] ?? null, $usageKey);

            if ($tokenCounts[$usageKey] > PHP_INT_MAX - $totalTokens) {
                throw new OverflowException('Pixelforge total token count exceeds the supported integer range.');
            }

            $totalTokens += $tokenCounts[$usageKey];
        }

        $reportedTotalTokens = $this->nonNegativeInteger($providerUsage['total_tokens'] ?? null, 'total_tokens');

        if ($reportedTotalTokens !== $totalTokens) {
            throw new InvalidArgumentException('Pixelforge total_tokens does not match the token category sum.');
        }

        $providerCost = $this->providerCostNanos($tokenCounts, $tokenRates);

        return [
            'provider_cost' => $this->formatAmount($providerCost, 9),
            'user_charge' => $this->formatAmount($this->userChargeSubunits($providerCost), 10),
        ];
    }

    /** @param array<string, mixed> $estimateSnapshot
     * @return array<string, int>
     */
    private function estimateUsageBound(array $estimateSnapshot, string $rangeBound): array
    {
        $textTokenRange = $estimateSnapshot['input_text_tokens'] ?? null;
        $reasoningTokenRange = $estimateSnapshot['reasoning_tokens'] ?? null;

        if (! is_array($textTokenRange) || ! is_array($reasoningTokenRange)) {
            throw new InvalidArgumentException('Estimate usage snapshot is missing token ranges.');
        }

        $minimumTextTokens = $this->nonNegativeInteger($textTokenRange['min'] ?? null, 'input_text_tokens.min');
        $estimatedTextTokens = $this->nonNegativeInteger($textTokenRange['estimated'] ?? null, 'input_text_tokens.estimated');
        $maximumTextTokens = $this->nonNegativeInteger($textTokenRange['max'] ?? null, 'input_text_tokens.max');
        $minimumReasoningTokens = $this->nonNegativeInteger($reasoningTokenRange['min'] ?? null, 'reasoning_tokens.min');
        $maximumReasoningTokens = $this->nonNegativeInteger($reasoningTokenRange['max'] ?? null, 'reasoning_tokens.max');

        if (
            $minimumTextTokens > $estimatedTextTokens || $estimatedTextTokens > $maximumTextTokens ||
            $minimumReasoningTokens > $maximumReasoningTokens
        ) {
            throw new InvalidArgumentException('Estimate usage snapshot has an invalid token range.');
        }

        return [
            'input_text_tokens' => $rangeBound === 'min' ? $minimumTextTokens : $maximumTextTokens,
            'input_image_tokens' => $this->nonNegativeInteger(
                $estimateSnapshot['input_image_tokens'] ?? null,
                'input_image_tokens',
            ),
            'output_tokens' => $this->nonNegativeInteger($estimateSnapshot['output_tokens'] ?? null, 'output_tokens'),
            'reasoning_tokens' => $rangeBound === 'min' ? $minimumReasoningTokens : $maximumReasoningTokens,
        ];
    }

    /** @param array<string, int> $tokenCounts @param array<string, mixed> $tokenRates */
    private function providerCostNanos(array $tokenCounts, array $tokenRates): int
    {
        $totalCostNanos = 0;

        foreach (self::TOKEN_RATES as $usageKey => $rateKey) {
            $tokenCount = $this->nonNegativeInteger($tokenCounts[$usageKey] ?? null, $usageKey);
            $rateInCentsPerMillionTokens = $this->rateCents($tokenRates[$rateKey] ?? null, $rateKey);
            $costNanosPerToken = $rateInCentsPerMillionTokens * 10;

            if ($costNanosPerToken > 0 && $tokenCount > intdiv(PHP_INT_MAX, $costNanosPerToken)) {
                throw new OverflowException('Pixelforge token cost exceeds the supported integer range.');
            }

            $componentCostNanos = $tokenCount * $costNanosPerToken;

            if ($componentCostNanos > PHP_INT_MAX - $totalCostNanos) {
                throw new OverflowException('Pixelforge token cost exceeds the supported integer range.');
            }

            $totalCostNanos += $componentCostNanos;
        }

        return $totalCostNanos;
    }

    private function userChargeSubunits(int $providerCostNanos): int
    {
        if ($providerCostNanos % 2 !== 0) {
            throw new LogicException('Provider cost cannot be represented exactly after the 25% markup.');
        }

        $providerCostHalfNanos = intdiv($providerCostNanos, 2);

        if ($providerCostHalfNanos > intdiv(PHP_INT_MAX, 25)) {
            throw new OverflowException('Pixelforge user charge exceeds the supported integer range.');
        }

        return $providerCostHalfNanos * 25;
    }

    private function rateCents(mixed $rate, string $key): int
    {
        if (! is_string($rate) || ! preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $rate)) {
            throw new InvalidArgumentException("Pixelforge rate {$key} must be an exact decimal string with at most two places.");
        }

        [$wholeDollarRate, $fractionalCentRate] = array_pad(explode('.', $rate, 2), 2, '');

        return ((int) $wholeDollarRate * 100) + (int) str_pad($fractionalCentRate, 2, '0');
    }

    private function basisPoints(mixed $value): int
    {
        if (is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');
        } elseif (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || ! preg_match('/^\d+(?:\.\d{1,4})?$/D', $value)) {
            throw new InvalidArgumentException('Text token variance must be a non-negative decimal.');
        }

        [$wholePercent, $fractionalPercent] = array_pad(explode('.', $value, 2), 2, '');
        $basisPoints = ((int) $wholePercent * 10_000) + (int) str_pad($fractionalPercent, 4, '0');

        if ($basisPoints > 10_000) {
            throw new InvalidArgumentException('Text token variance cannot exceed 100%.');
        }

        return $basisPoints;
    }

    private function nonNegativeInteger(mixed $value, string $key): int
    {
        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer.");
        }

        return $value;
    }

    private function formatAmount(int $subunits, int $scale): string
    {
        $subunitsPerDollar = $scale === 9 ? 1_000_000_000 : 10_000_000_000;

        return intdiv($subunits, $subunitsPerDollar).'.'.str_pad((string) ($subunits % $subunitsPerDollar), $scale, '0', STR_PAD_LEFT);
    }
}
