<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 会员折扣活动。
 *
 * 规则（本轮只有一条，不做叠加）：
 * - 折扣存「折」：discount=5 → 按原价 50% 计；运营直接填 5，不填 0.5；
 * - scope=all：全部**在售**套餐，包含活动创建之后才上架的新套餐；
 * - scope=plans：只覆盖指定套餐；
 * - audience=first_paid：只对「首次成功支付会员订单」的用户生效；
 * - 未开始 / 已结束 / 已停用 / 套餐不适用 / 用户不符合资格 → 一律原价；
 * - 结束时间留空 = 手动结束（不虚构截止日期）。
 */
class Campaign
{
    public const SCOPE_ALL   = 'all';
    public const SCOPE_PLANS = 'plans';
    public const AUDIENCE_FIRST_PAID = 'first_paid';

    /**
     * 当前生效的活动（未开始/已结束/停用都不返回）。
     * 同一时间只支持一个：取最近创建的启用记录。
     */
    public static function current(?int $nowTs = null): ?array
    {
        $now = $nowTs ?? time();
        $rows = Db::name('peiyin_campaign')
            ->where('enabled', 1)
            ->order('id', 'desc')
            ->select()->toArray();

        foreach ($rows as $row) {
            if (self::phase($row, $now) === 'running') {
                return $row;
            }
        }
        return null;
    }

    /** 活动阶段：not_started / running / ended / disabled */
    public static function phase(array $c, ?int $nowTs = null): string
    {
        $now = $nowTs ?? time();
        if ((int)$c['enabled'] !== 1) {
            return 'disabled';
        }
        if (!empty($c['starts_at']) && strtotime((string)$c['starts_at']) > $now) {
            return 'not_started';
        }
        if (!empty($c['ends_at']) && strtotime((string)$c['ends_at']) <= $now) {
            return 'ended';
        }
        return 'running';
    }

    public static function phaseLabel(string $phase): string
    {
        return [
            'not_started' => '未开始',
            'running'     => '进行中',
            'ended'       => '已结束',
            'disabled'    => '已停用',
        ][$phase] ?? $phase;
    }

    /** 活动是否覆盖该套餐（all = 全部在售，含以后新增的） */
    public static function covers(array $c, array $plan): bool
    {
        if ((string)$c['scope'] === self::SCOPE_ALL) {
            return (int)$plan['status'] === 1;
        }
        $ids = array_filter(array_map('intval', explode(',', (string)$c['plan_ids'])));
        return in_array((int)$plan['id'], $ids, true);
    }

    /**
     * 该用户在该套餐上实际能拿到的价格。
     *
     * @return array{listFen:int,amountFen:int,discountFen:int,discounted:bool,promotionLabel:string,reason:string,campaignId:int}
     */
    public static function price(int $userId, array $plan, ?int $nowTs = null): array
    {
        $now  = $nowTs ?? time();
        $list = max(0, (int)$plan['price_fen']);
        $base = [
            'listFen' => $list, 'amountFen' => $list, 'discountFen' => 0,
            'discounted' => false, 'promotionLabel' => '', 'reason' => '', 'campaignId' => 0,
        ];

        if ($list <= 0) {
            return $base;
        }

        $c = self::current($now);
        if (!$c) {
            $base['reason'] = '当前没有进行中的活动';
            return $base;
        }
        if (!self::covers($c, $plan)) {
            $base['reason'] = '该套餐不参与本次活动';
            return $base;
        }
        if ((string)$c['audience'] === self::AUDIENCE_FIRST_PAID && !self::isFirstPaid($userId)) {
            // 两个原因都归到「首购优惠已使用」：对用户而言结论一样——不再享受首购价。
            // 不区分「买过」与「已经是会员」，避免把运营后台的发放渠道暴露给前台。
            $base['reason'] = '首购优惠已使用';
            return $base;
        }

        $discount = (float)$c['discount'];
        if ($discount <= 0 || $discount >= 10) {
            $base['reason'] = '活动折扣配置无效';
            return $base;
        }

        // 四舍五入到分（整数分），只用整数运算避免浮点误差
        $rate   = (int)round($discount * 100) / 1000;          // 5 → 0.5
        $amount = (int)round($list * $rate);

        return [
            'listFen'        => $list,
            'amountFen'      => $amount,
            'discountFen'    => max(0, $list - $amount),
            'discounted'     => $amount < $list,
            'promotionLabel' => (string)$c['name'],
            'reason'         => '',
            'campaignId'     => (int)$c['id'],
        ];
    }

    /**
     * 是否仍是「首购」用户（可以对它展示并适用首购价）。
     *
     * 原来只判 `Orders::hasPaidOrder()`——那只看**已支付订单**。
     * 踩过的真实问题：一个通过后台发放/兑换码开通的正式会员，订单表里没有一分钱记录，
     * 于是被判成「首购用户」，侧栏继续给他「新用户免费体验1天 · 月会员 ¥19.5」。
     * 对一个有效期到明年的季度会员展示「新用户」价格，不只是文案不准，
     * 而是让他点进去发现价格对不上，直接损伤信任。
     *
     * 所以这里加第二个判据：**当前已是有效正式会员**同样不算首购。
     * 只加判据、不放宽任何一条：原本返回 false 的仍返回 false，
     * 唯一变化是「没有订单但已有正式会员身份」这类用户从 true 变成 false。
     *
     * 体验会员（trial）不算——体验是免费领的，不代表已经付过首购，
     * 否则会人为剥夺新用户升级时本该享有的首购价。
     */
    public static function isFirstPaid(int $userId): bool
    {
        if ($userId <= 0) {
            // 未登录：按「可能符合」处理，价格只是展示；真正下单时会以登录后的身份重算
            return true;
        }
        if (Orders::hasPaidOrder($userId)) {
            return false;
        }
        try {
            $sum = Membership::summary($userId);
            if (($sum['level'] ?? '') === 'paid') {
                return false;
            }
        } catch (\Throwable $e) {
            // 会员摘要读不出来时不要误判成「已购」——那会把折扣无故收回；
            // 回落到原有判据（无订单 ⇒ 视为首购），与改动前行为一致。
        }

        return true;
    }

    /** 后台列表：阶段由开关 + 时间共同计算 */
    public static function listAll(): array
    {
        $rows = Db::name('peiyin_campaign')->order('id', 'desc')->select()->toArray();
        foreach ($rows as &$r) {
            // 统一类型：MySQL 驱动可能把整型列返回成字符串，前端拿 '0' 会当成真值
            $r['id']       = (int)$r['id'];
            $r['enabled']  = (int)$r['enabled'];
            $r['discount'] = (float)$r['discount'];
            $phase = self::phase($r);
            $r['phase'] = $phase;
            $r['phase_label'] = self::phaseLabel($phase);
            $r['plan_ids_arr'] = array_values(array_filter(array_map('intval', explode(',', (string)$r['plan_ids']))));
        }
        return $rows;
    }

    /** 保存前的价格预览：三个套餐原价/优惠价/优惠金额 */
    public static function preview(array $data, ?int $nowTs = null): array
    {
        $discount = (float)($data['discount'] ?? 10);
        $scope    = (string)($data['scope'] ?? self::SCOPE_ALL);
        $planIds  = array_filter(array_map('intval', (array)($data['plan_ids'] ?? [])));
        $starts   = $data['starts_at'] ?? null;
        $ends     = $data['ends_at'] ?? null;
        $now      = $nowTs ?? time();

        $c = [
            'enabled'  => 1,
            'scope'    => $scope,
            'plan_ids' => implode(',', $planIds),
            'audience' => (string)($data['audience'] ?? self::AUDIENCE_FIRST_PAID),
            'discount' => $discount,
            'starts_at'=> $starts,
            'ends_at'  => $ends,
        ];
        $phase = self::phase($c, $now);

        $out = [];
        foreach (Membership::plans(true) as $plan) {
            $list = max(0, (int)$plan['price_fen']);
            $hit  = self::covers($c, $plan) && $discount > 0 && $discount < 10;
            $amt  = $hit ? (int)round($list * ((int)round($discount * 100) / 1000)) : $list;
            $out[] = [
                'planId'    => (int)$plan['id'],
                'planName'  => (string)$plan['name'],
                'months'    => (int)$plan['months'],
                'listFen'   => $list,
                'amountFen' => $amt,
                'discountFen' => max(0, $list - $amt),
                'covered'   => $hit,
            ];
        }

        return ['phase' => $phase, 'phaseLabel' => self::phaseLabel($phase), 'plans' => $out];
    }
}
