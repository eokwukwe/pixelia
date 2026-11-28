<?php

namespace Tests\Unit;

use App\Services\Pixelforge\PixelforgeSubmissionRetryPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PixelforgeSubmissionRetryPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-11-25T10:00:00+00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_it_honors_retry_after_and_applies_exponential_backoff(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 'overloaded']], 503, ['Retry-After' => '7'])]);
        $response = Http::get('https://pixelforge.test/v1/images');
        $policy = new PixelforgeSubmissionRetryPolicy;

        $this->assertSame('2026-11-25T10:00:07+00:00', $policy->nextRetryAt($response, 1)?->toIso8601String());
        $this->assertSame('2026-11-25T10:00:32+00:00', $policy->nextRetryAt($response, 5)?->toIso8601String());
    }

    public function test_it_stops_after_seven_attempts_and_does_not_retry_daily_quota_errors(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['code' => 'overloaded']], 503)
            ->push(['error' => ['code' => 'daily_limit_exceeded']], 429, ['Retry-After' => '30']);

        $attemptLimitResponse = Http::get('https://pixelforge.test/v1/images');
        $dailyLimitResponse = Http::get('https://pixelforge.test/v1/images');
        $policy = new PixelforgeSubmissionRetryPolicy;

        $this->assertNull($policy->nextRetryAt($attemptLimitResponse, 7));
        $this->assertNull($policy->nextRetryAt($dailyLimitResponse, 1));
    }

    public function test_it_does_not_retry_permanent_client_errors(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 'content_policy']], 400)]);
        $response = Http::get('https://pixelforge.test/v1/images');

        $this->assertNull((new PixelforgeSubmissionRetryPolicy)->nextRetryAt($response, 1));
    }
}
