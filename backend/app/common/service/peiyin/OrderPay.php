<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;
use think\facade\Log;

/**
 * 订单与支付尝试的衔接层。
 *
 * 为什么需要单独一层：易支付协议的收款材料（payUrl / qrCode）**只在建单那一次的响应里有效**，
 * 查询接口拿不到码，过期旧码也不可复用。所以「再拿一次码」本质是**再发起一次尝试**，
 * 而不是把旧码重新展示。这一层负责：
 *   - 每次发起支付写一条 attempt，记下当时的通道、终端、配置版本与金额；
 *   - 把 attempt 上的材料交给前端（收银台据此渲染，不用自己拼）；
 *   - 终态（成功/失败/过期）回写 attempt，便于对账；
 *   - 明确区分「本地 30 分钟 TTL」与「渠道侧真实状态」——两者不是一回事。
 *
 * 关于关单：易支付兼容面**没有关单接口**。本地把订单标成 closed 只是我们自己的账，
 * 渠道侧那笔可能仍可支付。因此：
 *   - 本地关闭后如果渠道通知到账，Orders::confirmPaid 会接受并记 close_pay_race（钱已经收了，
 *     不能因为「我们以为关了」就吞掉用户的钱）；
 *   - 补偿任务对已关闭订单仍会继续查一段时间，确认渠道侧不会再有收款。
 */
class OrderPay
{
    /** 本地支付尝试有效期（分钟）。这是本地展示口径，不等于渠道付款窗口。 */
    public const ATTEMPT_TTL_MINUTES = 30;

    /**
     * 发起一次支付：建 attempt → 调渠道 → 回写材料。
     *
     * @param array  $order   订单行
     * @param string $channel 通道（alipay|wxpay，空=取第一个可用）
     * @param array  $ctx     terminal / notify_url / return_url
     */
    public static function begin(array $order, string $channel, array $ctx): array
    {
        $orderNo = (string)$order['order_no'];
        $now     = time();

        // 已支付的单不再发起新尝试：否则会多出一条无意义的 attempt
        if ((string)$order['pay_status'] === 'paid') {
            throw new PeiyinException('ORDER_PAID', '订单已支付', 409);
        }

        $seq = (int)Db::name('peiyin_pay_attempt')->where('order_no', $orderNo)->max('seq') + 1;

        // 先落一条 created，再调渠道：即使调渠道超时炸掉，也能看到「发起过」这件事
        $attemptId = Db::name('peiyin_pay_attempt')->insertGetId([
            'order_no'       => $orderNo,
            'attempt_no'     => $orderNo . '-' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT),
            'seq'            => $seq,
            'channel_type'   => $channel,
            'terminal'       => (string)($ctx['terminal'] ?? ''),
            'amount_fen'     => (int)$order['amount_fen'],
            'config_version' => PayConfig::version(),
            'status'         => 'created',
            'expires_at'     => date('Y-m-d H:i:s', $now + self::ATTEMPT_TTL_MINUTES * 60),
            'created_at'     => date('Y-m-d H:i:s', $now),
            'updated_at'     => date('Y-m-d H:i:s', $now),
        ]);

        $r = Payment::create($order, $channel, $ctx);

        Db::name('peiyin_pay_attempt')->where('id', $attemptId)->update([
            'channel_type' => (string)$r['type'],
            'pay_url'      => (string)$r['payUrl'],
            'qr_code'      => (string)$r['qrCode'],
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        // 订单上也记一份通道，便于「我的订单」直接展示，不必回查 attempt
        if ((string)$order['pay_channel_type'] === '' && (string)$r['type'] !== '') {
            Db::name('peiyin_order')->where('id', (int)$order['id'])->update([
                'channel'          => Payment::driverName(),
                'pay_channel_type' => (string)$r['type'],
                'pay_terminal'     => (string)($ctx['terminal'] ?? ''),
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);
        }

        return [
            'attemptNo'    => $orderNo . '-' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT),
            // 前端拿到的就是渠道原值：不许拼接、不许改写、不许转发第三方
            'provider'     => Payment::driverName(),
            'channel'      => (string)$r['type'],
            'payUrl'       => (string)$r['payUrl'],
            'qrCode'       => (string)$r['qrCode'],
            'amountFen'    => (int)$order['amount_fen'],
            'expiresAt'    => date('Y-m-d H:i:s', $now + self::ATTEMPT_TTL_MINUTES * 60),
            // 提醒前端：页面状态不是终态，付完必须回服务端查
            'terminalHint' => (string)($ctx['terminal'] ?? ''),
        ];
    }

    /** 最近一次可用的收款材料（收银台刷新后重新取用；不新建尝试） */
    public static function latestMaterial(string $orderNo): ?array
    {
        $row = Db::name('peiyin_pay_attempt')
            ->where('order_no', $orderNo)
            ->whereIn('status', ['created', 'success'])
            ->order('seq', 'desc')
            ->find();
        if (!$row) {
            return null;
        }
        return [
            'attemptNo' => (string)$row['attempt_no'],
            'channel'   => (string)$row['channel_type'],
            'payUrl'    => (string)$row['pay_url'],
            'qrCode'    => (string)$row['qr_code'],
            'amountFen' => (int)$row['amount_fen'],
            'expiresAt' => (string)$row['expires_at'],
            'status'    => (string)$row['status'],
        ];
    }

    /** 落账后把该订单所有未终态的尝试标记为成功（渠道侧已确认收款） */
    public static function markSuccess(string $orderNo): void
    {
        Db::name('peiyin_pay_attempt')
            ->where('order_no', $orderNo)
            ->whereIn('status', ['created'])
            ->update(['status' => 'success', 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /** 超时尝试置 expired：只影响本地展示，不代表渠道已关 */
    public static function expireStale(?int $nowTs = null): int
    {
        $now = date('Y-m-d H:i:s', $nowTs ?? time());
        return (int)Db::name('peiyin_pay_attempt')
            ->where('status', 'created')
            ->where('expires_at', '<', $now)
            ->update(['status' => 'expired', 'updated_at' => $now]);
    }

    /**
     * 通知留证。
     *
     * 平台会重复投递、也可能乱序；原始参数必须原样留下供排障与对账。
     * 但**签名值不存**——签名材料进日志/库都是红线，只存「验签是否通过」这个结论。
     */
    public static function logNotify(array $params, array $verified, string $result, string $reason, string $ip): void
    {
        $clean = $params;
        unset($clean['sign'], $clean['sign_type']);

        Db::name('peiyin_pay_notify')->insert([
            'order_no'     => (string)($verified['orderNo'] ?? ($params['out_trade_no'] ?? '')),
            'trade_no'     => (string)($verified['tradeNo'] ?? ($params['trade_no'] ?? '')),
            'trade_status' => (string)($verified['status'] ?? ($params['trade_status'] ?? '')),
            'money'        => (string)($params['money'] ?? ''),
            'params_json'  => json_encode($clean, JSON_UNESCAPED_UNICODE),
            'sign_ok'      => !empty($verified['verified']) ? 1 : 0,
            'result'       => mb_substr($result, 0, 24, 'UTF-8'),
            'reason'       => mb_substr($reason, 0, 250, 'UTF-8'),
            'ip'           => $ip,
            'created_at'   => date('Y-m-d H:i:s'),
        ]);

        if ($result !== 'applied' && $result !== 'duplicate') {
            Log::warning('[pay] notify ' . $result . ' order=' . ($verified['orderNo'] ?? '') . ' reason=' . $reason);
        }
    }

    /** 该订单是否已经收到过同一笔平台交易的通知（判重用） */
    public static function notifySeen(string $orderNo, string $tradeNo): bool
    {
        if ($orderNo === '') {
            return false;
        }
        $q = Db::name('peiyin_pay_notify')->where('order_no', $orderNo)->where('result', 'applied');
        if ($tradeNo !== '') {
            $q->where('trade_no', $tradeNo);
        }
        return (bool)$q->find();
    }
}
