<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;
use think\db\exception\PDOException;

/**
 * 统一权益发放服务。
 *
 * 所有发权益的入口（注册体验、后台发放、兑换码、周期发放）都走这里，
 * 调用方不得直接改用户到期时间——到期时间只由「批次」表达。
 *
 * 幂等靠 `peiyin_grant.issue_key` 的唯一索引：同一业务键只会产生一条批次。
 */
class Grants
{
    /**
     * @param array $o user_id, source, characters, starts_at(ts), expires_at(ts),
     *                 issue_key, source_id, subscription_id, snapshot(array), remark
     * @return array{grant_id:int, created:bool}
     */
    public static function issue(array $o): array
    {
        $issueKey = (string)($o['issue_key'] ?? '');

        if ($issueKey !== '') {
            $exist = Db::name('peiyin_grant')->where('issue_key', $issueKey)->find();
            if ($exist) {
                return ['grant_id' => (int)$exist['id'], 'created' => false];
            }
        }

        $row = [
            'user_id'         => (int)$o['user_id'],
            'source'          => (string)$o['source'],
            'characters'      => (int)$o['characters'],
            'used'            => 0,
            'reserved'        => 0,
            // ⚠️ V1.1 礼包：starts_at / expires_at 传 0 或 null 时落库为 NULL，
            // 表达「待启用」（尚未激活、尚未开始计时）。旧逻辑会把 0 落成 1970-01-01。
            'starts_at'       => empty($o['starts_at']) ? null : date('Y-m-d H:i:s', (int)$o['starts_at']),
            'expires_at'      => empty($o['expires_at']) ? null : date('Y-m-d H:i:s', (int)$o['expires_at']),
            'status'          => 'active',
            'remark'          => (string)($o['remark'] ?? ''),
            'created_at'      => date('Y-m-d H:i:s'),
            'issue_key'       => $issueKey !== '' ? $issueKey : null,
            'source_id'       => (int)($o['source_id'] ?? 0),
            'subscription_id' => (int)($o['subscription_id'] ?? 0),
            'snapshot_json'   => isset($o['snapshot']) ? json_encode($o['snapshot'], JSON_UNESCAPED_UNICODE) : null,
        ];

        try {
            $id = Db::name('peiyin_grant')->insertGetId($row);
            return ['grant_id' => (int)$id, 'created' => true];
        } catch (PDOException $e) {
            // 并发下唯一键冲突：回读已存在的批次，视为未新建
            if ($issueKey !== '') {
                $exist = Db::name('peiyin_grant')->where('issue_key', $issueKey)->find();
                if ($exist) {
                    return ['grant_id' => (int)$exist['id'], 'created' => false];
                }
            }
            throw $e;
        }
    }

    /**
     * 注册体验：同一用户只有一次。
     * 开发夹具用户（存在 source=dev 批次）不视为新注册，不发放。
     */
    public static function issueTrial(int $userId, ?int $nowTs = null): array
    {
        $cfg = Membership::trialConfig();
        if (!$cfg['enabled'] || $cfg['characters'] <= 0 || $cfg['days'] <= 0) {
            return ['grant_id' => 0, 'created' => false, 'reason' => 'trial_disabled'];
        }

        if (Db::name('peiyin_grant')->where('user_id', $userId)->where('source', 'dev')->count() > 0) {
            return ['grant_id' => 0, 'created' => false, 'reason' => 'dev_fixture'];
        }

        // 去重只看「注册奖励」这一来源，不看 source=trial 的全部批次：
        // 用户可能有别的赠送体验（运营补偿、活动赠送），那不该算作已领注册奖励。
        // 'trial:register' 是历史全局键（只有第一个用户有），一并兼容。
        $exist = Db::name('peiyin_grant')->where('user_id', $userId)
            ->whereIn('issue_key', ['trial:register:' . $userId, 'trial:register'])
            ->find();
        if ($exist) {
            return ['grant_id' => (int)$exist['id'], 'created' => false, 'reason' => 'already_issued'];
        }

        $now = $nowTs ?? time();

        return self::issue([
            'user_id'    => $userId,
            'source'     => 'trial',
            'characters' => $cfg['characters'],
            'starts_at'  => $now,
            'expires_at' => Periods::addDays($now, $cfg['days']),
            // 幂等键必须带用户 ID：issue_key 是全局唯一索引，
            // 只写 'trial:register' 会导致只有第一个用户拿到体验额度，后面的人静默拿不到。
            'issue_key'  => 'trial:register:' . $userId,
            'snapshot'   => $cfg,
            'remark'     => '注册体验',
        ]) + ['reason' => 'ok'];
    }

    /**
     * 后台受控发放正式会员（本阶段唯一的正式会员入口，不涉及支付）。
     *
     * 三种生效方式（与 product 规则一致）：
     * - replace：体验转正式 —— 立即生效，从生效时间算套餐时长；原体验剩余作废、不结转；
     * - renew  ：正式续期   —— 未到期时从现有有效期结束时间延长，不重发当期额度、不重置已用量；
     * - reopen ：到期重开   —— 已过期后从本次生效时间开启新周期和首期额度。
     *
     * 预览与提交共用 planPreview()，提交时用 fingerprint 复查状态是否变化。
     */
    /**
     * @param array|null $snapshotOverride 覆盖套餐条款（兑换码按批次约定发放时用），
     *                                     不传则用当前套餐配置；两种都写进订阅快照，后续改套餐不影响。
     */
    public static function issuePlan(int $userId, int $planId, int $adminId, string $reason, ?int $nowTs = null, ?string $fingerprint = null, ?array $snapshotOverride = null): array
    {
        $plan = Membership::plan($planId);
        if (!$plan) {
            throw new PeiyinException('PLAN_NOT_FOUND', '套餐不存在', 404);
        }
        // 带快照的发放（兑换码履约）不受「套餐已下架」影响：那是发行时已经承诺的条款
        if ($snapshotOverride === null && (int)$plan['status'] !== 1) {
            throw new PeiyinException('PLAN_UNAVAILABLE', '该套餐已下架，不能发放', 409);
        }
        if ($reason === '') {
            throw new PeiyinException('REASON_REQUIRED', '后台发放必须填写原因', 400);
        }

        $now     = $nowTs ?? time();
        $preview = self::planPreview($userId, $planId, $now, $snapshotOverride !== null);

        // 预览过期：用户状态变了就不能按旧预览执行
        if ($fingerprint !== null && $fingerprint !== '' && !hash_equals((string)$preview['fingerprint'], $fingerprint)) {
            throw new PeiyinException('PREVIEW_STALE', '用户状态已变化，请刷新预览后重新提交', 409);
        }

        $mode    = (string)$preview['mode'];
        // 套餐条款：默认取当前配置；兑换码等场景按发放时约定的快照执行
        $months  = max(1, (int)($snapshotOverride['months_total'] ?? $plan['months']));
        $perChar = (int)($snapshotOverride['characters_per_period'] ?? $plan['characters_per_period']);
        $planName = (string)($snapshotOverride['plan_name'] ?? $plan['name']);
        $priceFen = (int)($snapshotOverride['price_fen'] ?? $plan['price_fen']);
        $startTs = strtotime((string)$preview['startsAt']);
        $anchor  = date('Y-m-d H:i:s', $startTs);

        // 规则快照：只记录发放当时的规则，后续改套餐不影响已发批次
        $snapshot = [
            'kind'                  => 'plan',
            'plan_id'               => (int)$plan['id'],
            'plan_code'             => (string)$plan['code'],
            'plan_name'             => $planName,
            'months_total'          => $months,
            'characters_per_period' => $perChar,
            'price_fen'             => $priceFen,
            'grant_mode'            => $mode,
        ];
        if ($snapshotOverride !== null && isset($snapshotOverride['via'])) {
            $snapshot['via'] = (string)$snapshotOverride['via'];
        }

        $subId = Db::name('peiyin_subscription')->where('user_id', $userId)
            ->where('plan_id', (int)$plan['id'])->where('anchor_at', $anchor)->value('id');
        if (!$subId) {
            $subId = Db::name('peiyin_subscription')->insertGetId([
                'user_id'       => $userId,
                'plan_id'       => (int)$plan['id'],
                'anchor_at'     => $anchor,
                'periods'       => $months,
                'status'        => 'active',
                'snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        // 体验转正式：关闭有效体验批次，剩余作废不结转（历史与流水保留）
        $superseded = [];
        if ($mode === 'replace') {
            $superseded = self::supersedeTrials($userId, $now, '已被正式会员替代');
        }

        // 续期：从现有结束时间延长期限，不立即发当期额度（避免与当前周期并存两份额度）
        if ($mode === 'renew') {
            self::logAdmin($adminId, 'issue', $userId, 0, [
                'plan_id' => (int)$plan['id'], 'mode' => $mode, 'subscription_id' => (int)$subId,
            ], $reason);

            return [
                'grant_id'        => 0,
                'created'         => false,
                'mode'            => $mode,
                'subscription_id' => (int)$subId,
                'superseded'      => $superseded,
            ];
        }

        [$start, $end] = Periods::window($startTs, 0);

        $result = self::issue([
            'user_id'         => $userId,
            'source'          => 'plan',
            'characters'      => $perChar,
            'starts_at'       => $start,
            'expires_at'      => $end,
            'issue_key'       => 'plan:sub:' . $subId . ':0',
            'source_id'       => (int)$plan['id'],
            'subscription_id' => $subId,
            'snapshot'        => $snapshot + ['period_index' => 0],
            'remark'          => '正式会员第 1 期',
        ]);

        self::logAdmin($adminId, 'issue', $userId, $result['grant_id'], [
            'plan_id' => (int)$plan['id'], 'mode' => $mode, 'subscription_id' => (int)$subId,
        ], $reason);

        return $result + ['mode' => $mode, 'subscription_id' => (int)$subId, 'superseded' => $superseded];
    }

    /**
     * 发放预览：后台选完套餐后展示的结果预览。
     * 与 issuePlan 用同一套规则，提交时靠 fingerprint 复查状态是否变化。
     */
    /**
     * @param bool $allowUnavailable 兑换码等「按既定快照履约」的场景：套餐即使已下架也要认账
     */
    public static function planPreview(int $userId, int $planId, ?int $nowTs = null, bool $allowUnavailable = false): array
    {
        $plan = Membership::plan($planId);
        if (!$plan) {
            throw new PeiyinException('PLAN_NOT_FOUND', '套餐不存在', 404);
        }
        if (!$allowUnavailable && (int)$plan['status'] !== 1) {
            throw new PeiyinException('PLAN_UNAVAILABLE', '该套餐已下架，不能发放', 409);
        }

        $now    = $nowTs ?? time();
        $sum    = Membership::summary($userId, $now);
        $months = max(1, (int)$plan['months']);
        $chars  = (int)$plan['characters_per_period'];

        if ($sum['level'] === 'paid') {
            $mode    = 'renew';
            $startTs = strtotime((string)$sum['endsAt']);
        } else {
            $mode    = ($sum['level'] === 'trial') ? 'replace' : 'reopen';
            $startTs = $now;
        }
        $endTs = Periods::addMonths($startTs, $months);

        // 原体验剩余如何处理
        $trialRemaining = 0;
        $trialEndsAt    = null;
        if ($mode === 'replace') {
            $t = Db::name('peiyin_grant')
                ->where('user_id', $userId)->where('source', 'trial')->where('status', 'active')
                ->where('starts_at', '<=', date('Y-m-d H:i:s', $now))
                ->where('expires_at', '>', date('Y-m-d H:i:s', $now))
                ->order('expires_at', 'asc')->find();
            if ($t) {
                $trialRemaining = max(0, (int)$t['characters'] - (int)$t['used'] - (int)$t['reserved']);
                $trialEndsAt    = date('c', strtotime((string)$t['expires_at']));
            }
        }

        $currentPeriod = $sum['period'];
        if ($mode === 'renew') {
            // 续期：当期额度与已用量都不动
            $period = [
                'characters'  => $currentPeriod['characters'] ?? $chars,
                'available'   => $currentPeriod['available'] ?? 0,
                'used'        => $currentPeriod['used'] ?? 0,
                'startsAt'    => $currentPeriod['startsAt'] ?? null,
                'endsAt'      => $currentPeriod['endsAt'] ?? null,
                'changed'     => false,
            ];
            $nextRefreshAt = $sum['nextRefreshAt'];
        } else {
            [$ws, $we] = Periods::window($startTs, 0);
            $period = [
                'characters' => $chars,
                'available'  => $chars,
                'used'       => 0,
                'startsAt'   => date('c', $ws),
                'endsAt'     => date('c', $we),
                'changed'    => true,
            ];
            $nextRefreshAt = date('c', Periods::addMonths($startTs, 1));
        }

        return [
            'mode'          => $mode,
            'modeLabel'     => ['replace' => '体验替换', 'renew' => '正式续期', 'reopen' => '到期重新开通'][$mode],
            'current'       => [
                'level'          => $sum['level'],
                'levelLabel'     => $sum['levelLabel'],
                'planName'       => $sum['planName'],
                'endsAt'         => $sum['endsAt'],
                'periodAvailable' => $currentPeriod['available'] ?? 0,
                'periodEndsAt'   => $currentPeriod['endsAt'] ?? null,
            ],
            'plan'          => [
                'id'                   => (int)$plan['id'],
                'name'                 => (string)$plan['name'],
                'months'               => $months,
                'charactersPerPeriod'  => $chars,
            ],
            'startsAt'      => date('c', $startTs),
            'endsAt'        => date('c', $endTs),
            'period'        => $period,
            'nextRefreshAt' => $nextRefreshAt,
            'trial'         => [
                'remaining' => $trialRemaining,
                'expiresAt' => $trialEndsAt,
                'handling'  => $trialRemaining > 0 ? '剩余作废，不结转、不延期' : '无体验剩余',
            ],
            'fingerprint'   => md5(implode('|', [
                $userId, $planId, $sum['level'], (string)$sum['endsAt'],
                (string)($currentPeriod['grantId'] ?? 0), $chars, $months, $mode,
            ])),
        ];
    }

    /**
     * 关闭仍有效的体验批次：标记为已被替代，剩余不结转。
     * 历史发放、使用与调整流水全部保留。
     */
    public static function supersedeTrials(int $userId, ?int $nowTs = null, string $reason = '已被正式会员替代'): array
    {
        $now = date('Y-m-d H:i:s', $nowTs ?? time());
        $rows = Db::name('peiyin_grant')
            ->where('user_id', $userId)
            ->where('source', 'trial')
            ->where('status', 'active')
            ->where('starts_at', '<=', $now)
            ->where('expires_at', '>', $now)
            ->select()->toArray();

        $ids = [];
        foreach ($rows as $g) {
            $remain = max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']);
            Db::name('peiyin_grant')->where('id', (int)$g['id'])->update([
                'status'   => 'superseded',
                'remark'   => mb_substr((string)$g['remark'] . '｜' . $reason, 0, 250, 'UTF-8'),
                'snapshot_json' => json_encode([
                    'kind' => 'trial',
                    'superseded_at' => $now,
                    'reason' => $reason,
                    'dropped_remaining' => $remain,
                ], JSON_UNESCAPED_UNICODE),
            ]);
            $ids[] = ['grant_id' => (int)$g['id'], 'dropped_remaining' => $remain];
        }
        return $ids;
    }

    /**
     * 周期发放：只发「当前这一期」。
     * 错过多期也不补成多月累计（不循环补发），避免一次到账多个月度额度。
     * 重复运行幂等：issue_key 已存在则跳过。
     */
    public static function issueNextPeriod(int $subscriptionId, ?int $nowTs = null): array
    {
        $sub = Db::name('peiyin_subscription')->where('id', $subscriptionId)->find();
        if (!$sub || (string)$sub['status'] !== 'active') {
            return ['ok' => false, 'reason' => 'inactive'];
        }

        $now     = $nowTs ?? time();
        $anchor  = strtotime((string)$sub['anchor_at']);
        $periods = max(1, (int)$sub['periods']);

        // 续费段的锚点在将来：不到生效时间不发放（未到生效时间不得提前领取额度）
        if ($now < $anchor) {
            return ['ok' => false, 'reason' => 'not_started'];
        }

        $index   = Periods::currentIndex($anchor, $periods, $now);

        if ($index >= $periods) {
            Db::name('peiyin_subscription')->where('id', $subscriptionId)->update(['status' => 'finished']);
            return ['ok' => false, 'reason' => 'finished'];
        }

        $snapshot = json_decode((string)$sub['snapshot_json'], true) ?: [];

        // 快照边界：后续每一期都必须用「订阅创建时」的规则，绝不读当前套餐表。
        // 缺快照说明数据不完整，宁可报错也不能静默按 0 或按当前套餐发。
        if (!isset($snapshot['characters_per_period'])) {
            throw new PeiyinException('SNAPSHOT_MISSING', '订阅缺少发放规则快照，已停止发放', 500, 'subscription=' . $subscriptionId);
        }

        [$start, $end] = Periods::window($anchor, $index);

        $result = self::issue([
            'user_id'         => (int)$sub['user_id'],
            'source'          => 'plan',
            'characters'      => (int)$snapshot['characters_per_period'],
            'starts_at'       => $start,
            'expires_at'      => $end,
            'issue_key'       => 'plan:sub:' . $subscriptionId . ':' . $index,
            'source_id'       => (int)$sub['plan_id'],
            'subscription_id' => $subscriptionId,
            'snapshot'        => $snapshot + ['period_index' => $index],
            'remark'          => '正式会员第 ' . ($index + 1) . ' 期',
        ]);

        return ['ok' => true, 'created' => $result['created'], 'grant_id' => $result['grant_id'], 'period' => $index];
    }

    /** 后台补偿/手工发放（必须填原因，记录操作者） */
    public static function issueCompensation(int $userId, int $characters, int $days, int $adminId, string $reason, ?int $nowTs = null): array
    {
        if ($reason === '') {
            throw new PeiyinException('REASON_REQUIRED', '补偿必须填写原因', 400);
        }
        if ($characters <= 0 || $days <= 0) {
            throw new PeiyinException('PARAM_INVALID', '字符数与天数都必须大于 0', 400);
        }

        $now = $nowTs ?? time();

        $result = self::issue([
            'user_id'    => $userId,
            'source'     => 'admin',
            'characters' => $characters,
            'starts_at'  => $now,
            'expires_at' => Periods::addDays($now, $days),
            'issue_key'  => '',
            'snapshot'   => ['kind' => 'admin', 'characters' => $characters, 'days' => $days, 'admin_id' => $adminId],
            'remark'     => '后台补偿：' . mb_substr($reason, 0, 40, 'UTF-8'),
        ]);

        self::logAdmin($adminId, 'compensate', $userId, $result['grant_id'], ['characters' => $characters, 'days' => $days], $reason);

        return $result;
    }

    public static function logAdmin(int $adminId, string $action, int $targetUserId, int $grantId, array $payload, string $reason): void
    {
        $admin = $adminId > 0 ? Db::name('admin')->where('id', $adminId)->find() : null;
        Db::name('peiyin_admin_log')->insert([
            'admin_id'       => $adminId,
            'admin_name'     => $admin ? (string)($admin['username'] ?? '') : '',
            'action'         => $action,
            'target_user_id' => $targetUserId,
            'grant_id'       => $grantId,
            'payload_json'   => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'reason'         => mb_substr($reason, 0, 250, 'UTF-8'),
            'created_at'     => date('Y-m-d H:i:s'),
        ]);
    }
}
