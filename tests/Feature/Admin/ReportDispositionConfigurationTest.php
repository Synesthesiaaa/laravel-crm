<?php

namespace Tests\Feature\Admin;

use App\Models\Campaign;
use App\Models\User;
use App\Services\Telephony\ReportDispositionSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportDispositionConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        Campaign::factory()->create(['code' => 'mbsales', 'name' => 'MB Sales']);
    }

    public function test_super_admin_can_configure_system_dispositions_for_reports(): void
    {
        $this->actingAs($this->superAdmin)
            ->withSession($this->campaignSession())
            ->get(route('admin.configuration', ['tab' => 'disposition']))
            ->assertOk()
            ->assertSee('Hide system dispositions by default')
            ->assertSee('name="system_disposition_codes"', false);

        $this->actingAs($this->superAdmin)
            ->withSession($this->campaignSession())
            ->post(route('admin.configuration.report-dispositions.update'), [
                'hide_system_dispositions' => '1',
                'system_disposition_codes' => 'na, AB; na',
            ])
            ->assertRedirect(route('admin.configuration', ['tab' => 'disposition']));

        $this->assertDatabaseHas('system_settings', [
            'setting_key' => ReportDispositionSettingsService::HIDE_SYSTEM_DISPOSITIONS_KEY,
            'setting_value' => '1',
        ]);
        $this->assertDatabaseHas('system_settings', [
            'setting_key' => ReportDispositionSettingsService::SYSTEM_DISPOSITION_CODES_KEY,
            'setting_value' => 'NA,AB',
        ]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->withSession($this->campaignSession())
            ->get(route('reports.index'))
            ->assertOk()
            ->assertDontSee('systemDispositionFilterLocked', false)
            ->assertSee('disposition_scope: "exclude_system"', false)
            ->assertSee('NA', false)
            ->assertSee('AB', false);
    }

    public function test_hiding_system_dispositions_requires_at_least_one_code(): void
    {
        $this->actingAs($this->superAdmin)
            ->withSession($this->campaignSession())
            ->from(route('admin.configuration', ['tab' => 'disposition']))
            ->post(route('admin.configuration.report-dispositions.update'), [
                'hide_system_dispositions' => '1',
                'system_disposition_codes' => '',
            ])
            ->assertRedirect(route('admin.configuration', ['tab' => 'disposition']))
            ->assertSessionHasErrors('system_disposition_codes');

        $this->assertDatabaseMissing('system_settings', [
            'setting_key' => ReportDispositionSettingsService::HIDE_SYSTEM_DISPOSITIONS_KEY,
        ]);
    }

    public function test_super_admin_can_save_and_clear_sales_codes_by_campaign(): void
    {
        $mbsales = Campaign::query()->where('code', 'mbsales')->firstOrFail();
        $pjli = Campaign::factory()->create(['code' => 'pjli', 'name' => 'PJLI']);
        $settings = app(ReportDispositionSettingsService::class);
        $page = route('admin.configuration', ['tab' => 'disposition']);
        $action = route('admin.configuration.report-dispositions.update');

        $this->actingAs($this->superAdmin)->withSession($this->campaignSession())
            ->get($page)->assertOk()->assertSee('Sales disposition codes')
            ->assertSee('name="sales_disposition_codes['.$pjli->id.']"', false);

        $this->post($action, ['sales_disposition_codes' => [
            $mbsales->id => 'sale, SSALE; sale',
            $pjli->id => "won\nrenewed",
        ]])->assertRedirect($page);

        $this->assertSame(['SALE', 'SSALE'], $settings->salesDispositionCodes($mbsales->id));
        $this->assertSame(['WON', 'RENEWED'], $settings->salesDispositionCodes($pjli->id));
        $this->get($page)->assertOk()->assertSee('WON, RENEWED');

        $this->post($action, ['sales_disposition_codes' => [$pjli->id => '']])->assertRedirect($page);

        $this->assertSame([], $settings->salesDispositionCodes($pjli->id));
        $this->assertSame(['SALE', 'SSALE'], $settings->salesDispositionCodes($mbsales->id));

        $this->from($page)->post($action, ['sales_disposition_codes' => [99999 => 'SALE']])
            ->assertRedirect($page)->assertSessionHasErrors('sales_disposition_codes');
    }

    public function test_outcome_codes_are_saved_per_campaign_and_overlapping_lead_groups_are_rejected(): void
    {
        $id = Campaign::query()->where('code', 'mbsales')->value('id');
        $other = Campaign::factory()->create()->id;
        $page = route('admin.configuration', ['tab' => 'disposition']);
        $action = route('admin.configuration.report-dispositions.update');
        $this->actingAs($this->superAdmin)->withSession($this->campaignSession());

        $this->post($action, ['outcome_disposition_codes' => [$id => [
            'touched' => 'sale, na, SALE', 'untouched' => 'new', 'abandoned' => 'drop; ab',
        ]]])->assertRedirect($page)->assertSessionHasNoErrors();
        $settings = app(ReportDispositionSettingsService::class);
        $this->assertSame(['touched' => ['SALE', 'NA'], 'untouched' => ['NEW'], 'abandoned' => ['DROP', 'AB']], $settings->outcomeDispositionCodes($id));
        $this->assertSame(['touched' => [], 'untouched' => ['NEW'], 'abandoned' => []], $settings->outcomeDispositionCodes($other));
        $this->get($page)->assertOk()->assertSee('DROP, AB');

        $this->from($page)->post($action, ['outcome_disposition_codes' => [$id => [
            'touched' => 'New', 'untouched' => ' NEW ', 'abandoned' => '',
        ]]])->assertRedirect($page)->assertSessionHasErrors("outcome_disposition_codes.$id.untouched");
        $this->assertSame(['DROP', 'AB'], $settings->outcomeDispositionCodes($id)['abandoned']);

        $this->post($action, ['outcome_disposition_codes' => [$id => [
            'touched' => '', 'untouched' => '', 'abandoned' => '',
        ]]])->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertSame(['touched' => [], 'untouched' => [], 'abandoned' => []], $settings->outcomeDispositionCodes($id));
    }

    public function test_non_super_admin_cannot_change_report_disposition_settings(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($user)
            ->withSession($this->campaignSession())
            ->post(route('admin.configuration.report-dispositions.update'), [
                'hide_system_dispositions' => '1',
                'system_disposition_codes' => 'NA,AB',
                'sales_disposition_codes' => [Campaign::query()->where('code', 'mbsales')->value('id') => 'SALE'],
                'outcome_disposition_codes' => [Campaign::query()->where('code', 'mbsales')->value('id') => [
                    'touched' => 'NA', 'untouched' => 'NEW', 'abandoned' => 'DROP',
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('system_settings', [
            'setting_key' => ReportDispositionSettingsService::HIDE_SYSTEM_DISPOSITIONS_KEY,
        ]);
    }

    /**
     * @return array{campaign: string, campaign_name: string}
     */
    private function campaignSession(): array
    {
        return ['campaign' => 'mbsales', 'campaign_name' => 'MB Sales'];
    }
}
