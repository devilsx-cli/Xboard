<?php

namespace Tests\Unit\Jobs;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Middleware\Client;
use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\User;
use App\Services\TrafficStatWriter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TrafficStatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_reports_increment_existing_user_and_server_rows_without_new_inserts(): void
    {
        $id = $this->createAccount('active@example.test');
        $server = ['id' => 42, 'rate' => 2];
        $at = strtotime('yesterday 23:59:59');
        $userJob = new StatUserJob($server, [$id => [7, 11]], 'vless', 'd', $at);
        $serverJob = new StatServerJob($server, [$id => [7, 11]], 'vless', 'd', $at);
        $userJob->handle();
        $serverJob->handle();

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            for ($i = 0; $i < 10; ++$i) {
                $userJob->handle();
                $serverJob->handle();
            }
            $inserts = array_filter(DB::getQueryLog(), static fn ($q) =>
                preg_match('/^insert .*v2_stat_(user|server)/i', $q['query']));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertDatabaseCount('v2_stat_user', 1);
        $this->assertDatabaseCount('v2_stat_server', 1);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => $id, 'u' => 154, 'd' => 242]);
        $this->assertDatabaseHas('v2_stat_server', ['server_id' => 42, 'u' => 77, 'd' => 121]);
        $this->assertCount(0, $inserts);
    }

    public function test_mysql_fractional_traffic_matches_account_without_rounding_the_billing_rate(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Checks MySQL BIGINT and DECIMAL conversion.');
        }

        $id = $this->createAccount('fractional@example.test');
        $server = ['rate' => 0.125];
        $usage = [$id => [12, 1000]];
        $at = strtotime('today');
        for ($i = 0; $i < 2; $i++) {
            (new TrafficFetchJob($server, $usage, 'anytls', $at))->applyTraffic();
            (new StatUserJob($server, $usage, 'anytls', 'd', $at))->handle();
        }

        $this->assertDatabaseHas('v2_user', ['id' => $id, 'u' => 4, 'd' => 250]);
        $this->assertDatabaseCount('v2_stat_user', 1);
        $this->assertDatabaseHas('v2_stat_user', [
            'user_id' => $id, 'server_rate' => 0.13, 'u' => 4, 'd' => 250,
        ]);
    }

    public function test_stat_keys_keep_rates_days_protocols_and_free_traffic_separate(): void
    {
        $id = $this->createAccount('rates@example.test');
        $first = strtotime('yesterday 23:59:59');
        foreach ([[1, $first], [0.5, $first], [0, $first], [0, $first], [1, $first + 1]] as [$rate, $at]) {
            (new StatUserJob(['rate' => $rate], [$id => [10, 40]], 'vless', 'd', $at))->handle();
        }
        $this->assertDatabaseCount('v2_stat_user', 4);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => $id, 'server_rate' => 0.5, 'u' => 5, 'd' => 20]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => $id, 'server_rate' => 0, 'u' => 0, 'd' => 0]);
        foreach (['vless', 'anytls'] as $protocol) {
            (new StatServerJob(['id' => 42], [$id => [1, 2]], $protocol, 'd', $first))->handle();
        }
        $this->assertDatabaseCount('v2_stat_server', 2);
    }

    public function test_concurrent_first_report_retries_only_the_matching_stat_key(): void
    {
        $key = [
            'server_id' => 41, 'server_type' => 'anytls',
            'record_at' => strtotime('today'), 'record_type' => 'd',
        ];
        DB::transaction(function () use ($key) {
            TrafficStatWriter::increment('v2_stat_server', $key, 10, 20, false);
            // Both reporters initially observed an empty day.
            TrafficStatWriter::increment('v2_stat_server', $key, 30, 40, false);
        });
        $this->assertDatabaseCount('v2_stat_server', 1);
        $this->assertDatabaseHas('v2_stat_server', $key + ['u' => 40, 'd' => 60]);
    }

    public function test_mysql_stats_migration_widens_both_keys_and_is_safe_to_run_again(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Checks legacy MySQL schema migration.');
        }

        foreach (['v2_stat_user', 'v2_stat_server'] as $table) {
            $this->assertSame('bigint', DB::getSchemaBuilder()->getColumnType($table, 'id'));
        }
        $migration = require database_path('migrations/2026_12_19_000001_widen_traffic_stat_ids.php');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $migration->up();
            $migration->down();
            $this->assertEmpty(array_filter(DB::getQueryLog(), static fn ($q) =>
                preg_match('/^alter table/i', $q['query'])));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_exhausted_legacy_mysql_id_cannot_redirect_usage_to_the_last_user(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Requires InnoDB AUTO_INCREMENT.');
        }

        $last = $this->createAccount('last@example.test');
        $next = $this->createAccount('next@example.test');
        // Connection-local table emulates an unmigrated installation without changing its real schema.
        DB::statement('CREATE TEMPORARY TABLE v2_stat_user (
            id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, server_rate DECIMAL(10,2),
            record_at INT, record_type CHAR(2), u BIGINT, d BIGINT, created_at INT, updated_at INT,
            UNIQUE KEY daily (server_rate, user_id, record_at)
        ) ENGINE=InnoDB');
        try {
            DB::table('v2_stat_user')->insert([
                'id' => 2147483647, 'user_id' => $last, 'server_rate' => 1, 'record_type' => 'd',
                'record_at' => strtotime('yesterday'), 'u' => 10, 'd' => 20,
            ]);
            try {
                (new StatUserJob(['rate' => 1], [$next => [30, 40]], 'anytls'))->handle();
                $this->fail('An exhausted primary key must fail the job instead of crediting an unrelated row.');
            } catch (QueryException $error) {
                $this->assertContains($error->errorInfo[1], [1062, 1467, 167, 1264]);
            }
            $this->assertDatabaseHas('v2_stat_user', ['user_id' => $last, 'u' => 10, 'd' => 20]);
        } finally {
            DB::statement('DROP TEMPORARY TABLE v2_stat_user');
        }
    }

    public function test_user_job_rolls_back_partial_writes_and_keeps_report_day_on_retry(): void
    {
        $first = $this->createAccount('first@example.test');
        $second = $this->createAccount('second@example.test');
        $reportedAt = strtotime('yesterday 23:59:59');
        $job = new class (['rate' => 1], [$first => [10, 20], $second => [30, 40]], 'vless', 'd', $reportedAt) extends StatUserJob {
            public ?int $failUserId = null;

            protected function processUserStat(int $uid, array $traffic, array $key, bool $exists): void
            {
                if ($uid === $this->failUserId) {
                    throw new RuntimeException('Simulated statistics write failure.');
                }

                parent::processUserStat($uid, $traffic, $key, $exists);
            }
        };

        $job->failUserId = $second;
        try {
            $job->handle();
            $this->fail('The job should fail after processing the first user.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated statistics write failure.', $exception->getMessage());
        }
        $this->assertDatabaseCount('v2_stat_user', 0);

        $job->failUserId = null;
        $job->handle();
        $this->assertDatabaseCount('v2_stat_user', 2);
        $this->assertDatabaseHas('v2_stat_user', [
            'user_id' => $first,
            'u' => 10,
            'd' => 20,
            'record_at' => strtotime('today', $reportedAt),
        ]);
    }

    public function test_late_report_does_not_recreate_deleted_user_statistics_or_charge_another_user(): void
    {
        $deleted = $this->createAccount('deleted@example.test');
        $other = $this->createAccount('other@example.test');
        DB::table('v2_user')->where('id', $deleted)->delete();
        $new = $this->createAccount('new@example.test');
        $this->assertNotSame($deleted, $new);

        $usage = [$deleted => [300, 500], $other => [10, 20], "{$new}.5" => [90, 90]];
        $server = ['rate' => 1];
        (new TrafficFetchJob($server, $usage, 'vless', time()))->applyTraffic();
        (new StatUserJob($server, $usage, 'vless'))->handle();

        $this->assertDatabaseHas('v2_user', ['id' => $other, 'u' => 10, 'd' => 20]);
        $this->assertDatabaseHas('v2_user', ['id' => $new, 'u' => 0, 'd' => 0]);
        $this->assertDatabaseMissing('v2_stat_user', ['user_id' => $deleted]);
        $this->assertDatabaseMissing('v2_stat_user', ['user_id' => $new]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => $other, 'u' => 10, 'd' => 20]);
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

    public function test_subscription_reset_invalidates_the_old_token_and_keeps_usage_with_the_account(): void
    {
        $user = User::findOrFail($this->createAccount('reset@example.test'));
        User::query()->whereKey($user->id)->incrementEach(['u' => 15, 'd' => 25]);
        $oldToken = $user->token;
        $oldUuid = $user->uuid;
        $middleware = new Client();
        $subscriptionOwner = fn ($request) => Auth::id();
        $oldRequest = Request::create('/?token=' . $oldToken);
        $this->assertSame($user->id, $middleware->handle($oldRequest, $subscriptionOwner));

        $reset = Request::create('/');
        $reset->setUserResolver(fn () => $user);
        app(UserController::class)->resetSecurity($reset);
        $user->refresh();
        $this->assertNotSame($oldUuid, $user->uuid);
        $this->assertNotSame($oldToken, $user->token);
        $newRequest = Request::create('/?token=' . $user->token);
        $this->assertSame($user->id, $middleware->handle($newRequest, $subscriptionOwner));

        (new TrafficFetchJob(['rate' => 1], [$user->id => [10, 20]], 'vless', time()))->applyTraffic();
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'u' => 25, 'd' => 45]);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $middleware->handle($oldRequest, $subscriptionOwner);
    }

    private function createAccount(string $email): int
    {
        return DB::table('v2_user')->insertGetId([
            'email' => $email,
            'password' => 'fixture',
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }
}
