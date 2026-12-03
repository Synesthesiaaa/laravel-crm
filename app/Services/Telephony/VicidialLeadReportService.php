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
    public function __construct(
        private VicidialHistoricalCallProvider $provider,
        private ReportDispositionSettingsService $dispositionSettings,
    ) {}

    public function report(VicidialCampaignScope $scope, array $report): array
    {
        $filters = $report['filters'];
        $campaigns = $scope->narrowCampaignCodes($filters['campaigns'] ?? null);
        $inventoryCampaigns = $scope->historicalCampaignCodes();
        $result = [
            'source_issue' => null,
            'inventory' => null,
            'contact_rate' => $report['summary']['contact_rate'] ?? null,
            'abandoned_calls' => $report['summary']['abandoned_calls'] ?? null,
            'abandoned_rate' => $report['summary']['abandoned_rate'] ?? null,
            'sales_calls' => null,
            'sales_dispositions' => [],
        ];

        if ($scope->server === null || $inventoryCampaigns === []) {
            return [...$result, 'source_issue' => 'no_mapped_server'];
        }

        $codes = $this->dispositionSettings->salesDispositionCodes($scope->campaign->id);
        if ($codes !== []) {
            $result = array_replace($result, $this->sales($report, fn ($campaign, $code) => in_array($code, $codes, true)));
        }

        if (blank($scope->server->db_host) || blank($scope->server->db_username)) {
            return [...$result, 'source_issue' => 'database_not_configured'];
        }

        $issue = null;
        $serverId = $scope->server->getKey();
        $readReport = function (Connection $db) use ($campaigns, $inventoryCampaigns, $report, $filters, $result, $serverId, &$issue): array {
            $db->getPdo();
            $asOf = now($filters['timezone']);
            $sourceAsOf = $asOf->copy()->setTimezone(config('vicidial.report_timezone', $filters['timezone']))->toDateTimeString();
            $historySince = config('vicidial.report_lifetime_history_since.'.$serverId);
            if (! is_string($historySince) || ! Carbon::canBeCreatedFromFormat($historySince, 'Y-m-d H:i:s') || $historySince > $sourceAsOf) {
                $historySince = null;
            }

            $inventory = $this->read($serverId, 'lifetime_attempts', fn () => $this->inventory($db, $inventoryCampaigns, $sourceAsOf, $historySince), $issue)
                ?? $this->read($serverId, 'inventory', fn () => $this->inventory($db, $inventoryCampaigns), $issue);
            if ($inventory !== null) {
                $result['inventory'] = [...$inventory, 'campaigns' => $inventoryCampaigns, 'as_of' => $asOf->toIso8601String()];
                if ($inventory['touched'] === null) {
                    $issue ??= 'incomplete_lifetime_history';
                }
            }

            $statuses = $campaigns === [] ? null : $this->read($serverId, 'status_definitions', fn () => $this->statuses($db, $campaigns), $issue);
            if ($statuses !== null) {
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

    private function inventory(Connection $db, array $campaigns, ?string $asOf = null, ?string $historySince = null): array
    {
        $leads = $db->table('vicidial_lists as lists')
            ->leftJoin('vicidial_list as leads', 'leads.list_id', '=', 'lists.list_id')
            ->whereIn('lists.campaign_id', $campaigns)
            ->select('lists.list_id', 'lists.list_name', 'lists.campaign_id', 'lists.active', 'leads.lead_id', 'leads.status')
            ->selectRaw('CASE WHEN leads.called_count >= 100 THEN 100 ELSE COALESCE(leads.called_count, 0) END as attempt_count');

        if ($asOf === null) {
            $leads->selectRaw('NULL as touched');
        } else {
            $live = $this->leadAttempt($db, 'vicidial_log', $asOf);
            $attemptCondition = 'EXISTS ('.$live->toSql().')';
            $bindings = $live->getBindings();
            if ($db->getSchemaBuilder()->hasTable('vicidial_log_archive')) {
                $archive = $this->leadAttempt($db, 'vicidial_log_archive', $asOf);
                $attemptCondition .= ' OR EXISTS ('.$archive->toSql().')';
                $bindings = [...$bindings, ...$archive->getBindings()];
            }
            $leads->selectRaw(
                'CASE WHEN '.$attemptCondition.' THEN 1 WHEN leads.entry_date BETWEEN ? AND ? THEN 0 ELSE NULL END as touched',
                [...$bindings, $historySince, $asOf],
            );
        }

        $group = ['list_id', 'list_name', 'campaign_id', 'active', 'status', 'attempt_count'];
        $rows = $db->query()->fromSub($leads, 'inventory')->select($group)
            ->selectRaw('COUNT(lead_id) as total, SUM(touched) as touched, COUNT(lead_id) - COUNT(touched) as unknown')
            ->groupBy($group)->orderBy('list_id')->orderBy('status')->orderBy('attempt_count')->get();

        $lists = $rows->groupBy('list_id')->map(function (Collection $rows): array {
            $first = $rows->first();
            $counts = $rows->where('total', '>', 0);
            $statuses = $counts->groupBy(fn (object $row): string => trim((string) $row->status))->map(
                fn (Collection $rows, string|int $status): array => [
                    'code' => (string) $status,
                    ...$this->touchCounts($rows),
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
                ...$this->touchCounts($rows),
                'statuses' => $statuses,
            ];
        })->values();

        $enabled = $lists->where('enabled', true);
        $complete = $lists->every(fn (array $list): bool => $list['touched'] !== null);

        return [
            'total' => $lists->sum('total'),
            'touched' => $complete ? $lists->sum('touched') : null,
            'untouched' => $complete ? $lists->sum('untouched') : null,
            'active' => $enabled->sum('total'),
            'active_lists' => $enabled->count(),
            'lists' => $lists->all(),
        ];
    }

    private function leadAttempt(Connection $db, string $table, string $asOf): Builder
    {
        return $db->table($table.' as attempt')->selectRaw('1')
            ->whereColumn('attempt.lead_id', 'leads.lead_id')
            ->whereColumn('attempt.call_date', '>=', 'leads.entry_date')
            ->where('attempt.call_date', '<=', $asOf);
    }

    private function touchCounts(Collection $rows): array
    {
        if ($rows->sum('unknown') > 0) {
            return ['touched' => null, 'untouched' => null];
        }

        $touched = (int) $rows->sum('touched');

        return ['touched' => $touched, 'untouched' => (int) $rows->sum('total') - $touched];
    }

    private function statuses(Connection $db, array $campaigns): array
    {
        $columns = ['status', 'sale'];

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
