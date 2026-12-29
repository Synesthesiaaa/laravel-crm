<?php

namespace App\Services\Checkpoint;

use App\Jobs\GenerateUserCheckpoint;
use App\Models\Campaign;
use App\Models\Checkpoint;
use App\Models\CheckpointRun;
use App\Models\User;
use App\Services\DashboardStatsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckpointRollout
{
    public const NOTIFICATION = 'checkpoint.published';

    public function __construct(private DashboardStatsService $dashboard) {}

    public function start(Checkpoint $checkpoint, ?array $testUsers = null, bool $automatic = false): CheckpointRun
    {
        return DB::transaction(function () use ($checkpoint, $testUsers, $automatic): CheckpointRun {
            $edition = Checkpoint::query()->lockForUpdate()->findOrFail($checkpoint->id);
            $now = CarbonImmutable::now($edition->timezone);
            $end = CarbonImmutable::parse($edition->cutoff, $edition->timezone)->addDay();
            if ($edition->year > $now->year || ($testUsers === null && $end->subDay()->greaterThan($now))) {
                throw ValidationException::withMessages(['cutoff' => 'An annual run can start on or after the cutoff. Test a current or previous reporting year.']);
            }
            if ($edition->runs()->where('is_test', $testUsers !== null)->where('status', 'building')->exists()) {
                throw ValidationException::withMessages(['generation' => 'A run for this audience is already building.']);
            }

            $input = [
                'version' => CheckpointMetrics::VERSION,
                'year' => $edition->year,
                'cutoff' => $edition->cutoff,
                'timezone' => $edition->timezone,
                'storage_timezone' => config('app.timezone'),
                'telephony_timezone' => config('vicidial.report_timezone', config('app.timezone')),
                'until' => $end->min($now)->toIso8601String(),
                'settings' => $edition->settings,
                'max_user_id' => (int) User::query()->max('id'),
                'test_users' => $testUsers,
                'sales_sources' => $this->salesSources($edition->settings),
            ];

            return $edition->runs()->create([
                'configuration' => $input,
                'is_test' => $testUsers !== null,
                'automatic' => $automatic,
            ]);
        });
    }

    private function salesSources(array $settings): array
    {
        $enabledSources = array_intersect_key($settings['metrics'], array_flip($settings['roles']));
        if (! collect($enabledSources)->contains(fn ($groups) => in_array('sales', $groups, true))) {
            return [];
        }

        $sales = [];
        foreach (Campaign::query()->active()->pluck('code') as $campaign) {
            foreach ($this->dashboard->submissionSalesSources($campaign) as $source) {
                $sales[$campaign][$source['form_code']][] = $source;
            }
        }

        return $sales;
    }

    public function advance(CheckpointRun $run): void
    {
        [$ids, $token] = DB::transaction(function () use ($run): array {
            $locked = CheckpointRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($locked->status !== 'building') {
                return [[], null];
            }
            $expired = now()->subMinutes(max(5, (int) config('checkpoint.lease_minutes')));
            $pending = $locked->summaries()->where('status', 'pending');
            $inFlight = (clone $pending)->where('scheduled_at', '>', $expired)->count();
            $window = max(1, min(20, (int) config('checkpoint.concurrency'))) * 25;
            if ($inFlight >= $window) {
                return [[], null];
            }
            if ($locked->seeded_at === null && (clone $pending)->count() < $window) {
                $this->seed($locked);
            }

            $ids = (clone $pending)->where(fn ($query) => $query->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', $expired))
                ->orderBy('id')->limit($window - $inFlight)->pluck('id')->all();
            if ($ids === []) {
                if ($locked->seeded_at !== null && ! $pending->exists()) {
                    $locked->update(['status' => 'review', 'finished_at' => now()]);
                }

                return [[], null];
            }
            $token = (string) Str::uuid();
            $locked->summaries()->whereKey($ids)->update(['dispatch_token' => $token, 'scheduled_at' => now()]);

            return [$ids, $token];
        }, 3);

        if ($ids !== []) {
            try {
                Bus::batch(array_map(fn ($id) => new GenerateUserCheckpoint($id, $token), $ids))
                    ->name('CID Wrapped run '.$run->id)->allowFailures()
                    ->onConnection(config('checkpoint.connection') ?: config('queue.default'))
                    ->onQueue(config('checkpoint.queue'))
                    ->dispatch();
            } catch (\Throwable $exception) {
                $run->summaries()->whereKey($ids)->where('status', 'pending')->where('dispatch_token', $token)
                    ->update(['dispatch_token' => null, 'scheduled_at' => null]);

                throw $exception;
            }
        }
    }

    private function seed(CheckpointRun $run): void
    {
        $input = $run->configuration;
        $limit = max(1, min(1000, (int) config('checkpoint.seed_size')));
        $users = User::query()->where('id', '>', $run->cursor)->where('id', '<=', $input['max_user_id'])
            ->where('created_at', '<', CarbonImmutable::parse($input['until'])->setTimezone($input['storage_timezone'])->toDateTimeString())
            ->whereIn('role', $input['settings']['roles'])
            ->when($input['settings']['campaigns'] !== [], fn ($query) => $query->whereIn('default_campaign', $input['settings']['campaigns']))
            ->when($run->is_test, fn ($query) => $query->whereKey($input['test_users']))
            ->orderBy('id')->limit($limit)->pluck('id');
        $timestamp = now()->toDateTimeString();
        DB::table('checkpoint_user_summaries')->insertOrIgnore($users->map(fn ($id) => [
            'checkpoint_run_id' => $run->id,
            'user_id' => $id,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ])->all());
        $run->update([
            'cursor' => $users->last() ?? $run->cursor,
            'seeded_at' => $users->count() < $limit ? now() : null,
        ]);
    }

    public function retry(CheckpointRun $run): void
    {
        DB::transaction(function () use ($run): void {
            $edition = Checkpoint::query()->lockForUpdate()->findOrFail($run->checkpoint_id);
            $locked = $edition->runs()->lockForUpdate()->findOrFail($run->id);
            if ($locked->status !== 'review' || $edition->runs()->where('is_test', $locked->is_test)->where('status', 'building')->exists()) {
                throw ValidationException::withMessages(['generation' => 'Retry is available once the current run finishes.']);
            }
            $reset = $locked->summaries()->where('status', 'failed')->update([
                'status' => 'pending', 'dispatch_token' => null, 'scheduled_at' => null,
                'failed_at' => null, 'failure_code' => null,
            ]);
            if ($reset > 0) {
                $locked->update(['status' => 'building', 'finished_at' => null]);
            }
        });
    }

    public function publish(CheckpointRun $run, bool $scheduled = false): void
    {
        DB::transaction(function () use ($run, $scheduled): void {
            $edition = Checkpoint::query()->lockForUpdate()->findOrFail($run->checkpoint_id);
            $locked = $edition->runs()->lockForUpdate()->findOrFail($run->id);
            if ($scheduled && (
                ! $edition->enabled || $edition->published_run_id !== null
                || $edition->publish_at === null || $edition->publish_at->isFuture()
                || ! $this->matchesSettings($edition, $locked)
            )) {
                return;
            }
            if ($locked->status !== 'review' || $locked->summaries()->whereIn('status', ['pending', 'failed'])->exists()
                || ! $locked->summaries()->where('status', 'ready')->exists()) {
                throw ValidationException::withMessages(['generation' => 'Publication requires a finished run with ready summaries and no failed jobs.']);
            }

            if ($locked->is_test) {
                $edition->update(['test_run_id' => $locked->id]);
            } elseif ((int) $edition->published_run_id !== $locked->id) {
                $edition->update(['published_run_id' => $locked->id, 'published_at' => now()]);
                $withdrawn = DB::table('checkpoint_engagements')->where('checkpoint_id', $edition->id)
                    ->whereNotIn('user_id', $locked->summaries()->where('status', 'ready')->select('user_id'));
                DB::table('notifications')->where('type', self::NOTIFICATION)
                    ->whereIn('id', (clone $withdrawn)->whereNotNull('notification_id')->select('notification_id'))->delete();
                $withdrawn->update(['notification_id' => null]);
                Log::info('Checkpoint edition published.', ['checkpoint_id' => $edition->id, 'run_id' => $locked->id, 'scheduled' => $scheduled]);
            }
        }, 3);
    }

    public function unpublish(Checkpoint $checkpoint, bool $test = false): void
    {
        DB::transaction(function () use ($checkpoint, $test): void {
            $edition = Checkpoint::query()->lockForUpdate()->findOrFail($checkpoint->id);
            if ($test) {
                $edition->update(['test_run_id' => null]);

                return;
            }
            $edition->update(['published_run_id' => null, 'published_at' => null, 'enabled' => false]);
            DB::table('notifications')->where('type', self::NOTIFICATION)
                ->whereIn('id', DB::table('checkpoint_engagements')->select('notification_id')->where('checkpoint_id', $edition->id)->whereNotNull('notification_id'))
                ->delete();
            DB::table('checkpoint_engagements')->where('checkpoint_id', $edition->id)->update(['notification_id' => null]);
            DB::table('checkpoint_user_summaries')->whereIn('checkpoint_run_id', $edition->runs()->where('is_test', false)->select('id'))
                ->whereNotNull('announced_at')->update(['announced_at' => null]);
        }, 3);
    }

    public function tick(): void
    {
        $this->createRecurringEdition();
        Checkpoint::query()->where('enabled', true)->whereNotNull('publish_at')->whereNull('published_run_id')
            ->eachById(function (Checkpoint $edition): void {
                try {
                    $this->schedule($edition);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }, 50);
        CheckpointRun::query()->where('status', 'building')->eachById(function (CheckpointRun $run): void {
            try {
                $this->advance($run);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }, 50);
        Checkpoint::query()->whereNotNull('published_run_id')->eachById(function (Checkpoint $edition): void {
            try {
                $this->announce($edition);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }, 50);
    }

    private function schedule(Checkpoint $edition): void
    {
        $end = CarbonImmutable::parse($edition->cutoff, $edition->timezone)->addDay();
        if ($end->isFuture()) {
            return;
        }
        $run = $edition->runs()->where('is_test', false)->latest('id')->first();
        if ($run?->status === 'building') {
            return;
        }
        if ($run === null || ! $this->matchesSettings($edition, $run) || CarbonImmutable::parse($run->configuration['until'])->lessThan($end)) {
            try {
                $this->start($edition, automatic: true);
            } catch (ValidationException) {
                // A concurrent administrator action can reserve the run first.
            }

            return;
        }
        if (! $edition->publish_at->isFuture() && ! $run->summaries()->whereIn('status', ['pending', 'failed'])->exists()
            && $run->summaries()->where('status', 'ready')->exists()) {
            $this->publish($run, scheduled: true);
        }
    }

    private function matchesSettings(Checkpoint $edition, CheckpointRun $run): bool
    {
        $configuration = $run->configuration;

        return $configuration['settings'] == $edition->settings
            && $configuration['cutoff'] === $edition->cutoff
            && $configuration['timezone'] === $edition->timezone
            && $configuration['version'] === CheckpointMetrics::VERSION;
    }

    private function createRecurringEdition(): void
    {
        $year = CarbonImmutable::now(config('app.timezone'))->year;
        if (Checkpoint::query()->where('year', $year)->exists()) {
            return;
        }
        $previous = Checkpoint::query()->where('year', $year - 1)->first();
        if ($previous === null || ! $previous->enabled || ! $previous->repeat_annually || $previous->publish_at === null) {
            return;
        }
        Checkpoint::query()->firstOrCreate(['year' => $year], [
            'cutoff' => CarbonImmutable::parse($previous->cutoff, $previous->timezone)->addYearNoOverflow()->toDateString(),
            'timezone' => $previous->timezone,
            'enabled' => true,
            'repeat_annually' => true,
            'publish_at' => $previous->publish_at->setTimezone($previous->timezone)->addYearNoOverflow()->setTimezone(config('app.timezone')),
            'settings' => $previous->settings,
        ]);
    }

    private function announce(Checkpoint $checkpoint): void
    {
        DB::transaction(function () use ($checkpoint): void {
            $edition = Checkpoint::query()->lockForUpdate()->findOrFail($checkpoint->id);
            if ($edition->published_run_id === null) {
                return;
            }
            $summaries = CheckpointRun::query()->findOrFail($edition->published_run_id)->summaries()
                ->where('status', 'ready')->whereNull('announced_at')->orderBy('id')->limit(200)->get(['id', 'user_id']);
            if ($summaries->isEmpty()) {
                return;
            }
            $now = now()->toDateTimeString();
            $keys = DB::table('checkpoint_engagements')->where('checkpoint_id', $edition->id)
                ->whereIn('user_id', $summaries->pluck('user_id'))->whereNotNull('notification_id')->pluck('notification_id', 'user_id');
            $activeUsers = User::query()->whereKey($summaries->pluck('user_id'))->pluck('id')->flip();
            $updates = $notifications = [];
            foreach ($summaries as $summary) {
                if ($keys->has($summary->user_id) || ! $activeUsers->has($summary->user_id)) {
                    continue;
                }
                $id = (string) Str::uuid();
                $updates[] = [
                    'checkpoint_id' => $edition->id, 'user_id' => $summary->user_id, 'notification_id' => $id,
                    'created_at' => $now, 'updated_at' => $now,
                ];
                $notifications[] = [
                    'id' => $id, 'type' => self::NOTIFICATION, 'notifiable_type' => (new User)->getMorphClass(),
                    'notifiable_id' => $summary->user_id,
                    'data' => json_encode(['year' => $edition->year, 'title' => 'Your '.$edition->year.' Checkpoint has arrived!'], JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table('checkpoint_engagements')->upsert($updates, ['checkpoint_id', 'user_id'], ['notification_id', 'updated_at']);
            DB::table('notifications')->insert($notifications);
            DB::table('checkpoint_user_summaries')->whereIn('id', $summaries->modelKeys())->update(['announced_at' => $now]);
        }, 3);
    }
}
