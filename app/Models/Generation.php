<?php

namespace App\Models;

use App\Enums\GenerationSubmissionState;
use App\Enums\PixelforgeGenerationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $user_id
 * @property string $idempotency_key
 * @property int $submission_attempts
 * @property string|null $pixelforge_id
 * @property GenerationSubmissionState $submission_state
 * @property PixelforgeGenerationStatus|null $provider_status
 * @property string $prompt
 * @property string $size
 * @property string $quality
 * @property array<int, string> $reference_images
 * @property array<string, int|array<string, int>> $estimate_usage
 * @property string $estimated_provider_cost_min
 * @property string $estimated_provider_cost_max
 * @property string $estimated_user_charge_min
 * @property string $estimated_user_charge_max
 * @property string|null $actual_provider_cost
 * @property string|null $actual_user_charge
 * @property Carbon|null $image_url_expires_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $next_attempt_at
 */
#[Fillable([
    'user_id',
    'idempotency_key',
    'submission_attempts',
    'pixelforge_id',
    'submission_state',
    'provider_status',
    'prompt',
    'size',
    'quality',
    'reference_images',
    'estimate_usage',
    'estimate_rate_input_text',
    'estimate_rate_input_image',
    'estimate_rate_output',
    'estimate_rate_reasoning',
    'provider_rate_input_text',
    'provider_rate_input_image',
    'provider_rate_output',
    'provider_rate_reasoning',
    'estimated_provider_cost_min',
    'estimated_provider_cost_max',
    'estimated_user_charge_min',
    'estimated_user_charge_max',
    'input_text_tokens',
    'input_image_tokens',
    'output_tokens',
    'reasoning_tokens',
    'total_tokens',
    'actual_provider_cost',
    'actual_user_charge',
    'image_url',
    'image_url_expires_at',
    'failure_code',
    'failure_message',
    'submitted_at',
    'started_at',
    'completed_at',
    'reconciliation_attempted_at',
    'next_attempt_at',
])]
class Generation extends Model
{
    use HasUuids;

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereIn('submission_state', [
                GenerationSubmissionState::Pending->value,
                GenerationSubmissionState::OutcomeUnknown->value,
            ])->orWhereIn('provider_status', [
                PixelforgeGenerationStatus::Queued->value,
                PixelforgeGenerationStatus::Processing->value,
            ]);
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'submission_state' => GenerationSubmissionState::class,
            'provider_status' => PixelforgeGenerationStatus::class,
            'reference_images' => 'array',
            'estimate_usage' => 'array',
            'estimate_rate_input_text' => 'decimal:2',
            'estimate_rate_input_image' => 'decimal:2',
            'estimate_rate_output' => 'decimal:2',
            'estimate_rate_reasoning' => 'decimal:2',
            'provider_rate_input_text' => 'decimal:2',
            'provider_rate_input_image' => 'decimal:2',
            'provider_rate_output' => 'decimal:2',
            'provider_rate_reasoning' => 'decimal:2',
            'estimated_provider_cost_min' => 'decimal:9',
            'estimated_provider_cost_max' => 'decimal:9',
            'estimated_user_charge_min' => 'decimal:10',
            'estimated_user_charge_max' => 'decimal:10',
            'actual_provider_cost' => 'decimal:9',
            'actual_user_charge' => 'decimal:10',
            'image_url_expires_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'reconciliation_attempted_at' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'submission_attempts' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(PixelforgeEvent::class);
    }
}
