<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Checkpoint extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'enabled' => 'boolean',
            'repeat_annually' => 'boolean',
            'publish_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'settings' => 'array',
        ];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(CheckpointRun::class);
    }
}
