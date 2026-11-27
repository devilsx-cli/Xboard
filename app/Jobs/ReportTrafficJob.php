<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class ReportTrafficJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;
    public $timeout = 60;
    public $backoff = [1, 5, 10];

    public function __construct(
        private int $nodeId,
        private string $reportId,
        private array $server,
        private array $data,
        private string $protocol,
        private int $reportedAt,
    ) {
        $this->onQueue('traffic_fetch');
    }

    public function handle(): void
    {
        DB::transaction(function () {
            $inserted = DB::table('v2_traffic_report')->insertOrIgnore([
                'node_id' => $this->nodeId,
                'report_id' => $this->reportId,
            ]);
            if ($inserted === 0) {
                return;
            }

            $data = $this->data;
            ksort($data);
            $dayStart = strtotime('today', $this->reportedAt);
            (new TrafficFetchJob($this->server, $data, $this->protocol, $dayStart))->applyTraffic();
            (new StatUserJob($this->server, $data, $this->protocol, 'd', $this->reportedAt))->handle();
            (new StatServerJob($this->server, $data, $this->protocol, 'd', $this->reportedAt))->handle();
        }, 3);

        // Retrying a failed cache notification must not reapply the accounting writes.
        foreach (array_chunk(array_keys($this->data), 1000) as $userIds) {
            TrafficFetchJob::queueQuotaChecks($userIds);
        }
    }
}
