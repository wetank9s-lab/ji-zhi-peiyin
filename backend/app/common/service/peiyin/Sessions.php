<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 会话：只存令牌哈希；开发会话与后续短信会话走同一张表、同一套鉴权。
 */
class Sessions
{
    public static function create(int $userId, int $hours, string $source = 'dev'): array
    {
        $token = bin2hex(random_bytes(32));
        $now   = date('Y-m-d H:i:s');
        $exp   = date('Y-m-d H:i:s', time() + max(1, $hours) * 3600);
        Db::name('peiyin_session')->insert([
            'user_id'    => $userId,
            'token_hash' => hash('sha256', $token),
            'source'     => $source,
            'expires_at' => $exp,
            'created_at' => $now,
        ]);
        return ['token' => $token, 'expires_at' => $exp];
    }

    public static function resolve(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $session = Db::name('peiyin_session')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s'))
            ->find();
        if (!$session) {
            return null;
        }
        $user = Db::name('user')->where('id', $session['user_id'])->find();
        if (!$user || ($user['status'] ?? 'enable') !== 'enable') {
            return null;
        }
        return $user;
    }

    public static function revoke(string $token): void
    {
        if ($token === '') {
            return;
        }
        Db::name('peiyin_session')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => date('Y-m-d H:i:s')]);
    }

    public static function maskMobile(string $mobile): string
    {
        $len = strlen($mobile);
        if ($len < 7) {
            return $mobile === '' ? '' : str_repeat('*', $len);
        }
        return substr($mobile, 0, 3) . str_repeat('*', $len - 7) . substr($mobile, -4);
    }
}
