<?php

namespace Tests\Feature\Admin;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmailCampaignMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_migrations_roll_back_and_reapply_without_removing_legacy_campaigns(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $actor = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $template = EmailTemplate::create(['created_by_user_id' => $actor->id, 'name' => 'Legacy message', 'subject' => 'Legacy subject', 'html_body' => 'Original plain text']);
        $campaign = EmailCampaign::create(['created_by_user_id' => $actor->id, 'email_template_id' => $template->id, 'name' => 'Legacy campaign', 'purpose' => 'marketing', 'attachment_mode' => 'none', 'status' => 'draft', 'recipient_count' => 1]);
        EmailCampaignRecipient::create(['email_campaign_id' => $campaign->id, 'email' => 'legacy@example.com', 'status' => 'pending']);
        $emailMigrations = [
            'database/migrations/2026_11_11_100000_extend_email_campaign_lifecycle.php',
            'database/migrations/2026_11_11_100100_create_email_audience_management.php',
            'database/migrations/2026_11_11_100200_add_email_feedback_and_suppressions.php',
            'database/migrations/2026_11_11_100300_create_protected_email_imports.php',
            'database/migrations/2026_11_11_100400_add_email_approval_preparation.php',
        ];
        $this->artisan('migrate:rollback', [
            '--path' => $emailMigrations,
            '--step' => DB::table('migrations')->count(),
            '--force' => true,
        ])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('email_campaign_attempts'));
        $this->assertFalse(Schema::hasColumn('email_campaigns', 'management_version'));
        $this->assertTrue(Schema::hasTable('checkpoints'));
        $this->assertSame('Legacy campaign', DB::table('email_campaigns')->where('id', $campaign->id)->value('name'));
        $this->assertDatabaseCount('email_campaign_recipients', 1);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertTrue(Schema::hasTable('email_campaign_attempts'));
        $this->assertSame(1, (int) $campaign->fresh()->management_version);
        $this->assertSame('text', $template->fresh()->body_format);
        $this->assertSame('Original plain text', $template->fresh()->html_body);
    }
}
