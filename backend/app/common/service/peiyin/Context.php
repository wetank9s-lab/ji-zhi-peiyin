<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

/**
 * 当前请求上下文（由 v1 鉴权中间件写入）。
 */
class Context
{
    protected static ?array $user = null;
    protected static string $token = '';

    public static function setUser(?array $user): void
    {
        self::$user = $user;
    }

    public static function setToken(string $token): void
    {
        self::$token = $token;
    }

    public static function token(): string
    {
        return self::$token;
    }

    public static function user(): ?array
    {
        return self::$user;
    }

    public static function userId(): int
    {
        return (int)(self::$user['id'] ?? 0);
    }
}
