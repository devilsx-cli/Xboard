<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Redis;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    public $tries = 1;
    public $timeout = 20;

    public function __construct(array $server, array $data, $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        $this->applyTraffic();
        self::queueQuotaChecks(array_keys($this->data));
    }

    public function applyTraffic(): void
    {
        foreach ($this->data as $uid => $v) {
            if (!is_int($uid) || $uid <= 0) {
                continue;
            }
            User::where('id', $uid)
                ->incrementEach(
                    [
                        'u' => $v[0] * $this->server['rate'],
                        'd' => $v[1] * $this->server['rate'],
                    ],
                    ['t' => time()]
                );
        }
    }

    public static function queueQuotaChecks(array $userIds): void
    {
        if ($userIds !== []) {
            Redis::sadd('traffic:pending_check', ...$userIds);
            try {
                NodeSyncService::notifyQuotaExceeded($userIds);
            } catch (\Throwable $error) {
                // The periodic checker can retry the notification without charging again.
                report($error);
            }
        }
    }
}
