<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $event_id
 * @property string|null $generation_id
 * @property string|null $pixelforge_generation_id
 * @property string $event_type
 * @property Carbon $received_at
 */
#[Fillable([
    'event_id',
    'generation_id',
    'pixelforge_generation_id',
    'event_type',
    'received_at',
])]
class PixelforgeEvent extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'received_at' => 'immutable_datetime',
        ];
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
