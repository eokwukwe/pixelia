<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['user_id', 'balance_subunits', 'reserved_subunits'])]
class CreditAccount extends Model
{
    protected function casts(): array
    {
        return [
            'balance_subunits' => 'integer',
            'reserved_subunits' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class);
    }
}
