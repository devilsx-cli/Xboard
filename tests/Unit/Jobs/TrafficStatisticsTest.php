<?php

namespace Tests\Unit\Jobs;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class TrafficStatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_job_rolls_back_partial_writes_and_keeps_report_day_on_retry(): void
    {
        $reportedAt = strtotime('yesterday 23:59:59');
        $job = new class (['rate' => 1], [1 => [10, 20], 2 => [30, 40]], 'vless', 'd', $reportedAt) extends StatUserJob {
            public bool $failSecondUser = true;

            protected function processUserStat(int $uid, array $traffic, int $recordAt): void
            {
                if ($uid === 2 && $this->failSecondUser) {
                    throw new RuntimeException('Simulated statistics write failure.');
                }

                parent::processUserStat($uid, $traffic, $recordAt);
            }
        };

        try {
            $job->handle();
            $this->fail('The job should fail after processing the first user.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated statistics write failure.', $exception->getMessage());
        }
        $this->assertDatabaseCount('v2_stat_user', 0);

        $job->failSecondUser = false;
        $job->handle();
        $this->assertDatabaseCount('v2_stat_user', 2);
        $this->assertDatabaseHas('v2_stat_user', [
            'user_id' => 1,
            'u' => 10,
            'd' => 20,
            'record_at' => strtotime('today', $reportedAt),
        ]);
    }

    public function test_server_job_rolls_back_daily_total_when_server_counter_write_fails(): void
    {
        $job = new class (['id' => 1], [1 => [10, 20]], 'vless') extends StatServerJob {
            protected function updateServerTraffic(int $u, int $d): void
            {
                throw new RuntimeException('Simulated server counter failure.');
            }
        };

        try {
            $job->handle();
            $this->fail('The job should fail after writing the daily total.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated server counter failure.', $exception->getMessage());
        }
        $this->assertDatabaseCount('v2_stat_server', 0);
    }
}
