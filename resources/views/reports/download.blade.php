@php
    $summary = $report['summary'];
    $outcomes = $report['leads'];
    $inventory = $outcomes['inventory'];
    $metricVersion = $report['metric_version'] ?? 1;
    $currentMetrics = $metricVersion >= 2;
    $dispositionMetrics = $metricVersion >= 3;
    $number = static fn ($value) => $value === null ? 'Unavailable' : number_format($value);
    $rate = static fn ($value, $total) => $total === 0 ? '—' : ($value === null ? 'Unavailable' : number_format($value, 2).'%');
@endphp
<h1>VICIdial Reports</h1>
<p><b>CRM Campaign</b> {{ $report['campaign'] }}<br />
<b>VICIdial Campaigns</b> {{ $report['mapped_campaigns'] }}<br />
<b>Call Period</b> {{ $report['start'] }} to {{ $report['end'] }} ({{ $report['timezone'] }})<br />
<b>Disposition Scope</b> {{ str_replace('_', ' ', $report['disposition_scope']) }}
@if($report['ingroups'])<br /><b>In-groups</b> {{ $report['ingroups'] }}@endif
@if($report['observed_at'])<br /><b>Call Report Fetched</b> {{ $report['observed_at'] }}@endif
@if($report['provisional'] || $report['reconciliation'] !== 'approved')
<br />{{ $report['provisional'] ? 'Provisional period. ' : '' }}{{ $report['reconciliation'] !== 'approved' ? 'Native VICIdial reconciliation pending.' : '' }}
@endif
</p>
<h2>Report Summary</h2>
<p><b>Total Leads</b> {{ $number($inventory['total'] ?? null) }} &nbsp; <b>Touched Leads</b> {{ $number($inventory['touched'] ?? null) }} &nbsp; <b>Untouched Leads</b> {{ $number($inventory['untouched'] ?? null) }} &nbsp; <b>{{ $currentMetrics ? 'Active Lists' : 'Active Leads' }}</b> {{ $number($inventory[$currentMetrics ? 'active_lists' : 'active'] ?? null) }}<br />
@if($dispositionMetrics)
    <b>Unclassified Leads</b> {{ $number($inventory['unclassified'] ?? null) }}<br />
@endif
<b>Call Attempts</b> {{ $number($summary['total_calls']) }} &nbsp; <b>Answered Attempts</b> {{ $number($summary['answered_calls']) }} &nbsp; <b>Answer Rate</b> {{ $summary['answer_rate'] === null ? 'Unavailable' : number_format($summary['answer_rate'], 2).'%' }}<br />
<b>Calls Matching Disposition Filter</b> {{ $number($summary['disposition_calls']) }} &nbsp; <b>Agents With Activity</b> {{ $number($summary['agents_with_activity']) }}<br />
@if($currentMetrics)
    <b>Contact Rate</b> {{ $rate($summary['contact_rate'], $summary['total_calls']) }} ({{ $number($summary['answered_calls']) }} answered calls / {{ $number($summary['total_calls']) }} total calls)<br />
    <b>Abandoned Rate</b> {{ $rate($summary['abandoned_rate'], $summary['total_calls']) }} ({{ $number($summary['abandoned_calls']) }} {{ $dispositionMetrics ? 'abandoned dispositions' : 'Agent Not Available' }} / {{ $number($summary['total_calls']) }} total calls)<br />
@else
    <b>Contact Rate</b> {{ $rate($outcomes['contact_rate'], $inventory['touched'] ?? null) }} ({{ $number($outcomes['connected_leads']) }} agent-connected leads / {{ $number($inventory['touched'] ?? null) }} touched leads since list reset)<br />
    <b>Abandoned Rate</b> {{ $rate($outcomes['abandoned_rate'], $outcomes['human_answered_calls']) }} ({{ $number($outcomes['abandoned_calls']) }} no-agent drops / {{ $number($outcomes['human_answered_calls']) }} human-answered outbound calls)<br />
@endif
<b>Sales Dispositions</b> {{ $number($outcomes['sales_calls']) }}</p>
@if($outcomes['sales_dispositions'])
    <p>{{ collect($outcomes['sales_dispositions'])->map(fn ($row) => $row['code'].' '.$number($row['count']))->join(' · ') }}</p>
@endif
<h2>VICIdial Lead Lists</h2>
@if($inventory)
    <p><b>Inventory as of</b> {{ $inventory['as_of'] }}<br />
    @if($dispositionMetrics)
        <b>All mapped campaigns</b> {{ implode(', ', $inventory['campaigns']) }}<br />Summary counts cover active lists. Lead groups use current dispositions.
    @elseif($currentMetrics)
        <b>All mapped campaigns</b> {{ implode(', ', $inventory['campaigns']) }}<br />Touched leads have been dialed at least once.
    @else
        Touched and untouched reflect each list’s last reset. Active leads are leads in enabled lists.
    @endif
    </p>
    @forelse($inventory['lists'] as $list)
        <h3>{{ $list['id'] }} · {{ $list['name'] }} ({{ $list['campaign'] }})</h3>
        <p>{{ $list['enabled'] ? 'Enabled' : 'Disabled' }} &nbsp; <b>Total</b> {{ $number($list['total']) }} &nbsp; <b>Touched</b> {{ $number($list['touched']) }} &nbsp; <b>Untouched</b> {{ $number($list['untouched']) }}
            @if($dispositionMetrics)
                &nbsp; <b>Unclassified</b> {{ $number($list['unclassified']) }}
            @endif
        </p>
        @if($list['statuses'])
            <table border="1" cellpadding="4">
                <thead><tr bgcolor="#e8eef6"><th width="20%">Disposition</th><th width="15%">{{ $dispositionMetrics ? 'Total' : 'Touched' }}</th><th width="15%">{{ $dispositionMetrics ? 'Lead group' : 'Untouched' }}</th><th width="50%">{{ $currentMetrics ? 'VICIdial attempt counter × leads' : 'Call attempts × leads' }}</th></tr></thead>
                @foreach($list['statuses'] as $status)
                    <tr>
                        <td width="20%">{{ $status['code'] ?: 'Unspecified' }}</td>
                        <td width="15%">{{ $number($status[$dispositionMetrics ? 'total' : 'touched']) }}</td>
                        <td width="15%">{{ $dispositionMetrics ? ucfirst($status['group']) : $number($status['untouched']) }}</td>
                        <td width="50%">{{ collect($status['attempts'])->map(fn ($row) => ($row['count'] === 100 ? '100+' : $row['count']).' × '.$number($row['leads']))->join(', ') }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    @empty
        <p>{{ $currentMetrics ? 'No VICIdial lists in the mapped campaigns.' : 'No VICIdial lists match the selected campaigns.' }}</p>
    @endforelse
@else
    <p>Lead inventory unavailable.</p>
@endif
