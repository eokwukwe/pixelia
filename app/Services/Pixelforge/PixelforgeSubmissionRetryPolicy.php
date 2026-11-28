<?php

namespace App\Services\Pixelforge;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

final class PixelforgeSubmissionRetryPolicy
{
    private const MAX_ATTEMPTS = 7;

    private const MAX_BACKOFF_SECONDS = 60;

    public function nextRetryAt(Response $response, int $submissionAttempt): ?CarbonImmutable
    {
        $responseStatusCode = $response->status();
        $providerErrorCode = $response->json('error.code');
        $httpStatusIsRetryable = $responseStatusCode === 408
            || $responseStatusCode === 425
            || $responseStatusCode === 429
            || $responseStatusCode >= 500;
        $submissionRetryLimitReached = $submissionAttempt >= self::MAX_ATTEMPTS;
        $providerDailyQuotaReached = $providerErrorCode === 'daily_limit_exceeded';

        if (
            $submissionRetryLimitReached ||
            ! $httpStatusIsRetryable ||
            $providerDailyQuotaReached
        ) {
            return null;
        }

        $providerRetryAfterSeconds = $this->retryAfterSeconds($response);
        $exponentialBackoffSeconds = min(2 ** max($submissionAttempt, 1), self::MAX_BACKOFF_SECONDS);
        $retryDelaySeconds = max($providerRetryAfterSeconds ?? 0, $exponentialBackoffSeconds);

        return now()->addSeconds($retryDelaySeconds);
    }

    public function deferUntil(Response $response, int $minimumDelaySeconds): CarbonImmutable
    {
        $providerRetryAfterSeconds = $this->retryAfterSeconds($response);
        $retryDelaySeconds = max(
            $minimumDelaySeconds,
            $providerRetryAfterSeconds ?? 0,
        );

        return now()->addSeconds($retryDelaySeconds);
    }

    private function retryAfterSeconds(Response $response): ?int
    {
        $retryAfterHeader = $response->header('Retry-After');

        if (! is_string($retryAfterHeader) || ! preg_match('/^\d+$/D', trim($retryAfterHeader))) {
            return null;
        }

        $retryAfterSeconds = filter_var(trim($retryAfterHeader), FILTER_VALIDATE_INT);

        return $retryAfterSeconds === false ? null : $retryAfterSeconds;
    }
}
