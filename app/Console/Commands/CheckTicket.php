<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use Illuminate\Console\Command;

class CheckTicket extends Command
{
    protected $signature = 'check:ticket';
    protected $description = '按最后更新时间关闭到期的普通工单';

    public function handle(): int
    {
        $days = filter_var(admin_setting('ticket_auto_close_days', 0), FILTER_VALIDATE_INT);
        if (!$days || $days < 1 || $days > 1000) {
            return self::SUCCESS;
        }

        $cutoff = now()->timestamp - $days * 86400;
        $eligible = Ticket::query()
            ->where('ticket_source', Ticket::SOURCE_SUPPORT)
            ->where('status', Ticket::STATUS_OPENING)
            ->where('updated_at', '<=', $cutoff);

        // Recheck all predicates in the UPDATE. Replies lock the same ticket row.
        // Limit work per minute even when a site enables this with a large backlog.
        $ids = (clone $eligible)->orderBy('updated_at')->orderBy('id')->limit(200)->pluck('id');
        if ($ids->isNotEmpty()) {
            $eligible->whereKey($ids->all())->update(['status' => Ticket::STATUS_CLOSED]);
        }

        return self::SUCCESS;
    }
}
