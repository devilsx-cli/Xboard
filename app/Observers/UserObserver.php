<?php

namespace App\Observers;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use App\Services\TrafficResetService;

class UserObserver
{
  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
  }

  public function updated(User $user): void
  {
    $syncFields = ['group_id', 'uuid', 'speed_limit', 'device_limit', 'banned', 'expired_at', 'transfer_enable', 'u', 'd', 'plan_id'];
    $needsSync = $user->wasChanged($syncFields);
    // Snapshot the change before Eloquent syncs the original attributes or saves again.
    $oldGroupId = $user->wasChanged('group_id') ? $user->getRawOriginal('group_id') : null;
    $reset = $user->wasChanged(['plan_id', 'expired_at']);
    if ($needsSync || $reset) {
      $this->schedule($user, 'updated', $oldGroupId, $reset);
    }
  }

  public function created(User $user): void
  {
    $this->schedule($user, 'created', null, true);
  }

  public function deleted(User $user): void
  {
    if ($user->group_id) {
      $this->schedule($user, 'deleted', $user->group_id, false);
    }
  }

  private function schedule(User $user, string $action, ?int $oldGroupId, bool $reset): void
  {
    $id = $user->id;
    $user->getConnection()->afterCommit(function () use ($id, $action, $oldGroupId, $reset) {
      if ($reset && ($current = User::find($id))) {
        $this->recalculateNextResetAt($current);
      }
      NodeUserSyncJob::dispatch($id, $action, $oldGroupId);
    });
  }

  /**
   * 根据当前用户状态重新计算 next_reset_at
   */
  private function recalculateNextResetAt(User $user): void
  {
    User::withoutEvents(function () use ($user) {
      $nextResetTime = $this->trafficResetService->calculateNextResetTime($user);
      $next = $nextResetTime?->timestamp;
      if ($next !== $user->next_reset_at) {
        // Another request may have committed a newer schedule since the read.
        User::whereKey($user->id)->where('plan_id', $user->plan_id)
          ->where('expired_at', $user->expired_at)->where('next_reset_at', $user->next_reset_at)
          ->update(['next_reset_at' => $next]);
      }
    });
  }
}
