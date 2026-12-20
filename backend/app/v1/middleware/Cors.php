<?php
declare (strict_types=1);

namespace app\v1\middleware;

use Closure;
use think\facade\Config;
use think\Request;
use think\Response;

/**
 * 用户端 API 的跨域处理。
 * 只允许 config/peiyin.php 中列出的来源，不使用通配符。
 */
class Cors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin   = (string)$request->header('origin', '');
        $allowed  = (array)Config::get('peiyin.cors_origins', []);
        $isAllow  = $origin !== '' && in_array($origin, $allowed, true);

        if ($request->method(true) === 'OPTIONS') {
            $response = Response::create('', 'html', 204);
        } else {
            $response = $next($request);
        }

        if ($isAllow) {
            $response->header([
                'Access-Control-Allow-Origin'  => $origin,
                'Vary'                         => 'Origin',
                'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                'Access-Control-Allow-Headers' => 'Content-Type, Authorization, Idempotency-Key',
                'Access-Control-Max-Age'       => '600',
            ]);
        }

        return $response;
    }
}
