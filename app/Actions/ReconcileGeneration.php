<?php

namespace App\Actions;

use App\Enums\GenerationSubmissionState;
use App\Enums\PixelforgeGenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeGenerationStateMapper;
use App\Services\Pixelforge\PixelforgeSubmissionRetryPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

class ReconcileGeneration
{
    private const STALE_AFTER_MINUTES = 2;

    private const EXHAUSTED_UNKNOWN_RETRY_SECONDS = 3600;

    public function __construct(
        private readonly PixelforgeClient $pixelforge,
        private readonly PixelforgeGenerationStateMapper $stateMapper,
        private readonly PixelforgeSubmissionRetryPolicy $retryPolicy,
        private readonly ApplyGenerationCreditOutcome $applyCreditOutcome,
    ) {}

    public function execute(string $generationId): void
    {
        $reconciliationRequest = $this->claim($generationId);

        if ($reconciliationRequest === null) {
            return;
        }

        $providerIdIsUnknown = $reconciliationRequest['pixelforge_id'] === null;

        try {
            $providerGeneration = $providerIdIsUnknown
                ? $this->pixelforge->createGeneration(
                    $reconciliationRequest['payload'],
                    $reconciliationRequest['idempotency_key'],
                )
                : $this->pixelforge->generation($reconciliationRequest['pixelforge_id']);

            $this->applySnapshot($generationId, $providerGeneration);
        } catch (RequestException $exception) {
            if ($providerIdIsUnknown) {
                $retryAt = $this->retryPolicy->nextRetryAt($exception->response, $reconciliationRequest['submission_attempts']);

                if ($retryAt !== null) {
                    $this->scheduleRetry($generationId, $exception, $retryAt);
                } elseif ($reconciliationRequest['submission_state'] === GenerationSubmissionState::OutcomeUnknown) {
                    $this->defer(
                        $generationId,
                        $exception,
                        $this->retryPolicy->deferUntil($exception->response, self::EXHAUSTED_UNKNOWN_RETRY_SECONDS),
                    );
                } else {
                    $this->markRejected($generationId, $exception);
                }
            } else {
                $this->defer(
                    $generationId,
                    $exception,
                    $this->retryPolicy->deferUntil($exception->response, self::STALE_AFTER_MINUTES * 60),
                );
            }
        } catch (ConnectionException|InvalidArgumentException|UnexpectedValueException $exception) {
            if ($providerIdIsUnknown) {
                $this->markOutcomeUnknown($generationId, $exception);
            } else {
                $this->defer($generationId, $exception, now()->addMinutes(self::STALE_AFTER_MINUTES));
            }
        } catch (LogicException $exception) {
            $this->defer($generationId, $exception, now()->addMinutes(self::STALE_AFTER_MINUTES));
        }
    }

    /**
     * @return array{pixelforge_id: string|null, idempotency_key: string, submission_attempts: int, submission_state: GenerationSubmissionState, payload: array<string, mixed>}|null
     */
    private function claim(string $generationId): ?array
    {
        return DB::transaction(function () use ($generationId): ?array {
            $generation = Generation::query()->lockForUpdate()->find($generationId);

            if (! $generation) {
                return null;
            }

            if (! $this->needsReconciliation($generation)) {
                return null;
            }

            $submissionAttempts = $generation->submission_attempts;
            $reconciliationUpdates = [
                'reconciliation_attempted_at' => now(),
                'next_attempt_at' => now()->addSeconds(30),
            ];

            if ($generation->pixelforge_id === null) {
                $submissionAttempts++;
                $reconciliationUpdates['submission_attempts'] = $submissionAttempts;
            }

            DB::table('generations')->where('id', $generation->id)->update($reconciliationUpdates);

            return [
                'pixelforge_id' => $generation->pixelforge_id,
                'idempotency_key' => $generation->idempotency_key,
                'submission_attempts' => $submissionAttempts,
                'submission_state' => $generation->submission_state,
                'payload' => [
                    'prompt' => $generation->prompt,
                    'size' => $generation->size,
                    'quality' => $generation->quality,
                    'reference_images' => $generation->reference_images,
                    'metadata' => ['local_generation_id' => $generation->id],
                ],
            ];
        });
    }

    private function needsReconciliation(Generation $generation): bool
    {
        $now = now();
        $hasScheduledAttempt = $generation->next_attempt_at !== null;
        $scheduledAttemptIsInFuture = $hasScheduledAttempt && $generation->next_attempt_at?->isAfter($now);
        $generationWasRejected = $generation->submission_state === GenerationSubmissionState::Rejected;

        if ($scheduledAttemptIsInFuture || $generationWasRejected) {
            return false;
        }

        if (! $hasScheduledAttempt) {
            $staleBefore = $now->copy()->subMinutes(self::STALE_AFTER_MINUTES);

            $generationWasUpdatedRecently = $generation->updated_at?->isAfter($staleBefore);
            $wasReconciledRecently = $generation->reconciliation_attempted_at?->isAfter($staleBefore);

            if ($generationWasUpdatedRecently || $wasReconciledRecently) {
                return false;
            }
        }

        $providerStatusIsTerminal = in_array($generation->provider_status, [
            PixelforgeGenerationStatus::Succeeded,
            PixelforgeGenerationStatus::Failed,
        ], true);

        if ($providerStatusIsTerminal) {
            return false;
        }

        $submissionNeedsRetry = in_array($generation->submission_state, [
            GenerationSubmissionState::Pending,
            GenerationSubmissionState::OutcomeUnknown,
        ], true);
        $providerStatusNeedsRefresh = in_array($generation->provider_status, [
            PixelforgeGenerationStatus::Queued,
            PixelforgeGenerationStatus::Processing,
        ], true);

        return $generation->pixelforge_id !== null || $submissionNeedsRetry || $providerStatusNeedsRefresh;
    }

    /** @param array<string, mixed> $providerGeneration */
    private function applySnapshot(string $generationId, array $providerGeneration): void
    {
        DB::transaction(function () use ($generationId, $providerGeneration): void {
            $generation = Generation::query()->lockForUpdate()->find($generationId);

            if (! $generation) {
                return;
            }

            $providerAttributes = $this->stateMapper->attributes($generation, $providerGeneration);

            if ($providerAttributes !== []) {
                $generation->fill($providerAttributes)->save();
                $this->applyCreditOutcome->execute($generation);
            }
        });
    }

    private function markRejected(string $generationId, RequestException $exception): void
    {
        $response = $exception->response;
        $providerError = $response->json('error');

        DB::transaction(function () use ($generationId, $providerError): void {
            $generation = Generation::query()->lockForUpdate()->find($generationId);

            if (! $generation) {
                return;
            }

            $providerIdIsKnown = $generation->pixelforge_id !== null;
            $providerStatusIsKnown = $generation->provider_status !== null;
            $submissionCanBeRejected = in_array($generation->submission_state, [
                GenerationSubmissionState::Pending,
                GenerationSubmissionState::OutcomeUnknown,
            ], true);

            if ($providerIdIsKnown || $providerStatusIsKnown || ! $submissionCanBeRejected) {
                return;
            }

            $generation->submission_state = GenerationSubmissionState::Rejected;
            $generation->next_attempt_at = null;
            $generation->actual_provider_cost = '0.000000000';
            $generation->actual_user_charge = '0.0000000000';
            $generation->failure_code = is_array($providerError) && is_string($providerError['code'] ?? null)
                ? $providerError['code']
                : 'provider_rejected';
            $generation->failure_message = is_array($providerError) && is_string($providerError['message'] ?? null)
                ? $providerError['message']
                : 'Pixelforge rejected the generation request.';
            $generation->save();
            $this->applyCreditOutcome->execute($generation);
        });
    }

    private function markOutcomeUnknown(string $generationId, \Throwable $exception): void
    {
        Log::warning('Pixelforge may have accepted a generation whose response was not received.', [
            'generation_id' => $generationId,
            'exception' => $exception::class,
        ]);

        DB::transaction(function () use ($generationId): void {
            $generation = Generation::query()->lockForUpdate()->find($generationId);

            if (! $generation) {
                return;
            }

            $providerIdIsKnown = $generation->pixelforge_id !== null;
            $providerStatusIsKnown = $generation->provider_status !== null;
            $submissionIsUnresolved = in_array($generation->submission_state, [
                GenerationSubmissionState::Pending,
                GenerationSubmissionState::OutcomeUnknown,
            ], true);

            if ($providerIdIsKnown || $providerStatusIsKnown || ! $submissionIsUnresolved) {
                return;
            }

            $generation->submission_state = GenerationSubmissionState::OutcomeUnknown;
            $generation->failure_code = 'outcome_unknown';
            $generation->failure_message = 'Pixelforge may have accepted this request. We are checking its status before trying again.';
            $generation->next_attempt_at = now()->addMinutes(self::STALE_AFTER_MINUTES);
            $generation->save();
        });
    }

    private function scheduleRetry(string $generationId, RequestException $exception, CarbonImmutable $retryAt): void
    {
        $providerError = $exception->response->json('error');

        DB::transaction(function () use ($generationId, $providerError, $retryAt): void {
            $generation = Generation::query()->lockForUpdate()->find($generationId);

            if (! $generation) {
                return;
            }

            $providerIdIsUnknown = $generation->pixelforge_id === null;
            $submissionCanBeRetried = in_array($generation->submission_state, [
                GenerationSubmissionState::Pending,
                GenerationSubmissionState::OutcomeUnknown,
            ], true);

            if (! $providerIdIsUnknown || ! $submissionCanBeRetried) {
                return;
            }

            $generation->failure_code = is_array($providerError) && is_string($providerError['code'] ?? null)
                ? $providerError['code']
                : 'provider_temporary_failure';
            $generation->failure_message = is_array($providerError) && is_string($providerError['message'] ?? null)
                ? $providerError['message'].' We will retry automatically.'
                : 'Pixelforge is temporarily unavailable. We will retry automatically.';
            $generation->next_attempt_at = $retryAt;
            $generation->save();
        });
    }

    private function defer(string $generationId, \Throwable $exception, CarbonImmutable $retryAt): void
    {
        Log::warning('Pixelforge generation reconciliation will be retried.', [
            'generation_id' => $generationId,
            'exception' => $exception::class,
        ]);

        DB::transaction(function () use ($generationId, $retryAt): void {
            $generation = Generation::query()->lockForUpdate()->find($generationId);

            if (! $generation) {
                return;
            }

            $submissionWasRejected = $generation->submission_state === GenerationSubmissionState::Rejected;
            $providerStatusIsTerminal = in_array($generation->provider_status, [
                PixelforgeGenerationStatus::Succeeded,
                PixelforgeGenerationStatus::Failed,
            ], true);

            if ($submissionWasRejected || $providerStatusIsTerminal) {
                return;
            }

            $generation->next_attempt_at = $retryAt;
            $generation->save();
        });
    }
}
