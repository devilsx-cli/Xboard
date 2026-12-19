<?php


namespace App\Jobs;

use App\Models\User;
use App\Services\TrafficStatWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;
    protected ?int $reportedAt = null;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd', ?int $reportedAt = null)
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
        $this->reportedAt = $reportedAt ?? time();
    }

    public function handle(): void
    {
        $reportedAt = $this->reportedAt ?? time();
        $recordAt = strtotime(date($this->recordType === 'm' ? 'Y-m-01' : 'Y-m-d', $reportedAt));
        $data = array_filter($this->data, fn ($uid) => is_int($uid) && $uid > 0, ARRAY_FILTER_USE_KEY);
        ksort($data);

        DB::transaction(function () use ($data, $recordAt) {
            // Keep the account row locked across the statistic write. User deletion
            // takes the same lock before deleting the account's statistics.
            $userIds = User::query()->whereIntegerInRaw('id', array_keys($data))
                ->orderBy('id')->lockForUpdate()->pluck('id');
            if ($userIds->isEmpty()) {
                return;
            }

            // Do not UPDATE missing keys under InnoDB REPEATABLE READ. Concurrent
            // first reports would lock the same index gap before both insert.
            // SQL DECIMAL(10,2) rounds the stored key. SQLite retains the actual
            // rate. In either case calculate bytes from the original rate.
            $rate = (float) $this->server['rate'];
            $key = [
                'server_rate' => DB::getDriverName() === 'sqlite' ? $rate : round($rate, 2),
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
            ];
            $existing = DB::table('v2_stat_user')->where($key)
                ->whereIntegerInRaw('user_id', $userIds->all())
                ->pluck('user_id')->flip();
            foreach ($userIds as $uid) {
                try {
                    $this->processUserStat($uid, $data[$uid], $key, $existing->has($uid));
                } catch (\Exception $e) {
                    Log::error('StatUserJob failed for user ' . $uid . ': ' . $e->getMessage());
                    throw $e;
                }
            }
        }, 3);
    }

    protected function processUserStat(int $uid, array $v, array $key, bool $exists): void
    {
        $rate = $this->server['rate'];
        // Match the integer account counters instead of truncating fractional bytes.
        TrafficStatWriter::increment('v2_stat_user', ['user_id' => $uid] + $key,
            (int) round($v[0] * $rate), (int) round($v[1] * $rate), $exists);
    }
}
