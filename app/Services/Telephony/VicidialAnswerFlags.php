<?php

namespace App\Services\Telephony;

use Illuminate\Database\Connection;

class VicidialAnswerFlags
{
    public static function load(Connection $connection, array $campaigns, ?array $statuses = null): array
    {
        $global = $connection->table('vicidial_statuses');
        $scoped = $connection->table('vicidial_campaign_statuses')->whereIn('campaign_id', $campaigns);
        if ($statuses !== null) {
            $global->whereIn('status', $statuses);
            $scoped->whereIn('status', $statuses);
        }

        return [
            'global' => $global->pluck('human_answered', 'status')
                ->mapWithKeys(fn ($flag, $status) => [strtoupper(trim((string) $status)) => $flag])->all(),
            'campaign' => $scoped->get(['campaign_id', 'status', 'human_answered'])
                ->mapWithKeys(fn ($row) => [strtoupper(trim($row->campaign_id)).':'.strtoupper(trim($row->status)) => $row->human_answered])->all(),
        ];
    }

    public static function answered(array $flags, string $campaign, string $status): ?bool
    {
        $status = strtoupper(trim($status));
        $campaign = strtoupper(trim($campaign));

        return match ($flags['campaign'][$campaign.':'.$status] ?? $flags['global'][$status] ?? null) {
            'Y' => true,
            'N' => false,
            default => null,
        };
    }
}
