<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 邀请体验礼包（V1.1 核心模型）。
 *
 * 一次有效邀请 = 一份「邀请体验礼包」，表达为一条 source='invite' 的 peiyin_grant 批次：
 *   - characters = 礼包字符数（唯一可消耗额度）
 *   - days       = 礼包使用期限天数，存进 snapshot.package.days
 *   - starts_at / expires_at = NULL 表示「待启用」，首次实际使用时才激活计时
 *
 * 礼包状态机（任一用尽即结束，天数与字符互不延长）：
 *   - pending   待启用：已发放但尚未首次使用，starts_at/expires_at 均为 NULL
 *   - active    使用中：已激活（starts_at=now, expires_at=now+days*86400），尚未用尽/过期
 *   - exhausted 已用尽：字符耗尽（characters - used - reserved <= 0）
 *   - expired   已过期：使用期限到（expires_at <= now）
 *
 * 与旧模型的根本区别：
 *   - 不再有「会员天数顺延 + 30 天独立字符」两份权益，礼包就是一份整体体验；
 *   - 礼包不参与会员身份/到期时间判定（那是 Membership 的职责，本类只管礼包自身）；
 *   - 多次邀请 = 多份独立礼包，不合并；同一时间只「使用中」一份（按激活时间/发放顺序取最早），
 *     用尽或过期后下一份待启用礼包才会在下次使用时激活。
 */
class InvitePackage
{
    /* 状态枚举（这是「计算出的展示状态」，不是 peiyin_grant.status 的落库值。
     * 落库的 grant.status 仍保持 active/expired 等既有语义，避免污染其它链路）。 */
    public const STATE_PENDING    = 'pending';     // 待启用
    public const STATE_ACTIVE     = 'active';      // 使用中
    public const STATE_EXHAUSTED  = 'exhausted';   // 已用尽
    public const STATE_EXPIRED    = 'expired';     // 已过期

    /** 状态中文 */
    public const STATE_LABEL = [
        self::STATE_PENDING   => '待启用',
        self::STATE_ACTIVE    => '使用中',
        self::STATE_EXHAUSTED => '已用尽',
        self::STATE_EXPIRED   => '已过期',
    ];

    /**
     * 判定单个礼包批次的当前状态。
     *
     * 判定顺序严格：先看是否已激活（starts_at/expires_at 是否非空），
     * 再按「字符用尽优先于时间过期」给出终态（两者同时满足时，用尽更贴近业务直觉）。
     *
     * @param array $g  peiyin_grant 行（必须含 starts_at/expires_at/characters/used/reserved/status）
     * @param int|null $nowTs
     */
    public static function state(array $g, ?int $nowTs = null): string
    {
        $now = $nowTs ?? time();

        // 批次整体已非 active（如被冲正/替代）→ 不参与礼包状态机，直接透传为过期语义
        if ((string)($g['status'] ?? '') !== 'active') {
            return self::STATE_EXPIRED;
        }

        $startsAt = (string)($g['starts_at'] ?? '');
        $expiresAt = (string)($g['expires_at'] ?? '');

        // 待启用：尚未激活计时
        if ($startsAt === '' || $startsAt === null || $expiresAt === '' || $expiresAt === null) {
            return self::STATE_PENDING;
        }

        // 「已用尽」只认已结算的 used：used 达到上限才是永久用尽。
        // reserved 是预占额（任务失败/取消会 refund 退回），占满只表示「当前无空闲余额」，
        // 不是永久用尽 —— 若把 reserved 也算进用尽，一旦全部预占，refund 退回后
        // remaining 已恢复但 state 仍卡在 exhausted，available 恒为 0，用户再也用不了。
        if ((int)$g['used'] >= (int)$g['characters']) {
            return self::STATE_EXHAUSTED;
        }

        if (strtotime($expiresAt) <= $now) {
            return self::STATE_EXPIRED;
        }

        return self::STATE_ACTIVE;
    }

    /**
     * 判定「待启用」礼包是否已过保留期限（领取后 keep_days 天内不使用则失效）。
     *
     * 保留期限从礼包发放时刻（peiyin_grant.created_at）起算，天数取
     * snapshot.package.keep_days（发放时的不可变快照）。
     *
     * 兼容历史数据：快照缺 keep_days 时，回退当前配置的 package_keep_days
     * （仅在「发放时未存快照」的旧礼包上发生，属于兜底，不改变新礼包语义）。
     *
     * @param array $g   peiyin_grant 行（须含 created_at / snapshot_json）
     * @param int|null $nowTs
     * @return bool  true = 已过保留期限，不得再激活
     */
    /**
     * 计算「最晚启用」截止时间戳（供前台展示待启用礼包的最晚启用日期）。
     *
     * 与 isKeepExpired 同一套口径：
     *   - 原始保留期限：created_at + keep_days*86400（快照不可变）
     *   - 曾激活过的礼包取 max(保留期限, 首次激活后 72h)
     *
     * 返回 null 表示无法判定 / 无此语义（已激活、无发放时间），前台应回退通用文案。
     *
     * @param array $g peiyin_grant 行
     */
    public static function keepDeadlineTs(array $g): ?int
    {
        $startsAt = (string)($g['starts_at'] ?? '');
        // 已激活的礼包不走「保留期限」语义（它已经在计时了）
        if ($startsAt !== '' && $startsAt !== null) {
            return null;
        }

        $snap = json_decode((string)($g['snapshot_json'] ?? ''), true) ?: [];

        $firstActivatedAt = strtotime((string)($snap['first_activated_at'] ?? ''));
        $hasActivated = ($firstActivatedAt !== false && $firstActivatedAt > 0);

        $keepDays = (int)($snap['package']['keep_days'] ?? 0);
        if ($keepDays <= 0) {
            // 快照缺失：回退当前配置（历史兜底）；配置也没有则视为不设保留期限
            $cfg = \app\common\service\peiyin\Invites::config();
            $keepDays = (int)($cfg['package_keep_days'] ?? 30);
        }

        $issuedAt = strtotime((string)($g['created_at'] ?? ''));
        if ($issuedAt === false || $issuedAt <= 0) {
            return null;
        }

        $deadline = $issuedAt + $keepDays * 86400;
        if ($hasActivated) {
            $deadline = max($deadline, $firstActivatedAt + 72 * 3600);
        }

        return $deadline;
    }

    public static function isKeepExpired(array $g, ?int $nowTs = null): bool
    {
        $deadline = self::keepDeadlineTs($g);
        if ($deadline === null) {
            return false;   // 无法判定（已激活 / 无发放时间），保守不拦截
        }

        return ($nowTs ?? time()) >= $deadline;
    }

    /**
     * 首次使用礼包额度时激活：写入 starts_at=now、expires_at=now+days*86400。
     *
     * 只在「待启用」状态生效，幂等：已激活的礼包直接返回既有起止时间，不重置计时。
     * days 从 snapshot.package.days 读取（发放时快照），缺失时回退 0（立即过期）。
     *
     * ⚠️ 必须在额度预占的同一事务内调用，否则可能出现「激活了但没预占成功」或反之。
     *
     * @param array $g   peiyin_grant 行
     * @param int|null $nowTs
     * @return array{activated:bool, starts_at:?string, expires_at:?string, keep_expired:bool}
     */
    public static function activate(array $g, ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $nowStr = date('Y-m-d H:i:s', $now);

        $startsAt = (string)($g['starts_at'] ?? '');
        $expiresAt = (string)($g['expires_at'] ?? '');

        // 已激活：幂等返回，不重置
        if ($startsAt !== '' && $startsAt !== null) {
            return ['activated' => false, 'starts_at' => $startsAt, 'expires_at' => $expiresAt, 'keep_expired' => false];
        }

        // 保留期限到期：拒绝激活（服务端强制，不依赖前端展示）
        if (self::isKeepExpired($g, $now)) {
            return ['activated' => false, 'starts_at' => null, 'expires_at' => null, 'keep_expired' => true];
        }

        $snap = json_decode((string)($g['snapshot_json'] ?? ''), true) ?: [];
        $days = max(0, (int)($snap['package']['days'] ?? 0));

        // 非法礼包：使用期限 <= 0，拒绝激活，避免「立即过期但仍可被消耗」。
        if ($days <= 0) {
            return ['activated' => false, 'starts_at' => null, 'expires_at' => null, 'keep_expired' => false, 'invalid' => true];
        }

        $expiresStr = date('Y-m-d H:i:s', $now + $days * 86400);

        // 激活即记录「首次真实激活时间」并打「曾激活」标记（写入快照）。
        // first_activated_at 只在第一次激活时写入、后续不再更新：
        //   - 首用失败被 compensate 重置回待启用后，isKeepExpired 用它算 72h 有限重试窗口；
        //   - 连续失败不会顺延截止（标记不刷新），超出窗口自动激活被拒绝，
        //     只能走人工补偿（有审计记录）。
        if (empty($snap['first_activated_at'])) {
            $snap['first_activated_at'] = $nowStr;
        }
        $snap['ever_activated'] = true;

        Db::name('peiyin_grant')->where('id', (int)$g['id'])->update([
            'starts_at'     => $nowStr,
            'expires_at'    => $expiresStr,
            'snapshot_json' => json_encode($snap, JSON_UNESCAPED_UNICODE),
        ]);

        return ['activated' => true, 'starts_at' => $nowStr, 'expires_at' => $expiresStr, 'keep_expired' => false];
    }

    /**
     * 取用户当前「使用中」的那一份礼包（同一时间只用一份）。
     *
     * 规则：
     *   - 已在使用的礼包（active）优先，且只有一份（按 expires_at 最早）；
     *   - 若没有 active 礼包，则取最早发放的待启用礼包作为「下一份待激活」，
     *     但不在这里激活（激活必须发生在真实扣减额度的事务里）。
     *
     * @return array|null  当前使用中的礼包行；无则 null
     */
    public static function activePackage(int $userId, ?int $nowTs = null): ?array
    {
        $now = $nowTs ?? time();
        $nowStr = date('Y-m-d H:i:s', $now);

        // 使用中的礼包：已激活、未用尽、未过期
        $active = Db::name('peiyin_grant')
            ->where('user_id', $userId)
            ->where('source', 'invite')
            ->where('status', 'active')
            ->where('starts_at', '<=', $nowStr)
            ->where('expires_at', '>', $nowStr)
            ->whereRaw('characters - used - reserved > 0')
            ->order('expires_at', 'asc')
            ->order('id', 'asc')
            ->find();

        return $active ?: null;
    }

    /**
     * 取「下一份待激活」的邀请礼包（待启用中最早发放、且未过保留期限的一份）。
     *
     * 只在当前没有使用中的礼包时才应该被调用；用它来支撑
     * Quota::reserve(package) 在用户明确选择礼包时激活下一份。
     * 这里只读、不激活——激活必须发生在 reserve 的扣减事务里。
     *
     * ⚠️ 已过保留期限的待启用礼包会被跳过（服务端强制，不依赖前端展示），
     * 用户不能靠「直接传 package 来源」绕过保留期限检查。
     *
     * @return array|null  待启用礼包行；无则 null
     */
    public static function nextPending(int $userId, ?int $nowTs = null): ?array
    {
        $now = $nowTs ?? time();

        // 先取出全部待启用礼包（按发放顺序），逐份跳过已过保留期限的，
        // 再对最终选中那份加行锁 —— 锁的一定是要激活的那份。
        $candidates = Db::name('peiyin_grant')
            ->where('user_id', $userId)
            ->where('source', 'invite')
            ->where('status', 'active')
            ->whereNull('starts_at')
            ->whereNull('expires_at')
            ->whereRaw('characters - used - reserved > 0')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        foreach ($candidates as $c) {
            if (self::isKeepExpired($c, $now)) {
                continue;   // 过保留期限，跳过
            }
            // 锁住最终选中的这一份，返回（与 reserve/activate 加锁对象一致）
            return Db::name('peiyin_grant')->where('id', (int)$c['id'])->lock(true)->find() ?: null;
        }

        return null;
    }

    /**
     * 首用失败补偿：当一次礼包预占被返还（refund），且该礼包**从未成功结算过任何字符**
     * （used=0、reserved=0）时，把它重置回「待启用」（starts_at/expires_at 归 NULL），
     * 让用户不会因为「首次合成失败」就白白损失 3 天使用期限。
     *
     * ⚠️ 只在 used=0 时生效：已经成功消耗过字符的礼包不得通过普通重试重新获得完整期限
     * （审批决定第五节）。
     *
     * 必须在 finalize 的同一事务内、持有 grant 行锁之后调用。
     */
    public static function compensateIfUnused(int $grantId): void
    {
        $g = Db::name('peiyin_grant')->where('id', $grantId)->lock(true)->find();
        if (!$g) {
            return;
        }
        if ((string)$g['source'] !== 'invite' || (string)$g['status'] !== 'active') {
            return;
        }
        if ((int)$g['used'] > 0 || (int)$g['reserved'] > 0) {
            return;   // 已有成功消耗或在途，不回滚计时
        }
        // 已激活才需要重置；本来待启用则无需处理
        if (($g['starts_at'] ?? null) === null && ($g['expires_at'] ?? null) === null) {
            return;
        }
        Db::name('peiyin_grant')->where('id', $grantId)->update([
            'starts_at'  => null,
            'expires_at' => null,
        ]);
    }

    /**
     * 放弃当前礼包（换包机制：主动结束当前礼包，改用下一份）。
     *
     * 前提（调用方必须已在事务内、并持 grant 行锁后调用）：
     *   - 该 grant 是 source='invite' 且 status='active'；
     *   - 无在途任务（reserved=0），否则放弃会破坏在途结算的账。
     *
     * 落库语义与 Grants::supersedeTrials 一致：status 置为 abandoned，剩余额度在
     * snapshot_json 里留痕（abandoned_at / abandoned_reason / abandoned_chars），
     * 已主动放弃的额度不可恢复（abandoned 状态不再出现在 activePackage / nextPending
     * 的查询范围，state() 也因 status!='active' 判为过期语义）。
     *
     * @return int 被放弃的剩余可用字符数（characters - used - reserved）
     */
    public static function abandon(int $grantId, string $reason = '换包放弃'): int
    {
        $g = Db::name('peiyin_grant')->where('id', $grantId)->lock(true)->find();
        if (!$g || (string)$g['source'] !== 'invite' || (string)$g['status'] !== 'active') {
            return 0;
        }
        // 有在途预占：不得放弃（会破坏在途任务的 settle/refund 账）
        if ((int)$g['reserved'] > 0) {
            return -1;
        }
        $remaining = max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']);

        $snap = json_decode((string)($g['snapshot_json'] ?? ''), true) ?: [];
        $snap['abandoned_at']     = date('Y-m-d H:i:s');
        $snap['abandoned_reason'] = $reason;
        $snap['abandoned_chars']  = $remaining;

        Db::name('peiyin_grant')->where('id', $grantId)->update([
            'status'        => 'abandoned',
            'snapshot_json' => json_encode($snap, JSON_UNESCAPED_UNICODE),
        ]);

        return $remaining;
    }

    /**
     * 取用户所有邀请礼包（含各状态），供「我的礼包」列表展示。
     *
     * 排序：使用中优先，其次待启用（按发放顺序），最后已用尽/已过期（按到期时间倒序）。
     *
     * @return array<array{grantId:int, state:string, stateLabel:string, days:int, characters:int, used:int, remaining:int, startsAt:?string, endsAt:?string, keepEndsAt:?string, createdAt:string}>
     */
    public static function listFor(int $userId, ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $rows = Db::name('peiyin_grant')
            ->where('user_id', $userId)
            ->where('source', 'invite')
            ->order('id', 'asc')
            ->select()->toArray();

        $out = [];
        foreach ($rows as $g) {
            $snap = json_decode((string)($g['snapshot_json'] ?? ''), true) ?: [];
            $state = self::state($g, $now);
            // 待启用礼包展示「最晚启用日期」用；其它状态无此语义
            $keepEndsAt = null;
            if ($state === self::STATE_PENDING) {
                $ts = self::keepDeadlineTs($g);
                $keepEndsAt = $ts !== null ? date('c', $ts) : null;
            }
            $out[] = [
                'grantId'    => (int)$g['id'],
                'state'      => $state,
                'stateLabel' => self::STATE_LABEL[$state] ?? $state,
                'days'       => (int)($snap['package']['days'] ?? 0),
                'characters' => (int)$g['characters'],
                'used'       => (int)$g['used'],
                'remaining'  => max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']),
                'startsAt'   => ($g['starts_at'] ?? null) ? date('c', strtotime((string)$g['starts_at'])) : null,
                'endsAt'     => ($g['expires_at'] ?? null) ? date('c', strtotime((string)$g['expires_at'])) : null,
                'keepEndsAt' => $keepEndsAt,
                'createdAt'  => date('c', strtotime((string)$g['created_at'])),
            ];
        }

        // 使用中 > 待启用 > 其它（按 id 倒序），保持稳定展示
        $rank = [
            self::STATE_ACTIVE    => 0,
            self::STATE_PENDING   => 1,
            self::STATE_EXHAUSTED => 2,
            self::STATE_EXPIRED   => 3,
        ];
        usort($out, static function ($a, $b) use ($rank) {
            $ra = $rank[$a['state']] ?? 9;
            $rb = $rank[$b['state']] ?? 9;
            return $ra !== $rb ? $ra <=> $rb : ($b['grantId'] <=> $a['grantId']);
        });

        return $out;
    }

    /**
     * 统计用户礼包概况（邀请中心成果栏用）。
     *
     * @return array{pending:int, active:int, exhausted:int, expired:int, total:int}
     */
    public static function statsFor(int $userId, ?int $nowTs = null): array
    {
        $list = self::listFor($userId, $nowTs);
        $stats = [
            'pending'   => 0,
            'active'    => 0,
            'exhausted' => 0,
            'expired'   => 0,
            'total'     => count($list),
        ];
        foreach ($list as $p) {
            $stats[$p['state']] = ($stats[$p['state']] ?? 0) + 1;
        }
        return $stats;
    }
}
