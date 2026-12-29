<?php

namespace App\Services\Checkpoint;

use Carbon\CarbonImmutable;

class CheckpointStory
{
    public const ACHIEVEMENTS = [
        'century' => 'Century Club',
        'consistency' => 'Consistency Champion',
        'growth' => 'Growth Milestone',
    ];

    public const PERSONALITIES = [
        'growth' => 'The Momentum Maker',
        'consistency' => 'The Consistency Champion',
        'connections' => 'The Connection Builder',
        'operations' => 'The Milestone Breaker',
    ];

    public function build(array $metrics, array $series, array $fullMonths, int $minimum, array $thresholds, array $rules): array
    {
        $activityKeys = ['calls', 'sales', 'captures', 'imports', 'email', 'attendance'];
        $primary = collect($activityKeys)->first(fn ($key) => isset($series[$key]) && ($metrics[$key]['value'] ?? 0) > 0);
        $volumeKey = collect(array_slice($activityKeys, 0, -1))
            ->first(fn ($key) => $this->meets($metrics[$key]['value'] ?? null, $thresholds['century'] ?? null));
        $enough = collect($activityKeys)->contains(fn ($key) => ($metrics[$key]['value'] ?? 0) >= $minimum);
        $months = $primary === null ? [] : $series[$primary];
        $metricLabel = $primary === null ? '' : $metrics[$primary]['label'];
        $streak = $metrics['streak']['value'] ?? null;
        $growth = $this->growth($months, $fullMonths);
        $record = $this->personalRecord($months, $fullMonths);
        $peakMonth = $months === [] ? null : array_search(max($months), $months, true);
        $achievements = $enough ? $this->achievements($metrics, $volumeKey, $streak, $growth, $thresholds) : [];
        $personality = $enough ? $this->personality($metrics, $streak, $growth, $rules) : null;

        $chapters = [$this->chapter('welcome', 'Your year starts here', 'Take a moment to look back at the work you put into this year.')];
        if ($metrics !== []) {
            $chapters[] = $this->chapter('numbers', 'The year in numbers', '', array_slice(array_values($metrics), 0, 3));
        }
        if (! $enough) {
            $chapters[] = $this->chapter('limited', 'Every story starts somewhere', 'There’s limited CRM history for this reporting period. As more of your activity is recorded, future recaps can show more of your year.');
        }
        if (isset($metrics['attendance'])) {
            $chapters[] = $this->chapter('attendance', 'You showed up', $metrics['streak']['definition'] ?? 'These are the days you signed in to the CRM.', array_values(array_intersect_key($metrics, array_flip(['attendance', 'streak']))));
        }
        $connections = array_values(array_intersect_key($metrics, array_flip(['calls', 'inbound', 'outbound', 'answered', 'answer_rate', 'captures'])));
        if ($connections !== []) {
            $chapters[] = $this->chapter('connections', 'Making connections', 'Explore the call and form records linked to your account.', $connections);
        }
        if ($peakMonth !== null && count($months) >= 2 && $months[$peakMonth] > 0) {
            $chapters[] = [
                ...$this->chapter('peak', 'Your peak moment', $this->month($peakMonth).' had your highest recorded monthly count.', [
                    [...$metrics[$primary], 'value' => $months[$peakMonth]],
                ]),
                'chart' => $months,
                'chart_label' => $metricLabel,
            ];
        }
        if (isset($metrics['talk_hours'])) {
            $chapters[] = $this->chapter('hours', 'Time in conversation', 'Your recorded talk time across the period.', [$metrics['talk_hours']]);
        }
        if ($growth !== null) {
            $chapters[] = [
                ...$this->chapter('growth', 'Your growth arc', $metricLabel.' across two three-month periods with recorded activity.', [
                    ['value' => $growth['percent'], 'unit' => '%', 'label' => 'Change in recorded activity'],
                ]),
                'chart' => $growth['months'],
                'chart_label' => $metricLabel,
            ];
        }
        if ($record !== null && $primary !== null) {
            $chapters[] = $this->chapter('record', 'Against your own best', 'In '.$this->month($record['month']).', you exceeded your earlier complete-month high of '.number_format($record['previous']).'.', [
                [...$metrics[$primary], 'value' => $record['value']],
            ]);
        }
        if ($achievements !== []) {
            $chapters[] = [...$this->chapter('milestones', 'Milestones unlocked'), 'achievements' => $achievements];
        }
        $impact = array_values(array_intersect_key($metrics, array_flip(['campaigns', 'sales', 'imports', 'leads_imported', 'email', 'email_sent'])));
        if ($impact !== []) {
            $chapters[] = $this->chapter('impact', 'Your impact', 'Recorded contributions across your CRM work.', $impact);
        }
        if ($personality !== null) {
            $chapters[] = [
                ...$this->chapter('personality', 'Your performance personality', $personality['reason']),
                'profile' => $personality['title'],
            ];
        }
        $chapters[] = $this->chapter('summary', 'Your year at a glance', '', array_values($metrics));
        $chapters[] = $this->chapter('next', 'The next chapter', match ($personality['key'] ?? null) {
            'growth' => 'Think about what helped you build momentum and choose one habit to carry forward.',
            'consistency' => 'Build on the routines that made it easier to show up consistently.',
            'connections' => 'Pick one thing you learned from your customer conversations and share it with your team.',
            'operations' => 'Pick one workflow that helped your team move work forward and share what made it effective.',
            default => 'Choose one part of your work you’d like to build on next year.',
        });

        return [
            'metrics' => $metrics,
            'achievements' => $achievements,
            'personality' => $personality,
            'chapters' => $chapters,
            'status' => $enough ? 'full' : 'limited',
        ];
    }

    private function achievements(array $metrics, ?string $volumeKey, ?int $streak, ?array $growth, array $thresholds): array
    {
        $earned = [];
        if ($volumeKey !== null) {
            $earned[] = $this->achievement('century', $metrics[$volumeKey]['label'].' reached '.number_format($metrics[$volumeKey]['value']).' (threshold '.number_format($thresholds['century']).').');
        }
        if ($this->meets($streak, $thresholds['consistency'] ?? null)) {
            $earned[] = $this->achievement('consistency', $streak.' consecutive qualifying weeks. '.$metrics['streak']['definition']);
        }
        if ($this->meets($growth['percent'] ?? null, $thresholds['growth'] ?? null)) {
            $earned[] = $this->achievement('growth', 'Recorded activity rose '.$growth['percent'].'% between the two comparison periods.');
        }

        return $earned;
    }

    private function personality(array $metrics, ?int $streak, ?array $growth, array $rules): ?array
    {
        $operations = collect(['sales', 'captures', 'imports', 'email'])
            ->map(fn ($key) => $metrics[$key] ?? null)
            ->first(fn ($metric) => $this->meets($metric['value'] ?? null, $rules['operations'] ?? null));
        $profile = match (true) {
            $this->meets($growth['percent'] ?? null, $rules['growth'] ?? null) => [
                'growth', 'Your recorded activity rose '.$growth['percent'].'% between the two comparison periods.', 1,
            ],
            $this->meets($streak, $rules['consistency'] ?? null) => [
                'consistency', 'You recorded '.$streak.' qualifying weeks in a row. '.$metrics['streak']['definition'], 2,
            ],
            $this->meets($metrics['calls']['value'] ?? null, $rules['connections'] ?? null) => [
                'connections', 'Your VICIdial history contains '.number_format($metrics['calls']['value']).' user-linked calls.', 0,
            ],
            $operations !== null => [
                'operations', $operations['label'].' reached '.number_format($operations['value']).' (threshold '.number_format($rules['operations']).').', 1,
            ],
            default => null,
        };

        return $profile === null ? null : [
            'key' => $profile[0], 'title' => self::PERSONALITIES[$profile[0]], 'reason' => $profile[1], 'aura_offset' => $profile[2],
        ];
    }

    private function growth(array $series, array $fullMonths): ?array
    {
        if (count($fullMonths) < 6) {
            return null;
        }
        $early = array_slice($fullMonths, 0, 3);
        $late = array_slice($fullMonths, -3);
        $comparison = array_intersect_key($series, array_flip([...$early, ...$late]));
        if (count($comparison) !== 6) {
            return null;
        }
        $before = array_sum(array_intersect_key($comparison, array_flip($early)));
        $after = array_sum(array_intersect_key($comparison, array_flip($late)));
        if ($before <= 0) {
            return null;
        }

        return ['percent' => round(100 * ($after - $before) / $before, 1), 'months' => $comparison];
    }

    private function personalRecord(array $series, array $fullMonths): ?array
    {
        $observed = array_intersect_key($series, array_flip($fullMonths));
        if (count($observed) < 3) {
            return null;
        }
        $value = array_pop($observed);
        $previous = max($observed);
        if ($value <= $previous) {
            return null;
        }
        $months = array_keys(array_intersect_key($series, array_flip($fullMonths)));

        return ['month' => end($months), 'previous' => $previous, 'value' => $value];
    }

    private function chapter(string $kind, string $title, string $body = '', array $metrics = []): array
    {
        return compact('kind', 'title', 'body', 'metrics');
    }

    private function achievement(string $key, string $reason): array
    {
        return ['key' => $key, 'title' => self::ACHIEVEMENTS[$key], 'reason' => $reason];
    }

    private function meets(int|float|null $value, ?int $threshold): bool
    {
        return $value !== null && $threshold > 0 && $value >= $threshold;
    }

    private function month(string $month): string
    {
        return CarbonImmutable::parse($month.'-01')->format('F');
    }
}
