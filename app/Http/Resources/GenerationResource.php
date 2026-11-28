<?php

namespace App\Http\Resources;

use App\Enums\GenerationSubmissionState;
use App\Enums\PixelforgeGenerationStatus;
use App\Models\Generation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Generation */
class GenerationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $displayStatus = match (true) {
            $this->submission_state === GenerationSubmissionState::Pending && $this->next_attempt_at?->isFuture() => 'Retry scheduled',
            $this->submission_state === GenerationSubmissionState::Pending => 'Submitting',
            $this->submission_state === GenerationSubmissionState::OutcomeUnknown => 'Checking status',
            $this->submission_state === GenerationSubmissionState::Rejected => 'Rejected',
            $this->provider_status !== null => ucfirst($this->provider_status->value),
            default => 'Pending',
        };

        return [
            'id' => $this->id,
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'status' => $displayStatus,
            'is_active' => in_array($this->submission_state, [
                GenerationSubmissionState::Pending,
                GenerationSubmissionState::OutcomeUnknown,
            ], true) || in_array($this->provider_status, [
                PixelforgeGenerationStatus::Queued,
                PixelforgeGenerationStatus::Processing,
            ], true),
            'estimated_user_charge_min' => $this->estimated_user_charge_min,
            'estimated_user_charge_max' => $this->estimated_user_charge_max,
            'actual_user_charge' => $this->actual_user_charge,
            'image_url' => $this->image_url,
            'image_url_expires_at' => $this->image_url_expires_at?->toIso8601String(),
            'image_url_expired' => $this->image_url_expires_at?->isPast() ?? false,
            'failure_message' => $this->failure_message,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
