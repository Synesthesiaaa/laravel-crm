@extends('layouts.app')

@section('title', 'CRM Checkpoint')
@section('header-title', 'CRM Checkpoint')

@section('content')
<div class="mx-auto max-w-6xl space-y-6">
    <header class="flex flex-wrap justify-between gap-4">
        <div>
            <h1 class="text-3xl font-bold">CRM Checkpoint</h1>
            <p class="mt-1 text-sm text-[var(--color-on-surface-muted)]">Prepare, review, and publish your annual CRM recap.</p>
        </div>
        <form method="GET" action="{{ route('admin.checkpoint.index') }}" class="flex items-end gap-2">
            <label class="block text-sm font-medium">Reporting year
                <input class="form-input mt-1 w-28" name="year" type="number" min="2000" max="{{ (int) substr($today, 0, 4) + 1 }}" value="{{ $year }}" required>
            </label>
            <button class="btn-secondary" type="submit">Load year</button>
        </form>
    </header>

    @if (session('success'))
        <p role="status" class="md-card p-4">{{ session('success') }}</p>
    @endif
    @include('components.validation-errors')

    @if ($editions->isNotEmpty())
        <nav aria-label="Historical editions" class="flex flex-wrap gap-2">
            @foreach ($editions as $historical)
                <a href="{{ route('admin.checkpoint.index', ['year' => $historical->year]) }}"
                   class="{{ $historical->year === $year ? 'btn-primary' : 'btn-secondary' }}"
                   @if ($historical->year === $year) aria-current="page" @endif>{{ $historical->year }}</a>
            @endforeach
        </nav>
    @endif

    @if ($edition)
        <section class="md-card space-y-4 p-5" aria-labelledby="checkpoint-state-title">
            <div class="flex flex-wrap justify-between gap-4">
                <div>
                    <h2 class="text-xl font-bold" id="checkpoint-state-title">{{ $year }} rollout</h2>
                    <p class="mt-1 text-sm text-[var(--color-on-surface-muted)]">
                        @if ($edition->published_run_id)
                            Published run #{{ $edition->published_run_id }}
                        @else
                            Awaiting publication
                        @endif
                        @if ($edition->test_run_id) · Test run #{{ $edition->test_run_id }} is available @endif
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @if ($edition->published_run_id)
                        <form method="POST" action="{{ route('admin.checkpoint.unpublish', $edition) }}">
                            @csrf
                            <button class="btn-secondary" type="submit">Unpublish edition</button>
                        </form>
                    @endif
                    @if ($edition->test_run_id)
                        <form method="POST" action="{{ route('admin.checkpoint.unpublish', $edition) }}">
                            @csrf
                            <input type="hidden" name="test" value="1">
                            <button class="btn-secondary" type="submit">End test rollout</button>
                        </form>
                    @endif
                </div>
            </div>
            @if ($participants)
                <dl class="flex flex-wrap gap-6">
                    <div><dt>Available</dt><dd class="text-2xl font-bold">{{ $publishedCount }}</dd></div>
                    <div><dt>Opened</dt><dd class="text-2xl font-bold">{{ $participants->opened }}</dd></div>
                    <div><dt>Completed</dt><dd class="text-2xl font-bold">{{ $participants->completed }}</dd></div>
                    <div><dt>Announcement dismissed</dt><dd class="text-2xl font-bold">{{ $participants->dismissed }}</dd></div>
                </dl>
            @endif
            <div class="flex flex-wrap items-end gap-4">
                <form method="POST" action="{{ route('admin.checkpoint.generate', $edition) }}">
                    @csrf
                    <button class="btn-primary" type="submit">{{ $runs->isEmpty() ? 'Queue annual generation' : 'Queue a new annual run' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.checkpoint.generate', $edition) }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <label class="block text-sm font-medium">Selected usernames
                        <input name="test_users" class="form-input mt-1 w-52" autocomplete="off" placeholder="Comma-separated usernames" maxlength="1024" required>
                    </label>
                    <button type="submit" class="btn-secondary">Queue preview / test</button>
                </form>
            </div>
            <p class="text-sm text-[var(--color-on-surface-muted)]">Find usernames in <a class="underline" href="{{ route('admin.users.index') }}">User Access</a>. A test run remains private until you publish it to the selected users.</p>
        </section>

        <section class="md-card space-y-4 p-5" aria-labelledby="checkpoint-runs-title">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xl font-bold" id="checkpoint-runs-title">Generation runs</h2>
                <a class="btn-secondary" href="{{ route('admin.checkpoint.index', ['year' => $year]) }}">Refresh progress</a>
            </div>
            @if ($runs->isEmpty())
                <p class="text-[var(--color-on-surface-muted)]">No runs have been queued for this year.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left">
                            <th scope="col" class="p-2">Run</th><th scope="col" class="p-2">Cutoff</th><th scope="col" class="p-2">Status</th>
                            <th scope="col" class="p-2">Ready</th><th scope="col" class="p-2">Pending</th><th scope="col" class="p-2">Failed</th><th scope="col" class="p-2">Skipped</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($runs as $run)
                                <tr class="border-t border-[var(--color-border)]">
                                    <th scope="row" class="p-2 text-left"><a class="underline" href="{{ route('admin.checkpoint.run', $run) }}">#{{ $run->id }} {{ $run->is_test ? 'Test' : 'Annual' }}</a></th>
                                    <td class="p-2 whitespace-nowrap">{{ $run->configuration['cutoff'] }}</td>
                                    <td class="p-2">{{ $run->status === 'review' ? 'Ready for review' : 'Building' }}</td>
                                    <td class="p-2">{{ $run->ready_count }}</td><td class="p-2">{{ $run->pending_count }}</td>
                                    <td class="p-2">{{ $run->failed_count }}</td><td class="p-2">{{ $run->skipped_count }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    <form method="POST" action="{{ route('admin.checkpoint.save') }}" class="md-card space-y-6 p-5">
        @csrf
        <input type="hidden" name="year" value="{{ $year }}">
        <section class="space-y-4" aria-labelledby="checkpoint-settings-title">
            <h2 id="checkpoint-settings-title" class="text-xl font-bold">{{ $year }} settings</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="block text-sm font-medium">Reporting cutoff
                    <input class="form-input mt-1 w-full" name="cutoff" type="date" min="{{ $year }}-01-01" max="{{ $year }}-12-31" value="{{ old('cutoff', $edition?->cutoff ?? $year.'-12-31') }}" required>
                </label>
                <label class="block text-sm font-medium">Reporting timezone
                    <input class="form-input mt-1 w-full" name="timezone" value="{{ old('timezone', $edition?->timezone ?? config('app.timezone')) }}" required list="checkpoint-timezones">
                    <datalist id="checkpoint-timezones"><option value="Asia/Manila"><option value="UTC"></datalist>
                </label>
                <label class="block text-sm font-medium">Scheduled publication
                    <input class="form-input mt-1 w-full" name="publish_at" type="datetime-local"
                           value="{{ old('publish_at', $edition?->publish_at?->setTimezone($edition->timezone)->format('Y-m-d\TH:i')) }}">
                </label>
            </div>
            <div class="flex flex-wrap gap-5">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $edition?->enabled))> Enable scheduled rollout</label>
                <label><input type="checkbox" name="repeat_annually" value="1" @checked(old('repeat_annually', $edition?->repeat_annually))> Repeat schedule annually</label>
            </div>
            <p class="text-sm text-[var(--color-on-surface-muted)]">Publication uses the reporting timezone. To finalize an interim recap, set the cutoff to December 31 after year-end, generate a new run, and publish the reviewed revision.</p>
        </section>
        <fieldset class="space-y-3">
            <legend class="text-lg font-bold">Audience and activity</legend>
            <div class="flex flex-wrap gap-4">
                @foreach ($roles as $role)
                    <label><input type="checkbox" name="roles[]" value="{{ $role }}" @checked(in_array($role, old('roles', $settings['roles']), true))> {{ $role }}</label>
                @endforeach
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="block text-sm font-medium">Eligible default campaigns
                    <select class="form-input mt-1 w-full" name="campaigns[]" multiple size="3">
                        @foreach ($campaigns as $code => $label)
                            <option value="{{ $code }}" @selected(in_array($code, old('campaigns', $settings['campaigns']), true))>{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="block text-xs text-[var(--color-on-surface-muted)]">Leave empty for all campaigns.</span>
                </label>
                <label class="block text-sm font-medium">Minimum activity for a full recap
                    <input class="form-input mt-1 w-full" type="number" min="1" max="100000" name="minimum_activity" value="{{ old('minimum_activity', $settings['minimum_activity']) }}" required>
                </label>
                <label class="block text-sm font-medium">Login days in a qualifying week
                    <input class="form-input mt-1 w-full" type="number" min="1" max="7" name="days_per_week" value="{{ old('days_per_week', $settings['days_per_week']) }}" required>
                </label>
            </div>
        </fieldset>
        <fieldset>
            <legend class="text-lg font-bold mb-2">Metric sources by role</legend>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($roles as $role)
                    <fieldset class="space-y-1">
                        <legend class="text-sm font-semibold mb-1">{{ $role }}</legend>
                        @foreach ($groups as $key => $label)
                            <label class="block text-sm"><input type="checkbox" name="metrics[{{ $role }}][]" value="{{ $key }}"
                                @checked(in_array($key, old('metrics', $settings['metrics'])[$role] ?? [], true))> {{ $label }}</label>
                        @endforeach
                    </fieldset>
                @endforeach
            </div>
        </fieldset>
        <div class="grid gap-5 md:grid-cols-2">
            @foreach (['achievements' => $achievements, 'personalities' => $personalities] as $type => $rules)
                <fieldset class="space-y-2">
                    <legend class="text-lg font-bold mb-2">{{ $type === 'achievements' ? 'Achievement thresholds' : 'Personality thresholds' }}</legend>
                    @php($units = ['century' => 'items', 'growth' => '% growth', 'consistency' => 'weeks', 'connections' => 'calls', 'operations' => 'items'])
                    @foreach ($rules as $key => $label)
                        <label class="flex items-center justify-between gap-2 text-sm">
                            <span>{{ $label }} <span class="text-[var(--color-on-surface-muted)]">({{ $units[$key] }})</span></span>
                            <input class="form-input w-24" name="{{ $type }}[{{ $key }}]" type="number" min="0" max="100000" value="{{ old($type.'.'.$key, $settings[$type][$key] ?? 0) }}" required>
                        </label>
                    @endforeach
                    <p class="text-xs text-[var(--color-on-surface-muted)]">Set a threshold to 0 to disable that rule.</p>
                </fieldset>
            @endforeach
        </div>
        <details class="space-y-3">
            <summary class="cursor-pointer font-semibold">Achievement thresholds by role</summary>
            <p class="text-xs text-[var(--color-on-surface-muted)]">Leave a field blank to use the edition threshold.</p>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($roles as $role)
                    <fieldset class="space-y-1">
                        <legend class="font-semibold">{{ $role }}</legend>
                        @foreach ($achievements as $key => $label)
                            <label class="flex items-center justify-between gap-2 text-sm">
                                <span>{{ $label }}</span>
                                <input class="form-input w-24" type="number" min="0" max="100000" name="role_achievements[{{ $role }}][{{ $key }}]"
                                       value="{{ old('role_achievements.'.$role.'.'.$key, $settings['role_achievements'][$role][$key] ?? '') }}">
                            </label>
                        @endforeach
                    </fieldset>
                @endforeach
            </div>
        </details>
        <fieldset class="space-y-3">
            <legend class="text-lg font-bold">Brand and performance aura</legend>
            <div class="flex flex-wrap items-end gap-3">
                <label class="text-sm font-medium">Recap name
                    <input class="form-input block mt-1" name="brand" maxlength="40" value="{{ old('brand', $settings['brand']) }}" required>
                </label>
                @foreach ($settings['aura'] as $color)
                    <label class="text-sm font-medium">Color {{ $loop->iteration }}
                        <input class="block mt-1 size-10" name="aura[]" type="color" value="{{ old('aura.'.$loop->index, $color) }}">
                    </label>
                @endforeach
            </div>
        </fieldset>
        <button class="btn-primary" type="submit">Save settings</button>
    </form>
</div>
@endsection
