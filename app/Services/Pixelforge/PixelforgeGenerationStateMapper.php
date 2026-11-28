<?php

namespace App\Services\Pixelforge;

use App\Enums\GenerationSubmissionState;
use App\Enums\PixelforgeGenerationStatus;
use App\Models\Generation;
use App\Services\PricingCalculator;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class PixelforgeGenerationStateMapper
{
    public function __construct(private readonly PricingCalculator $pricingCalculator) {}

    /**
     * Map an authoritative provider snapshot to local model attributes.
     *
     * @param  array<string, mixed>  $providerGeneration
     * @return array<string, mixed>
     */
    public function attributes(Generation $generation, array $providerGeneration): array
    {
        $providerGenerationId = $providerGeneration['id'] ?? null;

        if (! is_string($providerGenerationId) || preg_match('/^gen_[A-Za-z0-9]+$/D', $providerGenerationId) !== 1) {
            throw new InvalidArgumentException('Pixelforge returned an invalid generation ID or status.');
        }

        $providerStatusValue = $providerGeneration['status'] ?? null;
        $providerStatus = is_string($providerStatusValue)
            ? PixelforgeGenerationStatus::tryFrom($providerStatusValue)
            : null;

        if ($providerStatus === null) {
            throw new InvalidArgumentException('Pixelforge returned an invalid generation ID or status.');
        }

        $storedProviderGenerationId = $generation->pixelforge_id;

        if ($storedProviderGenerationId !== null && $storedProviderGenerationId !== $providerGenerationId) {
            throw new InvalidArgumentException('Pixelforge returned a conflicting generation ID.');
        }

        $currentProviderStatus = $generation->provider_status;

        if ($this->isTerminal($currentProviderStatus)) {
            return [];
        }

        $providerRates = $providerGeneration['rates'] ?? null;

        if (! is_array($providerRates)) {
            throw new InvalidArgumentException('Pixelforge generation snapshot is missing rates.');
        }

        foreach (['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'] as $rateKey) {
            $providerRate = $providerRates[$rateKey] ?? null;

            if (! is_string($providerRate) || ! preg_match('/^\d+(?:\.\d{1,2})?$/D', $providerRate)) {
                throw new InvalidArgumentException('Pixelforge generation snapshot has invalid rates.');
            }
        }

        $providerSnapshotIsOlder = $this->statusRank($providerStatus) < $this->statusRank($currentProviderStatus);
        $effectiveProviderStatus = $providerSnapshotIsOlder
            ? $currentProviderStatus
            : $providerStatus;

        $generationAttributes = [
            'pixelforge_id' => $providerGenerationId,
            'submission_state' => GenerationSubmissionState::Accepted,
            'provider_status' => $effectiveProviderStatus,
            'provider_rate_input_text' => $providerRates['input_text_tokens'],
            'provider_rate_input_image' => $providerRates['input_image_tokens'],
            'provider_rate_output' => $providerRates['output_tokens'],
            'provider_rate_reasoning' => $providerRates['reasoning_tokens'],
            'submitted_at' => $generation->submitted_at ?? $this->date($providerGeneration['created_at'] ?? null),
            'started_at' => $generation->started_at ?? $this->date($providerGeneration['started_at'] ?? null),
            'failure_code' => null,
            'failure_message' => null,
            'next_attempt_at' => null,
        ];

        if ($effectiveProviderStatus === PixelforgeGenerationStatus::Succeeded) {
            $providerUsage = $providerGeneration['usage'] ?? null;

            if (! is_array($providerUsage)) {
                throw new InvalidArgumentException('Successful Pixelforge snapshot is missing usage.');
            }

            $actualCost = $this->pricingCalculator->calculateActual($providerUsage, $providerRates);

            $generationAttributes = [
                ...$generationAttributes,
                'input_text_tokens' => $providerUsage['input_text_tokens'],
                'input_image_tokens' => $providerUsage['input_image_tokens'],
                'output_tokens' => $providerUsage['output_tokens'],
                'reasoning_tokens' => $providerUsage['reasoning_tokens'],
                'total_tokens' => $providerUsage['total_tokens'],
                'actual_provider_cost' => $actualCost['provider_cost'],
                'actual_user_charge' => $actualCost['user_charge'],
                'image_url' => is_string($providerGeneration['image_url'] ?? null)
                    ? $providerGeneration['image_url']
                    : null,
                'image_url_expires_at' => $this->date($providerGeneration['image_url_expires_at'] ?? null),
                'completed_at' => $this->date($providerGeneration['completed_at'] ?? null),
            ];
        } elseif ($effectiveProviderStatus === PixelforgeGenerationStatus::Failed) {
            $providerError = $providerGeneration['error'] ?? [];

            $generationAttributes = [
                ...$generationAttributes,
                'actual_provider_cost' => '0.000000000',
                'actual_user_charge' => '0.0000000000',
                'failure_code' => is_array($providerError) && is_string($providerError['code'] ?? null)
                    ? $providerError['code']
                    : null,
                'failure_message' => is_array($providerError) && is_string($providerError['message'] ?? null)
                    ? $providerError['message']
                    : null,
                'completed_at' => $this->date($providerGeneration['completed_at'] ?? null),
            ];
        }

        return $generationAttributes;
    }

    private function statusRank(?PixelforgeGenerationStatus $status): int
    {
        return match ($status) {
            PixelforgeGenerationStatus::Queued => 1,
            PixelforgeGenerationStatus::Processing => 2,
            PixelforgeGenerationStatus::Succeeded, PixelforgeGenerationStatus::Failed => 3,
            default => 0,
        };
    }

    private function isTerminal(?PixelforgeGenerationStatus $status): bool
    {
        return in_array($status, [PixelforgeGenerationStatus::Succeeded, PixelforgeGenerationStatus::Failed], true);
    }

    private function date(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
