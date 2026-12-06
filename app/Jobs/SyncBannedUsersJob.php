<?php

namespace App\Jobs;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class SyncBannedUsersJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(private array $ids)
    {
        $this->onQueue('node_sync');
    }

    public function handle(): void
    {
        // A delayed or retried batch must not remove users who have since been unbanned.
        $groups = User::whereIn('id', $this->ids)->where('banned', 1)
            ->where('group_id', '>', 0)->get(['id', 'group_id'])->groupBy('group_id');
        foreach ($groups as $groupId => $users) {
            $delta = $users->map(fn ($user) => ['id' => $user->id])->values()->all();
            foreach (Server::forGroup($groupId)->pluck('id') as $nodeId) {
                if (NodeSyncService::isNodeOnline($nodeId)) {
                    NodeSyncService::push($nodeId, 'sync.user.delta', ['action' => 'remove', 'users' => $delta]);
                }
            }
        }
    }
}
