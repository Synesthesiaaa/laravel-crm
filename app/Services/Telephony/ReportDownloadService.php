<?php

namespace App\Services\Telephony;

use App\Models\User;
use TCPDF;

class ReportDownloadService
{
    public function snapshot(array $report, User $user): array
    {
        $filters = $report['filters'];
        $snapshot = json_encode([
            'metric_version' => 3,
            'campaign' => $filters['crm_campaign'],
            'mapped_campaigns' => $filters['campaigns'],
            'start' => $filters['query_date'],
            'end' => $filters['end_date'],
            'timezone' => $filters['timezone'],
            'disposition_scope' => $filters['disposition_scope'],
            'ingroups' => $filters['ingroups'],
            'observed_at' => $report['report_scope']['observed_at'],
            'provisional' => $report['report_scope']['days_open'],
            'reconciliation' => $report['report_scope']['reconciliation'],
            'summary' => $report['summary'],
            'leads' => $report['lead_report'],
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return [
            'snapshot' => $snapshot,
            'signature' => $this->sign($snapshot, $user),
        ];
    }

    public function valid(array $data, User $user): bool
    {
        return hash_equals($this->sign($data['snapshot'], $user), $data['signature']);
    }

    private function sign(string $snapshot, User $user): string
    {
        return hash_hmac('sha256', 'reports-pdf:'.$user->getKey().':'.$snapshot, (string) config('app.key'));
    }

    public function pdf(array $data): string
    {
        $pdf = new TCPDF;
        $pdf->SetTitle('VICIdial Reports');
        $pdf->setPrintHeader(false);
        $pdf->SetMargins(14, 14, 14);
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->AddPage();
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->writeHTML(view('reports.download', ['report' => $data])->render());

        return $pdf->Output('vicidial-report.pdf', 'S');
    }
}
