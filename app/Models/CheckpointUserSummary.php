<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckpointUserSummary extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['snapshot', 'dispatch_token'];

    protected function casts(): array
    {
        return [
            'snapshot' => 'encrypted:array',
            'generated_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CheckpointRun::class, 'checkpoint_run_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
