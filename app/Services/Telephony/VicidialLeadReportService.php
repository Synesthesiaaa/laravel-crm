<?php

namespace App\Services\Telephony;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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

        $campaignId = $scope->campaign->id;
        $codes = $this->dispositionSettings->salesDispositionCodes($campaignId);
        if ($codes !== []) {
            $result = array_replace($result, $this->sales($report, fn ($campaign, $code) => in_array($code, $codes, true)));
        }

        if (blank($scope->server->db_host) || blank($scope->server->db_username)) {
            return [...$result, 'source_issue' => 'database_not_configured'];
        }

        $issue = null;
        $serverId = $scope->server->getKey();
        $outcomeCodes = $this->dispositionSettings->outcomeDispositionCodes($campaignId);
        $leadGroups = array_fill_keys($outcomeCodes['touched'], 'touched') + array_fill_keys($outcomeCodes['untouched'], 'untouched');
        $inventoryKey = 'vicidial_lead_inventory:'.hash('sha256', serialize([
            $campaignId, $serverId, $scope->server->updated_at, $inventoryCampaigns, $leadGroups,
        ]));
        $readReport = function (Connection $db) use ($campaigns, $inventoryCampaigns, $report, $filters, $result, $leadGroups, $inventoryKey, $serverId, &$issue): array {
            $db->getPdo();
            $inventory = $this->read($serverId, 'inventory', fn () => Cache::remember($inventoryKey, 60, fn () => [
                ...$this->inventory($db, $inventoryCampaigns, $leadGroups),
                'campaigns' => $inventoryCampaigns,
                'as_of' => now('UTC')->toIso8601String(),
            ]), $issue);
            if ($inventory !== null) {
                $inventory['as_of'] = Carbon::parse($inventory['as_of'], $filters['timezone'])->setTimezone($filters['timezone'])->toIso8601String();
                $result['inventory'] = $inventory;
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

    private function inventory(Connection $db, array $campaigns, array $leadGroups): array
    {
        $leads = $db->table('vicidial_lists as lists')
            ->leftJoin('vicidial_list as leads', 'leads.list_id', '=', 'lists.list_id')
            ->whereIn('lists.campaign_id', $campaigns)
            ->select('lists.list_id', 'lists.list_name', 'lists.campaign_id', 'lists.active', 'leads.lead_id')
            ->selectRaw('UPPER(TRIM(leads.status)) as status')
            ->selectRaw('CASE WHEN leads.called_count >= 100 THEN 100 ELSE COALESCE(leads.called_count, 0) END as attempt_count');

        $group = ['list_id', 'list_name', 'campaign_id', 'active', 'status', 'attempt_count'];
        $rows = $db->query()->fromSub($leads, 'inventory')->select($group)
            ->selectRaw('COUNT(lead_id) as total')
            ->groupBy($group)->orderBy('list_id')->orderBy('status')->orderBy('attempt_count')->get();

        $lists = $rows->groupBy('list_id')->map(function (Collection $rows) use ($leadGroups): array {
            $first = $rows->first();
            $statuses = $rows->where('total', '>', 0)->groupBy('status')->map(function (Collection $rows, string|int $status) use ($leadGroups): array {
                $total = (int) $rows->sum('total');
                $group = $leadGroups[$status] ?? 'unclassified';

                return [
                    'code' => (string) $status,
                    'total' => $total,
                    'group' => $group,
                    'touched' => $group === 'touched' ? $total : 0,
                    'untouched' => $group === 'untouched' ? $total : 0,
                    'unclassified' => $group === 'unclassified' ? $total : 0,
                    'attempts' => $rows->map(fn (object $row): array => [
                        'count' => (int) $row->attempt_count,
                        'leads' => (int) $row->total,
                    ])->values()->all(),
                ];
            })->values();

            return [
                'id' => (string) $first->list_id,
                'name' => (string) $first->list_name,
                'campaign' => (string) $first->campaign_id,
                'enabled' => $first->active === 'Y',
                'total' => $statuses->sum('total'),
                'touched' => $statuses->sum('touched'),
                'untouched' => $statuses->sum('untouched'),
                'unclassified' => $statuses->sum('unclassified'),
                'statuses' => $statuses->all(),
            ];
        })->values();

        $enabled = $lists->where('enabled', true);
        $total = $enabled->sum('total');

        return [
            'total' => $total,
            'touched' => $enabled->sum('touched'),
            'untouched' => $enabled->sum('untouched'),
            'unclassified' => $enabled->sum('unclassified'),
            'active' => $total,
            'active_lists' => $enabled->count(),
            'lists' => $lists->all(),
        ];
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
