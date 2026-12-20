<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;
use think\facade\Log;

/**
 * 短信验证码：签发、频控、校验、一次性核销。
 *
 * 安全约束（本类集中实现，控制器不得绕过）：
 *   - 模板由服务端固定，客户端不能指定；
 *   - 手机号与 IP 双维度限频；
 *   - 有效期 5 分钟，最多允许 5 次错误；
 *   - 核销用条件更新，保证一次性；
 *   - 发送失败立即作废该码，不留可登录的有效码；
 *   - 日志只记掩码手机号，不记验证码与 token。
 */
class SmsAuth
{
    /** 登录场景：正文由 Smsbao 服务端固定拼装，客户端不能传入任意短信内容 */
    public const SCENE = 'login';

    private const TTL_SECONDS        = 300;
    private const MAX_ATTEMPTS       = 5;
    private const MOBILE_PER_MINUTE  = 1;
    private const MOBILE_PER_HOUR    = 5;
    private const IP_PER_HOUR        = 10;

    public static function validateMobile(string $mobile): void
    {
        if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
            throw new PeiyinException('MOBILE_INVALID', '请输入正确的手机号', 400);
        }
    }

    /**
     * 发送验证码。返回 retryAfter（秒），供前端倒计时。
     */
    public static function send(string $mobile, string $ip): array
    {
        self::validateMobile($mobile);

        // 登录能力依赖已发布的协议；未发布不允许发短信（避免白花钱且无法合规登录）
        Membership::assertLoginAvailable();

        $now = time();

        $lastMinute = Db::name('peiyin_sms_code')->where('mobile', $mobile)
            ->where('created_at', '>', date('Y-m-d H:i:s', $now - 60))->count();
        if ($lastMinute > 0) {
            throw new PeiyinException('SMS_TOO_FREQUENT', '发送过于频繁，请 60 秒后再试', 429);
        }

        $hourMobile = Db::name('peiyin_sms_code')->where('mobile', $mobile)
            ->where('created_at', '>', date('Y-m-d H:i:s', $now - 3600))->count();
        if ($hourMobile >= self::MOBILE_PER_HOUR) {
            throw new PeiyinException('SMS_LIMIT_MOBILE', '该手机号今日验证码次数已达上限', 429);
        }

        if ($ip !== '') {
            $hourIp = Db::name('peiyin_sms_code')->where('ip', $ip)
                ->where('created_at', '>', date('Y-m-d H:i:s', $now - 3600))->count();
            if ($hourIp >= self::IP_PER_HOUR) {
                throw new PeiyinException('SMS_LIMIT_IP', '当前网络请求过于频繁，请稍后再试', 429);
            }
        }

        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $id = Db::name('peiyin_sms_code')->insertGetId([
            'mobile'       => $mobile,
            'scene'        => self::SCENE,
            'code_hash'    => self::hash($mobile, $code),
            'expires_at'   => date('Y-m-d H:i:s', $now + self::TTL_SECONDS),
            'attempts'     => 0,
            'max_attempts' => self::MAX_ATTEMPTS,
            'consumed_at'  => null,
            'ip'           => $ip,
            'provider'     => Smsbao::GATEWAY,
            'created_at'   => date('Y-m-d H:i:s', $now),
        ]);

        // 通道未配置时在这里抛 SMS_NOT_CONFIGURED，码随即作废，不留可登录的空转码
        try {
            $send = Smsbao::send($mobile, $code);
        } catch (\Throwable $e) {
            Db::name('peiyin_sms_code')->where('id', $id)->update(['consumed_at' => date('Y-m-d H:i:s')]);
            throw $e;
        }

        Smsbao::recordResult((string)$send['result'], (bool)$send['accepted']);

        if ($send['accepted']) {
            // 平台受理（返回 "0"）。这只代表受理，不代表用户已收到。
            Db::name('peiyin_sms_code')->where('id', $id)->update([
                'sent_at'     => date('Y-m-d H:i:s'),
                'result_code' => '0',
                'result_msg'  => '平台已受理',
            ]);

            return ['retryAfter' => 60];
        }

        if (!empty($send['unknown'])) {
            // 网络层失败：结果不明。既不作废也不重发——用户可能已收到这条。
            Db::name('peiyin_sms_code')->where('id', $id)->update([
                'result_code' => 'unknown',
                'result_msg'  => mb_substr((string)$send['message'], 0, 100),
            ]);

            throw new PeiyinException(
                'SMS_RESULT_UNKNOWN',
                '发送结果未知，请勿重复提交；若稍后仍未收到，可重新获取',
                503,
                (string)$send['message']
            );
        }

        // 平台明确拒绝：立刻作废，绝不留一条"能登录但没发出去"的码
        Db::name('peiyin_sms_code')->where('id', $id)->update([
            'consumed_at' => date('Y-m-d H:i:s'),
            'result_code' => (string)$send['result'],
            'result_msg'  => mb_substr((string)$send['message'], 0, 100),
        ]);

        throw new PeiyinException(
            'SMS_SEND_FAILED',
            '验证码发送失败：' . (string)$send['message'] . '，请联系客服',
            503,
            (string)$send['message']
        );
    }

    /**
     * 校验并核销。成功仅一次，重复使用会失败。
     */
    public static function verify(string $mobile, string $code): void
    {
        self::validateMobile($mobile);

        if (!preg_match('/^\d{6}$/', $code)) {
            throw new PeiyinException('CODE_INVALID', '验证码格式不正确', 400);
        }

        $now = date('Y-m-d H:i:s');
        $row = Db::name('peiyin_sms_code')
            ->where('mobile', $mobile)->where('scene', self::SCENE)
            ->whereNull('consumed_at')
            ->order('id', 'desc')
            ->find();

        if (!$row) {
            throw new PeiyinException('CODE_EXPIRED', '验证码已失效，请重新获取', 410);
        }
        if (strtotime((string)$row['expires_at']) <= time()) {
            throw new PeiyinException('CODE_EXPIRED', '验证码已过期，请重新获取', 410);
        }
        if ((int)$row['attempts'] >= (int)$row['max_attempts']) {
            throw new PeiyinException('CODE_LOCKED', '错误次数过多，请重新获取验证码', 429);
        }

        if (!hash_equals((string)$row['code_hash'], self::hash($mobile, $code))) {
            Db::name('peiyin_sms_code')->where('id', $row['id'])->inc('attempts')->update();
            throw new PeiyinException('CODE_INVALID', '验证码不正确', 400);
        }

        // 一次性核销：条件更新，只有第一次生效
        $won = Db::name('peiyin_sms_code')
            ->where('id', $row['id'])->whereNull('consumed_at')
            ->update(['consumed_at' => $now]);

        if ($won !== 1) {
            throw new PeiyinException('CODE_USED', '验证码已被使用，请重新获取', 409);
        }
    }

    /**
     * 本机通道测试的发送记录。
     *
     * 只写一条「已作废」的记录用于留痕（scene=test、consumed_at 与 expires_at 都是当下），
     * 因此它永远不会被 verify() 接受，不会建号、不会发体验、不会打开登录能力。
     */
    public static function logTestSend(string $mobile, string $code, string $resultCode, string $resultMsg, bool $accepted): int
    {
        $now = date('Y-m-d H:i:s');

        return (int)Db::name('peiyin_sms_code')->insertGetId([
            'mobile'       => $mobile,
            'scene'        => 'test',
            'code_hash'    => self::hash($mobile, $code),
            'expires_at'   => $now,
            'attempts'     => 0,
            'max_attempts' => 0,
            'consumed_at'  => $now,
            'sent_at'      => $accepted ? $now : null,
            'ip'           => 'cli',
            'provider'     => Smsbao::GATEWAY,
            'result_code'  => $resultCode,
            'result_msg'   => mb_substr($resultMsg, 0, 100),
            'created_at'   => $now,
        ]);
    }

    private static function hash(string $mobile, string $code): string
    {
        $pepper = (string)\think\facade\Config::get('buildadmin.token.key', 'peiyin');
        return hash_hmac('sha256', $mobile . '|' . $code, $pepper);
    }
}
