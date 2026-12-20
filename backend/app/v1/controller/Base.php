<?php
declare (strict_types=1);

namespace app\v1\controller;

use app\BaseController;
use app\common\service\peiyin\Context;
use app\common\service\peiyin\PeiyinException;
use think\facade\Log;
use think\Response;

/**
 * 用户端 API 基类：统一 {"code":"OK","data":...} 响应格式。
 */
abstract class Base extends BaseController
{
    protected function ok(mixed $data): Response
    {
        return json(['code' => 'OK', 'data' => $data]);
    }

    /**
     * @param array $data 可公开的结构化附加信息；为空时不输出该字段，保持原有响应形状
     */
    protected function fail(string $code, string $message, int $status = 400, array $data = []): Response
    {
        $body = [
            'code'      => $code,
            'message'   => $message,
            'requestId' => uniqid('req_', true),
        ];
        if ($data) {
            $body['data'] = $data;
        }
        return json($body, $status);
    }

    /** 执行受保护逻辑，把业务异常转成规范错误响应 */
    protected function run(callable $fn): Response
    {
        try {
            return $this->ok($fn());
        } catch (PeiyinException $e) {
            // 只把用户话术返回给前端；detail 是内部诊断，仅写日志
            if ($e->detail !== '') {
                Log::warning('[v1] ' . $e->bizCode . ' ' . $e->getMessage() . ' | detail: ' . $e->detail);
            }
            return $this->fail($e->bizCode, $e->getMessage(), $e->status, $e->data);
        } catch (\Throwable $e) {
            Log::error('[v1] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return $this->fail('SYSTEM_ERROR', '服务异常，请稍后重试', 500);
        }
    }

    protected function user(): array
    {
        $user = Context::user();
        if (!$user) {
            throw new PeiyinException('UNAUTHORIZED', '登录已失效，请重新登录', 401);
        }
        return $user;
    }
}
