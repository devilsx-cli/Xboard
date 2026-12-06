<?php

namespace App\Services;

use App\Models\User;
use App\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    private User $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function generateAuthData(): array
    {
        // Serialize issuance with password changes and bans, including an in-flight login.
        $token = DB::transaction(function () {
            $user = User::lockForUpdate()->find($this->user->id);
            if (!$user || $user->banned || $user->password !== $this->user->password) {
                throw new ApiException('请重新登录', 401);
            }
            $this->user = $user;
            return $user->createToken(Str::random(20), ['*'], now()->addYear());
        });

        // Format token: remove ID prefix and add Bearer
        $tokenParts = explode('|', $token->plainTextToken);
        $formattedToken = 'Bearer ' . ($tokenParts[1] ?? $tokenParts[0]);

        return [
            'token' => $this->user->token,
            'auth_data' => $formattedToken,
            'is_admin' => $this->user->is_admin,
        ];
    }

    public function getSessions(): array
    {
        return $this->user->tokens()->get()->toArray();
    }

    public function removeSession(string $sessionId): bool
    {
        $this->user->tokens()->where('id', $sessionId)->delete();
        return true;
    }

    public function removeAllSessions(): bool
    {
        $this->user->tokens()->delete();
        return true;
    }

    public static function findUserByBearerToken(string $bearerToken): ?User
    {
        $token = preg_replace('/^Bearer\s+/i', '', trim($bearerToken));
        $accessToken = PersonalAccessToken::findToken($token);
        if (!self::sessionValid($accessToken)) {
            return null;
        }

        $user = $accessToken->tokenable;
        return $user instanceof User && !$user->banned ? $user->withAccessToken($accessToken) : null;
    }

    public static function sessionValid(?PersonalAccessToken $token): bool
    {
        $ttl = config('sanctum.expiration');
        return $token !== null
            && (!$ttl || $token->created_at?->gt(now()->subMinutes((int) $ttl)))
            && (!$token->expires_at || $token->expires_at->isFuture());
    }

    /**
     * 解密认证数据
     *
     * @param string $authorization
     * @return array|null 用户数据或null
     */
    public static function decryptAuthData(string $authorization): ?array
    {
        $user = self::findUserByBearerToken($authorization);
        
        if (!$user) {
            return null;
        }
        
        return [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => (bool)$user->is_admin,
            'is_staff' => (bool)$user->is_staff
        ];
    }
}
