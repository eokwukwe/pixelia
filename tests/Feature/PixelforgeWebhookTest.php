<?php

namespace Tests\Feature;

use App\Enums\PixelforgeGenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PixelforgeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'test-pixelforge-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.pixelforge.webhook_secret' => self::WEBHOOK_SECRET]);
    }

    public function test_duplicate_and_out_of_order_events_preserve_one_exact_charge(): void
    {
        $generation = $this->createGeneration();
        $successEvent = $this->successEvent($generation);

        $this->postSignedEvent($successEvent)->assertNoContent();
        $this->postSignedEvent($successEvent)->assertNoContent();
        $this->postSignedEvent($this->processingEvent($generation))->assertNoContent();

        $generation->refresh();

        $this->assertSame(PixelforgeGenerationStatus::Succeeded, $generation->provider_status);
        $this->assertSame('0.000055000', $generation->actual_provider_cost);
        $this->assertSame('0.0000687500', $generation->actual_user_charge);
        $this->assertSame(4, $generation->total_tokens);
        $this->assertDatabaseCount('pixelforge_events', 2);
        $this->assertSame(2, $generation->events()->count());
    }

    public function test_failed_generation_is_recorded_without_a_charge(): void
    {
        $generation = $this->createGeneration();
        $event = [
            'id' => 'evt_generation_failed',
            'type' => 'generation.failed',
            'created_at' => '2026-11-25T10:00:02Z',
            'data' => [
                'object' => [
                    'id' => 'gen_test123',
                    'status' => 'failed',
                    'metadata' => ['local_generation_id' => $generation->id],
                    'rates' => $this->rates(),
                    'created_at' => '2026-11-25T10:00:00Z',
                    'started_at' => '2026-11-25T10:00:01Z',
                    'completed_at' => '2026-11-25T10:00:02Z',
                    'error' => [
                        'code' => 'generation_failed',
                        'message' => 'The model could not produce an image.',
                    ],
                ],
            ],
        ];

        $this->postSignedEvent($event)->assertNoContent();
        $this->postSignedEvent($event)->assertNoContent();

        $generation->refresh();

        $this->assertSame(PixelforgeGenerationStatus::Failed, $generation->provider_status);
        $this->assertSame('0.000000000', $generation->actual_provider_cost);
        $this->assertSame('0.0000000000', $generation->actual_user_charge);
        $this->assertSame('generation_failed', $generation->failure_code);
        $this->assertDatabaseCount('pixelforge_events', 1);
    }

    public function test_invalid_and_expired_signatures_are_rejected_without_recording_events(): void
    {
        $event = ['id' => 'evt_invalid_signature', 'type' => 'ping'];
        $body = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $staleTimestamp = $timestamp - 301;

        $this->requestWithSignature($body, $timestamp, str_repeat('0', 64))
            ->assertBadRequest();

        $staleSignature = hash_hmac('sha256', $staleTimestamp.'.'.$body, self::WEBHOOK_SECRET);

        $this->requestWithSignature($body, $staleTimestamp, $staleSignature)
            ->assertBadRequest();

        $this->assertDatabaseCount('pixelforge_events', 0);
    }

    private function createGeneration(): Generation
    {
        return Generation::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => User::factory()->create()->id,
            'idempotency_key' => (string) Str::uuid(),
            'submission_state' => 'pending',
            'submission_attempts' => 1,
            'prompt' => 'A blue test image',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'estimate_usage' => [],
            'estimate_rate_input_text' => '5.00',
            'estimate_rate_input_image' => '10.00',
            'estimate_rate_output' => '40.00',
            'estimate_rate_reasoning' => '12.50',
            'estimated_provider_cost_min' => '0.000001000',
            'estimated_provider_cost_max' => '0.001000000',
            'estimated_user_charge_min' => '0.0000012500',
            'estimated_user_charge_max' => '0.0012500000',
        ]);
    }

    /** @return array<string, mixed> */
    private function successEvent(Generation $generation): array
    {
        return [
            'id' => 'evt_generation_succeeded',
            'type' => 'generation.succeeded',
            'created_at' => '2026-11-25T10:00:02Z',
            'data' => [
                'object' => [
                    'id' => 'gen_test123',
                    'status' => 'succeeded',
                    'metadata' => ['local_generation_id' => $generation->id],
                    'rates' => $this->rates(),
                    'usage' => [
                        'input_text_tokens' => 3,
                        'input_image_tokens' => 0,
                        'output_tokens' => 1,
                        'reasoning_tokens' => 0,
                        'total_tokens' => 4,
                    ],
                    'image_url' => 'https://pixelforge.promptedit.dev/images/gen_test123.png',
                    'image_url_expires_at' => '2026-11-26T10:00:02Z',
                    'created_at' => '2026-11-25T10:00:00Z',
                    'started_at' => '2026-11-25T10:00:01Z',
                    'completed_at' => '2026-11-25T10:00:02Z',
                    'error' => null,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function processingEvent(Generation $generation): array
    {
        return [
            'id' => 'evt_generation_processing',
            'type' => 'generation.processing',
            'created_at' => '2026-11-25T10:00:01Z',
            'data' => [
                'object' => [
                    'id' => 'gen_test123',
                    'status' => 'processing',
                    'metadata' => ['local_generation_id' => $generation->id],
                    'rates' => $this->rates(),
                    'created_at' => '2026-11-25T10:00:00Z',
                    'started_at' => '2026-11-25T10:00:01Z',
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    private function rates(): array
    {
        return [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ];
    }

    /** @param array<string, mixed> $event */
    private function postSignedEvent(array $event)
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, self::WEBHOOK_SECRET);

        return $this->requestWithSignature($body, $timestamp, $signature);
    }

    private function requestWithSignature(string $body, int $timestamp, string $signature)
    {
        return $this->call('POST', route('webhooks.pixelforge'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $body);
    }
}
