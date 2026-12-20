<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 邀请活动总开关（第三批 P0-2）
 *
 * 核心原则
 * ─────────────────────────────────────────────────────────────
 * 1. **默认关闭**。没有状态行时按 closed 处理，不按配置里的 enabled 猜。
 * 2. **与配置版本解耦**。恢复任何历史版本都不会改变这个开关 ——
 *    这是堵住「恢复 v24/v25/v26 顺带把活动打开」那个洞的关键。
 * 3. **开启是一次独立授权操作**，必须同时满足：
 *      - 操作人存在且启用；
 *      - 生效配置通过安全校验（存在、无测试标记、数值在硬边界内、有可用渠道）；
 *      - 显式确认文案精确匹配；
 *      - 填写开启原因。
 * 4. **每次变化都写审计**，只追加不修改：谁、何时、从什么到什么、为什么。
 *
 * 关闭语义（任务书第三节明确区分）
 * ─────────────────────────────────────────────────────────────
 *   closed / paused → **停止接受新的邀请归因**（recordVisit 拒绝写入）
 *   但**关闭前已建立的合法归因继续按锁定规则结算**（settle 不拦已 bound 的 attr）
 *
 * 这个不对称是刻意的：关闭 = 不再扩张，不等于撕毁已有承诺。
 * 若确实要中止某笔已建立的奖励，走 review/revoke 的审计路径，
 * 而不是靠关活动把它静默饿死。
 */
class InviteActivity
{
    public const OPEN   = 'open';
    public const CLOSED = 'closed';
    public const PAUSED = 'paused';

    /** 开启时必须输入的确认文案（逼操作人真的读一眼） */
    public const CONFIRM_TEXT = '开启邀请活动';

    /** 取当前状态行。不存在时返回默认 closed，不抛异常。 */
    public static function state(): array
    {
        $row = Db::name('peiyin_invite_activity')->where('id', 1)->find();
        if (!$row) {
            return [
                'status'      => self::CLOSED,
                'reason'      => '未初始化，按默认关闭处理',
                'operator_id' => 0,
                'changed_at'  => null,
            ];
        }
        return $row;
    }

    /** 是否对外开启（只有 open 才算开启，paused 也不算） */
    public static function isOpen(): bool
    {
        return (string)self::state()['status'] === self::OPEN;
    }

    /**
     * 供前台/结算用的窗口判定。
     *
     * 与 Invites::windowOpen() 的区别：
     *   windowOpen()  看的是**配置版本**的时间窗与 enabled 字段；
     *   gate()        额外叠加**独立总开关**。
     * 两者都通过才算「真的开着」。
     */
    public static function gate(?array $cfg = null, ?int $nowTs = null): array
    {
        $st = self::state();
        $status = (string)$st['status'];
        if ($status !== self::OPEN) {
            return [
                'open'   => false,
                'reason' => $status === self::PAUSED ? 'paused' : 'activity_closed',
                'status' => $status,
            ];
        }
        $win = Invites::windowOpen($cfg, $nowTs);
        if (!$win['open']) {
            return ['open' => false, 'reason' => $win['reason'], 'status' => $status];
        }
        return ['open' => true, 'reason' => 'ok', 'status' => $status];
    }

    /**
     * 变更状态。**所有**启停都必须走这里，不允许直接 update 表。
     *
     * @param string $to     目标状态
     * @param int    $adminId 操作人
     * @param string $reason  原因（必填）
     * @param array  $opt     confirmText 等
     */
    public static function change(string $to, int $adminId, string $reason, array $opt = []): array
    {
        if (!in_array($to, [self::OPEN, self::CLOSED, self::PAUSED], true)) {
            throw new PeiyinException('INVITE_STATUS_INVALID', '活动状态非法：' . $to, 400);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new PeiyinException('REASON_REQUIRED', '变更活动状态必须填写原因', 400);
        }

        // 操作人必须有效：这是「谁能开启有奖活动」的第一道闸
        if ($adminId <= 0) {
            throw new PeiyinException('ADMIN_REQUIRED', '操作人无效，无法变更活动状态', 403);
        }
        $admin = Db::name('admin')->where('id', $adminId)->where('status', 'enable')->find();
        if (!$admin) {
            throw new PeiyinException('ADMIN_INVALID', '操作人不存在或已禁用', 403);
        }

        $cur = self::state();
        $from = (string)$cur['status'];
        if ($from === $to) {
            // 幂等：同状态重复点击不写审计、不报错
            return ['ok' => true, 'status' => $to, 'idempotent' => true, 'from' => $from];
        }

        $cfgVersion = 0;
        if ($to === self::OPEN) {
            // 开启前的强制前置校验
            $check = self::precheckOpen();
            if (!$check['ok']) {
                throw new PeiyinException('INVITE_OPEN_BLOCKED', $check['msg'], 400);
            }
            $cfg = $check['cfg'];
            $cfgVersion = (int)$cfg['version'];

            // 二次确认文案必须精确匹配
            $got = trim((string)($opt['confirmText'] ?? ''));
            if ($got !== self::CONFIRM_TEXT) {
                throw new PeiyinException(
                    'INVITE_OPEN_CONFIRM',
                    '开启邀请活动会立即对用户产生真实奖励，请确认：' . self::CONFIRM_TEXT,
                    412
                );
            }
        }

        $now = date('Y-m-d H:i:s');
        Db::name('peiyin_invite_activity')->where('id', 1)->update([
            'status'      => $to,
            'reason'      => mb_substr($reason, 0, 255, 'UTF-8'),
            'operator_id' => $adminId,
            'changed_at'  => $now,
            'updated_at'  => $now,
        ]);

        // 审计：append-only
        Db::name('peiyin_invite_activity_log')->insert([
            'from_status'    => $from,
            'to_status'      => $to,
            'operator_id'    => $adminId,
            'operator_name'  => (string)($admin['username'] ?? ''),
            'reason'         => mb_substr($reason, 0, 255, 'UTF-8'),
            'config_version' => $cfgVersion,
            'created_at'     => $now,
        ]);

        Grants::logAdmin($adminId, 'invite_activity_' . $to, 0, 0,
            ['from' => $from, 'to' => $to], $reason);

        return ['ok' => true, 'status' => $to, 'from' => $from];
    }

    /**
     * 开启前的安全校验。
     *
     * 检查项（对应任务书第三节「开启前校验配置有效性及必要的安全条件」）：
     *   1. 必须存在生效配置
     *   2. 生效配置不得是历史测试版本（is_test=1）
     *   3. 奖励数值必须在服务层硬边界内（防手工改库塞进异常值）
     *   4. 至少一个渠道开启，否则用户拿不到入口
     *   5. 时间窗如果设置了，必须处于有效期内
     */
    public static function precheckOpen(): array
    {
        $cfg = Invites::config();
        if (!$cfg) {
            return ['ok' => false, 'msg' => '没有可用的活动配置，请先保存一版配置'];
        }
        if ((int)($cfg['is_test'] ?? 0) === 1) {
            return ['ok' => false, 'msg' => '当前生效配置被标记为测试版本，禁止开启'];
        }
        $limits = [
            'reward_days'        => [1, 365, '礼包使用期限'],
            'reward_characters'  => [1, 100000, '礼包字符'],
            'char_expires_days'  => [1, 365, '字符有效期'],
            'package_keep_days'  => [1, 365, '礼包待启用保留期限'],
            'daily_limit'        => [0, 100, '每日上限'],
            'monthly_limit'      => [0, 1000, '每月上限'],
            'attr_ttl_days'      => [1, 90, '归属有效期'],
        ];
        foreach ($limits as $f => [$min, $max, $label]) {
            $v = (int)($cfg[$f] ?? 0);
            if ($v < $min || $v > $max) {
                return ['ok' => false, 'msg' => sprintf('%s 当前为 %d，超出允许范围 %d~%d', $label, $v, $min, $max)];
            }
        }
        if ((int)$cfg['channel_pc'] !== 1 && (int)$cfg['channel_h5'] !== 1 && (int)$cfg['channel_mp'] !== 1) {
            return ['ok' => false, 'msg' => '所有渠道都已关闭，开启后用户无入口'];
        }
        // 时间窗校验必须**只看配置自身**，不能经过 windowOpen 的总开关 gate ——
        // precheckOpen 是「开启前」调用的，此刻总开关还是 closed，
        // 若走 windowOpen 会直接返回 activity_closed，时间窗校验被静默跳过，
        // 等于「活动已结束也能点开启」。这里直接按配置 starts_at/ends_at 判断。
        $now = time();
        if (!empty($cfg['starts_at']) && strtotime((string)$cfg['starts_at']) > $now) {
            return ['ok' => false, 'msg' => '活动开始时间还没到，请先调整时间窗'];
        }
        if (!empty($cfg['ends_at']) && strtotime((string)$cfg['ends_at']) <= $now) {
            return ['ok' => false, 'msg' => '活动结束时间已过，请先调整时间窗'];
        }
        return ['ok' => true, 'cfg' => $cfg];
    }

    /** 审计列表 */
    public static function logs(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return Db::name('peiyin_invite_activity_log')
            ->order('id', 'desc')
            ->limit($limit)
            ->select()->toArray();
    }
}
