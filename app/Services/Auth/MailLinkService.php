<?php

namespace App\Services\Auth;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Utils\CacheKey;
use App\Services\AuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class MailLinkService
{
    /**
     * 处理邮件链接登录逻辑
     *
     * @param string $email 用户邮箱
     * @param string|null $redirect 重定向地址
     * @return array 返回处理结果
     */
    public function handleMailLink(string $email, ?string $redirect = null): array
    {
        $email = User::normalizeEmail($email);

        if (!(int) admin_setting('login_with_mail_link_enable')) {
            return [false, [404, null]];
        }

        if (Cache::get(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $email))) {
            return [false, [429, __('Sending frequently, please try again later')]];
        }

        $user = User::byEmail($email)->first();
        if (!$user) {
            return [true, true]; // 成功但用户不存在，保护用户隐私
        }

        $code = self::issueLink($user, 300);
        Cache::put(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $email), time(), 60);

        $redirectUrl = '/#/login?verify=' . $code . '&redirect=' . rawurlencode($redirect ?: 'dashboard');
        if (admin_setting('app_url')) {
            $link = admin_setting('app_url') . $redirectUrl;
        } else {
            $link = url($redirectUrl);
        }

        $this->sendMailLinkEmail($user, $link);

        return [true, true];
    }

    /**
     * 发送邮件链接登录邮件
     *
     * @param User $user 用户对象
     * @param string $link 登录链接
     * @return void
     */
    private function sendMailLinkEmail(User $user, string $link): void
    {
        SendEmailJob::dispatch([
            'email' => $user->email,
            'subject' => __('Login to :name', [
                'name' => admin_setting('app_name', 'XBoard')
            ]),
            'template_name' => 'mailLogin',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'link' => $link,
                'url' => admin_setting('app_url')
            ]
        ]);
    }

    public static function issueLink(User $user, int $seconds, ?int $sessionId = null): string
    {
        $code = bin2hex(random_bytes(16));
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), [
            'id' => $user->id,
            'session' => $sessionId,
            'identity' => self::identity($user),
        ], $seconds);
        return $code;
    }

    private static function identity(User $user): string
    {
        return hash_hmac('sha256', $user->email . "\0" . $user->password, config('app.key'));
    }

    public function handleTokenLogin(string $token): ?array
    {
        $key = CacheKey::get('TEMP_TOKEN', $token);
        $grant = Cache::lock($key . ':consume', 10)->get(fn () => Cache::pull($key));
        // Legacy user-ID-only links cannot prove which credentials authorized them.
        if (!is_array($grant) || !isset($grant['id'], $grant['identity']) || !array_key_exists('session', $grant)) {
            return null;
        }

        return DB::transaction(function () use ($grant) {
            $user = User::lockForUpdate()->find($grant['id']);
            if (!$user || $user->banned || !hash_equals(self::identity($user), $grant['identity'])) {
                return null;
            }
            if ($grant['session'] !== null && !AuthService::sessionValid(
                $user->tokens()->lockForUpdate()->find($grant['session'])
            )) {
                return null;
            }
            return (new AuthService($user))->generateAuthData();
        });
    }
}
