<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CheckpointRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'is_test' => 'boolean',
            'automatic' => 'boolean',
            'seeded_at' => 'immutable_datetime',
        ];
    }

    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(Checkpoint::class);
    }

    public function summaries(): HasMany
    {
        return $this->hasMany(CheckpointUserSummary::class);
    }
}
