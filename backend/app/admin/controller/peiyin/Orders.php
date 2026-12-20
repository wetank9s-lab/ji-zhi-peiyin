<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use think\facade\Db;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\Orders as OrderService;
use app\common\service\peiyin\PeiyinException;

/**
 * 订单管理（S3）
 *
 * GET  peiyin/orders/index     列表：订单号、脱敏手机号、套餐、金额/优惠、支付与权益状态
 * GET  peiyin/orders/detail    详情：成交价、支付时间、权益发放结果、异常标记
 * POST peiyin/orders/regrant   已支付但权益失败 → 幂等补发（不会重复发放）
 *
 * 普通列表只放业务信息；渠道原始错误与诊断信息只进详情。
 * 退款只保留状态与扩展位置，不通过删订单处理。
 */
class Orders extends Backend
{
    public function index(): void
    {
        $page  = max(1, (int)$this->request->get('page', 1));
        $limit = min(100, max(10, (int)$this->request->get('limit', 20)));

        $q = Db::name('peiyin_order');
        $orderNo = trim((string)$this->request->get('order_no', ''));
        if ($orderNo !== '') {
            $q->where('order_no', 'like', '%' . $orderNo . '%');
        }
        $mobile = trim((string)$this->request->get('mobile', ''));
        if ($mobile !== '') {
            $uid = Db::name('user')->where('mobile', $mobile)->value('id');
            $q->where('user_id', (int)$uid);
        }
        $planId = (int)$this->request->get('plan_id', 0);
        if ($planId > 0) {
            $q->where('plan_id', $planId);
        }
        $status = (string)$this->request->get('status', '');
        if ($status !== '') {
            $q->where('status', $status);
        }
        $grantStatus = (string)$this->request->get('grant_status', '');
        if ($grantStatus !== '') {
            $q->where('grant_status', $grantStatus);
        }
        $from = (string)$this->request->get('from', '');
        if ($from !== '') {
            $q->where('created_at', '>=', $from . ' 00:00:00');
        }
        $to = (string)$this->request->get('to', '');
        if ($to !== '') {
            $q->where('created_at', '<=', $to . ' 23:59:59');
        }

        $total = (int)(clone $q)->count();
        $rows  = $q->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $userIds = array_values(array_unique(array_column($rows, 'user_id')));
        $users = $userIds ? Db::name('user')->whereIn('id', $userIds)->column('mobile,nickname,username', 'id') : [];

        $list = [];
        foreach ($rows as $r) {
            $u = $users[(int)$r['user_id']] ?? [];
            $list[] = [
                'order_no'    => $r['order_no'],
                'user_id'     => (int)$r['user_id'],
                'mobile'      => self::mask((string)($u['mobile'] ?? '')),
                'nickname'    => (string)($u['nickname'] ?? $u['username'] ?? ''),
                'plan_name'   => $r['plan_name'],
                'months'      => (int)$r['months'],
                'list_fen'    => (int)$r['list_fen'],
                'discount_fen'=> (int)$r['discount_fen'],
                'amount_fen'  => (int)$r['amount_fen'],
                'first_purchase' => (int)$r['first_purchase'] === 1,
                'status'      => $r['status'],
                'pay_status'  => $r['pay_status'],
                'grant_status'=> $r['grant_status'],
                'paid_at'     => $r['paid_at'],
                'created_at'  => $r['created_at'],
            ];
        }

        $this->success('', ['total' => $total, 'list' => $list]);
    }

    public function detail(): void
    {
        $orderNo = trim((string)$this->request->get('order_no', ''));
        if ($orderNo === '') {
            $this->error('请提供订单号');
        }
        $o = OrderService::findByNo($orderNo);
        if (!$o) {
            $this->error('订单不存在');
        }

        $u = Db::name('user')->where('id', (int)$o['user_id'])->find();
        $grant = (int)$o['grant_id'] > 0 ? Db::name('peiyin_grant')->where('id', (int)$o['grant_id'])->find() : null;
        $sub   = (int)$o['subscription_id'] > 0 ? Db::name('peiyin_subscription')->where('id', (int)$o['subscription_id'])->find() : null;

        $this->success('', [
            'order' => [
                'order_no' => $o['order_no'],
                'user_id'  => (int)$o['user_id'],
                'mobile'   => self::mask((string)($u['mobile'] ?? '')),
                'plan_name'=> $o['plan_name'],
                'plan_code'=> $o['plan_code'],
                'months'   => (int)$o['months'],
                'characters_per_period' => (int)$o['characters_per_period'],
                'list_fen' => (int)$o['list_fen'],
                'discount_fen' => (int)$o['discount_fen'],
                'amount_fen'   => (int)$o['amount_fen'],
                'paid_fen'     => (int)$o['paid_fen'],
                'promotion_label' => $o['promotion_label'],
                'first_purchase'  => (int)$o['first_purchase'] === 1,
                'status'      => $o['status'],
                'pay_status'  => $o['pay_status'],
                'grant_status'=> $o['grant_status'],
                'channel'     => $o['channel'],
                'channel_trade_no' => $o['channel_trade_no'],
                'paid_at'     => $o['paid_at'],
                'closed_at'   => $o['closed_at'],
                'close_reason'=> $o['close_reason'],
                'flags'       => $o['flags'],
                'remark'      => $o['remark'],
                'created_at'  => $o['created_at'],
            ],
            'snapshot' => json_decode((string)$o['plan_snapshot_json'], true) ?: null,
            'grant'    => $grant ? [
                'id' => (int)$grant['id'], 'source' => $grant['source'], 'status' => $grant['status'],
                'characters' => (int)$grant['characters'], 'used' => (int)$grant['used'], 'reserved' => (int)$grant['reserved'],
                'starts_at' => $grant['starts_at'], 'expires_at' => $grant['expires_at'], 'remark' => $grant['remark'],
            ] : null,
            'subscription' => $sub ? [
                'id' => (int)$sub['id'], 'status' => $sub['status'], 'anchor_at' => $sub['anchor_at'], 'periods' => (int)$sub['periods'],
            ] : null,
        ]);
    }

    /**
     * 补发权益：仅对「已支付 + 权益未发放」的订单生效。
     * 复用 Grants::issuePlan 的幂等键，重复点击不会重复发放。
     */
    public function regrant(): void
    {
        $orderNo = trim((string)$this->request->post('order_no', ''));
        if ($orderNo === '') {
            $this->error('请提供订单号');
        }
        $o = OrderService::findByNo($orderNo);
        if (!$o) {
            $this->error('订单不存在');
        }
        if ((string)$o['pay_status'] !== 'paid') {
            $this->error('订单未支付，不能补发权益');
        }
        if ((string)$o['grant_status'] === 'issued') {
            $this->success('该订单权益已发放，无需补发', ['grant_id' => (int)$o['grant_id']]);
            return;
        }

        try {
            $after = OrderService::grantForOrder($o);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        Grants::logAdmin((int)$this->auth->id, 'order_regrant', (int)$o['user_id'], (int)($after['grant_id'] ?? 0), [
            'order_no' => $orderNo,
        ], '订单权益补发');

        $this->success(
            (string)$after['grant_status'] === 'issued' ? '已补发' : '补发未成功，请查看订单备注',
            ['grant_status' => $after['grant_status'], 'grant_id' => (int)$after['grant_id'], 'remark' => $after['remark']]
        );
    }

    private static function mask(string $mobile): string
    {
        return strlen($mobile) === 11 ? substr($mobile, 0, 3) . '****' . substr($mobile, -4) : $mobile;
    }
}
