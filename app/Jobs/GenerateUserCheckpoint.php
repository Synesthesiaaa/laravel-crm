<?php

namespace App\Jobs;

use App\Models\CheckpointUserSummary;
use App\Models\User;
use App\Services\Checkpoint\CheckpointMetrics;
use App\Services\Checkpoint\CheckpointStory;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class GenerateUserCheckpoint implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [15, 60];

    public function __construct(public int $summaryId, public string $dispatchToken) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('checkpoint-summary-'.$this->summaryId))->dontRelease()->expireAfter(90)];
    }

    public function handle(CheckpointMetrics $metrics, CheckpointStory $story): void
    {
        $summary = $this->claim()->with('run')->first();
        if ($summary === null || $this->batch()?->cancelled()) {
            return;
        }
        $input = $summary->run->configuration;
        if ($input['version'] !== CheckpointMetrics::VERSION) {
            $this->markFailed('metric_version_changed');

            return;
        }
        $settings = $input['settings'];
        $user = User::query()->find($summary->user_id);
        if ($user === null || ! in_array($user->role, $settings['roles'], true)
            || ($settings['campaigns'] !== [] && ! in_array($user->default_campaign, $settings['campaigns'], true))) {
            $this->claim()->update(['status' => 'skipped']);

            return;
        }
        $data = $metrics->forUser($user, $input);
        $thresholds = array_replace($settings['achievements'], $settings['role_achievements'][$user->role] ?? []);
        $recap = $story->build($data['metrics'], $data['series'], $data['period']['full_months'], $settings['minimum_activity'], $thresholds, $settings['personalities']);
        $summary->snapshot = [
            ...$recap,
            'period' => $data['period'],
            'coverage' => $data['coverage'],
            'year' => $input['year'],
            'role' => $user->role,
            'brand' => $settings['brand'],
            'aura' => $settings['aura'],
            'version' => $input['version'],
        ];
        $this->claim()->update([
            'status' => 'ready',
            'snapshot' => $summary->getAttributes()['snapshot'],
            'chapter_count' => count($recap['chapters']),
            'generated_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->markFailed($exception === null ? 'job_failed' : class_basename($exception));
    }

    private function markFailed(string $code): void
    {
        $this->claim()->update([
            'status' => 'failed',
            'failure_code' => substr($code, 0, 80),
            'failed_at' => now(),
        ]);
    }

    private function claim(): \Illuminate\Database\Eloquent\Builder
    {
        return CheckpointUserSummary::query()->whereKey($this->summaryId)->where('status', 'pending')
            ->where('dispatch_token', $this->dispatchToken);
    }
}
