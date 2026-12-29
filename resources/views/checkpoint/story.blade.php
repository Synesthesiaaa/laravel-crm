<!doctype html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $snapshot['year'] }} · {{ $snapshot['brand'] }}</title>
    <script>
        try { document.documentElement.dataset.theme = localStorage.getItem('theme') === 'light' ? 'light' : 'dark'; } catch {}
    </script>
    @vite(['resources/css/checkpoint.css', 'resources/js/checkpoint.js'])
</head>
@php
    $chapters = $snapshot['chapters'];
    $firstChapter = min($chapter, count($chapters) - 1);
    $offset = $snapshot['personality']['aura_offset'] ?? 0;
    $colors = $snapshot['aura'];
    $color = static fn (int $index): string => $colors[($index + $offset) % 3];
    $monthName = static fn (string $month, string $format): string => \Carbon\CarbonImmutable::parse($month.'-01')->format($format);
    $period = $snapshot['period'];
    $cutoff = \Carbon\CarbonImmutable::parse($period['cutoff'], $period['timezone'])->format('M j, Y');
    $asOf = \Carbon\CarbonImmutable::parse($period['until_exclusive'])->setTimezone($period['timezone']);
    $early = !str_ends_with($period['cutoff'], '-12-31')
        || $asOf->lessThan(\Carbon\CarbonImmutable::parse($period['cutoff'], $period['timezone'])->addDay());
    $format = static fn ($value): string => number_format($value, floor($value) == $value ? 0 : (round($value, 1) == $value ? 1 : 2));
@endphp
<body>
    <div class="wrapped" data-wrapped data-initial="{{ $firstChapter }}" data-completed="{{ (int) $completed }}"
         data-run="{{ $runId }}" data-progress="{{ $progressUrl }}"
         style="--aura-one: {{ $color(0) }}; --aura-two: {{ $color(1) }}; --aura-three: {{ $color(2) }}">
        <div class="wrapped-art" aria-hidden="true"><i></i><i></i><i></i></div>
        <header class="wrapped-header">
            <div class="wrapped-top">
                <p class="wrapped-brand">{{ $snapshot['brand'] }} <span>{{ $snapshot['year'] }}</span></p>
                <div class="wrapped-tools">
                    @if ($mode)<span class="wrapped-mode">{{ $mode }}</span>@endif
                    <button hidden type="button" data-theme-toggle aria-pressed="false">Light mode</button>
                    <a href="{{ $exit }}">Exit recap</a>
                </div>
            </div>
            <nav class="wrapped-track" aria-label="Chapters" hidden>
                @foreach ($chapters as $item)
                    <button type="button" data-jump="{{ $loop->index }}" aria-label="{{ $item['title'] }}"><span></span></button>
                @endforeach
            </nav>
            <div class="wrapped-scope">
                <span>{{ $early ? 'Interim reporting cutoff' : 'Reporting cutoff' }} <time datetime="{{ $period['cutoff'] }}">{{ $cutoff }}</time></span>
                <span>{{ $period['timezone'] }}</span>
            </div>
        </header>

        <main class="wrapped-main" id="recap">
            @foreach ($chapters as $item)
                <section class="wrapped-chapter" data-chapter="{{ $item['kind'] }}" aria-labelledby="wrapped-heading-{{ $loop->index }}">
                    <div class="wrapped-copy">
                        @if ($item['kind'] === 'welcome')
                            <p class="wrapped-kicker">Your year starts here</p>
                            <h1 id="wrapped-heading-{{ $loop->index }}" tabindex="-1">Hello,<br>{{ $name }}.</h1>
                        @else
                            <h2 id="wrapped-heading-{{ $loop->index }}" tabindex="-1">{{ $item['title'] }}</h2>
                        @endif
                        @isset($item['profile'])
                            <p class="wrapped-profile">{{ $item['profile'] }}</p>
                        @endisset
                        @if ($item['body'] !== '')
                            <p class="wrapped-body">{{ $item['body'] }}</p>
                        @endif
                        @if ($item['kind'] === 'personality')
                            <p class="wrapped-note">A celebration of your recorded work. This profile carries no formal performance rating.</p>
                        @endif
                    </div>
                    @if ($item['metrics'] !== [])
                        <dl class="wrapped-metrics">
                            @foreach ($item['metrics'] as $metric)
                                <div>
                                    <dt>{{ $metric['label'] }}</dt>
                                    <dd><span class="wrapped-sr">{{ $format($metric['value']) }}</span><span aria-hidden="true" data-count="{{ $metric['value'] }}">{{ $format($metric['value']) }}</span>@if ($metric['unit'])<small>{{ $metric['unit'] }}</small>@endif</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                    @isset($item['chart'])
                        <figure class="wrapped-chart">
                            <figcaption>{{ $item['chart_label'] }} by month</figcaption>
                            @php($maximum = max(1, max($item['chart'])))
                            <div class="wrapped-bars" aria-label="Select a month for details">
                                @foreach ($item['chart'] as $month => $value)
                                    <button type="button" data-chart-detail="{{ $monthName($month, 'F') }} · {{ $format($value) }} {{ strtolower($item['chart_label']) }}"
                                            aria-label="{{ $monthName($month, 'F') }}, {{ $format($value) }} {{ $item['chart_label'] }}">
                                        <span>{{ $monthName($month, 'M') }}</span>
                                        <i aria-hidden="true" style="--bar: {{ $value / $maximum * 100 }}%"></i>
                                        <b>{{ $format($value) }}</b>
                                    </button>
                                @endforeach
                            </div>
                            <output class="wrapped-chart-detail" aria-live="polite">Select a month to explore.</output>
                        </figure>
                    @endisset
                    @isset($item['achievements'])
                        <ul class="wrapped-awards">
                            @foreach ($item['achievements'] as $award)
                                <li style="--award-delay: {{ $loop->index * 100 }}ms">
                                    <strong>{{ $award['title'] }}</strong>
                                    <span>{{ $award['reason'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endisset
                    @if ($item['kind'] === 'summary')
                        <div class="wrapped-summary-actions">
                            @if ($export)
                                <button type="button" class="wrapped-primary" data-export hidden>Download summary PNG</button>
                                <p class="wrapped-note" data-export-status role="status"></p>
                            @endif
                            <details class="wrapped-sources">
                                <summary>Reporting period and sources</summary>
                                <p>From {{ \Carbon\CarbonImmutable::parse($period['from'])->setTimezone($period['timezone'])->format('M j, Y H:i') }} until {{ $asOf->format('M j, Y H:i') }} (exclusive), {{ $period['timezone'] }}.</p>
                                <p>Generated {{ $generatedAt?->setTimezone($period['timezone'])->format('M j, Y H:i') }} · Metric version {{ $snapshot['version'] }}</p>
                                @foreach ($snapshot['coverage'] as $note)<p>{{ $note }}</p>@endforeach
                                @foreach (array_unique(array_column($snapshot['metrics'], 'source')) as $source)<p>{{ $source }}</p>@endforeach
                                @foreach ($snapshot['metrics'] as $metric)
                                    @isset($metric['definition'])<p>{{ $metric['definition'] }}</p>@endisset
                                @endforeach
                            </details>
                        </div>
                    @endif
                </section>
            @endforeach
        </main>

        <footer class="wrapped-controls" hidden>
            <button type="button" data-prev>Back</button>
            <button type="button" data-play aria-pressed="false">Auto-play</button>
            <span data-position class="wrapped-position" aria-live="polite"></span>
            <button type="button" data-replay hidden>Replay</button>
            <button type="button" class="wrapped-primary" data-next>Next</button>
            <button type="button" class="wrapped-primary" data-finish hidden>Finish recap</button>
        </footer>
        <p class="wrapped-save" data-save-message role="status" hidden></p>
        <button type="button" class="wrapped-save-retry" data-save-retry hidden>Retry saving</button>
    </div>
    @if ($export)
        <script type="application/json" id="wrapped-export-data">{!! json_encode([
            'year' => $snapshot['year'],
            'cutoff' => $cutoff,
            'brand' => $snapshot['brand'],
            'aura' => [$color(0), $color(1), $color(2)],
            'personality' => $snapshot['personality']['title'] ?? null,
            'metrics' => array_slice(array_values(array_intersect_key($snapshot['metrics'], array_flip(['calls','sales','captures','attendance','imports','email']))), 0, 3),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    @endif
</body>
</html>
