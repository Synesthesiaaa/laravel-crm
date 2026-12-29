@extends('layouts.app')

@section('title', 'Checkpoint run '.$run->id)
@section('header-title', 'CRM Checkpoint')

@section('content')
<div class="mx-auto max-w-5xl space-y-5">
    <header>
        <a class="underline" href="{{ route('admin.checkpoint.index', ['year' => $run->configuration['year']]) }}">All runs for {{ $run->configuration['year'] }}</a>
        <h1 class="mt-2 text-3xl font-bold">{{ $run->is_test ? 'Test' : 'Annual' }} run #{{ $run->id }}</h1>
        <p class="mt-2 text-sm text-[var(--color-on-surface-muted)]">
            {{ $run->status === 'review' ? 'Ready for review' : 'Building' }} ·
            Reporting cutoff {{ $run->configuration['cutoff'] }} · {{ $run->configuration['timezone'] }} ·
            Metric version {{ $run->configuration['version'] }}
        </p>
    </header>
    @if (session('success'))<p role="status" class="md-card p-4">{{ session('success') }}</p>@endif
    @include('components.validation-errors')
    <section class="md-card space-y-4 p-5" aria-label="Run actions and user summaries">
        <div class="flex flex-wrap items-end gap-3">
            <form method="GET" action="{{ route('admin.checkpoint.run', $run) }}" class="flex flex-wrap items-end gap-2">
                <label class="text-sm font-medium">CRM user ID
                    <input class="form-input mt-1 block w-28" type="number" min="1" name="user" value="{{ request('user') }}">
                </label>
                <label class="text-sm font-medium">Summary status
                    <select class="form-input mt-1 block" name="status">
                        <option value="">All statuses</option>
                        @foreach (['pending', 'ready', 'failed', 'skipped'] as $status)
                            <option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="btn-secondary" type="submit">Apply filters</button>
            </form>
            @if ($run->status === 'review')
                <form method="POST" action="{{ route('admin.checkpoint.retry', $run) }}">
                    @csrf
                    <button class="btn-secondary" type="submit">Retry failures</button>
                </form>
                <form method="POST" action="{{ route('admin.checkpoint.publish', $run) }}">
                    @csrf
                    <button class="btn-primary" type="submit">{{ $run->is_test ? 'Publish to selected users' : 'Publish annual edition' }}</button>
                </form>
            @endif
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left"><th scope="col" class="p-2">User</th><th scope="col" class="p-2">Status</th><th scope="col" class="p-2">Generated</th><th scope="col" class="p-2">Review</th></tr>
                </thead>
                <tbody>
                @forelse ($summaries as $summary)
                    <tr class="border-t border-[var(--color-border)]">
                        <th scope="row" class="p-2 text-left">#{{ $summary->user_id }} {{ $summary->user?->full_name ?: $summary->user?->username }}</th>
                        <td class="p-2">{{ ucfirst($summary->status) }}</td>
                        <td class="p-2">{{ $summary->generated_at?->format('M j, Y H:i') ?? '—' }}</td>
                        <td class="p-2">
                            @if ($summary->status === 'ready' && $summary->user)
                                <a class="underline" data-no-soft-nav href="{{ route('admin.checkpoint.preview', $summary) }}" aria-label="Preview user {{ $summary->user_id }}">Preview</a>
                            @elseif ($summary->status === 'failed')
                                {{ $summary->failure_code ?? 'Job failed' }} · See worker logs
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-4 text-[var(--color-on-surface-muted)]">No user summaries match.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $summaries->links() }}
    </section>
</div>
@endsection
