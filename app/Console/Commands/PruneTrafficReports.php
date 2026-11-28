<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneTrafficReports extends Command
{
    protected $signature = 'traffic:prune-reports';
    protected $description = '清理超过 30 天且节点已确认的流量报告批次';

    public function handle(): int
    {
        // Unconfirmed batches can still be retried, including reports from older nodes.
        $cutoff = now()->subDays(30)->timestamp;
        for ($batch = 0; $batch < 50; $batch++) {
            $deleted = DB::table('v2_traffic_report')
                ->where('confirmed_at', '<', $cutoff)
                ->orderBy('confirmed_at')
                ->limit(1000)
                ->delete();
            if ($deleted < 1000) {
                break;
            }
        }

        return self::SUCCESS;
    }
}
