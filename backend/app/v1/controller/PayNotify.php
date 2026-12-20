<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use app\common\service\peiyin\OrderPay;
use app\common\service\peiyin\Orders as OrderService;
use app\common\service\peiyin\Payment;
use app\common\service\peiyin\PeiyinException;
use think\facade\Log;

/**
 * 支付渠道异步通知。
 *
 * GET|POST /v1/pay/notify/xiaodou
 *
 * 这一层**不能**用 Base::run()：那个包装会输出 {"code":"OK",...}，
 * 而渠道只认「响应体字节正好是 success」。所以这里自己写响应，且刻意绕开统一格式。
 *
 * 处理原则：
 *   - 验签不过 → 不落账，返回非 success（让平台按退避重投）并留证；
 *   - 通知不是终态的唯一来源：即使这里失败，用户从订单页触发查单仍能补齐；
 *   - 重复投递 → 幂等返回 success（否则平台会一直重投到 8 次耗尽）；
 *   - 金额不符 / 已退款等业务拒绝 → 仍然回 success（阻止无意义重投），但要留证并置异常标记，
 *     靠后台与对账而不是靠反复投递来解决。
 *
 * 注意：入参用 request->param() 而不是 JSON body——易支付通知是
 * application/x-www-form-urlencoded，参数可能在 query 也可能在 body。
 */
class PayNotify extends Base
{
    public function index(string $channel = 'xiaodou')
    {
        $params = $this->collectParams();
        $ip     = (string)$this->request->ip();

        // ---- 1. 验签 ----
        $verified = [];
        try {
            $verified = Payment::verifyNotify($channel, $params);
        } catch (PeiyinException $e) {
            OrderPay::logNotify($params, [], 'rejected:sign', $e->detail !== '' ? $e->detail : $e->getMessage(), $ip);
            return $this->plain('fail', 400);
        }

        $orderNo = (string)($verified['orderNo'] ?? '');
        $tradeNo = (string)($verified['tradeNo'] ?? '');

        // ---- 2. 只处理「支付成功」这一类，其余状态留证后确认收下 ----
        if (empty($verified['paid'])) {
            OrderPay::logNotify($params, $verified, 'ignored:not_success', '状态=' . ($verified['status'] ?? ''), $ip);
            return $this->plain('success', 200);
        }

        if ($orderNo === '') {
            OrderPay::logNotify($params, $verified, 'rejected:no_order', '缺少 out_trade_no', $ip);
            return $this->plain('fail', 400);
        }

        // ---- 3. 落账（幂等）。金额核对在 confirmPaid 里做，这里不重复判 ----
        try {
            $result = OrderService::confirmPaid($orderNo, [
                'verified' => true,
                'paidFen'  => (int)$verified['paidFen'],
                'tradeNo'  => $tradeNo,
                'channel'  => (string)$verified['channel'],
            ]);
        } catch (PeiyinException $e) {
            // 业务拒绝（金额不符、交易号重复、订单已退款…）：
            // 回 success 阻止无意义重投，证据已在 confirmPaid 内部落库。
            $result = str_starts_with($e->bizCode, 'PAY_AMOUNT') ? 'rejected:amount' : 'rejected:biz';
            OrderPay::logNotify($params, $verified, $result, $e->bizCode . ' ' . $e->getMessage(), $ip);
            return $this->plain('success', 200);
        } catch (\Throwable $e) {
            // 系统异常（数据库抖动等）：**不能**回 success，要让平台重投
            Log::error('[pay] notify 处理异常 order=' . $orderNo . ' err=' . $e->getMessage());
            OrderPay::logNotify($params, $verified, 'rejected:system', $e->getMessage(), $ip);
            return $this->plain('fail', 500);
        }

        OrderPay::markSuccess($orderNo);

        $dup = !empty($result['duplicated']);
        OrderPay::logNotify($params, $verified, $dup ? 'duplicate' : 'applied', '', $ip);

        return $this->plain('success', 200);
    }

    /**
     * 收集通知参数。query 与 body 都取，同键冲突时以 body 为准（平台以表单提交为主）。
     */
    private function collectParams(): array
    {
        $query = (array)$this->request->get();
        $body  = (array)$this->request->post();
        $all   = array_merge($query, $body);

        // 只保留标量：数组参数在易支付协议里不存在，出现即视为异常请求
        $out = [];
        foreach ($all as $k => $v) {
            if (is_scalar($v)) {
                $out[(string)$k] = (string)$v;
            }
        }
        return $out;
    }

    /**
     * 纯文本响应。刻意不用 json()：
     * 渠道只认字节正好是 success，多余空白或 JSON 包装都会导致判定失败。
     */
    private function plain(string $body, int $status): Response
    {
        return Response::create($body, 'html', $status)
            ->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
