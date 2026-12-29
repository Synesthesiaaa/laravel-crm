<?php

namespace App\Http\Controllers;

use App\Services\Checkpoint\CheckpointAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckpointController extends Controller
{
    public function index(Request $request, CheckpointAccess $access): Response
    {
        return response()->view('checkpoint.index', [
            'editions' => $access->available($request->user())->orderByDesc('editions.year')->paginate(12),
            'tests' => $access->available($request->user(), true)->orderByDesc('editions.year')->limit(12)->get(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $year, CheckpointAccess $access): Response
    {
        $test = $request->boolean('test');
        [$entry, $summary] = $access->snapshot($request->user(), $year, $test);
        $sameRevision = (int) $entry->engagement_run_id === (int) $entry->run_id;

        return response()->view('checkpoint.story', [
            'snapshot' => $summary->snapshot,
            'name' => $request->user()->full_name ?: $request->user()->name,
            'generatedAt' => $summary->generated_at,
            'chapter' => ! $test && $sameRevision ? (int) $entry->chapter : 0,
            'completed' => ! $test && $sameRevision && $entry->completed_at !== null,
            'progressUrl' => $test ? null : route('checkpoint.progress', $year),
            'runId' => (int) $entry->run_id,
            'mode' => $test ? 'Test edition' : null,
            'export' => true,
            'exit' => route('checkpoint.index'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function progress(Request $request, int $year, CheckpointAccess $access): Response
    {
        $data = $request->validate([
            'event' => ['required', 'in:start,progress,complete'],
            'chapter' => ['required', 'integer', 'min:0'],
            'run' => ['required', 'integer', 'min:1'],
        ]);
        $entry = $access->entry($request->user(), $year);
        abort_unless((int) $entry->run_id === (int) $data['run'], 409);
        $last = $entry->chapter_count - 1;
        abort_if($data['chapter'] > $last || ($data['event'] === 'complete' && $data['chapter'] !== $last), 422);
        $access->record($request->user(), $entry, $data['event'], (int) $data['chapter']);

        return response()->noContent();
    }

    public function dismiss(Request $request, int $year, CheckpointAccess $access): RedirectResponse
    {
        $entry = $access->entry($request->user(), $year);
        $access->record($request->user(), $entry, 'dismiss', 0);

        return redirect()->route('dashboard');
    }
}
