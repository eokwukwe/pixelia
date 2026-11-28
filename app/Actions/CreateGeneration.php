<?php

namespace App\Actions;

use App\Enums\GenerationSubmissionState;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeGenerationStateMapper;
use App\Services\Pixelforge\PixelforgeSubmissionRetryPolicy;
use App\Services\PricingCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;
use UnexpectedValueException;

class CreateGeneration
{
    public function __construct(
        private readonly PixelforgeClient $pixelforge,
        private readonly PricingCalculator $pricingCalculator,
        private readonly PixelforgeGenerationStateMapper $stateMapper,
        private readonly PixelforgeSubmissionRetryPolicy $retryPolicy,
        private readonly ReserveGenerationCredits $reserveCredits,
        private readonly ApplyGenerationCreditOutcome $applyCreditOutcome,
    ) {}

    /**
     * @param  array{prompt: string, size: string, quality: string, reference_images?: array<int, string>}  $input
     */
    public function execute(User $user, array $input): Generation
    {
        $referenceImages = array_values($input['reference_images'] ?? []);
        $pricingData = $this->pixelforge->pricing();
        $costEstimate = $this->pricingCalculator->estimate(
            $input['prompt'],
            count($referenceImages),
            $input['size'],
            $input['quality'],
            $pricingData,
        );

        $generation = DB::transaction(function () use ($user, $input, $referenceImages, $pricingData, $costEstimate): Generation {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $generation = Generation::query()->create([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'idempotency_key' => (string) Str::uuid(),
                'submission_state' => GenerationSubmissionState::Pending,
                'submission_attempts' => 1,
                'provider_status' => null,
                'prompt' => $input['prompt'],
                'size' => $input['size'],
                'quality' => $input['quality'],
                'reference_images' => $referenceImages,
                'estimate_usage' => $costEstimate['usage'],
                'estimate_rate_input_text' => $pricingData['rates']['input_text_tokens'],
                'estimate_rate_input_image' => $pricingData['rates']['input_image_tokens'],
                'estimate_rate_output' => $pricingData['rates']['output_tokens'],
                'estimate_rate_reasoning' => $pricingData['rates']['reasoning_tokens'],
                'estimated_provider_cost_min' => $costEstimate['provider_cost']['min'],
                'estimated_provider_cost_max' => $costEstimate['provider_cost']['max'],
                'estimated_user_charge_min' => $costEstimate['user_charge']['min'],
                'estimated_user_charge_max' => $costEstimate['user_charge']['max'],
            ]);

            $this->reserveCredits->execute($user, $generation, $costEstimate['user_charge']['max']);

            return $generation;
        });

        try {
            $providerResponse = $this->pixelforge->createGeneration([
                'prompt' => $generation->prompt,
                'size' => $generation->size,
                'quality' => $generation->quality,
                'reference_images' => $referenceImages,
                'metadata' => ['local_generation_id' => $generation->id],
            ], $generation->idempotency_key);
        } catch (RequestException $exception) {
            $retryAt = $this->retryPolicy->nextRetryAt($exception->response, $generation->submission_attempts);

            if ($retryAt !== null) {
                return $this->scheduleRetry($generation, $exception, $retryAt);
            }

            return $this->markRejected($generation, $exception);
        } catch (ConnectionException|UnexpectedValueException $exception) {
            return $this->markOutcomeUnknown($generation);
        } catch (LogicException $exception) {
            return $this->markRejected($generation, $exception);
        }

        try {
            return $this->applyProviderResponse($generation, $providerResponse);
        } catch (InvalidArgumentException|UnexpectedValueException $exception) {
            return $this->markOutcomeUnknown($generation);
        }
    }

    /** @param array<string, mixed> $providerResponse */
    private function applyProviderResponse(Generation $generation, array $providerResponse): Generation
    {
        return DB::transaction(function () use ($generation, $providerResponse): Generation {
            $lockedGeneration = Generation::query()->lockForUpdate()->findOrFail($generation->id);
            $providerAttributes = $this->stateMapper->attributes($lockedGeneration, $providerResponse);
            $lockedGeneration->fill($providerAttributes);
            $lockedGeneration->save();
            $this->applyCreditOutcome->execute($lockedGeneration);

            return $lockedGeneration;
        });
    }

    private function markRejected(Generation $generation, Throwable $exception): Generation
    {
        $providerResponse = $exception instanceof RequestException ? $exception->response : null;
        $providerError = $providerResponse?->json('error');

        return DB::transaction(function () use ($generation, $providerResponse, $providerError): Generation {
            $lockedGeneration = Generation::query()->lockForUpdate()->findOrFail($generation->id);
            $requestIsStillPending = $lockedGeneration->submission_state === GenerationSubmissionState::Pending;
            $providerStatusIsUnset = $lockedGeneration->provider_status === null;

            if ($providerStatusIsUnset && $requestIsStillPending) {
                $lockedGeneration->submission_state = GenerationSubmissionState::Rejected;
                $lockedGeneration->next_attempt_at = null;
                $lockedGeneration->actual_provider_cost = '0.000000000';
                $lockedGeneration->actual_user_charge = '0.0000000000';
                $lockedGeneration->failure_code = is_array($providerError) && is_string($providerError['code'] ?? null)
                    ? $providerError['code']
                    : ($providerResponse ? 'provider_rejected' : 'provider_not_configured');
                $lockedGeneration->failure_message = is_array($providerError) && is_string($providerError['message'] ?? null)
                    ? $providerError['message']
                    : 'The generation request could not be submitted.';
                $lockedGeneration->save();
                $this->applyCreditOutcome->execute($lockedGeneration);
            }

            return $lockedGeneration;
        });
    }

    private function markOutcomeUnknown(Generation $generation): Generation
    {
        return DB::transaction(function () use ($generation): Generation {
            $lockedGeneration = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if ($lockedGeneration->submission_state === GenerationSubmissionState::Pending) {
                $lockedGeneration->submission_state = GenerationSubmissionState::OutcomeUnknown;
                $lockedGeneration->next_attempt_at = now()->addMinutes(2);
                $lockedGeneration->failure_code = 'outcome_unknown';
                $lockedGeneration->failure_message = 'Pixelforge may have accepted this request. We are checking its status before retrying.';
                $lockedGeneration->save();
            }

            return $lockedGeneration;
        });
    }

    private function scheduleRetry(Generation $generation, RequestException $exception, CarbonImmutable $retryAt): Generation
    {
        $providerError = $exception->response->json('error');

        return DB::transaction(function () use ($generation, $providerError, $retryAt): Generation {
            $lockedGeneration = Generation::query()->lockForUpdate()->findOrFail($generation->id);
            $submissionIsStillPending = $lockedGeneration->submission_state === GenerationSubmissionState::Pending;
            $providerHasNotAccepted = $lockedGeneration->provider_status === null && $lockedGeneration->pixelforge_id === null;

            if (! $providerHasNotAccepted || ! $submissionIsStillPending) {
                return $lockedGeneration;
            }

            $lockedGeneration->failure_code = is_array($providerError) && is_string($providerError['code'] ?? null)
                ? $providerError['code']
                : 'provider_temporary_failure';
            $lockedGeneration->failure_message = is_array($providerError) && is_string($providerError['message'] ?? null)
                ? $providerError['message'].' We will retry automatically.'
                : 'Pixelforge is temporarily unavailable. We will retry automatically.';
            $lockedGeneration->next_attempt_at = $retryAt;
            $lockedGeneration->save();

            return $lockedGeneration;
        });
    }
}
