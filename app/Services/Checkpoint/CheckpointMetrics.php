<?php

namespace App\Services\Checkpoint;

use App\Models\LeadImport;
use App\Models\User;
use App\Services\DashboardStatsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CheckpointMetrics
{
    public const VERSION = 1;

    public const GROUPS = [
        'calls' => 'VICIdial call history',
        'attendance' => 'CRM attendance',
        'captures' => 'Agent form captures',
        'imports' => 'Completed lead imports',
        'email' => 'Completed email campaigns',
        'sales' => 'User-linked CRM sales forms',
    ];

    public function __construct(private DashboardStatsService $dashboard) {}

    public function forUser(User $user, array $run): array
    {
        $zone = $run['timezone'];
        $storageZone = $run['storage_timezone'];
        $start = CarbonImmutable::create($run['year'], 1, 1, 0, 0, 0, $zone);
        $account = $user->created_at?->toImmutable()->setTimezone($zone);
        $from = $account && $account->greaterThan($start) ? $account : $start;
        $until = CarbonImmutable::parse($run['until'])->setTimezone($zone);
        $metrics = $series = $coverage = [];

        if ($from->lessThan($until)) {
            foreach ($run['settings']['metrics'][$user->role] ?? [] as $group) {
                [$groupMetrics, $groupSeries, $note] = match ($group) {
                    'calls' => $this->calls($user, $from, $until, $run['telephony_timezone']),
                    'attendance' => $this->attendance($user, $from, $until, $storageZone, $run['settings']['days_per_week']),
                    'captures' => $this->countSeries('agent_capture_records', 'user_id', 'created_at', 'captures', 'Form captures', $user, $from, $until, $storageZone),
                    'imports' => $this->countSeries('lead_imports', 'uploaded_by_user_id', 'finished_at', 'imports', 'Completed lead imports', $user, $from, $until, $storageZone, ['status' => LeadImport::STATUS_COMPLETED], 'imported_count', 'leads_imported', 'Leads imported'),
                    'email' => $this->countSeries('email_campaigns', 'created_by_user_id', 'completed_at', 'email', 'Completed email campaigns', $user, $from, $until, $storageZone, ['status' => 'completed'], 'sent_count', 'email_sent', 'Recorded email sends'),
                    'sales' => $this->sales($user, $from, $until, $storageZone, $run['sales_sources'] ?? []),
                };
                $metrics += $groupMetrics;
                $series += $groupSeries;
                if ($note !== null) {
                    $coverage[] = $note;
                }
            }
        }

        return [
            'metrics' => $metrics,
            'series' => $series,
            'coverage' => $coverage,
            'period' => [
                'from' => $from->toIso8601String(),
                'until_exclusive' => $until->toIso8601String(),
                'cutoff' => min($run['cutoff'], $until->toDateString()),
                'timezone' => $zone,
                'full_months' => $this->fullMonths($from, $until),
            ],
        ];
    }

    private function calls(User $user, CarbonImmutable $from, CarbonImmutable $until, string $zone): array
    {
        $fields = ['vicidial_server_id', 'source_table', 'source_unique_id', 'direction', 'crm_campaign_id', 'talk_seconds', 'human_answered'];
        $dated = $this->range('telephony_call_histories', 'crm_user_id', 'call_date', $user, $from, $until, $zone)
            ->select($fields)->addSelect('call_date as occurred');
        $legacy = $this->range('telephony_call_histories', 'crm_user_id', 'call_started_at', $user, $from, $until, $zone)
            ->whereNull('call_date')->select($fields)->addSelect('call_started_at as occurred');
        $observations = DB::query()->fromSub($dated->unionAll($legacy), 'observed_calls')
            ->selectRaw('MIN(occurred) as occurred_at, MIN(direction) as direction, MAX(direction) as last_direction')
            ->selectRaw('MIN(talk_seconds) as min_talk, MAX(talk_seconds) as talk')
            ->selectRaw('MIN(human_answered) as min_answer, MAX(human_answered) as max_answer')
            ->selectRaw('MIN(crm_campaign_id) as min_campaign, MAX(crm_campaign_id) as max_campaign')
            ->groupBy('vicidial_server_id', 'source_table', 'source_unique_id');
        $calls = DB::query()->fromSub($observations, 'observations');
        [$month, $bindings] = $this->monthExpression('occurred_at', $from, $until, $zone);
        $rows = $calls->selectRaw("$month as month, COUNT(*) as total", $bindings)
            ->selectRaw("SUM(CASE WHEN direction = 'INBOUND' AND direction = last_direction THEN 1 ELSE 0 END) as inbound")
            ->selectRaw("SUM(CASE WHEN direction = 'OUTBOUND' AND direction = last_direction THEN 1 ELSE 0 END) as outbound")
            ->selectRaw('SUM(CASE WHEN min_talk = talk THEN talk END) as talk')
            ->selectRaw('SUM(CASE WHEN min_talk = talk THEN 1 ELSE 0 END) as timed')
            ->selectRaw('SUM(CASE WHEN min_answer = max_answer THEN max_answer END) as answered')
            ->selectRaw('SUM(CASE WHEN min_answer = max_answer THEN 1 ELSE 0 END) as classified')
            ->groupBy('month')->orderBy('month')->get();

        if ($rows->isEmpty()) {
            return [[], [], null];
        }

        $total = (int) $rows->sum('total');
        $metrics = ['calls' => $this->metric('Recorded calls', $total, 'calls')];
        if ($rows->sum('inbound') + $rows->sum('outbound') === $total) {
            $metrics['inbound'] = $this->metric('Inbound calls', (int) $rows->sum('inbound'), 'calls');
            $metrics['outbound'] = $this->metric('Outbound calls', (int) $rows->sum('outbound'), 'calls');
        }
        if ((int) $rows->sum('timed') === $total) {
            $metrics['talk_hours'] = $this->metric('Recorded talk time', round($rows->sum('talk') / 3600, 1), 'calls', 'hours');
        }
        if ((int) $rows->sum('classified') === $total) {
            $answered = (int) $rows->sum('answered');
            $metrics['answered'] = $this->metric('Human-answered calls', $answered, 'calls');
            $metrics['answer_rate'] = $this->metric('Answer rate', round(100 * $answered / $total, 2), 'calls', '%');
            $metrics['answer_rate']['definition'] = 'Human-answered call records divided by all recorded calls in the recap.';
        }

        $campaignCount = DB::query()->fromSub($observations, 'observations')
            ->whereColumn('min_campaign', 'max_campaign')->distinct()->count('min_campaign');
        if ($campaignCount > 0) {
            $metrics['campaigns'] = $this->metric('CRM campaigns in call history', $campaignCount, 'calls');
        }

        return [$metrics, ['calls' => $rows->pluck('total', 'month')->map(fn ($count) => (int) $count)->all()],
            'Call totals reflect synchronized, user-linked VICIdial records. Source coverage can vary by campaign and date.'];
    }

    private function sales(User $user, CarbonImmutable $from, CarbonImmutable $until, string $zone, array $sources): array
    {
        $activity = $this->range('crm_call_history', 'user_id', 'created_at', $user, $from, $until, $zone)
            ->where('status', 'RECORDED')->where('record_id', '>', 0);
        $observed = (clone $activity)->select('campaign_code', 'form_type')->distinct()->get();
        $months = $seen = [];
        $total = 0;
        $byTable = [];

        foreach ($observed as $form) {
            foreach ($sources[$form->campaign_code][$form->form_type] ?? [] as $source) {
                $byTable[$source['table']][] = [$form, $source];
            }
        }
        foreach ($byTable as $table => $matches) {
            $shared = count($matches) > 1;
            foreach ($matches as [$form, $source]) {
                $records = DB::table($table)
                    ->where('created_at', '>=', $from->setTimezone($zone)->toDateTimeString())
                    ->where('created_at', '<', $until->setTimezone($zone)->toDateTimeString())
                    ->whereIn('id', (clone $activity)->select('record_id')->where('campaign_code', $form->campaign_code)->where('form_type', $form->form_type))
                    ->whereNotExists(function (Builder $imports) use ($form, $table): void {
                        $imports->selectRaw('1')->from('lead_import_rows as receipt')
                            ->join('lead_imports as import', 'import.id', '=', 'receipt.lead_import_id')
                            ->where('import.campaign_code', $form->campaign_code)->where('import.form_type', $form->form_type)
                            ->whereColumn('receipt.record_id', $table.'.id');
                    });

                foreach ($records->select($source['select'])->lazyById(500) as $row) {
                    $id = $row->id;
                    if (! $shared || ! array_key_exists($id, $seen)) {
                        $total++;
                    }
                    $month = CarbonImmutable::parse($row->created_at, $zone)->setTimezone($from->timezone)->format('Y-m');
                    $months[$month] ??= 0;
                    $sale = ! ($seen[$id] ?? false) && $this->dashboard->isSaleSubmission($row, $source);
                    if ($shared) {
                        $seen[$id] = ($seen[$id] ?? false) || $sale;
                    }
                    if (! $sale) {
                        continue;
                    }
                    $months[$month]++;
                }
            }
            $seen = [];
        }

        if ($total === 0) {
            return [[], [], null];
        }
        ksort($months);
        $sales = array_sum($months);

        return [[
            'sales' => $this->metric('Recorded sales submissions', $sales, 'sales'),
        ], ['sales' => $months],
            'Sales apply the CRM dashboard rules saved for this run to user-linked form submissions. Identifiable CSV imports are excluded.'];
    }

    private function attendance(User $user, CarbonImmutable $from, CarbonImmutable $until, string $zone, int $daysPerWeek): array
    {
        $query = $this->range('attendance_logs', 'user_id', 'event_time', $user, $from, $until, $zone)
            ->where('event_type', 'login');
        $dates = $zone === $from->timezoneName
            ? $query->selectRaw('DISTINCT DATE(event_time) as day')->pluck('day')->all()
            : $query->select('id', 'event_time')->lazyById(1000)
                ->map(fn ($row) => CarbonImmutable::parse($row->event_time, $zone)->setTimezone($from->timezone)->toDateString())
                ->unique()->values()->all();
        if ($dates === []) {
            return [[], [], null];
        }

        $months = $weeks = [];
        foreach ($dates as $date) {
            $day = CarbonImmutable::parse($date, $from->timezone);
            $month = $day->format('Y-m');
            $months[$month] = ($months[$month] ?? 0) + 1;
            $week = $day->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            $weeks[$week] = ($weeks[$week] ?? 0) + 1;
        }
        ksort($months);

        $first = $from->startOfWeek(CarbonImmutable::MONDAY);
        $first = $first->lessThan($from) ? $first->addWeek() : $first;
        $longest = $current = $eligibleWeeks = 0;
        for ($week = $first; $week->addWeek()->lessThanOrEqualTo($until); $week = $week->addWeek()) {
            $eligibleWeeks++;
            $current = ($weeks[$week->toDateString()] ?? 0) >= $daysPerWeek ? $current + 1 : 0;
            $longest = max($current, $longest);
        }
        $metrics = ['attendance' => $this->metric('Days with a CRM login', count($dates), 'attendance')];
        if ($eligibleWeeks > 0) {
            $metrics['streak'] = $this->metric('Longest login streak', $longest, 'attendance', 'weeks');
            $metrics['streak']['definition'] = 'Consecutive complete weeks with at least '.$daysPerWeek.' CRM login days per week.';
        }

        return [$metrics, ['attendance' => $months], 'Attendance reflects days with recorded CRM sign-ins.'];
    }

    private function countSeries(
        string $table, string $owner, string $date, string $key, string $label,
        User $user, CarbonImmutable $from, CarbonImmutable $until, string $zone,
        array $where = [], ?string $sumColumn = null, ?string $sumKey = null, ?string $sumLabel = null,
    ): array {
        [$month, $bindings] = $this->monthExpression($date, $from, $until, $zone);
        $query = $this->range($table, $owner, $date, $user, $from, $until, $zone)
            ->where($where)->selectRaw("$month as month, COUNT(*) as total", $bindings);
        if ($sumColumn !== null) {
            $query->selectRaw("SUM($sumColumn) as subtotal, COUNT($sumColumn) as covered");
        }
        $rows = $query->groupBy('month')->orderBy('month')->get();
        if ($rows->isEmpty()) {
            return [[], [], null];
        }

        $total = (int) $rows->sum('total');
        $metrics = [$key => $this->metric($label, $total, $key)];
        $series = [$key => $rows->pluck('total', 'month')->map(fn ($count) => (int) $count)->all()];
        if ($sumKey !== null && (int) $rows->sum('covered') === $total) {
            $metrics[$sumKey] = $this->metric((string) $sumLabel, (int) $rows->sum('subtotal'), $key);
        }

        return [$metrics, $series, null];
    }

    private function range(string $table, string $owner, string $date, User $user, CarbonImmutable $from, CarbonImmutable $until, string $zone): Builder
    {
        return DB::table($table)->where($owner, $user->id)
            ->where($date, '>=', $from->setTimezone($zone)->toDateTimeString())
            ->where($date, '<', $until->setTimezone($zone)->toDateTimeString());
    }

    private function monthExpression(string $column, CarbonImmutable $from, CarbonImmutable $until, string $zone): array
    {
        if ($from->timezoneName === $zone) {
            return ["SUBSTR($column, 1, 7)", []];
        }

        $clauses = $bindings = [];
        for ($month = $from->startOfMonth(); $month->lessThan($until); $month = $month->addMonth()) {
            $clauses[] = "WHEN $column < ? THEN ?";
            $bindings[] = $month->addMonth()->setTimezone($zone)->toDateTimeString();
            $bindings[] = $month->format('Y-m');
        }

        return ['CASE '.implode(' ', $clauses).' END', $bindings];
    }

    private function fullMonths(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $months = [];
        $first = $from->startOfMonth();
        $first = $first->lessThan($from) ? $first->addMonth() : $first;
        for ($month = $first; $month->addMonth()->lessThanOrEqualTo($until); $month = $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        return $months;
    }

    private function metric(string $label, int|float $value, string $group, ?string $unit = null): array
    {
        return ['label' => $label, 'value' => $value, 'unit' => $unit, 'source' => self::GROUPS[$group]];
    }
}
