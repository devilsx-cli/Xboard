<?php


namespace App\Jobs;

use App\Models\StatUser;
use App\Models\User;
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
            foreach ($userIds as $uid) {
                try {
                    $this->processUserStat($uid, $data[$uid], $recordAt);
                } catch (\Exception $e) {
                    Log::error('StatUserJob failed for user ' . $uid . ': ' . $e->getMessage());
                    throw $e;
                }
            }
        }, 3);
    }

    protected function processUserStat(int $uid, array $v, int $recordAt): void
    {
        $driver = config('database.default');
        if ($driver === 'sqlite') {
            $this->processUserStatForSqlite($uid, $v, $recordAt);
        } elseif ($driver === 'pgsql') {
            $this->processUserStatForPostgres($uid, $v, $recordAt);
        } else {
            $this->processUserStatForOtherDatabases($uid, $v, $recordAt);
        }
    }

    protected function processUserStatForSqlite(int $uid, array $v, int $recordAt): void
    {
        $attributes = [
            'user_id' => $uid,
            'server_rate' => $this->server['rate'],
            'record_at' => $recordAt,
            'record_type' => $this->recordType,
        ];
        $record = StatUser::where($attributes)->first();
        $u = (int) ($v[0] * $this->server['rate']);
        $d = (int) ($v[1] * $this->server['rate']);

        if ($record) {
            $record->update(['u' => $record->u + $u, 'd' => $record->d + $d]);
        } else {
            StatUser::create($attributes + ['u' => $u, 'd' => $d]);
        }
    }

    protected function processUserStatForOtherDatabases(int $uid, array $v, int $recordAt): void
    {
        StatUser::upsert(
            [
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => intval($v[0] * $this->server['rate']),
                'd' => intval($v[1] * $this->server['rate']),
                'created_at' => time(),
                'updated_at' => time(),
            ],
            ['user_id', 'server_rate', 'record_at', 'record_type'],
            [
                'u' => DB::raw("u + VALUES(u)"),
                'd' => DB::raw("d + VALUES(d)"),
                'updated_at' => time(),
            ]
        );
    }

    /**
     * PostgreSQL upsert with arithmetic increments using ON CONFLICT ... DO UPDATE
     */
    protected function processUserStatForPostgres(int $uid, array $v, int $recordAt): void
    {
        $table = (new StatUser())->getTable();
        $now = time();
        $u = intval($v[0] * $this->server['rate']);
        $d = intval($v[1] * $this->server['rate']);

        $sql = "INSERT INTO {$table} (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (user_id, server_rate, record_at)
                DO UPDATE SET
                    u = {$table}.u + EXCLUDED.u,
                    d = {$table}.d + EXCLUDED.d,
                    updated_at = EXCLUDED.updated_at";

        DB::statement($sql, [
            $uid,
            $this->server['rate'],
            $recordAt,
            $this->recordType,
            $u,
            $d,
            $now,
            $now,
        ]);
    }
}
