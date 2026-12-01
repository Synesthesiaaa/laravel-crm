<?php

namespace App\Http\Controllers;

use App\Services\CampaignService;
use App\Services\Telephony\CrmCampaignVicidialScopeResolver;
use App\Services\Telephony\ReportDispositionSettingsService;
use App\Services\Telephony\ReportDownloadService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class ReportsController extends Controller
{
    public function __construct(
        protected CampaignService $campaignService,
        protected CrmCampaignVicidialScopeResolver $scopeResolver,
        protected ReportDispositionSettingsService $reportDispositionSettingsService,
    ) {}

    public function index(Request $request): View
    {
        $campaigns = $this->campaignService->getCampaigns();
        $selectedCampaign = trim((string) $request->query('campaign', ''));
        if ($selectedCampaign === '' || ! isset($campaigns[$selectedCampaign])) {
            $selectedCampaign = trim((string) $request->session()->get('campaign', ''));
        }
        if ($selectedCampaign === '' || ! isset($campaigns[$selectedCampaign])) {
            $selectedCampaign = (string) array_key_first($campaigns);
        }
        $scope = $selectedCampaign !== ''
            ? $this->scopeResolver->resolve($selectedCampaign)
            : null;

        return view('reports.index', [
            'campaign' => $selectedCampaign,
            'campaignName' => $campaigns[$selectedCampaign]['name']
                ?? $request->session()->get('campaign_name', 'CRM'),
            'reportCampaigns' => $campaigns,
            'vicidialCampaignCodes' => $scope?->historicalCampaignCodes() ?? [],
            'reportDispositionSettings' => $this->reportDispositionSettingsService->resolve(),
        ]);
    }

    public function download(Request $request, ReportDownloadService $downloads): Response
    {
        $data = $request->validate([
            'snapshot' => ['required', 'string', 'max:4000000'],
            'signature' => ['required', 'string', 'size:64'],
        ]);
        abort_unless($downloads->valid($data, $request->user()), 403);

        return response($downloads->pdf(json_decode($data['snapshot'], true, flags: JSON_THROW_ON_ERROR)), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="vicidial-report.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
