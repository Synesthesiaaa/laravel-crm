<?php

namespace App\Services\Telephony;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PDOException;

class VicidialRollingCallReportService
{
    public function __construct(
        private CrmCampaignVicidialScopeResolver $scopeResolver,
        private VicidialHistoricalCallProvider $provider,
        private ReportDispositionSettingsService $settings,
    ) {}

    /** @return array<string, mixed>|null */
    public function report(string $campaign, int $serverId, Carbon $from, Carbon $until): ?array
    {
        if ($serverId === 0) {
            return null;
        }

        $scope = $this->scopeResolver->resolve($campaign);
        $server = $scope->server;
        $codes = $scope->liveCampaignCodes();
        if ($server === null || (int) $server->getKey() !== $serverId || $codes === []
            || blank($server->db_host) || blank($server->db_username)) {
            return null;
        }

        $abandonedCodes = $this->settings->outcomeDispositionCodes($scope->campaign->id)['abandoned'];
        $fallback = array_change_key_case((array) config('vicidial.report_agent_not_available_codes.'.$serverId, []), CASE_UPPER);

        try {
            return $this->provider->withConnection($server, function (Connection $db) use ($serverId, $codes, $from, $until, $abandonedCodes, $fallback): array {
                $db->getReadPdo();
                $bounds = [$from->toDateTimeString(), $until->toDateTimeString()];
                $counts = collect(['vicidial_log', 'vicidial_closer_log'])->flatMap(fn (string $table) => $db->table($table)
                    ->whereIn('campaign_id', $codes)
                    ->where('call_date', '>=', $bounds[0])
                    ->where('call_date', '<', $bounds[1])
                    ->select('campaign_id', 'status')
                    ->selectRaw('COUNT(*) AS total')
                    ->groupBy('campaign_id', 'status')
                    ->get());

                $flags = $counts->isEmpty() ? [] : $this->answerFlags($db, $serverId, $codes, $counts);
                $answered = 0;
                $abandoned = 0;
                $dispositions = [];
                $abandonedByCampaign = [];
                foreach ($counts as $row) {
                    $status = strtoupper(trim((string) $row->status));
                    $code = strtoupper(trim((string) $row->campaign_id));
                    $total = (int) $row->total;
                    if ($status !== '') {
                        $dispositions[$status] = ($dispositions[$status] ?? 0) + $total;
                    }

                    $flag = $flags['campaign'][$code.':'.$status] ?? $flags['global'][$status] ?? null;
                    $answered = match (true) {
                        $answered === null, ! in_array($flag, ['Y', 'N'], true) => null,
                        $flag === 'Y' => $answered + $total,
                        default => $answered,
                    };

                    $matchingCodes = $abandonedByCampaign[$code] ??= $abandonedCodes ?: array_map(
                        fn ($value) => strtoupper(trim((string) $value)),
                        (array) ($fallback[$code] ?? []),
                    );
                    $abandoned = match (true) {
                        $abandoned === null, $matchingCodes === [], $status === '' => null,
                        in_array($status, $matchingCodes, true) => $abandoned + $total,
                        default => $abandoned,
                    };
                }

                $attempts = (int) $counts->sum('total');
                arsort($dispositions);

                return [
                    'calls_initiated' => $attempts,
                    'answered' => $answered,
                    'abandoned' => $abandoned,
                    'answer_rate' => $answered === null ? null : ($attempts === 0 ? 0 : round(100 * $answered / $attempts, 2)),
                    'dispositions' => $dispositions,
                ];
            });
        } catch (QueryException|PDOException $exception) {
            $this->logReadFailure($exception, $serverId, 'rolling_calls');

            return null;
        }
    }

    private function answerFlags(Connection $db, int $serverId, array $codes, Collection $counts): array
    {
        $statuses = $counts->pluck('status')->unique()->values();

        try {
            return [
                'global' => $db->table('vicidial_statuses')->whereIn('status', $statuses)
                    ->pluck('human_answered', 'status')->mapWithKeys(fn ($flag, $status) => [strtoupper(trim((string) $status)) => $flag]),
                'campaign' => $db->table('vicidial_campaign_statuses')->whereIn('campaign_id', $codes)
                    ->whereIn('status', $statuses)->get(['campaign_id', 'status', 'human_answered'])
                    ->mapWithKeys(fn (object $row) => [strtoupper(trim($row->campaign_id)).':'.strtoupper(trim($row->status)) => $row->human_answered]),
            ];
        } catch (QueryException|PDOException $exception) {
            $this->logReadFailure($exception, $serverId, 'rolling_answer_statuses');

            return [];
        }
    }

    private function logReadFailure(PDOException $exception, int $serverId, string $section): void
    {
        Log::warning('VICIdial report source unavailable.', [
            'server_id' => $serverId,
            'section' => $section,
            'sqlstate' => $exception->errorInfo[0] ?? $exception->getCode(),
            'driver_code' => $exception->errorInfo[1] ?? null,
        ]);
    }
}
