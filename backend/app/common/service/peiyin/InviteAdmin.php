<?php

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 邀请奖励 —— 后台运营服务（第二批 A）
 *
 * 只做「读取 + 运营视角聚合」，写操作仍走 Invites 的既有方法
 * （saveConfig / review / revoke），避免出现两套业务规则。
 *
 * 设计约束：
 *   - 所有统计一律来自真实数据库聚合，不生成任何模拟数字；
 *   - 列表默认脱敏手机号，只有明确需要核对时才用 maskMobile 的半掩码；
 *   - 不修改会员表、订单表、支付配置。
 */
class InviteAdmin
{
    /** 奖励状态中文 */
    public const REWARD_STATUS = [
        'pending'  => '待审核',
        'approved' => '已通过',
        'granted'  => '已发放',
        'rejected' => '已驳回',
        'failed'   => '发放失败',
        'revoked'  => '已冲正',
    ];

    /** 归因状态中文 */
    public const ATTR_STATUS = [
        'pending'  => '待绑定',
        'bound'    => '已绑定',
        'rejected' => '已拒绝',
        'expired'  => '已过期',
    ];

    /** 风控等级中文 */
    public const RISK_LEVEL = [
        'low'    => '低风险',
        'medium' => '中风险',
        'high'   => '高风险',
    ];

    /** 风控信号中文（与 Invites::assessRisk 的 reasons 一一对应） */
    public const RISK_REASON = [
        'inviter_too_new'      => '邀请人秒拉',
        'same_ip'              => '同 IP 注册',
        'ip_many_accounts'     => '同 IP 多账号',
        'mobile_prefix_cluster'=> '号段高度集中',
        'user_missing'         => '用户数据缺失',
        'daily_limit'          => '超出每日上限',
        'monthly_limit'        => '超出每月上限',
    ];

    /* =========================================================
     *  邀请记录
     * ========================================================= */

    /**
     * 邀请记录列表。
     *
     * @param array $f 过滤：keyword(手机号/邀请码) / status / risk_level / start / end / page / size
     */
    public static function attrList(array $f): array
    {
        $page = max(1, (int)($f['page'] ?? 1));
        $size = min(200, max(1, (int)($f['size'] ?? 20)));

        $q = Db::name('peiyin_invite_attr')->alias('a');

        $kw = trim((string)($f['keyword'] ?? ''));
        if ($kw !== '') {
            $q->where(function ($w) use ($kw) {
                $w->whereLike('a.code', '%' . $kw . '%');
                // 允许按被邀请人手机号后四位搜（不要求输入完整号码）
                if (preg_match('/^\d{4,11}$/', $kw)) {
                    $uids = Db::name('user')->whereLike('mobile', '%' . $kw)->column('id');
                    if ($uids) {
                        $w->whereOr('a.invitee_id', 'in', $uids);
                    }
                }
            });
        }
        if (!empty($f['status'])) {
            $q->where('a.status', (string)$f['status']);
        }
        if (!empty($f['start'])) {
            $q->where('a.created_at', '>=', (string)$f['start']);
        }
        if (!empty($f['end'])) {
            $q->where('a.created_at', '<=', (string)$f['end']);
        }

        $total = (clone $q)->count();
        $rows  = $q->order('a.id', 'desc')
            ->page($page, $size)
            ->select()->toArray();

        // 批量补邀请人/被邀请人信息，避免 N+1
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (int)$r['inviter_id'];
            $ids[] = (int)$r['invitee_id'];
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $users = $ids ? Db::name('user')->whereIn('id', $ids)->column('mobile,id') : [];
        $userMap = [];
        foreach ($users as $u) {
            $userMap[(int)$u['id']] = (string)$u['mobile'];
        }

        // 每条的奖励状态
        $attrIds = array_map(static fn ($r) => (int)$r['id'], $rows);
        $rewards = $attrIds
            ? Db::name('peiyin_invite_reward')->whereIn('attr_id', $attrIds)->select()->toArray()
            : [];
        $rewardMap = [];
        foreach ($rewards as $rw) {
            $rewardMap[(int)$rw['attr_id']] = $rw;
        }

        $list = [];
        foreach ($rows as $r) {
            $rw = $rewardMap[(int)$r['id']] ?? null;
            $list[] = [
                'id'            => (int)$r['id'],
                'inviterId'     => (int)$r['inviter_id'],
                'inviterPhone'  => Sessions::maskMobile($userMap[(int)$r['inviter_id']] ?? ''),
                'inviteeId'     => (int)$r['invitee_id'],
                'inviteePhone'  => Sessions::maskMobile($userMap[(int)$r['invitee_id']] ?? ''),
                'code'          => (string)$r['code'],
                'channel'       => (string)$r['channel'],
                'status'        => (string)$r['status'],
                'statusLabel'   => self::ATTR_STATUS[(string)$r['status']] ?? (string)$r['status'],
                'ip'            => (string)$r['ip'],
                'expiresAt'     => $r['expires_at'],
                'boundAt'       => $r['bound_at'],
                'createdAt'     => $r['created_at'],
                'rewardId'      => $rw ? (int)$rw['id'] : 0,
                'rewardStatus'  => $rw ? (string)$rw['status'] : '',
                'rewardStatusLabel' => $rw ? (self::REWARD_STATUS[(string)$rw['status']] ?? '') : '',
                'riskLevel'     => $rw ? (string)$rw['risk_level'] : '',
                'riskLabel'     => $rw ? (self::RISK_LEVEL[(string)$rw['risk_level']] ?? '') : '',
            ];
        }

        return ['list' => $list, 'total' => $total, 'page' => $page, 'size' => $size];
    }

    /* =========================================================
     *  奖励流水
     * ========================================================= */

    /**
     * 奖励发放流水。
     *
     * V1.1 礼包语义：一次有效邀请 = 一份「X 天 + XX 字符」的体验礼包，
     * 不再有「会员时长」与「字符」两份独立权益。每行展示：
     *   packageDays / packageCharacters  ← 礼包条款（快照）
     *   packageState / packageStateLabel ← 礼包状态（待启用/使用中/已用尽/已过期）
     *   packageStartsAt / packageEndsAt  ← 礼包激活后的起止时间（待启用为 null）
     */
    public static function rewardList(array $f): array
    {
        $page = max(1, (int)($f['page'] ?? 1));
        $size = min(200, max(1, (int)($f['size'] ?? 20)));

        $q = Db::name('peiyin_invite_reward')->alias('r');

        if (!empty($f['status'])) {
            $q->where('r.status', (string)$f['status']);
        }
        if (!empty($f['risk_level'])) {
            $q->where('r.risk_level', (string)$f['risk_level']);
        }
        if (!empty($f['start'])) {
            $q->where('r.created_at', '>=', (string)$f['start']);
        }
        if (!empty($f['end'])) {
            $q->where('r.created_at', '<=', (string)$f['end']);
        }
        $kw = trim((string)($f['keyword'] ?? ''));
        if ($kw !== '' && preg_match('/^\d{4,11}$/', $kw)) {
            $uids = Db::name('user')->whereLike('mobile', '%' . $kw)->column('id');
            $q->where(function ($w) use ($uids) {
                if ($uids) {
                    $w->whereIn('r.inviter_id', $uids)->whereOr('r.invitee_id', 'in', $uids);
                } else {
                    $w->where('r.id', -1);   // 没有匹配用户则不返回
                }
            });
        }

        $total = (clone $q)->count();
        $rows  = $q->order('r.id', 'desc')->page($page, $size)->select()->toArray();

        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (int)$r['inviter_id'];
            $ids[] = (int)$r['invitee_id'];
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $userMap = [];
        if ($ids) {
            foreach (Db::name('user')->whereIn('id', $ids)->column('mobile,id') as $u) {
                $userMap[(int)$u['id']] = (string)$u['mobile'];
            }
        }

        // 一次性取关联 grant，读出真实的字符到期与加成到期
        $grantIds = [];
        foreach ($rows as $r) {
            foreach (explode(',', (string)$r['grant_ids']) as $gid) {
                if ((int)$gid > 0) {
                    $grantIds[] = (int)$gid;
                }
            }
        }
        $grantMap = [];
        if ($grantIds) {
            foreach (Db::name('peiyin_grant')->whereIn('id', $grantIds)->select()->toArray() as $g) {
                $grantMap[(int)$g['id']] = $g;
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $g = null;
            foreach (explode(',', (string)$r['grant_ids']) as $gid) {
                if ((int)$gid > 0 && isset($grantMap[(int)$gid])) {
                    $g = $grantMap[(int)$gid];
                    break;
                }
            }
            $snap = $g ? (json_decode((string)($g['snapshot_json'] ?? ''), true) ?: []) : [];

            // V1.1：礼包条款快照。package.days / package.characters 是发放时锁定的，
            // 后续改配置不追溯。旧数据无 package 时回退到 reward 行上的字段。
            $pkgDays  = (int)($snap['package']['days'] ?? $r['days']);
            $pkgChars = (int)($snap['package']['characters'] ?? $r['characters']);
            $pkgState = $g ? InvitePackage::state($g) : '';
            $pkgStartsAt = ($g && ($g['starts_at'] ?? null)) ? (string)$g['starts_at'] : '';
            $pkgEndsAt   = ($g && ($g['expires_at'] ?? null)) ? (string)$g['expires_at'] : '';
            // 已使用 / 剩余（礼包可消耗额度只认字符：used 为已结算，remaining 已扣除在途预占）
            $pkgUsed      = $g ? (int)$g['used'] : 0;
            $pkgRemaining = $g ? max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']) : $pkgChars;

            $list[] = [
                'id'            => (int)$r['id'],
                'inviterId'     => (int)$r['inviter_id'],
                'inviterPhone'  => Sessions::maskMobile($userMap[(int)$r['inviter_id']] ?? ''),
                'inviteePhone'  => Sessions::maskMobile($userMap[(int)$r['invitee_id']] ?? ''),
                'status'        => (string)$r['status'],
                'statusLabel'   => self::REWARD_STATUS[(string)$r['status']] ?? (string)$r['status'],
                'riskLevel'     => (string)$r['risk_level'],
                'riskLabel'     => self::RISK_LEVEL[(string)$r['risk_level']] ?? '',
                'riskReasons'   => self::riskReasonsText((string)$r['risk_reasons']),
                // ---- 邀请体验礼包（整体一笔）----
                'packageDays'        => $pkgDays,
                'packageCharacters'  => $pkgChars,
                'packageState'       => $pkgState,
                'packageStateLabel'  => $pkgState ? (InvitePackage::STATE_LABEL[$pkgState] ?? $pkgState) : '',
                'packageStartsAt'    => $pkgStartsAt,
                'packageEndsAt'      => $pkgEndsAt,
                'packageUsed'        => $pkgUsed,
                'packageRemaining'   => $pkgRemaining,
                // ---- 批次 ----
                'grantId'       => $g ? (int)$g['id'] : 0,
                'grantStatus'   => $g ? (string)$g['status'] : '',
                'configId'      => (int)$r['config_id'],
                'reviewedBy'    => (int)$r['reviewed_by'],
                'reviewReason'  => (string)$r['review_reason'],
                'reviewedAt'    => $r['reviewed_at'],
                // ---- 冲正审计（与审核痕迹分开，互不覆盖）----
                'revokedBy'     => (int)($r['revoked_by'] ?? 0),
                'revokeReason'  => (string)($r['revoke_reason'] ?? ''),
                'revokedAt'     => $r['revoked_at'] ?? null,
                'grantedAt'     => $r['granted_at'],
                'error'         => (string)$r['error'],
                'createdAt'     => $r['created_at'],
            ];
        }

        return ['list' => $list, 'total' => $total, 'page' => $page, 'size' => $size];
    }

    /** 风控命中信号转中文 */
    public static function riskReasonsText(string $raw): string
    {
        $parts = array_filter(array_map('trim', explode(',', $raw)));
        $out = [];
        foreach ($parts as $p) {
            if (str_starts_with($p, 'activity_')) {
                $out[] = '活动不可用';
                continue;
            }
            $out[] = self::RISK_REASON[$p] ?? $p;
        }
        return implode('、', array_unique($out));
    }

    /* =========================================================
     *  运营统计（全部真实数据）
     * ========================================================= */

    /**
     * 运营总览。
     *
     * @param string|null $from 起始日期 Y-m-d
     * @param string|null $to   结束日期 Y-m-d
     */
    public static function stats(?string $from = null, ?string $to = null): array
    {
        $fromStr = $from ? $from . ' 00:00:00' : null;
        $toStr   = $to ? $to . ' 23:59:59' : null;

        $attrQ = static function () use ($fromStr, $toStr) {
            $q = Db::name('peiyin_invite_attr');
            if ($fromStr) { $q->where('created_at', '>=', $fromStr); }
            if ($toStr) { $q->where('created_at', '<=', $toStr); }
            return $q;
        };
        $rewardQ = static function () use ($fromStr, $toStr) {
            $q = Db::name('peiyin_invite_reward');
            if ($fromStr) { $q->where('created_at', '>=', $fromStr); }
            if ($toStr) { $q->where('created_at', '<=', $toStr); }
            return $q;
        };

        // 归因漏斗
        $attrTotal   = $attrQ()->count();
        $attrBound   = $attrQ()->where('status', 'bound')->count();
        $attrPending = $attrQ()->where('status', 'pending')->count();
        $attrExpired = $attrQ()->where('status', 'expired')->count();

        // 奖励状态分布
        $byStatus = [];
        foreach (array_keys(self::REWARD_STATUS) as $s) {
            $byStatus[$s] = $rewardQ()->where('status', $s)->count();
        }

        // 风控分布
        $byRisk = [];
        foreach (array_keys(self::RISK_LEVEL) as $lv) {
            $byRisk[$lv] = $rewardQ()->where('risk_level', $lv)->count();
        }

        // 实际发出的权益（只统计 granted）
        $grantedRows = $rewardQ()->where('status', 'granted')
            ->field('SUM(days) AS days, SUM(characters) AS chars, COUNT(*) AS cnt')
            ->find() ?: [];
        $totalDays   = (int)($grantedRows['days'] ?? 0);
        $totalChars  = (int)($grantedRows['chars'] ?? 0);
        $grantedCnt  = (int)($grantedRows['cnt'] ?? 0);

        // 参与邀请的人数（去重邀请人）
        $uniqueInviters = (int)Db::name('peiyin_invite_attr')->where('status', 'bound')
            ->when($fromStr, fn ($q) => $q->where('created_at', '>=', $fromStr))
            ->when($toStr, fn ($q) => $q->where('created_at', '<=', $toStr))
            ->group('inviter_id')->count();

        // 今日数据
        $today = date('Y-m-d');
        $todayInvites = Db::name('peiyin_invite_attr')->where('created_at', '>=', $today . ' 00:00:00')->count();
        $todayGranted = Db::name('peiyin_invite_reward')
            ->where('status', 'granted')->where('granted_at', '>=', $today . ' 00:00:00')->count();
        $todayDays = (int)(Db::name('peiyin_invite_reward')
            ->where('status', 'granted')->where('granted_at', '>=', $today . ' 00:00:00')
            ->sum('days') ?: 0);
        $todayChars = (int)(Db::name('peiyin_invite_reward')
            ->where('status', 'granted')->where('granted_at', '>=', $today . ' 00:00:00')
            ->sum('characters') ?: 0);

        // 待办：待审核数量
        $pendingReview = Db::name('peiyin_invite_reward')->whereIn('status', ['pending', 'failed'])->count();

        // 近 14 天趋势（真实按日聚合）
        $trend = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} day"));
            $trend[] = [
                'date'    => $d,
                'invites' => (int)Db::name('peiyin_invite_attr')->where('created_at', '>=', $d . ' 00:00:00')
                    ->where('created_at', '<=', $d . ' 23:59:59')->count(),
                'granted' => (int)Db::name('peiyin_invite_reward')->where('status', 'granted')
                    ->where('granted_at', '>=', $d . ' 00:00:00')->where('granted_at', '<=', $d . ' 23:59:59')->count(),
                'days'    => (int)(Db::name('peiyin_invite_reward')->where('status', 'granted')
                    ->where('granted_at', '>=', $d . ' 00:00:00')->where('granted_at', '<=', $d . ' 23:59:59')
                    ->sum('days') ?: 0),
            ];
        }

        // 邀请人排行（真实 Top 10）
        $top = Db::name('peiyin_invite_reward')->where('status', 'granted')
            ->field('inviter_id, COUNT(*) AS cnt, SUM(days) AS days, SUM(characters) AS chars')
            ->when($fromStr, fn ($q) => $q->where('created_at', '>=', $fromStr))
            ->when($toStr, fn ($q) => $q->where('created_at', '<=', $toStr))
            ->group('inviter_id')->order('cnt', 'desc')->limit(10)->select()->toArray();
        $topIds = array_map(static fn ($r) => (int)$r['inviter_id'], $top);
        $topUsers = $topIds ? Db::name('user')->whereIn('id', $topIds)->column('mobile,id') : [];
        $topMap = [];
        foreach ($topUsers as $u) {
            $topMap[(int)$u['id']] = (string)$u['mobile'];
        }
        $topList = [];
        foreach ($top as $r) {
            $topList[] = [
                'inviterId'    => (int)$r['inviter_id'],
                'inviterPhone' => Sessions::maskMobile($topMap[(int)$r['inviter_id']] ?? ''),
                'count'        => (int)$r['cnt'],
                'days'         => (int)$r['days'],
                'chars'        => (int)$r['chars'],
            ];
        }

        // 渠道分布
        $byChannel = [];
        foreach (['pc', 'h5', 'mp'] as $ch) {
            $byChannel[$ch] = $attrQ()->where('channel', $ch)->count();
        }

        return [
            'attr' => [
                'total'   => $attrTotal,
                'bound'   => $attrBound,
                'pending' => $attrPending,
                'expired' => $attrExpired,
                'boundRate' => $attrTotal > 0 ? round($attrBound / $attrTotal * 100, 1) : 0.0,
            ],
            'reward' => [
                'byStatus' => $byStatus,
                'byRisk'   => $byRisk,
                'grantedCount' => $grantedCnt,
                'totalDays'    => $totalDays,
                'totalChars'   => $totalChars,
                'pendingReview'=> $pendingReview,
            ],
            'today' => [
                'invites' => $todayInvites,
                'granted' => $todayGranted,
                'days'    => $todayDays,
                'chars'   => $todayChars,
            ],
            'uniqueInviters' => $uniqueInviters,
            'byChannel'      => $byChannel,
            'trend'          => $trend,
            'top'            => $topList,
            'range'          => ['from' => $from, 'to' => $to],
        ];
    }

    /* =========================================================
     *  配置版本
     * ========================================================= */

    /**
     * 配置历史（新版本在前），并把当前生效版本标出来。
     *
     * ⚠️ `isCurrent` 必须与 `Invites::config()` 的判定口径完全一致：
     * 生效版本是「is_test=0 里 version 最大的那条」，不是「全表 version 最大的那条」。
     * 若这里只取 $rows[0]，一旦测试版本排到最前面，就会出现
     * v23 和 v28 同时被标成「当前」的矛盾界面。
     */
    public static function configHistory(int $limit = 30): array
    {
        $rows = Db::name('peiyin_invite_config')->order('version', 'desc')->limit($limit)->select()->toArray();

        $latestId = 0;
        foreach ($rows as $r) {
            if ((int)($r['is_test'] ?? 0) === 0) {
                $latestId = (int)$r['id'];
                break;
            }
        }
        // 当前页可能全是测试版本（不太可能，但别让界面出现「无当前版本」的错觉）
        if ($latestId === 0) {
            $cur = Db::name('peiyin_invite_config')
                ->where('is_test', 0)->order('version', 'desc')->find();
            $latestId = $cur ? (int)$cur['id'] : 0;
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'                 => (int)$r['id'],
                'version'            => (int)$r['version'],
                'isCurrent'          => (int)$r['id'] === $latestId,
                'isTest'             => (int)($r['is_test'] ?? 0),
                'testNote'           => (string)($r['test_note'] ?? ''),
                'enabled'            => (int)$r['enabled'],
                'rewardDays'         => (int)$r['reward_days'],
                'rewardCharacters'   => (int)$r['reward_characters'],
                'charExpiresDays'    => (int)$r['char_expires_days'],
                'packageKeepDays'    => (int)($r['package_keep_days'] ?? 30),
                'dailyLimit'         => (int)$r['daily_limit'],
                'monthlyLimit'       => (int)$r['monthly_limit'],
                'attrTtlDays'        => (int)$r['attr_ttl_days'],
                'inviteeBonus'       => (int)$r['invitee_bonus'],
                'startsAt'           => $r['starts_at'],
                'endsAt'             => $r['ends_at'],
                'channelPc'          => (int)$r['channel_pc'],
                'channelH5'          => (int)$r['channel_h5'],
                'channelMp'          => (int)$r['channel_mp'],
                'riskAutoApprove'    => (int)$r['risk_auto_approve'],
                'riskManualLevel'    => (string)$r['risk_manual_level'],
                'title'              => (string)$r['title'],
                'subtitle'           => (string)$r['subtitle'],
                'createdAt'          => $r['created_at'],
            ];
        }
        return $out;
    }

    /** 每个配置版本已被多少条有效邀请引用（证明改配置不影响历史归属） */
    public static function configUsage(): array
    {
        $rows = Db::name('peiyin_invite_reward')
            ->field('config_id, COUNT(*) AS cnt')
            ->group('config_id')->select()->toArray();
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['config_id']] = (int)$r['cnt'];
        }
        return $map;
    }
}
