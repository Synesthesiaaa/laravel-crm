<?php

namespace App\Services\Checkpoint;

use App\Models\CheckpointUserSummary;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CheckpointAccess
{
    public function available(User $user, bool $test = false): Builder
    {
        $publication = $test ? 'test_run_id' : 'published_run_id';

        return DB::table('checkpoint_user_summaries as summaries')
            ->join('checkpoint_runs as runs', 'runs.id', '=', 'summaries.checkpoint_run_id')
            ->join('checkpoints as editions', 'editions.id', '=', 'runs.checkpoint_id')
            ->leftJoin('checkpoint_engagements as engagement', function ($join) use ($user): void {
                $join->on('engagement.checkpoint_id', '=', 'editions.id')->where('engagement.user_id', $user->id);
            })
            ->whereColumn('runs.id', 'editions.'.$publication)
            ->where('runs.is_test', $test)
            ->where('summaries.user_id', $user->id)
            ->where('summaries.status', 'ready')
            ->select([
                'summaries.id', 'summaries.chapter_count', 'runs.id as run_id', 'editions.id as checkpoint_id', 'editions.year',
                'engagement.chapter', 'engagement.checkpoint_run_id as engagement_run_id',
                'engagement.opened_at', 'engagement.completed_at', 'engagement.dismissed_at',
            ]);
    }

    public function announcement(User $user): ?object
    {
        return $this->available($user)->orderByDesc('editions.year')->first();
    }

    public function snapshot(User $user, int $year, bool $test): array
    {
        $access = $this->entry($user, $year, $test);
        $summary = new CheckpointUserSummary;
        $load = fn () => CheckpointUserSummary::query()->findOrFail($access->id, ['snapshot', 'generated_at'])->getAttributes();
        $store = config('cache.default');
        if (config('cache.stores.'.$store.'.driver') === 'redis') {
            try {
                $attributes = Cache::store($store)->remember('checkpoint:snapshot:'.$access->id, 21600, $load);
            } catch (\RedisException|\Predis\Connection\ConnectionException $exception) {
                report($exception);
                $attributes = $load();
            }
        } else {
            $attributes = $load();
        }
        $summary->setRawAttributes($attributes);
        abort_if($summary->snapshot === null, 404);

        return [$access, $summary];
    }

    public function entry(User $user, int $year, bool $test = false): object
    {
        $entry = $this->available($user, $test)->where('editions.year', $year)->first();
        abort_if($entry === null, 404);

        return $entry;
    }

    public function record(User $user, object $access, string $event, int $chapter): void
    {
        DB::transaction(function () use ($user, $access, $event, $chapter): void {
            $key = ['checkpoint_id' => $access->checkpoint_id, 'user_id' => $user->id];
            $now = now()->toDateTimeString();
            DB::table('checkpoint_engagements')->insertOrIgnore([...$key, 'created_at' => $now, 'updated_at' => $now]);
            $query = DB::table('checkpoint_engagements')->where($key);
            $engagement = (clone $query)->lockForUpdate()->first();
            if ($event === 'dismiss') {
                $query->update(['dismissed_at' => $engagement->dismissed_at ?? $now, 'updated_at' => $now]);

                return;
            }
            $sameRevision = (int) $engagement->checkpoint_run_id === (int) $access->run_id;
            $query->update([
                'checkpoint_run_id' => $access->run_id,
                'chapter' => $event === 'start' && $sameRevision ? $engagement->chapter : $chapter,
                'opened_at' => $sameRevision ? ($engagement->opened_at ?? $now) : $now,
                'completed_at' => $event === 'complete'
                    ? ($sameRevision ? ($engagement->completed_at ?? $now) : $now)
                    : ($sameRevision ? $engagement->completed_at : null),
                'updated_at' => $now,
            ]);
        }, 3);
    }
}
