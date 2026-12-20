<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use app\common\service\peiyin\OrderPay;
use app\common\service\peiyin\Orders as OrderService;
use app\common\service\peiyin\Payment;
use app\common\service\peiyin\PayConfig;
use app\common\service\peiyin\PeiyinException;

/**
 * GET  /v1/orders                 我的订单
 * GET  /v1/orders/{orderNo}       订单详情（含权益发放结果）
 * POST /v1/orders/{orderNo}/query 主动查询支付结果（客户端支付回调只用来触发查询）
 * POST /v1/orders/{orderNo}/pay   重新获取收款材料（易支付协议的码只在建单响应有效）
 */
class Orders extends Base
{
    public function index(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            return OrderService::listByUser((int)$user['id']);
        });
    }

    public function detail(string $orderNo): Response
    {
        return $this->run(function () use ($orderNo) {
            $order = $this->ownOrder($orderNo);
            return OrderService::toView($order) + [
                'planSnapshot' => json_decode((string)$order['plan_snapshot_json'], true) ?: null,
                'channel'      => (string)$order['channel'],
                'channelType'  => (string)($order['pay_channel_type'] ?? ''),
                // 收银台刷新后要能接着付：把最近一次材料带出来（不新建尝试）
                'material'     => (string)$order['pay_status'] === 'paid'
                    ? null
                    : OrderPay::latestMaterial($orderNo),
            ];
        });
    }

    /**
     * 主动查询：客户端支付成功后调用这里确认，服务端只信渠道结果。
     * 渠道未配置时明确返回「暂不可查询」，不返回假成功。
     */
    public function query(string $orderNo): Response
    {
        return $this->run(function () use ($orderNo) {
            $order = $this->ownOrder($orderNo);
            if ((string)$order['pay_status'] === 'paid') {
                return OrderService::toView($order);
            }
            if (!Payment::configured()) {
                throw new PeiyinException('PAY_NOT_CONFIGURED', '支付通道尚未开通，无法查询支付结果', 503);
            }

            $r = Payment::query($order);
            if (!empty($r['paid'])) {
                OrderPay::markSuccess($orderNo);
                return OrderService::confirmPaid($orderNo, $r);
            }
            // 未支付：把订单原样返回，前端据此展示「待支付」，不猜测结果
            return OrderService::toView($order);
        });
    }

    /**
     * 重新获取收款材料。
     *
     * 易支付协议里 payUrl/qrCode 只在建单响应中有效，查询接口恒为空，过期旧码不可复用。
     * 所以这里**新建一次支付尝试**，而不是把旧码再展示一遍。
     * 重复调用是安全的：每次只是新增一条 attempt，订单本身不变。
     */
    public function repay(string $orderNo): Response
    {
        return $this->run(function () use ($orderNo) {
            $order = $this->ownOrder($orderNo);

            if ((string)$order['pay_status'] === 'paid') {
                throw new PeiyinException('ORDER_PAID', '订单已支付，无需再次付款', 409);
            }
            if ((string)$order['status'] === 'closed') {
                throw new PeiyinException('ORDER_CLOSED', '订单已关闭，请重新下单', 409);
            }
            if ((string)$order['status'] === 'refunded' || (string)$order['status'] === 'refunding') {
                throw new PeiyinException('ORDER_REFUNDED', '订单已进入退款流程', 409);
            }

            $terminal = $this->terminal();
            if (!Payment::terminalAllowed($terminal)) {
                throw new PeiyinException('CHECKOUT_TERMINAL_BLOCKED', '当前环境暂不支持购买', 403);
            }

            $channel = strtolower(trim((string)$this->request->post('channel', '')));
            $autoBase = $this->request->domain();

            $payment = OrderPay::begin($order, $channel, [
                'terminal'   => $terminal,
                'notify_url' => PayConfig::notifyUrl($autoBase),
                'return_url' => PayConfig::returnBase($autoBase) . '?orderNo=' . rawurlencode($orderNo),
            ]);

            return [
                'order'   => OrderService::toView($order),
                'payment' => $payment,
            ];
        });
    }

    /** 取属于当前用户的订单，否则 404（不区分「不存在」与「别人的」，避免探测） */
    private function ownOrder(string $orderNo): array
    {
        $user  = $this->user();
        $order = OrderService::findByNo($orderNo);
        if (!$order || (int)$order['user_id'] !== (int)$user['id']) {
            throw new PeiyinException('ORDER_NOT_FOUND', '订单不存在', 404);
        }
        return $order;
    }

    /** 终端判定与 Checkout 同一套规则，避免两处口径不一致 */
    private function terminal(): string
    {
        $declared = strtolower(trim((string)$this->request->post('terminal', '')));
        $map = [
            'pc'                  => 'pc',
            'mobileoutsidewechat' => 'mobileOutsideWechat',
            'mobileinsidewechat'  => 'mobileInsideWechat',
            'mpweixin'            => 'mpWeixin',
        ];
        if (isset($map[$declared])) {
            return $map[$declared];
        }
        return Checkout::guessTerminal((string)$this->request->header('user-agent', ''));
    }
}
