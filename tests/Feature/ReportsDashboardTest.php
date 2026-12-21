<?php

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\Campaign;
use App\Models\CampaignVicidialMapping;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VicidialServer;
use App\Services\Telephony\ReportDispositionSettingsService;
use App\Services\Telephony\VicidialHistoricalCallProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function mapCampaign(Campaign $campaign, VicidialServer $server, string ...$codes): void
    {
        foreach ($codes as $code) {
            CampaignVicidialMapping::factory()->create([
                'campaign_id' => $campaign->id,
                'vicidial_server_id' => $server->id,
                'vicidial_campaign_code' => $code,
            ]);
        }
    }

    public function test_reports_page_renders_dashboard_sections_and_collapsed_debug_area(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_ADMIN,
        ]);

        $response = $this->actingAs($user)
            ->withSession([
                'campaign' => 'mbsales',
                'campaign_name' => 'MB Sales',
            ])
            ->get(route('reports.index'));

        $response->assertOk();
        $response->assertSee('Historical Performance');
        $response->assertSee('Live: Rolling Window');
        $response->assertSee('Today: Midnight to Now');
        $response->assertSee('chart-live-activity');
        $response->assertSee('Disposition Scope');
        $response->assertSee('Hide System Dispositions');
        $response->assertSee('id="reports-disposition-scope"', false);
        $response->assertSee('@change="refreshAll()"', false);
        $response->assertSee('Call Volume Trend');
        $response->assertSee('Agent Performance');
        $response->assertSee('Disposition Pareto');
        $response->assertDontSee('Campaign Comparison');
        $response->assertSee('Call Funnel');
        $response->assertSee('Agent Time Distribution');
        $response->assertSee('Debug and Raw VICIdial Output');
        $response->assertSee('<details', false);
        $response->assertDontSee('role="tablist"', false);
        $response->assertDontSee('Recording Browser');
    }

    public function test_reports_page_uses_polished_title_case_labels_and_readable_separators(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($user)
            ->withSession(['campaign' => 'mbsales', 'campaign_name' => 'MB Sales'])
            ->get(route('reports.index'));

        $response->assertOk();
        $response->assertSee('Performance Snapshot');
        $response->assertSee('Answer Rate');
        $response->assertSee('Total Call Attempts');
        $response->assertSee('Calls Matching Disposition Filter');
        $response->assertSee('Contact Rate');
        $response->assertSee('Abandoned Rate');
        $response->assertSee('Active Lists');
        $response->assertSee('Sales Dispositions');
        $response->assertSee('VICIdial Lead Lists');
        $response->assertDontSee('VICIdial attempt counter × leads');
        $response->assertSee('Download PDF');
        $response->assertSee('Download JPG');
        $response->assertSee('Calls per Agent');
        $response->assertSee('Average Talk Time');
        $response->assertSee('Agents With Activity');
        $response->assertSee("filters.query_date + ' to ' + filters.end_date", false);
        $response->assertSee("dashboard.agents.rows.length === 1 ? ' agent' : ' agents'", false);
        $response->assertSee("dashboard.status.rows.length === 1 ? ' row' : ' rows'", false);
    }

    public function test_report_pdf_uses_the_signed_snapshot_and_rejects_tampering(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $response = $this->actingAs($user)->getJson(route('api.reports.dashboard', ['include_lead_report' => 1]))
            ->assertOk()
            ->assertJsonPath('data.lead_report.inventory', null);
        $export = $response->json('data.export');
        $snapshot = json_decode($export['snapshot'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(3, $snapshot['metric_version']);
        $reportHtml = view('reports.download', ['report' => $snapshot])->render();
        $this->assertStringContainsString('Active Lists', $reportHtml);
        $this->assertStringContainsString('abandoned dispositions', $reportHtml);

        $download = $this->postJson(route('reports.download'), $export)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="vicidial-report.pdf"');
        $this->assertStringStartsWith('%PDF-', $download->getContent());

        $snapshot['metric_version'] = 2;
        $this->assertStringContainsString('Agent Not Available', view('reports.download', ['report' => $snapshot])->render());
        unset($snapshot['metric_version']);
        $snapshot['leads'] += ['connected_leads' => null, 'human_answered_calls' => null];
        $legacySnapshot = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $this->postJson(route('reports.download'), [
            'snapshot' => $legacySnapshot,
            'signature' => hash_hmac('sha256', 'reports-pdf:'.$user->id.':'.$legacySnapshot, (string) config('app.key')),
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('Active Leads', view('reports.download', ['report' => $snapshot])->render());

        $this->postJson(route('reports.download'), [
            ...$export,
            'snapshot' => '{"sales_calls":9000}',
        ])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->postJson(route('reports.download'), $export)->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_AGENT]))
            ->getJson(route('api.reports.dashboard', ['include_lead_report' => 1]))->assertForbidden();
    }

    public function test_reports_page_uses_one_cohesive_visual_system_for_controls_metrics_and_sections(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($user)
            ->withSession(['campaign' => 'mbsales', 'campaign_name' => 'MB Sales'])
            ->get(route('reports.index'));

        $response->assertOk();
        $response->assertSee('reports-command-center', false);
        $response->assertSee('reports-mode-switcher', false);
        $response->assertSee('reports-live-kpis', false);
        $response->assertSee('report-section-shell', false);
        $response->assertSee('report-panel', false);
        $response->assertSee('report-table-panel', false);
        $response->assertSee('report-inline-metrics', false);
    }

    public function test_reports_date_range_labels_are_bound_to_their_controls(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($user)
            ->withSession(['campaign' => 'mbsales', 'campaign_name' => 'MB Sales'])
            ->get(route('reports.index'))
            ->assertOk()
            ->assertSee('for="reports-date-start"', false)
            ->assertSee('id="reports-date-start"', false)
            ->assertSee('for="reports-date-end"', false)
            ->assertSee('id="reports-date-end"', false);
    }

    public function test_reports_advanced_filters_are_behind_more_filters_disclosure(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($user)
            ->withSession(['campaign' => 'mbsales', 'campaign_name' => 'MB Sales'])
            ->get(route('reports.index'))
            ->assertOk()
            ->assertSee('More Filters')
            ->assertSee('aria-controls="reports-advanced-filters"', false)
            ->assertSee('id="reports-advanced-filters"', false);
    }

    public function test_reports_page_requires_higher_role_access(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_AGENT,
        ]);

        $response = $this->actingAs($user)
            ->withSession([
                'campaign' => 'mbsales',
                'campaign_name' => 'MB Sales',
            ])
            ->get(route('reports.index'));

        $response->assertForbidden();
    }

    public function test_historical_dashboard_returns_campaign_scoped_aggregated_data(): void
    {
        $campaign = Campaign::factory()->create(['code' => 'campaign-a', 'name' => 'Campaign A']);
        $server = VicidialServer::factory()->create([
            'campaign_code' => 'campaign-a',
            'api_url' => 'https://reports-a.example/agc/api.php',
            'api_user' => 'report-user',
            'api_pass' => 'report-pass',
        ]);
        $this->mapCampaign($campaign, $server, 'TESTCAMP');
        $this->app->make(\App\Services\CampaignService::class)->clearCampaignsCache();

        Http::fake(function ($request) {
            return match ($request->data()['function'] ?? null) {
                'call_status_stats' => Http::response(file_get_contents(base_path('tests/Fixtures/Vicidial/call_status_stats.txt')), 200),
                'agent_stats_export' => Http::response(file_get_contents(base_path('tests/Fixtures/Vicidial/agent_stats_export.txt')), 200),
                'call_dispo_report' => Http::response(file_get_contents(base_path('tests/Fixtures/Vicidial/call_dispo_report.txt')), 200),
                default => Http::response('', 200),
            };
        });

        $user = User::factory()->create(['role' => User::ROLE_TEAM_LEADER]);
        $response = $this->actingAs($user)
            ->withSession(['campaign' => 'campaign-a', 'campaign_name' => 'Campaign A'])
            ->getJson(route('api.reports.dashboard', [
                'campaign' => 'campaign-a',
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
                'comparison' => 'none',
            ]));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.filters.crm_campaign', 'campaign-a')
            ->assertJsonPath('data.summary.total_calls', 10)
            ->assertJsonPath('data.summary.answered_calls', 4)
            ->assertJsonPath('data.status_totals.SALE', 2)
            ->assertJsonPath('data.agents.0.calls', 6)
            ->assertJsonPath('data.availability.status', 'live');

        Http::assertSent(function ($request): bool {
            return str_starts_with($request->url(), 'https://reports-a.example/non_agent_api.php')
                && ($request->data()['function'] ?? null) === 'call_status_stats'
                && ($request->data()['query_date'] ?? null) === '2026-08-20'
                && ($request->data()['end_date'] ?? null) === '2026-08-26';
        });
    }

    public function test_historical_dashboard_filters_unmapped_campaigns_and_weights_combined_rates(): void
    {
        $campaign = Campaign::factory()->create(['code' => 'campaign-a', 'name' => 'Campaign A']);
        $server = VicidialServer::factory()->create([
            'campaign_code' => 'campaign-a',
            'api_url' => 'https://reports-a.example/agc/api.php',
            'api_user' => 'report-user',
            'api_pass' => 'report-pass',
        ]);
        $this->mapCampaign($campaign, $server, 'CAMP_A', 'CAMP_B');
        $this->app->make(\App\Services\CampaignService::class)->clearCampaignsCache();

        Http::fake(function ($request) {
            return match ($request->data()['function'] ?? null) {
                'call_status_stats' => Http::response(
                    "CAMP_A|100|50|08-100|SALE-50\nCAMP_B|900|90|09-900|SALE-90\nOTHER|10000|10000|10-10000|SALE-10000",
                    200,
                ),
                'agent_stats_export' => Http::response(
                    "user|campaign|full_name|calls|total_talk_time\nagent-a|CAMP_A|Agent A|100|1000\nagent-a|CAMP_B|Agent A|900|9000\nagent-b|OTHER|Agent B|10000|10000",
                    200,
                ),
                'call_dispo_report' => Http::response(
                    "campaign|ingroup|SALE\nCAMP_A|IN|50\nCAMP_B|IN|90\nOTHER|IN|10000",
                    200,
                ),
                default => Http::response('', 200),
            };
        });

        $user = User::factory()->create(['role' => User::ROLE_TEAM_LEADER]);
        $response = $this->actingAs($user)
            ->withSession(['campaign' => 'campaign-a', 'campaign_name' => 'Campaign A'])
            ->getJson(route('api.reports.dashboard', [
                'campaign' => 'campaign-a',
                'query_date' => '2026-08-20',
                'end_date' => '2026-08-26',
            ]));

        $response->assertOk()
            ->assertJsonPath('data.summary.total_calls', 1000)
            ->assertJsonPath('data.summary.answered_calls', 140)
            ->assertJsonPath('data.summary.answer_rate', 14)
            ->assertJsonCount(2, 'data.campaigns')
            ->assertJsonPath('data.campaigns.0.campaign', 'CAMP_A')
            ->assertJsonPath('data.agents.0.calls', 1000)
            ->assertJsonPath('data.disposition_rows.0.campaign', 'CAMP_A')
            ->assertJsonPath('data.disposition_rows.1.campaign', 'CAMP_B');

        Http::assertSent(function ($request): bool {
            return ($request->data()['function'] ?? null) === 'call_status_stats'
                && ($request->data()['campaigns'] ?? null) === 'CAMP_A-CAMP_B';
        });
    }

    public function test_analytical_rates_use_the_same_scoped_call_counts_with_or_without_lead_inventory(): void
    {
        $campaign = Campaign::factory()->create(['code' => 'campaign-a']);
        $server = VicidialServer::factory()->create([
            'campaign_code' => 'campaign-a',
            'api_url' => 'https://reports-a.example/agc/api.php',
            'api_user' => 'report-user',
            'api_pass' => 'report-pass',
            'db_host' => '',
        ]);
        $this->mapCampaign($campaign, $server, 'CAMP_A', 'CAMP_B');
        config(['vicidial.report_agent_not_available_codes' => [
            $server->id => ['CAMP_A' => ['ANA'], 'CAMP_B' => ['CUSTOM']],
        ]]);
        app(ReportDispositionSettingsService::class)->update(false, 'ANA,CUSTOM');

        $status = "CAMP_A|80|20|08-80|ANA-4,NA-56,SALE-20\nCAMP_B|20|20|08-20|CUSTOM-1,SALE-19\nTOTAL|100|40|08-100|ANA-4,CUSTOM-1,NA-56,SALE-39";
        Http::fake(function ($request) use (&$status) {
            if (($request->data()['function'] ?? null) !== 'call_status_stats') {
                return Http::response('', 200);
            }

            return Http::response(isset($request->data()['ingroups'])
                ? 'CAMP_A/IN|10|3|08-10|ANA-2,SALE-8'
                : $status, 200);
        });

        $this->actingAs(User::factory()->create(['role' => User::ROLE_TEAM_LEADER]))
            ->withSession(['campaign' => 'campaign-a']);
        $filters = ['campaign' => 'campaign-a', 'include_lead_report' => 1, 'disposition_scope' => 'exclude_system'];

        foreach (['api.reports.dashboard', 'api.reports.today'] as $endpoint) {
            $this->getJson(route($endpoint, $filters))->assertOk()
                ->assertJsonPath('data.summary.total_calls', 100)
                ->assertJsonPath('data.summary.answered_calls', 40)
                ->assertJsonPath('data.summary.contact_rate', 40)
                ->assertJsonPath('data.summary.abandoned_calls', 5)
                ->assertJsonPath('data.summary.abandoned_rate', 5)
                ->assertJsonPath('data.lead_report.inventory', null)
                ->assertJsonPath('data.lead_report.contact_rate', 40)
                ->assertJsonMissingPath('data.status_totals.ANA');
        }

        $this->getJson(route('api.reports.dashboard', ['ingroups' => 'IN'] + $filters))->assertOk()
            ->assertJsonPath('data.summary.contact_rate', 30)
            ->assertJsonPath('data.summary.abandoned_rate', 20);

        $status = 'CAMP_A|10|2|08-10|SALE-10';
        $this->getJson(route('api.reports.dashboard', $filters))->assertOk()
            ->assertJsonPath('data.summary.abandoned_rate', 0);

        foreach (['SALE-9', 'SALE-10,BAD-nope', 'SALE-10,SALE-0', ''] as $incomplete) {
            $status = 'CAMP_A|10|2|08-10|'.$incomplete;
            $this->getJson(route('api.reports.dashboard', $filters))->assertOk()
                ->assertJsonPath('data.summary.contact_rate', 20)
                ->assertJsonPath('data.summary.abandoned_rate', null);
        }

        app(ReportDispositionSettingsService::class)->update(false, 'ANA,CUSTOM,NA', [], [$campaign->id => [
            'touched' => 'NA', 'untouched' => 'NEW', 'abandoned' => 'NA, CUSTOM',
        ]]);
        $status = "CAMP_A|80|20|08-80|ANA-4,NA-56,SALE-20\nCAMP_B|20|20|08-20|CUSTOM-1,SALE-19";
        foreach (['api.reports.dashboard', 'api.reports.today'] as $endpoint) {
            $this->getJson(route($endpoint, $filters))->assertOk()
                ->assertJsonPath('data.summary.total_calls', 100)
                ->assertJsonPath('data.summary.abandoned_calls', 57)
                ->assertJsonPath('data.summary.abandoned_rate', 57)
                ->assertJsonMissingPath('data.status_totals.NA');
        }

        $status = 'CAMP_A|0|0|08-0|';
        $this->getJson(route('api.reports.dashboard', $filters))->assertOk()
            ->assertJsonPath('data.summary.total_calls', 0)
            ->assertJsonPath('data.summary.contact_rate', null)
            ->assertJsonPath('data.summary.abandoned_rate', null);
    }

    public function test_disposition_defaults_and_explicit_filters_preserve_full_call_totals(): void
    {
        SystemSetting::query()->insert([
            [
                'setting_key' => ReportDispositionSettingsService::HIDE_SYSTEM_DISPOSITIONS_KEY,
                'setting_value' => '1',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'setting_key' => ReportDispositionSettingsService::SYSTEM_DISPOSITION_CODES_KEY,
                'setting_value' => 'NA,AB',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        $this->app->make(ReportDispositionSettingsService::class)->flush();
        $campaign = Campaign::factory()->create(['code' => 'campaign-a', 'name' => 'Campaign A']);
        $server = VicidialServer::factory()->create([
            'campaign_code' => 'campaign-a',
            'api_url' => 'https://reports-a.example/agc/api.php',
            'api_user' => 'report-user',
            'api_pass' => 'report-pass',
        ]);
        $this->mapCampaign($campaign, $server, 'TESTCAMP');
        $this->app->make(\App\Services\CampaignService::class)->clearCampaignsCache();

        Http::fake(function ($request) {
            return match ($request->data()['function'] ?? null) {
                'call_status_stats' => Http::response('TESTCAMP|6381|55|08-6381|SALE-1116,NA-5000,AB-265', 200),
                'agent_stats_export' => Http::response("user|campaign|full_name|calls|total_talk_time\nagent-a|TESTCAMP|Agent A|10|600", 200),
                'call_dispo_report' => Http::response("campaign|ingroup|SALE|NA|AB\nTESTCAMP|IN|1,116 (17.49%)|5,000|265", 200),
                default => Http::response('', 200),
            };
        });

        $user = User::factory()->create(['role' => User::ROLE_TEAM_LEADER]);
        $this->actingAs($user)
            ->withSession(['campaign' => 'campaign-a', 'campaign_name' => 'Campaign A']);
        $filters = [
            'campaign' => 'campaign-a',
            'query_date' => '2026-08-20',
            'end_date' => '2026-08-20',
        ];

        $this->getJson(route('api.reports.dashboard', $filters))->assertOk()
            ->assertJsonPath('data.filters.disposition_scope', 'exclude_system')
            ->assertJsonPath('data.summary.total_calls', 6381)
            ->assertJsonPath('data.summary.answered_calls', 55)
            ->assertJsonPath('data.summary.answer_rate', 0.86)
            ->assertJsonPath('data.summary.contact_rate', 0.86)
            ->assertJsonPath('data.summary.abandoned_rate', null)
            ->assertJsonPath('data.campaigns.0.total_calls', 6381)
            ->assertJsonPath('data.call_volume.values.8', 6381)
            ->assertJsonPath('data.disposition_summary.total_calls', 1116)
            ->assertJsonPath('data.status_totals.SALE', 1116)
            ->assertJsonMissingPath('data.status_totals.NA')
            ->assertJsonMissingPath('data.status_totals.AB');

        $this->getJson(route('api.reports.dashboard', $filters + ['disposition_scope' => 'all']))->assertOk()
            ->assertJsonPath('data.filters.disposition_scope', 'all')
            ->assertJsonPath('data.summary.total_calls', 6381)
            ->assertJsonPath('data.disposition_summary.total_calls', 6381)
            ->assertJsonPath('data.status_totals.NA', 5000);

        Http::assertNotSent(fn ($request): bool => isset($request->data()['statuses']));
    }

    public function test_live_uses_scoped_dialer_records_and_the_native_agent_feed(): void
    {
        config(['vicidial.report_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-08-26T16:05:00Z'));

        $campaign = Campaign::factory()->create(['code' => 'report-campaign']);
        $server = VicidialServer::factory()->create([
            'campaign_code' => $campaign->code,
            'api_url' => 'https://reports.example/agc/api.php',
            'api_user' => 'report-user',
            'api_pass' => 'report-pass',
        ]);
        $this->mapCampaign($campaign, $server, 'CAMP_A', 'CAMP_B');
        config(['vicidial.report_agent_not_available_codes.'.$server->id => ['CAMP_A' => ['DROP'], 'CAMP_B' => ['DROP']]]);
        app(\App\Services\CampaignService::class)->clearCampaignsCache();

        $dialer = DB::build(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        foreach (['vicidial_log', 'vicidial_closer_log'] as $table) {
            $dialer->statement("CREATE TABLE {$table} (campaign_id TEXT, status TEXT, call_date TEXT)");
        }
        $dialer->statement('CREATE TABLE vicidial_statuses (status TEXT, human_answered TEXT)');
        $dialer->statement('CREATE TABLE vicidial_campaign_statuses (campaign_id TEXT, status TEXT, human_answered TEXT)');
        $dialer->table('vicidial_statuses')->insert([
            ['status' => 'SALE', 'human_answered' => 'Y'],
            ['status' => 'DROP', 'human_answered' => 'N'],
        ]);
        $dialer->table('vicidial_campaign_statuses')->insert(['campaign_id' => 'CAMP_B', 'status' => 'DROP', 'human_answered' => 'Y']);
        $dialer->table('vicidial_log')->insert([
            ['campaign_id' => 'CAMP_A', 'status' => 'SALE', 'call_date' => '2026-08-26 23:50:00'],
            ['campaign_id' => 'CAMP_A', 'status' => 'DROP', 'call_date' => '2026-08-27 00:02:00'],
            ['campaign_id' => 'CAMP_A', 'status' => 'SALE', 'call_date' => '2026-08-26 23:49:59'],
            ['campaign_id' => 'CAMP_B', 'status' => 'SALE', 'call_date' => '2026-08-27 00:05:00'],
            ['campaign_id' => 'UNMAPPED', 'status' => 'SALE', 'call_date' => '2026-08-27 00:02:00'],
        ]);
        $dialer->table('vicidial_closer_log')->insert(['campaign_id' => 'CAMP_B', 'status' => 'DROP', 'call_date' => '2026-08-27 00:04:00']);
        $this->mock(VicidialHistoricalCallProvider::class)->shouldReceive('withConnection')
            ->withArgs(fn (VicidialServer $selected, callable $read) => $selected->is($server))
            ->andReturnUsing(fn (VicidialServer $selected, callable $read) => $read($dialer));

        $agentFeedAvailable = true;
        Http::fake(function ($request) use (&$agentFeedAvailable) {
            return match ($request->data()['function'] ?? null) {
                'logged_in_agents' => $agentFeedAvailable && $request->data()['campaigns'] === 'CAMP_A|CAMP_B'
                    ? Http::response("user|status|campaign|calls_waiting\n1001|INCALL|CAMP_A|0\n1002|READY|CAMP_B|0", 200)
                    : Http::response('ERROR: logged_in_agents NO LOGGED IN AGENTS: 9999|', 200),
                'agent_stats_export' => Http::response("user|calls\n", 200),
                'call_status_stats' => Http::response("CAMP_A|9|4|23-9|SALE-9\nCAMP_B|0|0||", 200),
                default => Http::response('', 200),
            };
        });

        $this->actingAs(User::factory()->create(['role' => User::ROLE_TEAM_LEADER]))
            ->withSession(['campaign' => $campaign->code]);
        $url = route('api.reports.live', ['campaign' => $campaign->code]);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.availability.status', 'live')
            ->assertJsonPath('data.metrics.active_agents', 2)
            ->assertJsonPath('data.metrics.available_agents', 1)
            ->assertJsonPath('data.metrics.live_calls', 1)
            ->assertJsonPath('data.rolling.source', 'vicidial')
            ->assertJsonPath('data.rolling.calls_initiated', 3)
            ->assertJsonPath('data.rolling.answered', 2)
            ->assertJsonPath('data.rolling.answer_rate', 66.67)
            ->assertJsonPath('data.rolling.abandoned', 2)
            ->assertJsonPath('data.rolling.dispositions', ['DROP' => 2, 'SALE' => 1])
            ->assertJsonPath('data.time_scope.start', '2026-08-26T23:50:00+08:00')
            ->assertJsonPath('data.time_scope.end', '2026-08-27T00:05:00+08:00')
            ->assertJsonPath('data.today.total_calls', 9);
        Http::assertSent(fn ($request) => ($request->data()['function'] ?? null) === 'call_status_stats'
            && ($request->data()['campaigns'] ?? null) === 'CAMP_A-CAMP_B');

        $agentFeedAvailable = false;
        $dialer->table('vicidial_log')->where('status', 'DROP')->update(['status' => 'UNCLASSIFIED']);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.availability.status', 'degraded')
            ->assertJsonPath('data.metrics.active_agents', null)
            ->assertJsonPath('data.rolling.calls_initiated', 3)
            ->assertJsonPath('data.rolling.answered', null)
            ->assertJsonPath('data.rolling.answer_rate', null)
            ->assertJsonPath('data.today.total_calls', 9);

        $this->travel(20)->minutes();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.rolling.available', true)
            ->assertJsonPath('data.rolling.calls_initiated', 0)
            ->assertJsonPath('data.rolling.answered', 0);
    }

    public function test_today_matches_historical_in_the_report_timezone_and_live_keeps_its_operational_window(): void
    {
        config(['vicidial.report_timezone' => 'Asia/Manila']);
        Carbon::setTestNow(Carbon::parse('2026-08-26T16:00:00Z'));

        try {
            $campaign = Campaign::factory()->create(['code' => 'campaign-a', 'name' => 'Campaign A']);
            $server = VicidialServer::factory()->create([
                'campaign_code' => 'campaign-a',
                'api_url' => 'https://reports-a.example/agc/api.php',
                'api_user' => 'report-user',
                'api_pass' => 'report-pass',
            ]);
            $this->mock(VicidialHistoricalCallProvider::class)->shouldReceive('withConnection')
                ->andThrow(new \PDOException('Dialer unavailable', 2002));
            $this->mapCampaign($campaign, $server, 'campaign-a', 'VICICAMP');
            CallSession::factory()->create([
                'campaign_code' => 'campaign-a',
                'status' => CallSession::STATUS_COMPLETED,
                'dialed_at' => now()->subMinutes(5),
                'answered_at' => now()->subMinutes(5)->addSeconds(10),
                'ended_at' => now()->subMinutes(5)->addSeconds(70),
                'call_duration_seconds' => 60,
                'disposition_code' => 'SALE',
                'disposition_at' => now()->subMinutes(4),
            ]);
            $this->app->make(\App\Services\CampaignService::class)->clearCampaignsCache();

            Http::fake(function ($request) {
                return match ($request->data()['function'] ?? null) {
                    'logged_in_agents' => Http::response("user|status\n", 200),
                    'agent_stats_export' => Http::response("user|calls\n", 200),
                    'call_status_stats' => Http::response('VICICAMP|9|4|12-9|SALE-9', 200),
                    default => Http::response('', 200),
                };
            });

            $user = User::factory()->create(['role' => User::ROLE_TEAM_LEADER]);
            $live = $this->actingAs($user)
                ->withSession(['campaign' => 'campaign-a', 'campaign_name' => 'Campaign A'])
                ->getJson(route('api.reports.live', ['campaign' => 'campaign-a']));

            $live->assertOk()
                ->assertJsonPath('data.mode', 'live')
                ->assertJsonPath('data.availability.status', 'unavailable')
                ->assertJsonPath('data.sources.rolling_calls.status', 'unavailable')
                ->assertJsonPath('data.rolling.calls_initiated', null)
                ->assertJsonPath('data.rolling.answered', null)
                ->assertJsonPath('data.rolling.average_talk_seconds', null)
                ->assertJsonPath('data.time_scope.label', 'Last 15 minutes');

            $today = $this->getJson(route('api.reports.today', ['campaign' => 'campaign-a']));
            $today->assertOk()
                ->assertJsonPath('data.mode', 'today')
                ->assertJsonPath('data.today.total_calls', 9)
                ->assertJsonPath('data.today.answered', 4)
                ->assertJsonPath('data.today.source', 'vicidial')
                ->assertJsonPath('data.today.available', true)
                ->assertJsonPath('data.today.label', 'Midnight → now')
                ->assertJsonPath('data.filters.query_date', '2026-08-27')
                ->assertJsonPath('data.report_scope.start', '2026-08-27T00:00:00+08:00')
                ->assertJsonPath('data.report_scope.days_open', true)
                ->assertJsonPath('data.report_scope.reconciliation', 'pending');

            Http::assertSentCount(6);
            $historical = $this->getJson(route('api.reports.dashboard', [
                'campaign' => 'campaign-a',
                'query_date' => '2026-08-27',
                'end_date' => '2026-08-27',
            ]))->assertOk();
            $this->assertSame($historical->json('data.summary'), $today->json('data.summary'));

            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => Http::response('', 503)]);
            $this->getJson(route('api.reports.today', ['campaign' => 'campaign-a']))
                ->assertOk()
                ->assertJsonPath('data.today.total_calls', null)
                ->assertJsonPath('data.today.source', 'unavailable')
                ->assertJsonPath('data.today.available', false);
        } finally {
            Carbon::setTestNow();
        }
    }
}
