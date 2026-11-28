<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'credit_account_id',
    'generation_id',
    'entry_type',
    'idempotency_key',
    'balance_change_subunits',
    'reserved_change_subunits',
    'balance_after_subunits',
    'reserved_after_subunits',
])]
class CreditLedgerEntry extends Model
{
    protected function casts(): array
    {
        return [
            'balance_change_subunits' => 'integer',
            'reserved_change_subunits' => 'integer',
            'balance_after_subunits' => 'integer',
            'reserved_after_subunits' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CreditAccount::class, 'credit_account_id');
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
