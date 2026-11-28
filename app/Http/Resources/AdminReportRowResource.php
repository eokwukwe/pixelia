<?php

namespace App\Http\Resources;

use App\Services\CreditAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminReportRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $userChargeSubunits = (int) $this->user_charge_subunits;
        $providerCostSubunits = (int) $this->provider_cost_subunits;
        $creditAmount = app(CreditAmount::class);

        return [
            'completed_date' => $this->completed_date,
            'user_id' => (int) $this->user_id,
            'user_name' => $this->user_name,
            'user_email' => $this->user_email,
            'user_charges' => $creditAmount->fromSubunits($userChargeSubunits),
            'provider_costs' => $creditAmount->fromSubunits($providerCostSubunits),
            'profit' => $creditAmount->fromSubunits($userChargeSubunits - $providerCostSubunits),
        ];
    }
}
