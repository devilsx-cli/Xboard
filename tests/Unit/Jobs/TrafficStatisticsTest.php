<?php

namespace Tests\Unit\Jobs;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Middleware\Client;
use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TrafficStatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_job_rolls_back_partial_writes_and_keeps_report_day_on_retry(): void
    {
        $first = $this->createAccount('first@example.test');
        $second = $this->createAccount('second@example.test');
        $reportedAt = strtotime('yesterday 23:59:59');
        $job = new class (['rate' => 1], [$first => [10, 20], $second => [30, 40]], 'vless', 'd', $reportedAt) extends StatUserJob {
            public ?int $failUserId = null;

            protected function processUserStat(int $uid, array $traffic, int $recordAt): void
            {
                if ($uid === $this->failUserId) {
                    throw new RuntimeException('Simulated statistics write failure.');
                }

                parent::processUserStat($uid, $traffic, $recordAt);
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
