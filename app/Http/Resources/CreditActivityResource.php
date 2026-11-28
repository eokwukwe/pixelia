<?php

namespace App\Http\Resources;

use App\Models\CreditLedgerEntry;
use App\Services\CreditAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CreditLedgerEntry */
class CreditActivityResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        [$activityLabel, $activityAmountSubunits, $activitySign] = match ($this->entry_type) {
            'demo_top_up' => ['Demo credit added', $this->balance_change_subunits, '+'],
            'generation_reservation' => ['Credits reserved', $this->reserved_change_subunits, ''],
            'generation_charge' => ['Successful generation charge', abs($this->balance_change_subunits), '−'],
            'reservation_release' => ['Reservation released', abs($this->reserved_change_subunits), '+'],
            default => ['Credit adjustment', abs($this->balance_change_subunits), ''],
        };

        $creditAmount = app(CreditAmount::class);

        return [
            'id' => $this->id,
            'label' => $activityLabel,
            'amount' => $creditAmount->fromSubunits($activityAmountSubunits),
            'sign' => $activitySign,
            'balance_after' => $creditAmount->fromSubunits($this->balance_after_subunits),
            'reserved_after' => $creditAmount->fromSubunits($this->reserved_after_subunits),
            'prompt' => $this->generation?->prompt,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
