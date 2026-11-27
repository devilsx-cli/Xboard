<?php

namespace Tests\Unit\Services;

use App\Models\Plan;
use App\Models\User;
use App\Services\TrafficResetService;
use Carbon\Carbon;
use Tests\TestCase;

class TrafficResetDateTest extends TestCase
{
    public function test_monthly_reset_uses_last_day_of_short_month(): void
    {
        config(['app.timezone' => 'UTC']);
        $user = new User(['expired_at' => Carbon::parse('2027-01-31 09:15:00', 'UTC')->timestamp]);
        $user->setRelation('plan', new Plan(['reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY]));

        $this->travelTo(Carbon::parse('2026-02-10', 'UTC'), function () use ($user) {
            $reset = (new TrafficResetService())->calculateNextResetTime($user);
            $this->assertSame('2026-02-28 09:15:00', $reset?->toDateTimeString());
        });
    }

    public function test_first_day_of_next_month_does_not_skip_february(): void
    {
        config(['app.timezone' => 'UTC']);
        $user = new User(['expired_at' => Carbon::parse('2027-01-31', 'UTC')->timestamp]);
        $user->setRelation('plan', new Plan(['reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH]));

        $this->travelTo(Carbon::parse('2026-01-31', 'UTC'), function () use ($user) {
            $reset = (new TrafficResetService())->calculateNextResetTime($user);
            $this->assertSame('2026-02-01', $reset?->toDateString());
        });
    }
}
