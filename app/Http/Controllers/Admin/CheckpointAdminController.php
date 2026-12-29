<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Checkpoint;
use App\Models\CheckpointRun;
use App\Models\CheckpointUserSummary;
use App\Models\User;
use App\Services\Checkpoint\CheckpointMetrics;
use App\Services\Checkpoint\CheckpointRollout;
use App\Services\Checkpoint\CheckpointStory;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CheckpointAdminController extends Controller
{
    public function index(Request $request): Response
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $editions = Checkpoint::query()->orderByDesc('year')->get();
        $year = $request->integer('year', $now->year);
        $edition = $editions->firstWhere('year', $year);
        $runs = $edition?->runs()->latest('id')->get()
            ->loadCount([
                'summaries as pending_count' => fn ($query) => $query->where('status', 'pending'),
                'summaries as ready_count' => fn ($query) => $query->where('status', 'ready'),
                'summaries as failed_count' => fn ($query) => $query->where('status', 'failed'),
                'summaries as skipped_count' => fn ($query) => $query->where('status', 'skipped'),
            ]) ?? collect();
        $participants = null;
        $publishedCount = 0;
        if ($edition?->published_run_id) {
            $publishedCount = $runs->firstWhere('id', $edition->published_run_id)?->ready_count ?? 0;
            $participants = DB::table('checkpoint_engagements as engagement')
                ->join('checkpoint_user_summaries as summaries', function ($join) use ($edition): void {
                    $join->on('summaries.user_id', '=', 'engagement.user_id')->where('summaries.checkpoint_run_id', $edition->published_run_id)
                        ->where('summaries.status', 'ready');
                })
                ->where('engagement.checkpoint_id', $edition->id)
                ->selectRaw('COUNT(CASE WHEN engagement.checkpoint_run_id = ? THEN engagement.opened_at END) as opened', [$edition->published_run_id])
                ->selectRaw('COUNT(CASE WHEN engagement.checkpoint_run_id = ? THEN engagement.completed_at END) as completed', [$edition->published_run_id])
                ->selectRaw('COUNT(engagement.dismissed_at) as dismissed')->first();
        }

        return response()->view('checkpoint.admin', [
            'editions' => $editions,
            'edition' => $edition,
            'year' => $year,
            'today' => $now->toDateString(),
            'runs' => $runs,
            'participants' => $participants,
            'publishedCount' => $publishedCount,
            'settings' => $edition?->settings ?? config('checkpoint.defaults'),
            'campaigns' => Campaign::query()->active()->ordered()->pluck('name', 'code'),
            'roles' => User::ROLES,
            'groups' => CheckpointMetrics::GROUPS,
            'achievements' => CheckpointStory::ACHIEVEMENTS,
            'personalities' => CheckpointStory::PERSONALITIES,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request): RedirectResponse
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:'.($now->year + 1)],
            'timezone' => ['required', 'timezone:all'],
            'cutoff' => ['required', 'date_format:Y-m-d'],
            'publish_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'enabled' => ['sometimes', 'boolean'],
            'repeat_annually' => ['sometimes', 'boolean'],
            'roles' => ['required', 'array', 'min:1', 'max:4'],
            'roles.*' => ['required', 'distinct', Rule::in(User::ROLES)],
            'campaigns' => ['sometimes', 'array', 'max:200'],
            'campaigns.*' => ['required', 'distinct', Rule::exists('campaigns', 'code')],
            'minimum_activity' => ['required', 'integer', 'between:1,100000'],
            'days_per_week' => ['required', 'integer', 'between:1,7'],
            'metrics' => ['sometimes', 'array:'.implode(',', User::ROLES)],
            'metrics.*' => ['array', 'max:'.count(CheckpointMetrics::GROUPS)],
            'metrics.*.*' => ['required', Rule::in(array_keys(CheckpointMetrics::GROUPS))],
            'achievements' => ['required', 'array:'.implode(',', array_keys(CheckpointStory::ACHIEVEMENTS))],
            'achievements.*' => ['required', 'integer', 'between:0,100000'],
            'role_achievements' => ['sometimes', 'array:'.implode(',', User::ROLES)],
            'role_achievements.*' => ['array:'.implode(',', array_keys(CheckpointStory::ACHIEVEMENTS))],
            'role_achievements.*.*' => ['nullable', 'integer', 'between:0,100000'],
            'personalities' => ['required', 'array:'.implode(',', array_keys(CheckpointStory::PERSONALITIES))],
            'personalities.*' => ['required', 'integer', 'between:0,100000'],
            'brand' => ['required', 'string', 'max:40'],
            'aura' => ['required', 'array', 'size:3'],
            'aura.*' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        $cutoff = CarbonImmutable::parse($data['cutoff'], $data['timezone']);
        if ($cutoff->year !== (int) $data['year']) {
            throw ValidationException::withMessages(['cutoff' => 'The cutoff must fall within the reporting year.']);
        }
        $publication = empty($data['publish_at']) ? null : CarbonImmutable::parse($data['publish_at'], $data['timezone']);
        if ($publication !== null && ($publication->lessThan($cutoff->addDay()) || $publication->year > $cutoff->year + 1)) {
            throw ValidationException::withMessages(['publish_at' => 'Schedule publication after the cutoff day and before the following year ends.']);
        }
        if ($request->boolean('repeat_annually') && $publication === null) {
            throw ValidationException::withMessages(['publish_at' => 'An annual schedule requires a publication date.']);
        }
        $settings = [
            'roles' => array_values($data['roles']),
            'campaigns' => array_values($data['campaigns'] ?? []),
            'minimum_activity' => (int) $data['minimum_activity'],
            'days_per_week' => (int) $data['days_per_week'],
            'metrics' => array_map(fn ($groups) => array_values(array_unique($groups)), $data['metrics'] ?? []),
            'achievements' => array_map('intval', $data['achievements']),
            'role_achievements' => array_map(
                fn ($values) => array_map('intval', array_filter($values, fn ($value) => $value !== null)),
                $data['role_achievements'] ?? [],
            ),
            'personalities' => array_map('intval', $data['personalities']),
            'brand' => $data['brand'],
            'aura' => array_values($data['aura']),
        ];
        $edition = DB::transaction(function () use ($request, $data, $publication, $settings): Checkpoint {
            $edition = Checkpoint::query()->firstOrCreate(['year' => $data['year']], [
                'cutoff' => $data['cutoff'], 'timezone' => $data['timezone'], 'settings' => $settings,
            ]);
            $edition = Checkpoint::query()->lockForUpdate()->findOrFail($edition->id);
            $edition->update([
                'cutoff' => $data['cutoff'],
                'timezone' => $data['timezone'],
                'publish_at' => $publication?->setTimezone(config('app.timezone')),
                'enabled' => $request->boolean('enabled'),
                'repeat_annually' => $request->boolean('repeat_annually'),
                'settings' => $settings,
            ]);

            return $edition;
        });
        $this->audit($request, $edition, 'settings updated');

        return $this->redirect($edition, 'Checkpoint settings saved.');
    }

    public function generate(Request $request, Checkpoint $checkpoint, CheckpointRollout $rollout): RedirectResponse
    {
        $data = $request->validate([
            'test_users' => ['nullable', 'string', 'max:1024'],
        ]);
        $testUsers = null;
        if (isset($data['test_users'])) {
            $names = array_unique(preg_split('/\s*,\s*/u', trim($data['test_users']), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if ($names === [] || count($names) > 50) {
                throw ValidationException::withMessages(['test_users' => 'Enter up to 50 CRM usernames.']);
            }
            $testUsers = User::query()->whereIn('username', $names)->pluck('id')->all();
            if (count($testUsers) !== count($names)) {
                throw ValidationException::withMessages(['test_users' => 'Every selected username must match an active CRM account.']);
            }
        }
        $run = $rollout->start($checkpoint, $testUsers);
        $this->audit($request, $checkpoint, $testUsers === null ? 'generation queued' : 'test generation queued', $run);

        return $this->redirect($checkpoint, 'Run #'.$run->id.' queued. The scheduler will dispatch generation jobs.');
    }

    public function run(Request $request, CheckpointRun $run): Response
    {
        $data = $request->validate([
            'user' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:pending,ready,failed,skipped'],
        ]);
        $summaries = $run->summaries()->with('user:id,full_name,name,username')
            ->when(isset($data['user']), fn ($query) => $query->where('user_id', $data['user']))
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->select(['id', 'checkpoint_run_id', 'user_id', 'status', 'generated_at', 'failed_at', 'failure_code'])
            ->orderBy('id')->paginate(40)->withQueryString();

        return response()->view('checkpoint.run', compact('run', 'summaries'))->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, CheckpointUserSummary $summary): Response
    {
        abort_unless($summary->status === 'ready' && $summary->user !== null && $summary->snapshot !== null, 404);
        $this->audit($request, $summary->run->checkpoint, 'summary previewed', $summary->run, $summary->user_id);

        return response()->view('checkpoint.story', [
            'snapshot' => $summary->snapshot,
            'name' => $summary->user->full_name ?: $summary->user->name,
            'generatedAt' => $summary->generated_at,
            'chapter' => 0,
            'completed' => false,
            'progressUrl' => null,
            'runId' => $summary->checkpoint_run_id,
            'mode' => 'Super Admin preview',
            'export' => false,
            'exit' => route('admin.checkpoint.run', $summary->run),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function retry(Request $request, CheckpointRun $run, CheckpointRollout $rollout): RedirectResponse
    {
        $rollout->retry($run);
        $this->audit($request, $run->checkpoint, 'retry queued', $run);

        return redirect()->route('admin.checkpoint.run', $run)->with('success', 'Failed summaries returned to the queue.');
    }

    public function publish(Request $request, CheckpointRun $run, CheckpointRollout $rollout): RedirectResponse
    {
        $rollout->publish($run);
        $this->audit($request, $run->checkpoint, $run->is_test ? 'test published' : 'published', $run);

        return $this->redirect($run->checkpoint, $run->is_test ? 'Test edition is available to selected users.' : 'Checkpoint published.');
    }

    public function unpublish(Request $request, Checkpoint $checkpoint, CheckpointRollout $rollout): RedirectResponse
    {
        $test = $request->boolean('test');
        $rollout->unpublish($checkpoint, $test);
        $this->audit($request, $checkpoint, $test ? 'test unpublished' : 'unpublished');

        return $this->redirect($checkpoint, 'Checkpoint access withdrawn.');
    }

    private function redirect(Checkpoint $edition, string $message): RedirectResponse
    {
        return redirect()->route('admin.checkpoint.index', ['year' => $edition->year])->with('success', $message);
    }

    private function audit(Request $request, Checkpoint $edition, string $event, ?CheckpointRun $run = null, ?int $user = null): void
    {
        activity('checkpoint')->causedBy($request->user())->performedOn($edition)
            ->withProperties(['year' => $edition->year, 'run_id' => $run?->id, 'user_id' => $user])
            ->log($event);
    }
}
