<?php

namespace App\Services\Telephony;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PDOException;

class VicidialLeadReportService
{
    private const TOUCHED = "COALESCE(leads.called_since_last_reset, '') <> 'N'";

    public function __construct(
        private VicidialHistoricalCallProvider $provider,
        private ReportDispositionSettingsService $dispositionSettings,
    ) {}

    public function report(VicidialCampaignScope $scope, array $report): array
    {
        $filters = $report['filters'];
        $campaigns = $scope->narrowCampaignCodes($filters['campaigns'] ?? null);
        $result = [
            'source_issue' => null,
            'inventory' => null,
            'connected_leads' => null,
            'contact_rate' => null,
            'human_answered_calls' => null,
            'abandoned_calls' => null,
            'abandoned_rate' => null,
            'sales_calls' => null,
            'sales_dispositions' => [],
        ];

        if ($scope->server === null || $campaigns === []) {
            return [...$result, 'source_issue' => 'no_mapped_server'];
        }

        $codes = $this->dispositionSettings->salesDispositionCodes($scope->campaign->id);
        if ($codes !== []) {
            $result = array_replace($result, $this->sales($report, fn ($campaign, $code) => in_array($code, $codes, true)));
        }

        if (blank($scope->server->db_host) || blank($scope->server->db_username)) {
            return [...$result, 'source_issue' => 'database_not_configured'];
        }

        // VICIdial stores call dates as local wall-clock times.
        $timezone = $filters['timezone'];
        $asOf = now($timezone);
        $start = Carbon::parse($report['report_scope']['start'], $timezone)->toDateTimeString();
        $end = Carbon::parse($report['report_scope']['end_exclusive'], $timezone)->min($asOf)->toDateTimeString();

        $issue = null;
        $serverId = $scope->server->getKey();
        $readReport = function (Connection $db) use ($campaigns, $report, $filters, $asOf, $start, $end, $result, $serverId, &$issue): array {
            $db->getPdo();
            $inventory = $this->read($serverId, 'inventory', fn () => $this->inventory($db, $campaigns), $issue);
            if ($inventory !== null) {
                $result['inventory'] = [...$inventory, 'as_of' => $asOf->toIso8601String()];
                $connected = $this->read($serverId, 'agent_connections', fn () => $this->connectedLeads($db, $inventory, $asOf->toDateTimeString()), $issue);
                $result['connected_leads'] = $connected;
                $result['contact_rate'] = $this->rate($connected, $inventory['touched']);
                if ($connected === null) {
                    $issue ??= 'incomplete_agent_history';
                }
            }

            $statuses = $this->read($serverId, 'status_definitions', fn () => $this->statuses($db, $campaigns), $issue);
            if ($statuses !== null) {
                if (blank($filters['ingroups'] ?? null)) {
                    $outcomes = $this->read($serverId, 'outbound_outcomes', fn () => $this->outboundOutcomes($db, $campaigns, $statuses, $start, $end), $issue);
                    $result = array_replace($result, $outcomes ?? []);
                }
                $result = array_replace($result, $this->sales(
                    $report,
                    fn ($campaign, $code) => ($this->status($statuses, $campaign, $code)->sale ?? 'N') === 'Y',
                ));
            }

            return $result;
        };
        $reportResult = $this->read($serverId, 'connection', fn () => $this->provider->withConnection($scope->server, $readReport), $issue) ?? $result;

        return [...$reportResult, 'source_issue' => $issue];
    }

    private function inventory(Connection $db, array $campaigns): array
    {
        $rows = $db->table('vicidial_lists as lists')
            ->leftJoin('vicidial_list as leads', 'leads.list_id', '=', 'lists.list_id')
            ->whereIn('lists.campaign_id', $campaigns)
            ->select('lists.list_id', 'lists.list_name', 'lists.campaign_id', 'lists.active', 'leads.status')
            ->selectRaw('CASE WHEN leads.called_count >= 100 THEN 100 ELSE COALESCE(leads.called_count, 0) END as attempt_count')
            ->selectRaw('COUNT(leads.lead_id) as total')
            ->selectRaw('SUM(CASE WHEN leads.lead_id IS NOT NULL AND '.self::TOUCHED.' THEN 1 ELSE 0 END) as touched')
            ->groupBy('lists.list_id', 'lists.list_name', 'lists.campaign_id', 'lists.active', 'leads.status', 'attempt_count')
            ->orderBy('lists.list_id')->orderBy('leads.status')->orderBy('attempt_count')->get();

        $lists = $rows->groupBy('list_id')->map(function (Collection $rows): array {
            $first = $rows->first();
            $counts = $rows->where('total', '>', 0);
            $statuses = $counts->groupBy(fn (object $row): string => trim((string) $row->status))->map(
                fn (Collection $rows, string|int $status): array => [
                    'code' => (string) $status,
                    'touched' => (int) $rows->sum('touched'),
                    'untouched' => (int) ($rows->sum('total') - $rows->sum('touched')),
                    'attempts' => $rows->map(fn (object $row): array => [
                        'count' => (int) $row->attempt_count,
                        'leads' => (int) $row->total,
                    ])->values()->all(),
                ],
            )->values()->all();

            return [
                'id' => (string) $first->list_id,
                'name' => (string) $first->list_name,
                'campaign' => (string) $first->campaign_id,
                'enabled' => $first->active === 'Y',
                'total' => (int) $rows->sum('total'),
                'touched' => (int) $rows->sum('touched'),
                'untouched' => (int) ($rows->sum('total') - $rows->sum('touched')),
                'statuses' => $statuses,
            ];
        })->values();

        return [
            'total' => $lists->sum('total'),
            'touched' => $lists->sum('touched'),
            'untouched' => $lists->sum('untouched'),
            'active' => $lists->where('enabled', true)->sum('total'),
            'lists' => $lists->all(),
        ];
    }

    private function connectedLeads(Connection $db, array $inventory, string $end): ?int
    {
        $lists = collect($inventory['lists'])->where('touched', '>', 0)->values();
        if ($lists->isEmpty()) {
            return 0;
        }

        $cycleStarts = $db->table('vicidial_admin_log')
            ->where('event_section', 'LISTS')->where('event_date', '<', $end)
            ->whereIn('record_id', $lists->pluck('id')->all())
            ->whereIn('event_code', ['ADMIN RESET LIST', 'ADMIN API RESET LIST', 'ADMIN ADD LIST', 'ADMIN API ADD LIST'])
            ->groupBy('record_id')->selectRaw('record_id, MAX(event_date) as started_at');
        $starts = (clone $cycleStarts)->pluck('started_at', 'record_id');

        if ($starts->count() !== $lists->count()) {
            return null;
        }

        $archiveAgents = $db->getSchemaBuilder()->hasTable('vicidial_agent_log_archive');
        $calls = $this->outboundCalls($db, $lists->pluck('campaign')->unique()->all(), $starts->min(), $end, $db->getSchemaBuilder()->hasTable('vicidial_log_archive'));
        $leads = $db->query()->fromSub($calls, 'calls')
            ->joinSub($cycleStarts, 'cycles', 'cycles.record_id', '=', 'calls.list_id')
            ->join('vicidial_lists as lists', function ($join): void {
                $join->on('lists.list_id', '=', 'calls.list_id')->on('lists.campaign_id', '=', 'calls.campaign_id');
            })
            ->join('vicidial_list as leads', function ($join): void {
                $join->on('leads.lead_id', '=', 'calls.lead_id')->on('leads.list_id', '=', 'calls.list_id');
            })
            ->whereColumn('calls.call_date', '>=', 'cycles.started_at')
            ->whereRaw(self::TOUCHED);
        $loggedCounts = (clone $leads)->groupBy('calls.list_id')
            ->selectRaw('calls.list_id, COUNT(DISTINCT leads.lead_id) as total')->pluck('total', 'list_id');

        foreach ($lists as $list) {
            if ((int) ($loggedCounts[$list['id']] ?? 0) !== $list['touched']) {
                return null;
            }
        }

        return $leads->where(function (Builder $query) use ($archiveAgents): void {
            $query->whereExists($this->agentConnection('vicidial_agent_log'));
            if ($archiveAgents) {
                $query->orWhereExists($this->agentConnection('vicidial_agent_log_archive'));
            }
        })->distinct()->count('leads.lead_id');
    }

    private function agentConnection(string $table): callable
    {
        return static fn (Builder $agent) => $agent->from($table.' as agent')
            ->whereColumn('agent.lead_id', 'calls.lead_id')->whereColumn('agent.uniqueid', 'calls.uniqueid')
            ->whereColumn('agent.campaign_id', 'calls.campaign_id')
            ->where('agent.talk_epoch', '>', 0)->where('agent.talk_sec', '>', 0)
            ->where('agent.user', '<>', '')->whereNotIn('agent.user', ['VDAD', 'VDCL']);
    }

    private function outboundCalls(Connection $db, array $campaigns, string $start, string $end, bool $archive): Builder
    {
        $select = fn (string $table): Builder => $db->table($table.' as log')
            ->select('log.uniqueid', 'log.lead_id', 'log.list_id', 'log.campaign_id', 'log.status', 'log.term_reason', 'log.call_date')
            ->whereIn('log.campaign_id', $campaigns)
            ->where('log.call_date', '>=', $start)->where('log.call_date', '<', $end);
        $calls = $select('vicidial_log');

        if ($archive) {
            $calls->unionAll($select('vicidial_log_archive')->whereNotExists(
                fn (Builder $live) => $live->from('vicidial_log as current_log')->whereColumn('current_log.uniqueid', 'log.uniqueid'),
            ));
        }

        return $calls;
    }

    private function outboundOutcomes(Connection $db, array $campaigns, array $statuses, string $start, string $end): array
    {
        $calls = $this->outboundCalls($db, $campaigns, $start, $end, $db->getSchemaBuilder()->hasTable('vicidial_log_archive'));
        $groups = $db->query()->fromSub($calls, 'calls')
            ->select('campaign_id', 'status', 'term_reason')->selectRaw('COUNT(*) as total')
            ->groupBy('campaign_id', 'status', 'term_reason')->get();
        $answered = 0;
        $abandoned = 0;
        foreach ($groups as $row) {
            $status = $this->status($statuses, $row->campaign_id, $row->status);
            // VICIdial's outbound no-agent branch records QUEUETIMEOUT after a live answer.
            $noAgent = $row->term_reason === 'QUEUETIMEOUT';
            if ($noAgent || ($status->human_answered ?? 'N') === 'Y') {
                $answered += (int) $row->total;
            }
            if ($noAgent) {
                $abandoned += (int) $row->total;
            }
        }

        return [
            'human_answered_calls' => $answered,
            'abandoned_calls' => $abandoned,
            'abandoned_rate' => $this->rate($abandoned, $answered),
        ];
    }

    private function statuses(Connection $db, array $campaigns): array
    {
        $columns = ['status', 'human_answered', 'sale'];

        return [
            'global' => $db->table('vicidial_statuses')->get($columns)->keyBy(fn (object $row) => $this->key($row->status)),
            'campaign' => $db->table('vicidial_campaign_statuses')->whereIn('campaign_id', $campaigns)
                ->get([...$columns, 'campaign_id'])->keyBy(fn (object $row) => $this->key($row->campaign_id).':'.$this->key($row->status)),
        ];
    }

    private function status(array $statuses, string $campaign, ?string $code): ?object
    {
        $code = $this->key($code);

        return $statuses['campaign'][$this->key($campaign).':'.$code] ?? $statuses['global'][$code] ?? null;
    }

    private function sales(array $report, callable $isSale): array
    {
        if ($report['disposition_summary']['total_calls'] === null) {
            return [];
        }

        $sales = [];
        foreach ($report['disposition_rows'] as $row) {
            foreach ($row['metrics'] as $metric) {
                $code = $this->key($metric['label']);
                if ($isSale($row['campaign'], $code)) {
                    $sales[$code] = ($sales[$code] ?? 0) + $metric['value'];
                }
            }
        }
        arsort($sales);

        return [
            'sales_calls' => array_sum($sales),
            'sales_dispositions' => collect($sales)->map(fn (int $count, string|int $code) => ['code' => (string) $code, 'count' => $count])->values()->all(),
        ];
    }

    private function key(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }

    private function rate(?int $count, int $total): ?float
    {
        return $count !== null && $total > 0 ? round(100 * $count / $total, 2) : null;
    }

    private function read(?int $serverId, string $section, callable $operation, ?string &$issue): mixed
    {
        try {
            return $operation();
        } catch (QueryException|PDOException $exception) {
            $driverCode = (int) ($exception->errorInfo[1] ?? $exception->getCode());
            $issue ??= match ($driverCode) {
                1044, 1045, 1130, 1142, 1143, 1227 => 'database_access_denied',
                1049, 1054, 1146 => 'database_schema_unavailable',
                2002, 2003, 2005, 2006, 2013, 2026, 3159 => 'database_connection_failed',
                default => 'database_read_failed',
            };
            Log::warning('VICIdial report source unavailable.', [
                'server_id' => $serverId,
                'section' => $section,
                'sqlstate' => $exception->errorInfo[0] ?? $exception->getCode(),
                'driver_code' => $driverCode,
            ]);

            return null;
        }
    }
}
