<?php
namespace App\Services;


use App\Exceptions\ApiException;
use App\Jobs\SendEmailJob;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\Plugin\HookManager;

class TicketService
{
    public function reply($ticket, $message, $userId)
    {
        try {
            DB::beginTransaction();
            $current = Ticket::whereKey($ticket->id)->lockForUpdate()->first();
            if (!$current || (int) $current->status !== Ticket::STATUS_OPENING) {
                DB::rollBack();
                return false;
            }
            $ticket->setRawAttributes($current->getAttributes(), true);
            $isAdmin = (int) $userId !== (int) $ticket->user_id;
            if (!$isAdmin && (int) admin_setting('ticket_must_wait_reply', 0)
                && (int) $ticket->messages()->latest('id')->value('user_id') === (int) $userId) {
                throw new ApiException(__('Please wait for the technical enginneer to reply'));
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);
            $ticket->reply_status = $isAdmin
                ? Ticket::REPLY_STATUS_REPLIED
                : Ticket::REPLY_STATUS_WAITING;
            $ticket->last_reply_user_id = $userId;
            $ticket->updated_at = now()->timestamp;
            if (!$ticketMessage || !$ticket->save()) {
                throw new \Exception();
            }
            DB::commit();
            return $ticketMessage;
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($e instanceof ApiException) {
                throw $e;
            }
            logger()->error('Ticket reply failed', ['exception' => get_class($e), 'code' => $e->getCode()]);
            return false;
        }
    }

    public function replyByAdmin($ticketId, $message, $userId): void
    {
        $ticket = Ticket::where('id', $ticketId)->first();
        if (!$ticket) {
            throw new ApiException('工单不存在');
        }
        $ticketMessage = $this->reply($ticket, $message, $userId);
        if (!$ticketMessage) {
            throw new ApiException('工单回复失败');
        }
        $this->notifyAdminReply($ticket, $ticketMessage);
    }

    public function notifyAdminReply(Ticket $ticket, TicketMessage $ticketMessage): void
    {
        HookManager::call('ticket.reply.admin.after', [$ticket, $ticketMessage]);
        $this->sendEmailNotify($ticket, $ticketMessage);
    }

    public function createTicket($userId, $subject, $level, $message, ?string $source = null)
    {
        return DB::transaction(function () use ($userId, $subject, $level, $message, $source) {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $tickets = Ticket::where('user_id', $userId);
            if ((clone $tickets)->where('status', Ticket::STATUS_OPENING)->exists()) {
                throw new ApiException('存在未关闭的工单');
            }
            $limit = (int) admin_setting('ticket_daily_limit', 3);
            if ($limit > 0 && $tickets->where('created_at', '>', now()->timestamp - 86400)->count() >= $limit) {
                throw new ApiException("最近24小时最多创建 {$limit} 个工单，请稍后再试", 429);
            }
            $ticket = Ticket::create([
                'user_id' => $userId,
                'subject' => $subject,
                'ticket_source' => $source,
                'level' => $level,
                'reply_status' => Ticket::REPLY_STATUS_WAITING,
                'last_reply_user_id' => $userId,
            ]);
            if (!$ticket) {
                throw new ApiException('工单创建失败');
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);
            if (!$ticketMessage) {
                throw new ApiException('工单消息创建失败');
            }
            return $ticket;
        }, 3);
    }

    // 半小时内不再重复通知
    private function sendEmailNotify(Ticket $ticket, TicketMessage $ticketMessage)
    {
        $user = User::find($ticket->user_id);
        $cacheKey = 'ticket_sendEmailNotify_' . $ticket->user_id;
        if (!Cache::get($cacheKey)) {
            Cache::put($cacheKey, 1, 1800);
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => '您在' . admin_setting('app_name', 'XBoard') . '的工单得到了回复',
                'template_name' => 'notify',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'url' => admin_setting('app_url'),
                    'content' => "主题：{$ticket->subject}\r\n回复内容：{$ticketMessage->message}"
                ]
            ]);
        }
    }
}
