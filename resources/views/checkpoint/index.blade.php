@extends('layouts.app')

@section('title', 'Checkpoint')
@section('header-title', 'Checkpoint')

@section('content')
    <div class="mx-auto max-w-3xl space-y-6">
        <header>
            <h1 class="text-3xl font-bold">Your annual Checkpoints</h1>
            <p class="mt-2 text-[var(--color-on-surface-muted)]">Revisit your milestones and the work behind them.</p>
        </header>
        <ul class="space-y-3">
            @forelse ($editions as $edition)
                @php($sameRevision = (int) $edition->engagement_run_id === (int) $edition->run_id)
                <li class="md-card flex items-center justify-between gap-4 p-5">
                    <h2 class="text-2xl font-bold">{{ $edition->year }}</h2>
                    <a href="{{ route('checkpoint.show', $edition->year) }}" aria-label="{{ $edition->year }} Checkpoint"
                       data-no-soft-nav class="btn-primary">
                        {{ $sameRevision && $edition->completed_at ? 'Revisit' : ($sameRevision && $edition->opened_at ? 'Resume' : 'Start') }}
                    </a>
                </li>
            @empty
                <li class="md-card p-5 text-[var(--color-on-surface-muted)]">Your annual recaps will appear here when they’re published.</li>
            @endforelse
        </ul>
        {{ $editions->links() }}
        @if ($tests->isNotEmpty())
            <section aria-labelledby="test-editions" class="space-y-3">
                <h2 id="test-editions" class="text-xl font-bold">Test editions</h2>
                <ul class="space-y-3">
                    @foreach ($tests as $edition)
                        <li class="md-card flex items-center justify-between gap-4 p-5">
                            <span>{{ $edition->year }} Checkpoint test</span>
                            <a href="{{ route('checkpoint.show', ['year' => $edition->year, 'test' => 1]) }}" data-no-soft-nav class="btn-secondary">Open test</a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
@endsection
