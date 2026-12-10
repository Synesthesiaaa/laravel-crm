<?php

namespace Tests\Unit\Services\Telephony;

use App\Models\Campaign;
use App\Models\CampaignVicidialMapping;
use App\Models\User;
use App\Models\VicidialServer;
use App\Services\Telephony\CrmCampaignVicidialScopeResolver;
use App\Services\Telephony\HistoricalTelephonyReportService;
use App\Services\Telephony\ReportingService;
use App\Support\OperationResult;
use Mockery;
use Tests\TestCase;

class HistoricalTelephonyReportServiceTest extends TestCase
{
    public function test_contact_rate_uses_answered_attempts_and_abandonment_requires_a_verified_mapping(): void
    {
        config()->set('vicidial.report_system_disposition_codes', ['SYS']);
        config()->set('vicidial.report_disposition_groups.contacted', []);
        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')->once()->andReturn($this->snapshot(
            [['campaign-a', '100', '60', '', 'ANA-10,SALE-20,NA-50,SYS-20']],
            [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '60']],
            [['campaign', 'ingroup', 'ANA', 'SALE', 'NA', 'SYS'], ['campaign-a', 'IN', '10', '20', '50', '20']],
        ));
        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            null, 'crm-campaign', ['query_date' => '2026-11-05', 'disposition_scope' => 'all'],
        );
        $this->assertSame(60.0, $data['summary']['answer_rate']);
        $this->assertSame(60.0, $data['campaigns'][0]['answer_rate']);
        $this->assertSame(10, $data['disposition_summary']['code_totals']['ANA']);
        $this->assertNull($data['summary']['abandoned_calls']);
        $this->assertNull($data['summary']['abandoned_rate']);
        $this->assertSame(60.0, $data['summary']['contact_rate']);
        $this->assertNull($data['campaigns'][0]['abandoned_rate']);
        $this->assertNull($data['campaigns'][0]['contact_rate']);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_rates_handle_zero_missing_and_partial_disposition_data(): void
    {
        foreach ([
            [0, 0, [['campaign', 'ANA', 'SALE'], ['campaign-a', '0', '0']], 0, 0],
            [7, 4, [['campaign', 'ANA', 'SALE'], ['campaign-a', '1', '6']], 57.14, 7],
            [10, 6, [['campaign', 'SALE', 'NA'], ['campaign-a', '4', '6']], 60.0, 10],
            [10, 6, [['campaign', 'ANA', 'SALE'], ['campaign-a', 'bad', '6']], 60.0, null],
            [0, 0, [], 0, null],
        ] as [$total, $answered, $dispositions, $answerRate, $dispositionCalls]) {
            $reporting = Mockery::mock(ReportingService::class);
            $reporting->shouldReceive('historicalSnapshot')->once()->andReturn($this->snapshot(
                [['campaign-a', (string) $total, (string) $answered, '', '']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '1']],
                $dispositions,
            ));
            $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
                null, 'crm-campaign', ['query_date' => '2026-11-05', 'disposition_scope' => 'all'],
            );
            $this->assertSame($answerRate, $data['summary']['answer_rate']);
            $this->assertSame($dispositionCalls, $data['summary']['disposition_calls']);
            $this->assertNull($data['summary']['abandoned_rate']);
            $this->assertSame($total > 0 ? $answerRate : null, $data['summary']['contact_rate']);
            $this->assertSame($answerRate, $data['campaigns'][0]['answer_rate']);
        }
    }

    public function test_answer_rates_are_weighted_and_compared_as_percentage_points(): void
    {
        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')->twice()->andReturn(
            $this->snapshot(
                [['campaign-a', '100', '60', '', ''], ['campaign-b', '900', '180', '', '']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '60']],
                [['campaign', 'ANA', 'SALE'], ['campaign-a', '10', '90'], ['campaign-b', '90', '810']],
            ),
            $this->snapshot(
                [['campaign-a', '100', '60', '', ''], ['campaign-b', '900', '160', '', '']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '60']],
                [['campaign', 'ANA', 'SALE'], ['campaign-a', '5', '95'], ['campaign-b', '45', '855']],
            ),
        );
        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            null, 'crm-campaign', ['query_date' => '2026-11-05', 'comparison' => 'previous_period', 'disposition_scope' => 'all'],
        );
        $this->assertSame(24.0, $data['summary']['answer_rate']);
        $this->assertSame(60.0, $data['campaigns'][0]['answer_rate']);
        $this->assertSame(20.0, $data['campaigns'][1]['answer_rate']);
        $this->assertSame(2.0, $data['comparison']['metrics']['answer_rate']['change']);
        $this->assertArrayNotHasKey('abandoned_rate', $data['comparison']['metrics']);
    }

    public function test_dashboard_aggregates_duplicate_agent_rows_and_returns_configured_funnel_data(): void
    {
        config()->set('vicidial.report_disposition_groups', [
            'contacted' => ['SALE'],
            'qualified' => ['SALE'],
            'successful' => ['SALE'],
        ]);

        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->once()
            ->andReturn($this->snapshot(
                [
                    ['campaign-a', '10', '4', '08-4,09-6', 'SALE-2,NA-8'],
                    ['campaign-b', '2', '1', '09-2', 'SALE-1,NA-1'],
                    ['TOTAL', '12', '5', '08-4,09-8', 'SALE-3,NA-9'],
                ],
                [
                    ['user', 'campaign', 'full_name', 'calls', 'avg_talk_time', 'pause_time'],
                    ['agent-a', 'campaign-a', 'Agent A', '4', '00:01:00', '00:10:00'],
                    ['agent-a', 'campaign-a', 'Agent A', '2', '00:02:00', '00:05:00'],
                ],
                [
                    ['campaign', 'ingroup', 'NA', 'SALE'],
                    ['campaign-a', 'IN', '8', '2'],
                ],
            ));

        $service = new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null);
        $data = $service->dashboard(
            User::factory()->make(),
            'crm-campaign',
            [
                'campaigns' => '---ALL---',
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
                'comparison' => 'none',
                'disposition_scope' => 'all',
            ],
        );

        $this->assertSame(12, $data['summary']['total_calls']);
        $this->assertSame(5, $data['summary']['answered_calls']);
        $this->assertSame(1, $data['summary']['agents_with_activity']);
        $this->assertSame(6, $data['agents'][0]['calls']);
        $this->assertSame(480, $data['agents'][0]['total_talk_time_seconds']);
        $this->assertNull($data['time_distribution']['ready_seconds']);
        $this->assertSame('unsupported', $data['time_distribution']['states']['ready_seconds']);
        $this->assertNull($data['time_distribution']['other_seconds']);
        $this->assertSame('unsupported', $data['time_distribution']['states']['other_seconds']);
        $this->assertSame(5, $data['funnel'][1]['value']);
        $this->assertSame(2, $data['funnel'][2]['value']);
        $this->assertSame(3, $data['status_totals']['SALE']);
        $this->assertSame(['campaign-a', 'campaign-b'], array_column($data['campaigns'], 'campaign'));
    }

    public function test_source_averages_can_be_displayed_without_inventing_pause_counts_or_duration_totals(): void
    {
        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')->once()->andReturn($this->snapshot(
            [['campaign-a', '10', '4', '', 'SALE-4,NA-6']],
            [
                ['user', 'campaign', 'calls', 'avg_wait_time', 'pause_time', 'avg_pause_time_per_event', 'pause_count'],
                ['agent-a', 'campaign-a', '8', '00:00:10', '240', '00:01:00', ''],
                ['agent-b', 'campaign-a', '2', '00:00:40', '30', '', '3'],
            ],
            [['campaign', 'ingroup', 'SALE'], ['campaign-a', 'IN', '4']],
        ));

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            null, 'crm-campaign', ['query_date' => '2026-11-05'],
        );

        $this->assertSame(60.0, $data['agents'][0]['avg_pause_time_seconds']);
        $this->assertSame(10.0, $data['agents'][1]['avg_pause_time_seconds']);
        $this->assertSame(270, $data['agent_summary']['total_pause_time_seconds']);
        $this->assertNull($data['agent_summary']['average_pause_time_seconds']);
        $this->assertSame(16.0, $data['agent_summary']['average_wait_time_seconds']);
        $this->assertNull($data['agent_summary']['total_wait_time_seconds']);
    }

    public function test_funnel_is_empty_without_disposition_classification_configuration(): void
    {
        config()->set('vicidial.report_disposition_groups', [
            'contacted' => [],
            'qualified' => [],
            'successful' => [],
        ]);

        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->once()
            ->andReturn($this->snapshot(
                [['campaign-a', '10', '4', '', 'SALE-4']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '10']],
                [['campaign', 'ingroup', 'SALE'], ['campaign-a', 'IN', '4']],
            ));

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            User::factory()->make(),
            'crm-campaign',
            ['query_date' => '2026-08-20', 'end_date' => '2026-08-26'],
        );

        $this->assertSame([], $data['funnel']);
    }

    public function test_rate_comparison_is_reported_in_percentage_points(): void
    {
        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->twice()
            ->andReturn(
                $this->snapshot(
                    [['campaign-a', '10', '4', '', '']],
                    [['user', 'campaign', 'calls', 'avg_talk_time'], ['agent-a', 'campaign-a', '10', '10']],
                    [['campaign', 'ingroup', 'SALE'], ['campaign-a', 'IN', '1']],
                ),
                $this->snapshot(
                    [['campaign-a', '10', '2', '', '']],
                    [['user', 'campaign', 'calls', 'avg_talk_time'], ['agent-a', 'campaign-a', '10', '10']],
                    [['campaign', 'ingroup', 'SALE'], ['campaign-a', 'IN', '1']],
                ),
            );

        $service = new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null);
        $data = $service->dashboard(
            User::factory()->make(),
            'crm-campaign',
            [
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
                'comparison' => 'previous_period',
                'disposition_scope' => 'all',
            ],
        );

        $this->assertSame(20.0, $data['comparison']['metrics']['answer_rate']['change']);
        $this->assertSame('rate', $data['comparison']['metrics']['answer_rate']['unit']);
        $this->assertSame('2026-08-13', $data['comparison']['period']['start']);
        $this->assertSame('2026-08-19', $data['comparison']['period']['end']);
    }

    public function test_system_disposition_exclusion_is_applied_to_both_comparison_periods(): void
    {
        config()->set('vicidial.report_system_disposition_codes', ['SYS']);

        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->twice()
            ->andReturn(
                $this->snapshot(
                    [['campaign-a', '10', '2', '', 'SALE-4,SYS-6']],
                    [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '10']],
                    [['campaign', 'ingroup', 'SALE', 'SYS'], ['campaign-a', 'IN', '4', '6']],
                ),
                $this->snapshot(
                    [['campaign-a', '20', '2', '', 'SALE-5,SYS-15']],
                    [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '20']],
                    [['campaign', 'ingroup', 'SALE', 'SYS'], ['campaign-a', 'IN', '5', '15']],
                ),
            );
        $reporting->shouldNotReceive('callStatusStats');

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            User::factory()->make(),
            'crm-campaign',
            [
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-20',
                'comparison' => 'previous_day',
                'disposition_scope' => 'exclude_system',
            ],
        );

        $this->assertSame(10, $data['comparison']['metrics']['total_calls']['current']);
        $this->assertSame(20, $data['comparison']['metrics']['total_calls']['previous']);
        $this->assertSame(-50.0, $data['comparison']['metrics']['total_calls']['change']);
        $this->assertSame(4, $data['comparison']['metrics']['disposition_calls']['current']);
        $this->assertSame(5, $data['comparison']['metrics']['disposition_calls']['previous']);
        $this->assertSame(-20.0, $data['comparison']['metrics']['disposition_calls']['change']);
        $this->assertSame(20.0, $data['comparison']['metrics']['answer_rate']['current']);
        $this->assertSame(10.0, $data['comparison']['metrics']['answer_rate']['previous']);
        $this->assertSame(10.0, $data['comparison']['metrics']['answer_rate']['change']);
    }

    public function test_answer_rate_is_weighted_from_raw_campaign_totals(): void
    {
        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->once()
            ->andReturn($this->snapshot(
                [
                    ['campaign-a', '100', '50', '', ''],
                    ['campaign-b', '900', '90', '', ''],
                ],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '100']],
                [['campaign', 'ingroup', 'SALE'], ['campaign-a', 'IN', '10']],
            ));

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            User::factory()->make(),
            'crm-campaign',
            ['query_date' => '2026-08-20', 'end_date' => '2026-08-26'],
        );

        $this->assertSame(1000, $data['summary']['total_calls']);
        $this->assertSame(140, $data['summary']['answered_calls']);
        $this->assertSame(14.0, $data['summary']['answer_rate']);
    }

    public function test_system_disposition_scope_is_applied_to_pareto_without_changing_attempts(): void
    {
        config()->set('vicidial.report_system_disposition_codes', ['SYS']);
        config()->set('vicidial.report_disposition_groups', [
            'contacted' => ['SALE'],
            'qualified' => [],
            'successful' => [],
        ]);

        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->once()
            ->andReturn($this->snapshot(
                [['campaign-a', '10', '2', '', 'SALE-3,SYS-7']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '10']],
                [['campaign', 'ingroup', 'SYS', 'SALE'], ['campaign-a', 'IN', '7', '3']],
            ));
        $reporting->shouldNotReceive('callStatusStats');

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            User::factory()->make(),
            'crm-campaign',
            [
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
                'disposition_scope' => 'exclude_system',
            ],
        );

        $this->assertSame(10, $data['summary']['total_calls']);
        $this->assertSame(2, $data['summary']['answered_calls']);
        $this->assertSame(20.0, $data['summary']['answer_rate']);
        $this->assertSame(3, $data['summary']['disposition_calls']);
        $this->assertSame(10, $data['campaigns'][0]['total_calls']);
        $this->assertSame(['SALE'], $data['dispositions']['labels']);
        $this->assertSame(['SALE' => 3], $data['status_totals']);
        $this->assertSame('SALE', $data['campaigns'][0]['top_status']);
        $this->assertNotContains('SYS', array_column($data['disposition_rows'][0]['metrics'], 'label'));
    }

    public function test_all_disposition_scope_keeps_system_and_non_system_values(): void
    {
        config()->set('vicidial.report_system_disposition_codes', ['SYS']);

        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->once()
            ->andReturn($this->snapshot(
                [['campaign-a', '10', '4', '', 'SALE-3,SYS-7']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '10']],
                [['campaign', 'ingroup', 'SYS', 'SALE'], ['campaign-a', 'IN', '7', '3']],
            ));

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            User::factory()->make(),
            'crm-campaign',
            [
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
                'disposition_scope' => 'all',
            ],
        );

        $this->assertSame(10, $data['summary']['total_calls']);
        $this->assertSame(4, $data['summary']['answered_calls']);
        $this->assertSame(40.0, $data['summary']['answer_rate']);
        $this->assertSame(['SYS', 'SALE'], $data['dispositions']['labels']);
        $this->assertSame(['SYS' => 7, 'SALE' => 3], $data['status_totals']);
        $this->assertSame('SYS', $data['campaigns'][0]['top_status']);
        $this->assertSame(10, $data['disposition_summary']['total_calls']);
    }

    public function test_system_only_disposition_scope_excludes_non_system_values(): void
    {
        config()->set('vicidial.report_system_disposition_codes', ['SYS']);

        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->once()
            ->andReturn($this->snapshot(
                [['campaign-a', '10', '4', '', 'SALE-3,SYS-7']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '10']],
                [['campaign', 'ingroup', 'SYS', 'SALE'], ['campaign-a', 'IN', '7', '3']],
            ));
        $reporting->shouldNotReceive('callStatusStats');

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            User::factory()->make(),
            'crm-campaign',
            [
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
                'disposition_scope' => 'system_only',
            ],
        );

        $this->assertSame(10, $data['summary']['total_calls']);
        $this->assertSame(4, $data['summary']['answered_calls']);
        $this->assertSame(40.0, $data['summary']['answer_rate']);
        $this->assertSame(['SYS'], $data['dispositions']['labels']);
        $this->assertSame(['SYS' => 7], $data['status_totals']);
        $this->assertSame('SYS', $data['campaigns'][0]['top_status']);
        $this->assertSame(7, $data['disposition_summary']['total_calls']);
        $this->assertNotContains('SALE', array_column($data['disposition_rows'][0]['metrics'], 'label'));
    }

    public function test_partial_call_status_cannot_establish_headline_totals(): void
    {
        config()->set('vicidial.report_system_disposition_codes', ['SYS']);

        $reporting = Mockery::mock(ReportingService::class);
        $reporting->shouldReceive('historicalSnapshot')
            ->once()
            ->andReturn($this->snapshot(
                [['campaign-a', '10', '4', '', 'SALE-3,SYS-7'], ['campaign-b', '3', '4', '', 'SALE-3']],
                [['user', 'campaign', 'calls'], ['agent-a', 'campaign-a', '10']],
                [['campaign', 'ingroup', 'SYS', 'SALE'], ['campaign-a', 'IN', '7', '3']],
            ));
        $reporting->shouldNotReceive('callStatusStats');

        $data = (new HistoricalTelephonyReportService($reporting, $this->legacyScopeResolver(), null))->dashboard(
            User::factory()->make(),
            'crm-campaign',
            [
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
                'disposition_scope' => 'exclude_system',
            ],
        );

        $this->assertNull($data['summary']['total_calls']);
        $this->assertNull($data['summary']['answered_calls']);
        $this->assertNull($data['summary']['answer_rate']);
        $this->assertSame(3, $data['summary']['disposition_calls']);
        $this->assertSame('degraded', $data['campaign_state']);
        $this->assertNull($data['report_scope']['observed_at']);
        $this->assertSame('degraded', $data['availability']['status']);
    }

    /**
     * @param  array<int, array<int, string>>  $callStatus
     * @param  array<int, array<int, string>>  $agentStats
     * @param  array<int, array<int, string>>  $dispositions
     * @return array<string, OperationResult>
     */
    private function snapshot(array $callStatus, array $agentStats, array $dispositions): array
    {
        return [
            'call_status' => OperationResult::success(['rows' => $callStatus]),
            'agent_stats' => OperationResult::success(['rows' => $agentStats]),
            'call_dispo' => OperationResult::success(['rows' => $dispositions]),
        ];
    }

    private function legacyScopeResolver(): CrmCampaignVicidialScopeResolver
    {
        $campaign = new Campaign(['code' => 'crm-campaign', 'name' => 'CRM Campaign']);
        $campaign->id = 1;
        $campaign->exists = true;
        $server = new VicidialServer(['server_name' => 'Test Server', 'campaign_code' => 'crm-campaign']);
        $server->id = 1;
        $server->exists = true;
        $mappings = collect([
            new CampaignVicidialMapping(['vicidial_campaign_code' => 'campaign-a', 'is_enabled' => true, 'status' => 'active']),
            new CampaignVicidialMapping(['vicidial_campaign_code' => 'campaign-b', 'is_enabled' => true, 'status' => 'active']),
        ]);

        $resolver = Mockery::mock(CrmCampaignVicidialScopeResolver::class);
        $resolver->shouldReceive('resolve')
            ->with('crm-campaign')
            ->andReturn(new \App\Services\Telephony\VicidialCampaignScope($campaign, $server, $mappings));

        return $resolver;
    }
}
