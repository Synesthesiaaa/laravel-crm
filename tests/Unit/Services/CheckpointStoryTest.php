<?php

namespace Tests\Unit\Services;

use App\Services\Checkpoint\CheckpointStory;
use PHPUnit\Framework\TestCase;

class CheckpointStoryTest extends TestCase
{
    public function test_sparse_history_has_no_invented_personality_or_statistics(): void
    {
        $story = (new CheckpointStory)->build([], [], [], 10, ['century' => 100], ['consistency' => 4]);

        $this->assertNull($story['personality']);
        $this->assertSame([], $story['metrics']);
        $this->assertSame([], $story['achievements']);
        $this->assertContains('limited', array_column($story['chapters'], 'kind'));
    }

    public function test_verified_growth_uses_equal_complete_periods_and_takes_precedence(): void
    {
        $months = ['2026-01' => 5, '2026-02' => 10, '2026-03' => 15, '2026-04' => 20, '2026-05' => 15, '2026-06' => 25];
        $metrics = [
            'calls' => ['label' => 'Recorded calls', 'value' => 90],
            'streak' => ['label' => 'Longest login streak', 'value' => 5, 'definition' => 'At least three CRM login days.'],
        ];
        $thresholds = ['century' => 90, 'consistency' => 5, 'growth' => 100];
        $rules = ['growth' => 100, 'consistency' => 5, 'connections' => 20];
        $story = (new CheckpointStory)->build($metrics, ['calls' => $months], array_keys($months), 10, $thresholds, $rules);

        $this->assertSame(['century', 'consistency', 'growth'], array_column($story['achievements'], 'key'));
        $this->assertSame('growth', $story['personality']['key']);
        $this->assertStringContainsString('100%', $story['personality']['reason']);
        $this->assertContains('record', array_column($story['chapters'], 'kind'));

        $partial = (new CheckpointStory)->build($metrics, ['calls' => $months], array_slice(array_keys($months), 0, -1), 10, $thresholds, $rules);
        $this->assertSame('consistency', $partial['personality']['key']);
        $this->assertNotContains('growth', array_column($partial['chapters'], 'kind'));
        $this->assertNotContains('growth', array_column($partial['achievements'], 'key'));
    }
}
