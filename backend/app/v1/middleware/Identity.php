<?php
declare (strict_types=1);

namespace app\v1\middleware;

use Closure;
use app\common\service\peiyin\Context;
use app\common\service\peiyin\Sessions;
use think\Request;
use think\Response;

/**
 * 解析 Bearer 令牌并把用户放进上下文。
 * 不做阻断：各控制器按需调用 $this->user() 要求登录，公开接口自然跳过。
 */
class Identity
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string)$request->header('authorization', '');
        $token  = '';
        if ($header !== '' && preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            $token = trim($m[1]);
        }
        Context::setToken($token);
        Context::setUser($token !== '' ? Sessions::resolve($token) : null);
        return $next($request);
    }
}
