<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignVicidialMapping;
use App\Models\VicidialServer;
use App\Services\Telephony\ReportDispositionSettingsService;
use App\Services\Telephony\VicidialCampaignScope;
use App\Services\Telephony\VicidialHistoricalCallProvider;
use App\Services\Telephony\VicidialLeadReportService;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

class VicidialLeadReportServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_classifies_current_statuses_and_counts_leads_inside_enabled_lists(): void
    {
        $this->travelTo(Carbon::parse('2026-08-15 10:00:00', 'Asia/Manila'));
        $db = $this->source();
        $service = $this->service($db);
        $scope = $this->scope();
        app(ReportDispositionSettingsService::class)->update(false, '', [$scope->campaign->id => 'CUSTOM']);
        $input = $this->report();
        $input['filters']['campaigns'] = 'CAMP_A';
        $input['disposition_rows'] = [$input['disposition_rows'][0]];
        $report = $service->report($scope, $input);

        $this->assertSame(4, $report['inventory']['total']);
        $this->assertSame(0, $report['inventory']['touched']);
        $this->assertSame(2, $report['inventory']['untouched']);
        $this->assertSame(2, $report['inventory']['unclassified']);
        $this->assertSame(4, $report['inventory']['active']);
        $this->assertSame(2, $report['inventory']['active_lists']);
        $this->assertSame(['CAMP_A', 'CAMP_B'], $report['inventory']['campaigns']);
        $this->assertSame(['101', '102', '103'], array_column($report['inventory']['lists'], 'id'));
        $this->assertSame(0, $report['inventory']['lists'][2]['total']);
        $this->assertSame(
            [['count' => 100, 'leads' => 1]],
            collect($report['inventory']['lists'][0]['statuses'])->firstWhere('code', 'NA')['attempts'],
        );
        $this->assertSame(1, $report['inventory']['lists'][1]['untouched']);
        $this->assertSame(3, $report['sales_calls']);
        $this->assertSame([['code' => 'CUSTOM', 'count' => 3]], $report['sales_dispositions']);

        $db->getSchemaBuilder()->drop('vicidial_log');
        $db->getSchemaBuilder()->drop('vicidial_log_archive');
        app(ReportDispositionSettingsService::class)->update(false, '', [], [$scope->campaign->id => [
            'touched' => 'custom, na',
            'untouched' => 'new',
            'abandoned' => '',
        ]]);
        $withoutLog = $service->report($scope, $input);
        $this->assertNull($withoutLog['source_issue']);
        $this->assertSame(4, $withoutLog['inventory']['total']);
        $this->assertSame(2, $withoutLog['inventory']['touched']);
        $this->assertSame(2, $withoutLog['inventory']['untouched']);
        $this->assertSame(0, $withoutLog['inventory']['unclassified']);
        $new = collect($withoutLog['inventory']['lists'][0]['statuses'])->firstWhere('code', 'NEW');
        $this->assertSame(2, $new['total']);
        $this->assertSame(2, $new['untouched']);
        $this->assertSame(0, $new['touched']);

        $db->table('vicidial_list')->delete();
        $this->travel(10)->seconds();
        $input['filters']['campaigns'] = 'CAMP_B';
        $input['filters']['timezone'] = 'UTC';
        $cached = $service->report($scope, $input);
        $this->assertSame(4, $cached['inventory']['total']);
        $this->assertSame('2026-08-15T02:00:00+00:00', $cached['inventory']['as_of']);

        $this->travel(51)->seconds();
        $empty = $service->report($scope, $input);
        $this->assertSame(0, $empty['inventory']['total']);
        $this->assertSame(0, $empty['inventory']['touched']);
        $this->assertSame(0, $empty['inventory']['untouched']);
        $this->assertSame(2, $empty['inventory']['active_lists']);
        $this->assertSame('2026-08-15T02:01:01+00:00', $empty['inventory']['as_of']);
    }

    public function test_sales_can_use_confirmed_codes_when_the_mapped_database_is_unreachable(): void
    {
        $scope = $this->scope();
        $settings = app(ReportDispositionSettingsService::class);
        $settings->update(false, '', [$scope->campaign->id => 'custom']);
        $provider = new class extends VicidialHistoricalCallProvider
        {
            public function withConnection(VicidialServer $server, callable $read): mixed
            {
                throw new PDOException('Database connection refused', 2002);
            }
        };

        $report = (new VicidialLeadReportService($provider, $settings))->report($scope, $this->report());

        $this->assertSame('database_connection_failed', $report['source_issue']);
        $this->assertSame(8, $report['sales_calls']);
        $this->assertNull($report['inventory']);
        $this->assertNull($report['contact_rate']);
        $this->assertNull($report['abandoned_rate']);
    }

    private function service(Connection $db): VicidialLeadReportService
    {
        $provider = new class($db) extends VicidialHistoricalCallProvider
        {
            public function __construct(private Connection $db) {}

            protected function makeConnection(VicidialServer $server): Connection
            {
                return $this->db;
            }

            protected function disconnect(Connection $connection): void {}
        };

        return new VicidialLeadReportService($provider, app(ReportDispositionSettingsService::class));
    }

    private function scope(): VicidialCampaignScope
    {
        return new VicidialCampaignScope(
            Campaign::factory()->create(['code' => 'crm']),
            (new VicidialServer(['db_host' => 'fixture', 'db_username' => 'fixture']))->forceFill(['id' => 77]),
            collect(['CAMP_A', 'CAMP_B'])->map(fn ($campaign) => new CampaignVicidialMapping([
                'vicidial_campaign_code' => $campaign,
                'is_enabled' => true,
                'status' => CampaignVicidialMapping::STATUS_ACTIVE,
            ])),
        );
    }

    private function report(): array
    {
        return [
            'filters' => ['campaigns' => 'CAMP_A|CAMP_B|OTHER', 'timezone' => 'Asia/Manila'],
            'report_scope' => ['start' => '2026-08-14T00:00:00+08:00', 'end_exclusive' => '2026-08-15T00:00:00+08:00'],
            'disposition_summary' => ['total_calls' => 8],
            'disposition_rows' => [
                ['campaign' => 'CAMP_A', 'metrics' => [['label' => 'CUSTOM', 'value' => 3]]],
                ['campaign' => 'CAMP_B', 'metrics' => [['label' => 'CUSTOM', 'value' => 5]]],
            ],
        ];
    }

    private function source(): Connection
    {
        $db = DB::build(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->unprepared(<<<'SQL'
            CREATE TABLE vicidial_lists (list_id INTEGER PRIMARY KEY, list_name TEXT, campaign_id TEXT, active TEXT);
            CREATE TABLE vicidial_list (lead_id INTEGER PRIMARY KEY, list_id INTEGER, status TEXT, called_count INTEGER, called_since_last_reset TEXT, entry_date TEXT DEFAULT '2026-08-01 00:00:00');
            CREATE TABLE vicidial_log (uniqueid TEXT PRIMARY KEY, lead_id INTEGER, list_id INTEGER, campaign_id TEXT, status TEXT, term_reason TEXT, call_date TEXT);
            CREATE TABLE vicidial_log_archive AS SELECT * FROM vicidial_log;
            CREATE TABLE vicidial_agent_log (uniqueid TEXT, lead_id INTEGER, campaign_id TEXT, user TEXT, talk_epoch INTEGER, talk_sec INTEGER);
            CREATE TABLE vicidial_agent_log_archive AS SELECT * FROM vicidial_agent_log;
            CREATE TABLE vicidial_admin_log (record_id TEXT, event_section TEXT, event_code TEXT, event_date TEXT);
            CREATE TABLE vicidial_statuses (status TEXT, human_answered TEXT, sale TEXT);
            CREATE TABLE vicidial_campaign_statuses (status TEXT, human_answered TEXT, sale TEXT, campaign_id TEXT);
            INSERT INTO vicidial_lists VALUES (101, 'Current', 'CAMP_A', 'Y'), (102, 'Disabled', 'CAMP_B', 'N'), (103, 'Empty', 'CAMP_B', 'Y'), (105, 'Outside scope', 'OTHER', 'Y');
            INSERT INTO vicidial_list (lead_id, list_id, status, called_count, called_since_last_reset) VALUES
                (1, 101, 'CUSTOM', 2, 'Y2'), (2, 101, 'NA', 105, 'Y1'), (3, 101, 'NEW', 0, 'N'),
                (4, 102, 'NEW', 0, 'N'), (5, 105, 'SALE', 1, 'Y'), (6, 101, 'NEW', 0, 'N');
            INSERT INTO vicidial_admin_log VALUES
                ('101', 'LISTS', 'ADMIN RESET LIST', '2026-08-14 08:00:00'),
                ('101', 'LISTS', 'ADMIN API RESET LIST FAILED', '2026-08-14 10:00:00'),
                ('102', 'LISTS', 'ADMIN API ADD LIST', '2026-08-14 08:30:00');
            INSERT INTO vicidial_statuses VALUES ('CUSTOM', 'Y', 'N'), ('DROP', 'N', 'N'), ('NA', 'N', 'N');
            INSERT INTO vicidial_campaign_statuses VALUES ('CUSTOM', 'Y', 'Y', 'CAMP_A');
            INSERT INTO vicidial_log VALUES
                ('one', 1, 101, 'CAMP_A', 'CUSTOM', 'AGENT', '2026-08-14 09:00:00'),
                ('two', 1, 101, 'CAMP_A', 'CUSTOM', 'AGENT', '2026-08-14 09:15:00'),
                ('no-agent', 2, 101, 'CAMP_A', 'DROP', 'QUEUETIMEOUT', '2026-08-14 09:30:00'),
                ('no-answer', 2, 101, 'CAMP_A', 'NA', 'NONE', '2026-08-14 09:35:00'),
                ('old', 2, 101, 'CAMP_A', 'CUSTOM', 'AGENT', '2026-08-14 07:59:00'),
                ('outside', 5, 105, 'OTHER', 'DROP', 'QUEUETIMEOUT', '2026-08-14 09:00:00'),
                ('future', 3, 101, 'CAMP_A', 'NA', 'NONE', '2026-08-16 00:00:00');
            INSERT INTO vicidial_log_archive VALUES
                ('one', 1, 101, 'CAMP_A', 'CUSTOM', 'AGENT', '2026-08-14 09:00:00'),
                ('archived-drop', 4, 104, 'CAMP_A', 'NA', 'NONE', '2026-08-13 09:30:00');
            INSERT INTO vicidial_agent_log VALUES
                ('one', 1, 'CAMP_A', 'agent', 10, 3), ('two', 1, 'CAMP_A', 'agent', 12, 4),
                ('old', 2, 'CAMP_A', 'agent', 9, 5), ('no-answer', 2, 'CAMP_A', 'agent', 13, 0);
            INSERT INTO vicidial_agent_log_archive VALUES ('one', 1, 'CAMP_A', 'agent', 10, 3);
            SQL);

        return $db;
    }
}
