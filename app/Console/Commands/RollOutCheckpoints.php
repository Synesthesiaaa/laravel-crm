<?php

namespace App\Console\Commands;

use App\Services\Checkpoint\CheckpointRollout;
use Illuminate\Console\Command;

class RollOutCheckpoints extends Command
{
    protected $signature = 'checkpoints:rollout';

    protected $description = 'Advance CID Wrapped runs, scheduled editions and employee announcements';

    public function handle(CheckpointRollout $rollout): int
    {
        $rollout->tick();

        return self::SUCCESS;
    }
}
