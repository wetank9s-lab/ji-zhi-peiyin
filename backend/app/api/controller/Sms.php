<?php

namespace app\api\controller;

use app\common\controller\Api;

/**
 * 短信发送入口已迁移。
 *
 * 说明：短信 v1.0.9 插件自带的 /api/sms/send 走的是云片网关，
 * 这条通道已停用（S2 起统一走短信宝，且发码前必须过图形验证 + 手机号/IP 频控）。
 * 保留这个占位是为了让还留在缓存里的旧客户端拿到明确提示，而不是 500 错误页。
 *
 * 正确的发码入口：POST /v1/auth/sms（需 captchaId + captchaCode）。
 */
class Sms extends Api
{
    public function send(): void
    {
        $this->error('短信发送入口已迁移，请使用 /v1/auth/sms', ['type' => 'moved'], 410);
    }

    public function index(): void
    {
        $this->send();
    }
}
