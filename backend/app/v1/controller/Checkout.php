<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use app\common\service\peiyin\OrderPay;
use app\common\service\peiyin\Orders;
use app\common\service\peiyin\Payment;
use app\common\service\peiyin\PayConfig;
use app\common\service\peiyin\PeiyinException;

/**
 * POST /v1/checkout/quote   服务端报价（不建单）
 * POST /v1/checkout         创建订单 + 发起支付
 *
 * 金额一律由服务端计算，前端只展示；未配置支付通道时返回明确错误，不伪造成功。
 *
 * 终端由前端显式声明（pc / mobileOutsideWechat / mobileInsideWechat / mpWeixin），
 * 服务端按终端授权逐项校验——小程序本轮明确不放开。
 */
class Checkout extends Base
{
    public function quote(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            $planId = (int)$this->request->post('planId', 0);
            if ($planId <= 0) {
                throw new PeiyinException('PARAM_INVALID', '请选择套餐', 400);
            }
            return Orders::quote((int)$user['id'], $planId);
        });
    }

    public function create(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            $planId = (int)$this->request->post('planId', 0);
            if ($planId <= 0) {
                throw new PeiyinException('PARAM_INVALID', '请选择套餐', 400);
            }

            // 幂等键：标识「这一次下单操作」，由客户端每次点击生成；网络重试沿用同一个键。
            // 不再从报价推导——否则相同条件下再次购买会永远命中旧订单。
            $key = trim((string)$this->request->header('Idempotency-Key', ''));
            if ($key === '' || mb_strlen($key) > 64) {
                throw new PeiyinException('IDEMPOTENCY_KEY_REQUIRED', '缺少下单标识，请重新发起', 400);
            }

            // 报价凭证：由 /checkout/quote 签发，带过期时间与条件摘要。
            // 过期 → QUOTE_EXPIRED；条件变化 → QUOTE_CHANGED；客户端金额不参与定价。
            $token = trim((string)$this->request->post('quoteFingerprint', ''));

            $terminal = $this->terminal();
            $channel  = strtolower(trim((string)$this->request->post('channel', '')));

            $result = Orders::create(
                (int)$user['id'],
                $planId,
                $key,
                null,
                $token === '' ? null : $token,
                $terminal,
                $channel
            );
            $order = Orders::findByNo((string)$result['orderNo']);
            if (!$order) {
                throw new PeiyinException('ORDER_NOT_FOUND', '订单创建失败', 500);
            }

            // 已支付的订单（同键重试命中历史单）：直接返回终态，不再去拉起支付
            if ((string)$order['pay_status'] === 'paid') {
                return [
                    'order'    => $result,
                    'payment'  => null,
                    'payable'  => true,
                    'payError' => '',
                    'paid'     => true,
                ];
            }

            // 支付通道未就绪：订单已经建好（待支付），但绝不返回「已支付」的假象
            if (!Payment::ready()) {
                return [
                    'order'    => $result,
                    'payment'  => null,
                    'payable'  => false,
                    'payError' => '支付通道尚未开通',
                    'paid'     => false,
                ];
            }

            $autoBase = $this->request->domain();
            $ctx = [
                'terminal'   => $terminal,
                'notify_url' => PayConfig::notifyUrl($autoBase),
                'return_url' => PayConfig::returnBase($autoBase) . '?orderNo=' . rawurlencode((string)$order['order_no']),
            ];

            $payment = null;
            $payError = '';
            try {
                $payment = OrderPay::begin($order, $channel, $ctx);
            } catch (PeiyinException $e) {
                // 支付发起失败不回滚订单：订单已落库，用户可以稍后重试或从订单页重新拉起。
                // 但必须如实告诉用户失败原因，不能吞掉。
                $payError = $e->getMessage();
            }

            return [
                'order'    => $result,
                'payment'  => $payment,
                'payable'  => true,
                'payError' => $payError,
                'paid'     => false,
            ];
        });
    }

    /**
     * 判定当前请求来自哪个终端。
     *
     * 优先级：客户端显式声明 > UA 推断。
     * 客户端声明只作提示，服务端仍按授权表校验；
     * UA 推断是为了在 WebView / 桌面微信这类场景下兜底，不让买家落到拉不起来的页面。
     */
    private function terminal(): string
    {
        $declared = strtolower(trim((string)$this->request->post('terminal', '')));
        $known = ['pc', 'mobileoutsidewechat', 'mobileinsidewechat', 'mpweixin'];
        $map = [
            'pc'                  => 'pc',
            'mobileoutsidewechat' => 'mobileOutsideWechat',
            'mobileinsidewechat'  => 'mobileInsideWechat',
            'mpweixin'            => 'mpWeixin',
        ];
        if (in_array($declared, $known, true)) {
            return $map[$declared];
        }

        $ua = (string)$this->request->header('user-agent', '');
        return self::guessTerminal($ua);
    }

    /** UA 推断：只做粗分，不做「发明分支」式的精细判断 */
    public static function guessTerminal(string $ua): string
    {
        $ua = strtolower($ua);
        if ($ua === '') {
            return 'pc';
        }
        $isMobile = (bool)preg_match('/android|iphone|ipad|ipod|mobile|harmonyos/', $ua);
        if (!$isMobile) {
            return 'pc';
        }
        // 微信内置浏览器（含桌面微信）按「微信内」处理——平台也是按 UA 判的
        $isWechat = str_contains($ua, 'micromessenger');
        return $isWechat ? 'mobileInsideWechat' : 'mobileOutsideWechat';
    }
}
