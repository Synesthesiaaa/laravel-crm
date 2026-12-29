<?php

namespace Tests\Feature;

use App\Jobs\GenerateUserCheckpoint;
use App\Models\AttendanceLog;
use App\Models\Campaign;
use App\Models\Checkpoint;
use App\Models\CheckpointRun;
use App\Models\CrmCallHistory;
use App\Models\Form;
use App\Models\FormField;
use App\Models\TelephonyCallHistory;
use App\Models\User;
use App\Services\Checkpoint\CheckpointRollout;
use App\Services\DashboardStatsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CheckpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkpoint_migration_can_resume_without_recreating_existing_schema(): void
    {
        $checkpoint = $this->edition();
        Schema::table('telephony_call_histories', fn ($table) => $table->dropIndex('checkpoint_calls_user_report_period'));

        $migration = require database_path('migrations/2026_12_29_000001_create_checkpoint_tables.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('checkpoints', ['id' => $checkpoint->id]);
        $this->assertTrue(Schema::hasIndex('telephony_call_histories', 'checkpoint_calls_user_report_period'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC', 'vicidial.report_timezone' => 'UTC', 'checkpoint.connection' => 'sync']);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00:00', 'UTC'));
        $this->withoutVite();
    }

    public function test_personal_metrics_are_deduplicated_and_use_the_manila_cutoff(): void
    {
        $agent = $this->employee();
        $other = $this->employee();
        $this->recordCall($agent, 'before-year', '2025-12-31 15:59:59', true);
        $this->recordCall($agent, 'start', '2025-12-31 16:00:00', true);
        $this->recordCall($agent, 'start', '2025-12-31 16:00:00', true, campaign: 2);
        $this->recordCall($agent, 'end', '2026-12-20 15:59:59', false, direction: 'INBOUND');
        $this->recordCall($agent, 'after', '2026-12-20 16:00:00', true);
        $this->recordCall($other, 'other', '2026-12-20 12:00:00', true);
        $this->loginDay($agent, '2026-12-10 12:00:00');
        $this->loginDay($agent, '2026-12-10 13:00:00');

        $edition = $this->edition(['minimum_activity' => 1]);
        $run = $this->generate($edition, [$agent->id]);
        $summary = $run->summaries()->sole();
        $snapshot = $summary->snapshot;

        $this->assertSame(2, $snapshot['metrics']['calls']['value']);
        $this->assertSame(1, $snapshot['metrics']['inbound']['value']);
        $this->assertSame(1, $snapshot['metrics']['outbound']['value']);
        $this->assertSame(1, $snapshot['metrics']['answered']['value']);
        $this->assertEquals(50, $snapshot['metrics']['answer_rate']['value']);
        $this->assertSame(1, $snapshot['metrics']['attendance']['value']);
        $this->assertArrayNotHasKey('talk_hours', $snapshot['metrics']);
        $this->assertSame('2026-12-21T00:00:00+08:00', $snapshot['period']['until_exclusive']);
        $this->assertStringNotContainsString('Recorded calls', $summary->getRawOriginal('snapshot'));
        $this->assertStringNotContainsString('customer-secret', json_encode($snapshot));
    }

    public function test_incomplete_classifications_and_role_specific_metrics_are_omitted(): void
    {
        $agent = $this->employee();
        $admin = $this->employee(User::ROLE_ADMIN);
        $this->recordCall($agent, 'yes', '2026-01-05 01:00:00', true);
        $this->recordCall($agent, 'unclassified', '2026-01-05 01:05:00', null);
        $this->recordCall($admin, 'admin-call', '2026-01-05 01:00:00', true);
        $this->loginDay($admin, '2026-01-05 12:00:00');
        $edition = $this->edition();
        $run = $this->generate($edition);
        $summaries = $run->summaries()->get()->keyBy('user_id');
        $agentRecap = $summaries[$agent->id]->snapshot;
        $adminRecap = $summaries[$admin->id]->snapshot;

        $this->assertArrayNotHasKey('answer_rate', $agentRecap['metrics']);
        $this->assertArrayNotHasKey('answered', $agentRecap['metrics']);
        $this->assertArrayNotHasKey('calls', $adminRecap['metrics']);
        $this->assertSame('limited', $adminRecap['status']);
        $this->assertNull($adminRecap['personality']);
        $this->assertContains('limited', array_column($adminRecap['chapters'], 'kind'));
    }

    public function test_eligibility_progress_notification_and_revision_switch_are_private(): void
    {
        $agent = $this->employee();
        $other = $this->employee(User::ROLE_ADMIN);
        $edition = $this->edition(['roles' => [User::ROLE_AGENT]]);
        $run = $this->generate($edition);
        $summary = $run->summaries()->sole();
        $this->assertSame($agent->id, $summary->user_id);

        $this->get(route('checkpoint.show', 2026))->assertRedirect(route('login'));
        $this->actingAs($agent)->get(route('checkpoint.show', 2026))->assertNotFound();
        $this->get(route('admin.checkpoint.preview', $summary))->assertForbidden();
        $this->post(route('admin.checkpoint.publish', $run))->assertForbidden();
        $this->rollout()->publish($run);
        $this->rollout()->tick();
        $this->rollout()->tick();

        $this->assertSame(1, $agent->notifications()->where('type', CheckpointRollout::NOTIFICATION)->count());
        $notification = $agent->notifications()->where('type', CheckpointRollout::NOTIFICATION)->sole();
        $this->getJson(route('api.notifications.detail', ['key' => 'database:'.$notification->id]))
            ->assertOk()->assertJsonPath('detail.action', route('checkpoint.show', 2026));
        $this->actingAs($other)->get(route('checkpoint.show', 2026))->assertNotFound();
        $this->postJson(route('checkpoint.progress', 2026), ['event' => 'start', 'chapter' => 0, 'run' => $run->id])->assertNotFound();
        $response = $this->actingAs($agent)->get(route('checkpoint.show', 2026))->assertOk()->assertSee('Your year starts here');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $progress = route('checkpoint.progress', 2026);
        $this->postJson($progress, ['event' => 'complete', 'chapter' => 0, 'run' => $run->id])->assertUnprocessable();
        $this->postJson($progress, ['event' => 'progress', 'chapter' => 1, 'run' => $run->id])->assertNoContent();
        $this->get(route('checkpoint.show', 2026))->assertSee('data-initial="1"', false);
        $this->postJson($progress, ['event' => 'complete', 'chapter' => $summary->chapter_count - 1, 'run' => $run->id])->assertNoContent();
        $this->get(route('checkpoint.index'))->assertSee('Revisit');

        $replacement = $this->generate($edition);
        $this->postJson($progress, ['event' => 'start', 'chapter' => 0, 'run' => $run->id])->assertNoContent();
        $this->rollout()->publish($replacement);
        $this->postJson($progress, ['event' => 'progress', 'chapter' => 1, 'run' => $run->id])->assertConflict();
        $this->get(route('checkpoint.show', 2026))->assertSee('data-initial="0"', false);
        $this->rollout()->unpublish($edition);
        $this->get(route('checkpoint.show', 2026))->assertNotFound();
        $this->assertFalse($agent->notifications()->where('type', CheckpointRollout::NOTIFICATION)->exists());
    }

    public function test_super_admin_preview_and_test_publication_do_not_open_the_annual_edition(): void
    {
        $agent = $this->employee();
        $other = $this->employee();
        $admin = $this->employee(User::ROLE_SUPER_ADMIN);
        $edition = $this->edition();
        $this->actingAs($admin)->get(route('admin.checkpoint.index', ['year' => 2026]))->assertOk()->assertSee('CRM Checkpoint');
        $this->post(route('admin.checkpoint.generate', $edition), ['test_users' => $agent->username])->assertRedirect();
        $run = $edition->runs()->sole();
        $this->rollout()->advance($run);
        $this->rollout()->advance($run);
        $this->get(route('admin.checkpoint.run', $run))->assertOk()->assertSee('Preview');
        $this->get(route('admin.checkpoint.preview', $run->summaries()->sole()))->assertOk()->assertSee('Super Admin preview');
        $this->post(route('admin.checkpoint.publish', $run))->assertRedirect();
        $testUrl = route('checkpoint.show', ['year' => 2026, 'test' => 1]);
        $this->actingAs($other)->get($testUrl)->assertNotFound();
        $this->actingAs($agent)->get($testUrl)->assertOk()->assertSee('Test edition');
        $this->get(route('checkpoint.show', 2026))->assertNotFound();
        $this->assertDatabaseCount('checkpoint_engagements', 0);
    }

    public function test_dispatch_is_bounded_and_failed_or_stale_attempts_are_safe_to_retry(): void
    {
        $this->employee();
        $edition = $this->edition();
        $run = $this->rollout()->start($edition);
        Bus::fake();
        $this->rollout()->advance($run);
        $this->rollout()->advance($run);
        Bus::assertBatchCount(1);
        $summary = $run->summaries()->sole();
        $old = new GenerateUserCheckpoint($summary->id, $summary->dispatch_token);
        $old->failed(null);
        $this->rollout()->advance($run);
        $this->assertSame('review', $run->fresh()->status);
        $this->rollout()->retry($run);
        $this->rollout()->advance($run);
        $old->failed(null);
        $this->assertSame('pending', $summary->fresh()->status);
        $current = new GenerateUserCheckpoint($summary->id, $summary->fresh()->dispatch_token);
        $current->handle(app(\App\Services\Checkpoint\CheckpointMetrics::class), app(\App\Services\Checkpoint\CheckpointStory::class));
        $current->failed(null);
        $this->rollout()->advance($run);
        $this->assertSame('ready', $summary->fresh()->status);
        $this->assertSame('review', $run->fresh()->status);
        $this->assertSame(1, $run->summaries()->count());
    }

    public function test_database_worker_processes_the_named_checkpoint_lane(): void
    {
        $this->employee();
        config(['checkpoint.connection' => 'database']);
        $run = $this->rollout()->start($this->edition());
        $this->rollout()->advance($run);
        $this->assertDatabaseHas('jobs', ['queue' => 'checkpoint']);
        $this->assertSame('pending', $run->summaries()->sole()->status);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'checkpoint', '--once' => true])
            ->assertSuccessful();
        $this->rollout()->advance($run);

        $this->assertDatabaseMissing('jobs', ['queue' => 'checkpoint']);
        $this->assertSame('review', $run->fresh()->status);
        $this->assertSame('ready', $run->summaries()->sole()->status);
    }

    public function test_generation_keeps_large_cohorts_in_a_bounded_dispatch_window(): void
    {
        User::factory()->count(30)->create(['role' => User::ROLE_AGENT, 'created_at' => '2025-01-01 00:00:00']);
        config(['checkpoint.concurrency' => 1]);
        Bus::fake();
        $run = $this->rollout()->start($this->edition());
        $this->rollout()->advance($run);
        $this->rollout()->advance($run);

        $this->assertSame(30, $run->summaries()->count());
        $this->assertSame(25, $run->summaries()->whereNotNull('dispatch_token')->count());
        Bus::assertBatchCount(1);
    }

    public function test_test_recap_before_the_cutoff_uses_only_observed_history(): void
    {
        $agent = $this->employee();
        $edition = $this->edition();
        $edition->update(['cutoff' => '2026-12-31']);
        $this->recordCall($agent, 'future', '2026-12-22 13:00:00', true);
        $preview = $this->generate($edition, [$agent->id])->summaries()->sole()->snapshot;

        $this->assertSame('2026-12-22', $preview['period']['cutoff']);
        $this->assertSame('2026-12-22T20:00:00+08:00', $preview['period']['until_exclusive']);
        $this->assertArrayNotHasKey('calls', $preview['metrics']);
    }

    public function test_scheduler_stages_then_publishes_and_creates_next_edition_from_template(): void
    {
        $this->employee();
        $edition = $this->edition();
        $edition->update([
            'enabled' => true, 'repeat_annually' => true,
            'publish_at' => CarbonImmutable::parse('2026-12-24 04:00:00', 'UTC'),
        ]);
        $this->artisan('checkpoints:rollout')->assertSuccessful();
        $this->artisan('checkpoints:rollout')->assertSuccessful();
        $this->assertNull($edition->fresh()->published_run_id);
        $this->assertSame('review', $edition->runs()->sole()->status);

        $this->travelTo(CarbonImmutable::parse('2026-12-24 04:01:00', 'UTC'));
        $this->artisan('checkpoints:rollout')->assertSuccessful();
        $this->assertSame($edition->runs()->sole()->id, $edition->fresh()->published_run_id);
        $this->travelTo(CarbonImmutable::parse('2027-01-01 04:00:00', 'UTC'));
        $this->artisan('checkpoints:rollout')->assertSuccessful();
        $next = Checkpoint::query()->where('year', 2027)->sole();
        $this->assertSame('2027-12-20', $next->cutoff);
        $this->assertSame('2027-12-24 04:00:00', $next->publish_at->toDateTimeString());
        $this->assertNull($next->published_run_id);
    }

    public function test_sales_reconcile_with_dashboard_rules_and_use_the_submission_owner(): void
    {
        $agent = $this->employee();
        $other = $this->employee();
        $campaign = Campaign::query()->create(['code' => 'cp_sales', 'name' => 'Sales', 'is_active' => true]);
        Schema::create('checkpoint_sale_fixture', function ($table): void {
            $table->id();
            $table->string('agent');
            $table->decimal('sale_amount', 12, 2)->nullable();
            $table->timestamps();
        });
        Form::query()->create([
            'campaign_code' => $campaign->code, 'form_code' => 'sales', 'name' => 'Sales',
            'table_name' => 'checkpoint_sale_fixture', 'is_active' => true,
        ]);
        FormField::query()->create([
            'campaign_code' => $campaign->code, 'form_type' => 'sales', 'field_name' => 'sale_amount',
            'field_label' => 'Sale amount', 'field_type' => 'number', 'is_sale_amount' => true,
        ]);
        foreach ([[$agent, 125], [$agent, null], [$other, 200]] as [$owner, $amount]) {
            $at = '2026-06-05 12:00:00';
            $id = DB::table('checkpoint_sale_fixture')->insertGetId([
                'agent' => $owner->username, 'sale_amount' => $amount, 'created_at' => $at, 'updated_at' => $at,
            ]);
            CrmCallHistory::query()->create([
                'user_id' => $owner->id, 'agent' => 'Legacy name', 'record_id' => $id, 'status' => 'RECORDED',
                'campaign_code' => $campaign->code, 'form_type' => 'sales', 'created_at' => $at,
            ])->forceFill(['created_at' => $at])->save();
        }
        $report = app(DashboardStatsService::class)->getSalesKpisForCampaign('cp_sales', Carbon::parse('2026-01-01'), Carbon::parse('2026-12-20'));
        $run = $this->generate($this->edition());
        $summaries = $run->summaries()->get()->keyBy('user_id');

        $this->assertSame(2, $report['sales']);
        $this->assertSame($report['sales'], $summaries->sum(fn ($summary) => $summary->snapshot['metrics']['sales']['value']));
        $this->assertSame(1, $summaries[$agent->id]->snapshot['metrics']['sales']['value']);
    }

    public function test_admin_settings_validate_cutoff_and_allow_per_role_thresholds(): void
    {
        $admin = $this->employee(User::ROLE_SUPER_ADMIN);
        $settings = [
            ...config('checkpoint.defaults'),
            'year' => 2026, 'timezone' => 'Asia/Manila', 'cutoff' => '2026-12-20',
            'publish_at' => '2026-12-22T12:00', 'enabled' => 1, 'repeat_annually' => 1,
            'role_achievements' => [User::ROLE_AGENT => ['century' => 20, 'growth' => '', 'consistency' => 0]],
        ];
        $route = route('admin.checkpoint.save');
        $this->actingAs($admin)->postJson($route, [...$settings, 'cutoff' => '2027-01-01'])->assertUnprocessable();
        $this->postJson($route, [...$settings, 'publish_at' => '2026-12-20T23:59'])->assertUnprocessable();
        $this->post($route, $settings)->assertRedirect(route('admin.checkpoint.index', ['year' => 2026]));
        $edition = Checkpoint::query()->sole();
        $this->assertSame('2026-12-22 04:00:00', $edition->publish_at->toDateTimeString());
        $this->assertSame(['century' => 20, 'consistency' => 0], $edition->settings['role_achievements'][User::ROLE_AGENT]);
    }

    public function test_migration_rolls_back_and_reapplies_without_removing_crm_source_tables(): void
    {
        $path = 'database/migrations/2026_12_29_000001_create_checkpoint_tables.php';
        $this->assertTrue(Schema::hasColumn('telephony_call_histories', 'human_answered'));
        $this->artisan('migrate:rollback', ['--path' => [$path], '--step' => 1, '--force' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('checkpoints'));
        $this->assertFalse(Schema::hasColumn('telephony_call_histories', 'human_answered'));
        $this->assertTrue(Schema::hasTable('agent_capture_records'));
        $this->assertTrue(Schema::hasTable('lead_imports'));
        $this->artisan('migrate', ['--path' => [$path], '--force' => true])->assertSuccessful();
        $this->assertTrue(Schema::hasTable('checkpoint_user_summaries'));
        $this->assertTrue(Schema::hasColumn('telephony_call_histories', 'human_answered'));
    }

    private function employee(string $role = User::ROLE_AGENT): User
    {
        return User::factory()->create(['role' => $role, 'created_at' => '2025-01-01 00:00:00']);
    }

    private function edition(array $settings = []): Checkpoint
    {
        return Checkpoint::query()->create([
            'year' => 2026, 'cutoff' => '2026-12-20', 'timezone' => 'Asia/Manila',
            'settings' => array_replace(config('checkpoint.defaults'), $settings),
        ]);
    }

    private function generate(Checkpoint $edition, ?array $testUsers = null): CheckpointRun
    {
        $run = $this->rollout()->start($edition, $testUsers);
        $this->rollout()->advance($run);
        $this->rollout()->advance($run);

        return $run->fresh();
    }

    private function rollout(): CheckpointRollout
    {
        return app(CheckpointRollout::class);
    }

    private function recordCall(User $user, string $key, string $at, ?bool $answered, int $campaign = 1, string $direction = 'OUTBOUND'): void
    {
        TelephonyCallHistory::query()->create([
            'crm_user_id' => $user->id, 'crm_campaign_id' => $campaign, 'vicidial_server_id' => 1,
            'source_table' => $direction === 'INBOUND' ? 'vicidial_closer_log' : 'vicidial_log',
            'source_unique_id' => $key, 'call_started_at' => $at, 'direction' => $direction,
            'human_answered' => $answered, 'phone_number' => 'customer-secret',
        ]);
    }

    private function loginDay(User $user, string $at): void
    {
        AttendanceLog::query()->create(['user_id' => $user->id, 'event_type' => 'login', 'event_time' => $at]);
    }
}
