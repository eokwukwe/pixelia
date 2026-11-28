<?php

namespace Tests\Feature;

use App\Actions\ApplyGenerationCreditOutcome;
use App\Enums\GenerationSubmissionState;
use App\Enums\PixelforgeGenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GenerationSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_top_up_with_the_same_idempotency_key_is_applied_once(): void
    {
        $user = User::factory()->create();
        $key = (string) Str::uuid();

        $this->actingAs($user)->post(route('credits.demo-top-up'), [
            'amount' => 5,
            'idempotency_key' => $key,
        ])->assertRedirect();
        $this->actingAs($user)->post(route('credits.demo-top-up'), [
            'amount' => 5,
            'idempotency_key' => $key,
        ])->assertRedirect();

        $this->assertSame(50000000000, (int) $user->creditAccount()->value('balance_subunits'));
        $this->assertSame(1, $user->creditAccount()->first()->entries()->where('entry_type', 'demo_top_up')->count());
    }

    public function test_exact_provider_charge_can_exceed_the_reservation_and_blocks_new_generations(): void
    {
        Cache::forget('pixelforge.pricing');
        Http::fake([
            '*pricing' => Http::response($this->pricing(), 200),
            '*generations' => Http::response([
                'id' => 'gen_overrun123',
                'status' => 'succeeded',
                'rates' => $this->pricing()['rates'],
                'usage' => [
                    'input_text_tokens' => 100000000,
                    'input_image_tokens' => 0,
                    'output_tokens' => 6450,
                    'reasoning_tokens' => 0,
                    'total_tokens' => 100006450,
                ],
                'image_url' => 'https://pixelforge.promptedit.dev/images/gen_overrun123.png',
                'image_url_expires_at' => '2026-11-26T10:00:02Z',
                'created_at' => '2026-11-25T10:00:00Z',
                'started_at' => '2026-11-25T10:00:01Z',
                'completed_at' => '2026-11-25T10:00:02Z',
            ], 201),
        ]);
        $user = User::factory()->create();
        $this->addCredits($user);

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'A request with unexpectedly high actual usage',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('dashboard'));

        $generation = Generation::query()->sole();
        $this->assertSame('625.3225000000', $generation->actual_user_charge);
        $this->assertSame(-6243225000000, (int) $user->creditAccount()->value('balance_subunits'));
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'A request after the account became negative',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertSessionHasErrors('credits');

        $this->assertDatabaseCount('generations', 1);
    }

    public function test_generation_requires_the_maximum_estimated_charge_to_be_available(): void
    {
        Cache::forget('pixelforge.pricing');
        Http::fake(['*pricing' => Http::response($this->pricing(), 200)]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'A generation with no credits',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertSessionHasErrors('credits');

        $this->assertDatabaseCount('generations', 0);
        $this->assertDatabaseCount('credit_ledger_entries', 0);
    }

    public function test_pricing_outage_returns_a_retryable_estimate_error(): void
    {
        Cache::forget('pixelforge.pricing');
        Http::fake(['*pricing' => Http::response(['error' => ['code' => 'overloaded']], 503)]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('generations.estimate'), [
                'prompt' => 'A valid image prompt',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Pricing is temporarily unavailable. Please try again shortly.');
    }

    public function test_pricing_outage_during_submission_preserves_form_and_reserves_no_credits(): void
    {
        Cache::forget('pixelforge.pricing');
        Http::fake(['*pricing' => Http::response(['error' => ['code' => 'overloaded']], 503)]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from(route('generations.create'))
            ->post(route('generations.store'), [
                'prompt' => 'A valid image prompt',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('generations.create'))
            ->assertSessionHasErrors([
                'pricing' => 'Pricing is temporarily unavailable. Your credits were not reserved. Please try again shortly.',
            ]);

        $this->assertDatabaseCount('generations', 0);
        $this->assertDatabaseCount('credit_accounts', 0);
        $this->assertDatabaseCount('credit_ledger_entries', 0);
    }

    public function test_definite_submission_rejection_releases_reserved_credits(): void
    {
        Cache::forget('pixelforge.pricing');
        Http::fake([
            '*pricing' => Http::response($this->pricing(), 200),
            '*generations' => Http::response(['error' => [
                'code' => 'content_policy_violation',
                'message' => 'This prompt cannot be processed.',
            ]], 422),
        ]);
        $user = User::factory()->create();
        $this->addCredits($user);

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'A rejected generation',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('dashboard'));

        $generation = Generation::query()->sole();
        $this->assertSame(GenerationSubmissionState::Rejected, $generation->submission_state);
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertDatabaseHas('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'reservation_release',
            'balance_change_subunits' => 0,
        ]);
        $this->assertDatabaseMissing('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'generation_charge',
        ]);
    }

    public function test_failed_webhook_releases_credits_reserved_for_an_accepted_generation(): void
    {
        Cache::forget('pixelforge.pricing');
        config(['services.pixelforge.webhook_secret' => 'test-pixelforge-webhook-secret']);
        Http::fake([
            '*pricing' => Http::response($this->pricing(), 200),
            '*generations' => Http::response($this->queuedGeneration('gen_delayedfail123'), 201),
        ]);
        $user = User::factory()->create();
        $this->addCredits($user);

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'An accepted generation that later fails',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('dashboard'));

        $generation = Generation::query()->sole();
        $this->assertGreaterThan(0, (int) $user->creditAccount()->value('reserved_subunits'));

        $this->postSignedEvent([
            'id' => 'evt_delayed_failure',
            'type' => 'generation.failed',
            'created_at' => '2026-11-25T10:00:02Z',
            'data' => [
                'object' => [
                    'id' => 'gen_delayedfail123',
                    'status' => 'failed',
                    'metadata' => ['local_generation_id' => $generation->id],
                    'rates' => $this->pricing()['rates'],
                    'created_at' => '2026-11-25T10:00:00Z',
                    'started_at' => '2026-11-25T10:00:01Z',
                    'completed_at' => '2026-11-25T10:00:02Z',
                    'error' => [
                        'code' => 'generation_failed',
                        'message' => 'Pixelforge could not produce the image.',
                    ],
                ],
            ],
        ])->assertNoContent();

        $generation->refresh();

        $this->assertSame(PixelforgeGenerationStatus::Failed, $generation->provider_status);
        $this->assertSame('0.0000000000', $generation->actual_user_charge);
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertSame(10000000000, (int) $user->creditAccount()->value('balance_subunits'));
        $this->assertDatabaseHas('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'reservation_release',
        ]);
        $this->assertDatabaseMissing('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'generation_charge',
        ]);
    }

    public function test_concurrency_rejection_retries_with_the_same_key_and_one_generation(): void
    {
        Cache::forget('pixelforge.pricing');

        Http::fake([
            '*pricing' => Http::response($this->pricing(), 200),
            '*generations' => Http::sequence()
                ->push(['error' => [
                    'code' => 'concurrency_limit_exceeded',
                    'message' => 'Too many active generations.',
                ]], 429, ['Retry-After' => '5'])
                ->push($this->queuedGeneration(), 201),
        ]);

        $user = User::factory()->create();
        $this->addCredits($user);

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'A test image for concurrency recovery',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('dashboard'));

        $generation = Generation::query()->where('user_id', $user->id)->sole();

        $this->assertSame(GenerationSubmissionState::Pending, $generation->submission_state);
        $this->assertSame('concurrency_limit_exceeded', $generation->failure_code);
        $this->assertNotNull($generation->next_attempt_at);
        $this->assertSame(1, $generation->submission_attempts);

        $this->travel(6)->seconds();
        Artisan::call('generations:reconcile');

        $generation->refresh();

        $this->assertSame(GenerationSubmissionState::Accepted, $generation->submission_state);
        $this->assertSame(PixelforgeGenerationStatus::Queued, $generation->provider_status);
        $this->assertSame(2, $generation->submission_attempts);
        $this->assertSame('gen_retry123', $generation->pixelforge_id);
        $this->assertNull($generation->actual_user_charge);
        $this->assertGreaterThan(0, $user->creditAccount()->value('reserved_subunits'));

        $createRequests = Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/generations')
        )->map(fn (array $recorded): Request => $recorded[0])->values();

        $this->assertCount(2, $createRequests);
        $this->assertSame(
            $createRequests[0]->header('Idempotency-Key'),
            $createRequests[1]->header('Idempotency-Key'),
        );
        $this->assertSame($createRequests[0]->data(), $createRequests[1]->data());
        $this->assertSame(1, Generation::query()->where('pixelforge_id', 'gen_retry123')->count());
    }

    public function test_ambiguous_submission_remains_reserved_after_retry_exhaustion_and_recovers_without_a_webhook(): void
    {
        $user = User::factory()->create();
        $generation = $this->submitAmbiguousGeneration($user, recoverAfterExhaustion: true);

        $this->exhaustAmbiguousSubmissionRetries($generation, $user);

        $this->travel(2)->hours();
        Artisan::call('generations:reconcile');

        $generation->refresh();

        $this->assertSame(PixelforgeGenerationStatus::Succeeded, $generation->provider_status);
        $this->assertSame('0.000055000', $generation->actual_provider_cost);
        $this->assertSame('0.0000687500', $generation->actual_user_charge);
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertSame(9999312500, (int) $user->creditAccount()->value('balance_subunits'));
        $this->assertDatabaseCount('credit_ledger_entries', 3);
        $this->assertDatabaseHas('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'generation_charge',
            'balance_change_subunits' => -687500,
        ]);
        $this->assertDatabaseMissing('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'reservation_release',
        ]);
    }

    public function test_timeout_during_a_scheduled_retry_stays_unknown_when_later_retries_are_rejected(): void
    {
        Cache::forget('pixelforge.pricing');
        config(['services.pixelforge.webhook_secret' => 'test-pixelforge-webhook-secret']);
        $submissionAttempts = 0;

        Http::fake(function (Request $request) use (&$submissionAttempts) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'GET' && str_ends_with($path, '/pricing')) {
                return Http::response($this->pricing(), 200);
            }

            if ($request->method() === 'POST' && str_ends_with($path, '/generations')) {
                $submissionAttempts++;

                if ($submissionAttempts === 1 || $submissionAttempts > 2) {
                    return Http::response(['error' => [
                        'code' => 'rate_limit_exceeded',
                        'message' => 'Too many requests.',
                    ]], 429, ['Retry-After' => '0']);
                }

                return Http::failedConnection('The response to the scheduled retry was lost.')($request);
            }

            return Http::response([], 500);
        });

        $user = User::factory()->create();
        $this->addCredits($user);

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'An accepted request whose retry response is lost',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('dashboard'));

        $generation = Generation::query()->where('user_id', $user->id)->sole();
        $this->assertSame(GenerationSubmissionState::Pending, $generation->submission_state);

        $this->travel(1)->minutes();
        Artisan::call('generations:reconcile');

        $generation->refresh();
        $this->assertSame(GenerationSubmissionState::OutcomeUnknown, $generation->submission_state);

        for ($attempt = 3; $attempt <= 7; $attempt++) {
            $this->travel(10)->minutes();
            Artisan::call('generations:reconcile');
        }

        $generation->refresh();
        $this->assertSame(GenerationSubmissionState::OutcomeUnknown, $generation->submission_state);
        $this->assertNull($generation->provider_status);
        $this->assertNull($generation->actual_user_charge);
        $this->assertGreaterThan(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertDatabaseMissing('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'reservation_release',
        ]);

        $this->postSignedEvent([
            'id' => 'evt_success_after_scheduled_retry_exhaustion',
            'type' => 'generation.succeeded',
            'created_at' => now()->toIso8601String(),
            'data' => ['object' => $this->succeededGeneration($generation->id)],
        ])->assertNoContent();

        $generation->refresh();
        $this->assertSame(PixelforgeGenerationStatus::Succeeded, $generation->provider_status);
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertSame(9999312500, (int) $user->creditAccount()->value('balance_subunits'));
        $this->assertSame(1, $user->creditAccount->entries()->where('entry_type', 'generation_charge')->count());
    }

    public function test_delayed_success_webhook_after_retry_exhaustion_settles_the_reservation_once(): void
    {
        config(['services.pixelforge.webhook_secret' => 'test-pixelforge-webhook-secret']);
        $user = User::factory()->create();
        $generation = $this->submitAmbiguousGeneration($user);

        $this->exhaustAmbiguousSubmissionRetries($generation, $user);

        $this->postSignedEvent([
            'id' => 'evt_delayed_success_after_exhaustion',
            'type' => 'generation.succeeded',
            'created_at' => now()->toIso8601String(),
            'data' => ['object' => $this->succeededGeneration($generation->id)],
        ])->assertNoContent();

        $generation->refresh();

        $this->assertSame(PixelforgeGenerationStatus::Succeeded, $generation->provider_status);
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertSame(9999312500, (int) $user->creditAccount()->value('balance_subunits'));
        $this->assertSame(1, $user->creditAccount->entries()->where('entry_type', 'generation_charge')->count());
        $this->assertDatabaseMissing('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'reservation_release',
        ]);
    }

    public function test_delayed_success_only_removes_a_reservation_that_is_still_outstanding(): void
    {
        config(['services.pixelforge.webhook_secret' => 'test-pixelforge-webhook-secret']);
        $user = User::factory()->create();
        $generation = $this->submitAmbiguousGeneration($user);

        $generation->forceFill([
            'submission_state' => GenerationSubmissionState::Rejected,
            'actual_provider_cost' => '0.000000000',
            'actual_user_charge' => '0.0000000000',
            'next_attempt_at' => null,
        ])->save();
        app(ApplyGenerationCreditOutcome::class)->execute($generation);

        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));

        $this->postSignedEvent([
            'id' => 'evt_success_after_prior_reservation_release',
            'type' => 'generation.succeeded',
            'created_at' => now()->toIso8601String(),
            'data' => ['object' => $this->succeededGeneration($generation->id)],
        ])->assertNoContent();

        $generation->refresh();

        $this->assertSame(PixelforgeGenerationStatus::Succeeded, $generation->provider_status);
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertSame(9999312500, (int) $user->creditAccount()->value('balance_subunits'));
        $this->assertDatabaseHas('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'generation_charge',
            'balance_change_subunits' => -687500,
            'reserved_change_subunits' => 0,
        ]);
        $this->assertDatabaseCount('credit_ledger_entries', 4);
    }

    public function test_success_webhook_received_before_create_response_is_not_overwritten(): void
    {
        Cache::forget('pixelforge.pricing');
        config(['services.pixelforge.webhook_secret' => 'test-pixelforge-webhook-secret']);

        $webhookResponse = null;

        Http::fake(function (Request $request) use (&$webhookResponse) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'GET' && str_ends_with($path, '/pricing')) {
                return Http::response($this->pricing(), 200);
            }

            if ($request->method() === 'POST' && str_ends_with($path, '/generations')) {
                $localGenerationId = $request->data()['metadata']['local_generation_id'];
                $webhookResponse = $this->postSignedEvent([
                    'id' => 'evt_early_success',
                    'type' => 'generation.succeeded',
                    'created_at' => '2026-11-25T10:00:02Z',
                    'data' => [
                        'object' => [
                            'id' => 'gen_early123',
                            'status' => 'succeeded',
                            'metadata' => ['local_generation_id' => $localGenerationId],
                            'rates' => $this->pricing()['rates'],
                            'usage' => [
                                'input_text_tokens' => 3,
                                'input_image_tokens' => 0,
                                'output_tokens' => 1,
                                'reasoning_tokens' => 0,
                                'total_tokens' => 4,
                            ],
                            'image_url' => 'https://pixelforge.promptedit.dev/images/gen_early123.png',
                            'image_url_expires_at' => '2026-11-26T10:00:02Z',
                            'created_at' => '2026-11-25T10:00:00Z',
                            'started_at' => '2026-11-25T10:00:01Z',
                            'completed_at' => '2026-11-25T10:00:02Z',
                            'error' => null,
                        ],
                    ],
                ]);

                return Http::response($this->queuedGeneration('gen_early123'), 201);
            }

            return Http::response([], 500);
        });

        $user = User::factory()->create();
        $this->addCredits($user);

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => 'A test image for early webhook delivery',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('dashboard'));

        $this->assertNotNull($webhookResponse);
        $webhookResponse->assertNoContent();

        $generation = Generation::query()->where('user_id', $user->id)->sole();

        $this->assertSame(PixelforgeGenerationStatus::Succeeded, $generation->provider_status);
        $this->assertSame('gen_early123', $generation->pixelforge_id);
        $this->assertSame('0.000055000', $generation->actual_provider_cost);
        $this->assertSame('0.0000687500', $generation->actual_user_charge);
        $this->assertDatabaseCount('pixelforge_events', 1);
        $this->assertSame(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertSame(1, $user->creditAccount->entries()->where('entry_type', 'generation_charge')->count());
        $this->assertSame(9999312500, (int) $user->creditAccount()->value('balance_subunits'));
    }

    /** @param array<string, mixed> $event */
    private function postSignedEvent(array $event)
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'test-pixelforge-webhook-secret');

        return $this->call('POST', route('webhooks.pixelforge'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $body);
    }

    private function addCredits(User $user): void
    {
        $this->actingAs($user)->post(route('credits.demo-top-up'), [
            'amount' => 1,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();
    }

    private function submitAmbiguousGeneration(User $user, bool $recoverAfterExhaustion = false): Generation
    {
        Cache::forget('pixelforge.pricing');
        $submissionAttempts = 0;

        Http::fake(function (Request $request) use (&$submissionAttempts, $recoverAfterExhaustion) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'GET' && str_ends_with($path, '/pricing')) {
                return Http::response($this->pricing(), 200);
            }

            if ($request->method() === 'POST' && str_ends_with($path, '/generations')) {
                $submissionAttempts++;

                if ($submissionAttempts === 1) {
                    return Http::failedConnection('Provider accepted the request but its response was lost.')($request);
                }

                if ($recoverAfterExhaustion && $submissionAttempts === 8) {
                    return Http::response($this->succeededGeneration($request->data()['metadata']['local_generation_id']), 201);
                }

                return Http::response(['error' => [
                    'code' => 'rate_limit_exceeded',
                    'message' => 'Too many requests.',
                ]], 429, ['Retry-After' => '0']);
            }

            return Http::response([], 500);
        });

        $this->addCredits($user);
        $this->actingAs($user)
            ->from(route('generations.create'))
            ->post(route('generations.store'), [
                'prompt' => 'A generation with an uncertain provider outcome',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_images' => [],
            ])
            ->assertRedirect(route('dashboard'));

        return Generation::query()->where('user_id', $user->id)->sole();
    }

    private function exhaustAmbiguousSubmissionRetries(Generation $generation, User $user): void
    {
        for ($attempt = 2; $attempt <= 7; $attempt++) {
            $this->travel(10)->minutes();
            Artisan::call('generations:reconcile');
        }

        $generation->refresh();

        $this->assertSame(GenerationSubmissionState::OutcomeUnknown, $generation->submission_state);
        $this->assertSame(7, $generation->submission_attempts);
        $this->assertGreaterThan(0, (int) $user->creditAccount()->value('reserved_subunits'));
        $this->assertNull($generation->actual_user_charge);
        $this->assertDatabaseMissing('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'entry_type' => 'reservation_release',
        ]);
    }

    /** @return array<string, mixed> */
    private function succeededGeneration(string $localGenerationId): array
    {
        return [
            'id' => 'gen_exhausted123',
            'status' => 'succeeded',
            'metadata' => ['local_generation_id' => $localGenerationId],
            'rates' => $this->pricing()['rates'],
            'usage' => [
                'input_text_tokens' => 3,
                'input_image_tokens' => 0,
                'output_tokens' => 1,
                'reasoning_tokens' => 0,
                'total_tokens' => 4,
            ],
            'image_url' => 'https://pixelforge.promptedit.dev/images/gen_exhausted123.png',
            'image_url_expires_at' => '2026-11-26T10:00:02Z',
            'created_at' => '2026-11-25T10:00:00Z',
            'started_at' => '2026-11-25T10:00:01Z',
            'completed_at' => '2026-11-25T10:00:02Z',
        ];
    }

    /** @return array<string, mixed> */
    private function pricing(): array
    {
        return [
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => '0.15',
                'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 3200],
                    'medium' => ['1024x1024' => 6450],
                    'high' => ['1024x1024' => 12800],
                ],
                'reasoning' => [
                    'low' => ['min' => 0, 'max' => 1000],
                    'medium' => ['min' => 1000, 'max' => 4000],
                    'high' => ['min' => 4000, 'max' => 8000],
                ],
            ],
            'rates' => [
                'input_text_tokens' => '5.00',
                'input_image_tokens' => '10.00',
                'output_tokens' => '40.00',
                'reasoning_tokens' => '12.50',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function queuedGeneration(string $id = 'gen_retry123'): array
    {
        return [
            'id' => $id,
            'status' => 'queued',
            'rates' => $this->pricing()['rates'],
            'created_at' => '2026-11-25T10:00:00Z',
        ];
    }
}
