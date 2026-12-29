@php($checkpointAnnouncement = auth()->check() ? app(\App\Services\Checkpoint\CheckpointAccess::class)->announcement(auth()->user()) : null)
@if ($checkpointAnnouncement)
    @php($checkpointUrl = route('checkpoint.show', $checkpointAnnouncement->year))
    <section class="md-card p-5 flex flex-wrap items-center justify-between gap-4" aria-labelledby="checkpoint-banner-title">
        <div>
            <h2 id="checkpoint-banner-title" class="text-xl font-bold">Your {{ $checkpointAnnouncement->year }} Checkpoint has arrived!</h2>
            <p class="mt-1 text-sm text-[var(--color-on-surface-muted)]">Explore the story behind your year in the CRM.</p>
        </div>
        <a href="{{ $checkpointUrl }}" data-no-soft-nav class="btn-primary">
            {{ (int) $checkpointAnnouncement->engagement_run_id === (int) $checkpointAnnouncement->run_id && $checkpointAnnouncement->opened_at ? 'Continue to Checkpoint' : 'Open Checkpoint' }}
        </a>
    </section>
    @if (!$checkpointAnnouncement->opened_at && !$checkpointAnnouncement->dismissed_at)
        <dialog class="md-card w-[min(92vw,30rem)] m-auto p-6 text-[var(--color-on-surface)] backdrop:bg-black/60"
                aria-labelledby="checkpoint-announcement-title" x-data
                x-init="$nextTick(() => { if (!$el.open && !$store.modal.open) $el.showModal() })"
                @cancel.prevent="$refs.checkpointDismiss.requestSubmit()">
            <h2 id="checkpoint-announcement-title" class="text-2xl font-bold">Your {{ $checkpointAnnouncement->year }} Checkpoint has arrived!</h2>
            <p class="mt-3 text-[var(--color-on-surface-muted)]">Your hard work, milestones, and achievements deserve to be celebrated. Discover the story of your year.</p>
            <div class="mt-6 flex flex-wrap gap-3">
                <a href="{{ $checkpointUrl }}" data-no-soft-nav class="btn-primary">Discover your year</a>
                <form method="POST" action="{{ route('checkpoint.dismiss', $checkpointAnnouncement->year) }}" x-ref="checkpointDismiss">
                    @csrf
                    <button type="submit" class="btn-secondary">Maybe later</button>
                </form>
            </div>
        </dialog>
    @endif
@endif
