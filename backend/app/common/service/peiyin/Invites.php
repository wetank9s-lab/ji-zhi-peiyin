<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 邀请奖励服务（V1.0 第一阶段）
 *
 * 设计边界（务必先读）：
 *
 * 1. **不新建会员状态机**。字符走 Grants::issue（source='invite'），
 *    天数也用同一个批次表达 —— grant 的 starts_at/expires_at 就是「这段权益的有效期」。
 *    会员身份仍由 Membership::summary 判定，本类只在它的基础上的「加成天数」里加一笔。
 *
 * 2. **幂等靠数据库唯一约束，不靠应用层判断**：
 *      peiyin_invite_attr.uk_invitee   一个被邀请账号只有一条归属
 *      peiyin_invite_reward.uk_attr    一条归因只结算一次
 *      peiyin_grant.uk_issue_key       一个用户一项奖励只有一个批次
 *    并发下靠捕获唯一键冲突回读，而不是「先查后插」。
 *
 * 3. **归因在注册事务内绑定**。Auth::login 已经在一个事务里建号，
 *    本类的 bindOnRegister 必须在该事务内调用，否则会出现
 *    「建号成功但归因丢失」的窗口。
 *
 * 4. **奖励发放失败不能影响注册**。归因绑定随注册事务走（必须原子），
 *    但奖励结算由独立的 settle 负责，失败只记 failed，可后台重试。
 */
class Invites
{
    /** 邀请码字符集：去掉 0/O/1/I/L 等易混字符，避免用户抄错 */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH   = 8;

    /* =========================================================
     *  配置
     * ========================================================= */

    /**
     * 当前生效配置：取最新版本。
     *
     * ⚠️ 必须跳过 is_test=1 的历史测试版本。
     * 第一批测试用例写过「30 天 / 99999 字符」，这些版本没有任何业务引用，
     * 只是审计留痕。若仅按 version 降序取第一条，一旦有人手工把测试版本
     * 改成最高 version，它就会凭空变成生产生效配置 —— 这是不可接受的风险。
     */
    public static function config(): ?array
    {
        $row = Db::name('peiyin_invite_config')
            ->where('is_test', 0)
            ->order('version', 'desc')
            ->find();
        return $row ?: null;
    }

    public static function configById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = Db::name('peiyin_invite_config')->where('id', $id)->find();
        return $row ?: null;
    }

    /**
     * 把某个历史版本恢复为「当前配置」。
     *
     * 恢复的语义是「按旧版本的内容再存一个新版本」，而不是改旧版本行 ——
     * 版本表必须保持 append-only，否则已结算奖励引用的快照会被追溯篡改
     *（任务书第六节第 8 条：改配置不追溯）。
     *
     * ⚠️ 绝不接受 is_test=1 的测试版本：
     * 测试版本是审计留痕，不是业务配置。若允许恢复，
     * 「30 天 / 99999 字符」就会重新变成生产生效额度。
     * 这道校验放在服务层，任何调用方（含以后的批量脚本）都绕不过。
     */
    public static function restoreConfig(int $id, int $adminId): array
    {
        // 恢复配置会改变发奖额度，操作人必须有效且可追溯
        if ($adminId <= 0) {
            return ['ok' => false, 'msg' => '恢复操作人无效'];
        }
        if (!Db::name('admin')->where('id', $adminId)->where('status', 'enable')->find()) {
            return ['ok' => false, 'msg' => '恢复操作人不存在或已禁用'];
        }
        $src = self::configById($id);
        if (!$src) {
            return ['ok' => false, 'msg' => '版本不存在'];
        }
        if ((int)($src['is_test'] ?? 0) === 1) {
            return ['ok' => false, 'msg' => '该版本为历史测试版本，禁止恢复为生效配置'];
        }

        /**
         * ⚠️ 第三批 P0-2 关键约束：恢复历史版本时**强制不开启**。
         *
         * 原来的实现是把源版本的 enabled 原样带过来。于是存在这个洞：
         * v24 / v25 / v26 是 enabled=1 的历史行，运营出于「回滚数值」的目的
         * 点一下恢复，活动就被顺带打开了，而操作人根本没想到自己开启了发奖。
         * 这类「以为自己只是改个数字、实际把钱发出去了」的事故，
         * 靠二次确认是不够的 —— 必须从语义上禁止恢复操作携带开启意图。
         *
         * 现在：恢复只负责「把数值搬过来」，enabled 一律写 0。
         * 要开启必须走 InviteActivity::change(OPEN)，那是一次独立授权操作，
         * 有前置校验、确认文案和审计记录。
         */
        $in = [
            'enabled'            => false,
            'startsAt'           => $src['starts_at'] ?? null,
            'endsAt'             => $src['ends_at'] ?? null,
            'rewardDays'         => (int)$src['reward_days'],
            'rewardCharacters'   => (int)$src['reward_characters'],
            'charExpiresDays'    => (int)$src['char_expires_days'],
            'packageKeepDays'    => (int)($src['package_keep_days'] ?? 30),
            'dailyLimit'         => (int)$src['daily_limit'],
            'monthlyLimit'       => (int)$src['monthly_limit'],
            'attrTtlDays'        => (int)$src['attr_ttl_days'],
            'inviteeBonus'       => (int)$src['invitee_bonus'] === 1,
            'inviteeDays'        => (int)$src['invitee_days'],
            'inviteeCharacters'  => (int)$src['invitee_characters'],
            'title'              => (string)($src['title'] ?? ''),
            'subtitle'           => (string)($src['subtitle'] ?? ''),
            'shareDesc'          => (string)($src['share_desc'] ?? ''),
            'shareCover'         => (string)($src['share_cover'] ?? ''),
            'channelPc'          => (int)$src['channel_pc'] === 1,
            'channelH5'          => (int)$src['channel_h5'] === 1,
            'channelMp'          => (int)$src['channel_mp'] === 1,
            'rules'              => (string)($src['rules'] ?? ''),
            'riskAutoApprove'    => (int)$src['risk_auto_approve'] === 1,
            'riskManualLevel'    => (string)($src['risk_manual_level'] ?? 'medium'),
        ];

        $out = self::saveConfig($in, $adminId);
        Grants::logAdmin(
            $adminId,
            'invite_config_restore',
            0,
            0,
            ['from_version' => (int)$src['version'], 'to_version' => $out['version'], 'src_enabled' => (int)$src['enabled']],
            '恢复邀请配置 v' . $src['version'] . ' 为 v' . $out['version']
                . '（数值已恢复，活动开关不受恢复操作影响，保持原状）'
        );
        return ['ok' => true, 'notice' => '已恢复数值；活动开启状态需单独授权操作，本次恢复不会开启活动'] + $out;
    }

    /**
     * 活动是否处于可发奖窗口（时间 + 配置开关 + **独立总开关**）。
     * 只判断活动本身，不判断某个用户的上限。
     *
     * ⚠️ 第三批 P0-2：新增 `activity_closed` / `paused` 两个 reason。
     * 判定顺序刻意是「先看独立总开关，再看配置自身」：
     *   总开关是运营层的授权闸，配置 enabled 只是「这一版数值是否启用」。
     * 两者任一不满足都不算开启，任何调用方拿到 open=false 都必须停手。
     */
    public static function windowOpen(?array $cfg = null, ?int $nowTs = null): array
    {
        // 独立总开关：默认 closed。放在最前面，避免任何配置层的疏漏把它绕过。
        $st = InviteActivity::state();
        $status = (string)$st['status'];
        if ($status !== InviteActivity::OPEN) {
            return [
                'open'   => false,
                'reason' => $status === InviteActivity::PAUSED ? 'paused' : 'activity_closed',
                'status' => $status,
            ];
        }

        $cfg = $cfg ?? self::config();
        if (!$cfg) {
            return ['open' => false, 'reason' => 'not_configured', 'status' => $status];
        }
        /*
         * ⚠️ 不再依赖配置的 enabled 字段判断启停。
         *
         * 第三批 P0-2 把启停权威收敛到独立总开关 InviteActivity：
         * saveConfig() 强制 enabled=0 且拒绝携带 enabled，没有任何路径能把
         * 配置 enabled 设为 1 —— 若这里继续要求 enabled=1，则活动永远开不起来
         * （实测：change(OPEN) 后 windowOpen 仍返回 disabled）。
         * 因此「总开关 open + 时间窗有效」就是活动开启的充要条件，
         * 配置 enabled 字段保留仅为历史结算快照兼容，不再参与当前开启判定。
         */
        $now = $nowTs ?? time();
        if (!empty($cfg['starts_at']) && strtotime((string)$cfg['starts_at']) > $now) {
            return ['open' => false, 'reason' => 'not_started', 'status' => $status];
        }
        if (!empty($cfg['ends_at']) && strtotime((string)$cfg['ends_at']) <= $now) {
            return ['open' => false, 'reason' => 'ended', 'status' => $status];
        }
        return ['open' => true, 'reason' => 'ok', 'status' => $status];
    }

    /**
     * 奖励数值服务端硬边界。
     *
     * 控制器层已校验并给出友好提示，但**服务层必须再钳一次**：
     * 这是最后一道闸，任何绕过控制器的调用方（脚本、定时任务、以后新增的接口）
     * 都不能写出超出业务合理范围的额度。上限按「运营可能配出的最大值」定，
     * 不是按测试用例的 99999 定 —— 99999 属于异常值，必须被钳下来。
     */
    private const MAX_REWARD_DAYS        = 365;
    private const MAX_REWARD_CHARACTERS  = 100000;
    private const MAX_CHAR_EXPIRES_DAYS  = 365;
    private const MAX_PACKAGE_KEEP_DAYS  = 365;
    private const MAX_ATTR_TTL_DAYS      = 90;
    private const MAX_LIMIT_PER_DAY      = 100;
    private const MAX_LIMIT_PER_MONTH    = 1000;

    /**
     * 保存新配置版本。
     * 不可变：永远插入新行，历史版本原样保留，已结算奖励继续引用旧版本。
     *
     * ⚠️ 两处安全要点：
     * 1. `is_test` 恒写 0 —— 运营在后台保存的版本永远是「正常版本」。
     *    存量测试版本由迁移一次性标记，之后新存的版本绝不可能是测试版本，
     *    也不会因为「奖励天数恰好等于 30」而被误标或误跳过。
     * 2. 数值全部走 clamp()，超出上限直接压到上限，不抛异常也不落库异常值。
     */
    public static function saveConfig(array $in, int $adminId): array
    {
        /*
         * 第三批 P0-2：保存配置**不能**携带开启意图。
         *
         * 这是把「改数值」和「开启活动」彻底分开的最后一道闸。
         * 保留 enabled 字段本身（历史数据与结算逻辑仍读它），
         * 但要求运营只能通过 InviteActivity::change() 开启。
         * 否则「保存一版配置」就变成了隐式开启入口，
         * 而那个动作在后台是高频、低压力的日常操作。
         */
        if (!empty($in['enabled'])) {
            throw new PeiyinException(
                'INVITE_ENABLE_NOT_HERE',
                '保存配置不能开启活动。请先保存配置，再通过「开启活动」独立操作授权开启',
                400
            );
        }

        $last    = Db::name('peiyin_invite_config')->order('version', 'desc')->find();
        $version = $last ? ((int)$last['version'] + 1) : 1;

        // 先把入参归一成**数据库列名**（snake_case），再拿它去校验规则。
        // ⚠️ 这里踩过一个隐蔽的坑：入参是 camelCase（rewardDays），
        // 而 InviteRules::validate() 按列名（reward_days）取配置值。
        // 若直接 validate($rules, $in)，所有字段都取到默认 0，
        // 于是「配置 3 天、文案 3 天」也会被判成「0 不一致」——
        // 表现为「任何带数字的规则都存不进去」，且报错内容指向文案，
        // 极难看出真正原因是键名不匹配。必须先归一、后校验。
        $now = date('Y-m-d H:i:s');
        $row = [
            'version'             => $version,
            // enabled 恒为 0：开启活动只能走 InviteActivity::change()，
            // 保存配置不参与启停（第三批 P0-2）。
            'enabled'             => 0,
            'starts_at'           => self::dt($in['startsAt'] ?? null),
            'ends_at'             => self::dt($in['endsAt'] ?? null),
            'reward_days'         => self::clamp((int)($in['rewardDays'] ?? 3), 0, self::MAX_REWARD_DAYS),
            'reward_characters'   => self::clamp((int)($in['rewardCharacters'] ?? 1000), 0, self::MAX_REWARD_CHARACTERS),
            'char_expires_days'   => self::clamp((int)($in['charExpiresDays'] ?? 30), 1, self::MAX_CHAR_EXPIRES_DAYS),
            // V1.1：待启用保留期限，与礼包使用期限（reward_days）语义独立
            'package_keep_days'   => self::clamp((int)($in['packageKeepDays'] ?? 30), 1, self::MAX_PACKAGE_KEEP_DAYS),
            'daily_limit'         => self::clamp((int)($in['dailyLimit'] ?? 3), 0, self::MAX_LIMIT_PER_DAY),
            'monthly_limit'       => self::clamp((int)($in['monthlyLimit'] ?? 10), 0, self::MAX_LIMIT_PER_MONTH),
            'attr_ttl_days'       => self::clamp((int)($in['attrTtlDays'] ?? 7), 1, self::MAX_ATTR_TTL_DAYS),
            'invitee_bonus'       => !empty($in['inviteeBonus']) ? 1 : 0,
            'invitee_days'        => self::clamp((int)($in['inviteeDays'] ?? 0), 0, self::MAX_REWARD_DAYS),
            'invitee_characters'  => self::clamp((int)($in['inviteeCharacters'] ?? 0), 0, self::MAX_REWARD_CHARACTERS),
            'title'               => (string)($in['title'] ?? ''),
            'subtitle'            => (string)($in['subtitle'] ?? ''),
            'share_desc'          => (string)($in['shareDesc'] ?? ''),
            'share_cover'         => (string)($in['shareCover'] ?? ''),
            'channel_pc'          => !empty($in['channelPc']) ? 1 : 0,
            'channel_h5'          => !empty($in['channelH5']) ? 1 : 0,
            'channel_mp'          => !empty($in['channelMp']) ? 1 : 0,
            'rules'               => (string)($in['rules'] ?? ''),
            'risk_auto_approve'   => !empty($in['riskAutoApprove']) ? 1 : 0,
            'risk_manual_level'   => in_array($in['riskManualLevel'] ?? 'medium', ['low', 'medium', 'high'], true)
                ? (string)($in['riskManualLevel'] ?? 'medium') : 'medium',
            'is_test'             => 0,
            'test_note'           => '',
            'created_by'          => $adminId,
            'created_at'          => $now,
        ];

        // 规则模板校验：用归一后的 $row（列名 + 已 clamp 的实际值）作为评判基准。
        // 用 clamp 后的值而不是原始入参，是因为落库的就是 clamp 后的结果 ——
        // 否则「运营填 999 被钳到 365」时，文案写 365 反而被判不一致。
        $errs = InviteRules::validate((string)$row['rules'], $row);
        if ($errs) {
            throw new PeiyinException(
                'INVITE_RULES_INVALID',
                '活动规则未通过校验：' . implode('；', $errs),
                400
            );
        }

        $id = Db::name('peiyin_invite_config')->insertGetId($row);

        Grants::logAdmin($adminId, 'invite_config', 0, 0, ['config_id' => (int)$id, 'version' => $version], '保存邀请活动配置 v' . $version);

        return ['id' => (int)$id, 'version' => $version];
    }

    private static function dt($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $ts = is_numeric($v) ? (int)$v : strtotime((string)$v);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }

    /** 服务端硬边界：小于下限取下限，大于上限取上限 */
    private static function clamp(int $v, int $min, int $max): int
    {
        return max($min, min($max, $v));
    }

    /* =========================================================
     *  邀请码
     * ========================================================= */

    /** 取或创建该用户的邀请码（幂等） */
    public static function codeFor(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        $row = Db::name('peiyin_invite_code')->where('user_id', $userId)->find();
        if ($row) {
            return (string)$row['code'];
        }

        // 随机生成 + 唯一索引兜底；冲突则重试。
        // 不使用 user_id 编码：那样码可被枚举，等于开放了「批量探测有效邀请人」。
        for ($i = 0; $i < 8; $i++) {
            $code = self::randomCode();
            try {
                Db::name('peiyin_invite_code')->insert([
                    'user_id'    => $userId,
                    'code'       => $code,
                    'status'     => 'active',
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                return $code;
            } catch (\think\db\exception\PDOException $e) {
                // 可能是 user_id 并发插入（同一个人同时点两次），回读即可
                $again = Db::name('peiyin_invite_code')->where('user_id', $userId)->find();
                if ($again) {
                    return (string)$again['code'];
                }
                // 否则是 code 撞了，继续重试
            }
        }
        throw new PeiyinException('INVITE_CODE_FAILED', '邀请码生成失败，请稍后重试', 500);
    }

    private static function randomCode(): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        $out = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $out .= self::CODE_ALPHABET[random_int(0, $max)];
        }
        return $out;
    }

    /** 码 → 邀请人用户ID；无效返回 0 */
    public static function inviterByCode(string $code): int
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return 0;
        }
        $row = Db::name('peiyin_invite_code')->where('code', $code)->where('status', 'active')->find();
        return $row ? (int)$row['user_id'] : 0;
    }

    /* =========================================================
     *  归因
     * ========================================================= */

    /**
     * 记录一次邀请链接点击（游客也可调用）。
     *
     * 不建立正式归属，只留一条 pending 记录并带有效期。
     * visitorKey 由前端生成的匿名随机串（存 localStorage），**不含任何个人信息**，
     * 仅用于把「同一次浏览」的多次刷新收敛到同一条归因，避免一次点击生成多条。
     *
     * ═══════════════════════════════════════════════════════════
     * ⚠️ 第三批 P0-2：活动关闭时**不再写入归因**。
     *
     * 改动前的行为是「点击不要求活动处于开启窗口内」，理由是
     * 「活动结束后落地页要能显示『已结束』而不是 500」。
     * 这个理由本身没错，但它把两件事混为一谈了：
     *   ① 落地页要能正常渲染、给出明确提示  → 这是**展示**需求
     *   ② 关闭后还能继续往库里写归因记录    → 这是**业务写入**
     * ①只需要接口正常返回，完全不需要写库。而②的后果是实打实的：
     * 生产关闭态下任何一次访问都会生成 pending 归因，
     * 若之后有人把活动打开，这批「关闭期归因」会立刻变成可结算订单 ——
     * 等于绕过了「关闭」这件事本身。
     *
     * 所以现在：窗口不 open 时只返回原因，不落库。
     * 关闭前已存在的 pending/bound 归因不受影响，它们各自带着
     * 建立时刻的 config_id，照旧结算。
     * ═══════════════════════════════════════════════════════════
     */
    public static function recordVisit(string $code, string $visitorKey, string $channel, string $ip, string $ua): array
    {
        $cfg = self::config();
        if (!$cfg) {
            return ['ok' => false, 'reason' => 'not_configured'];
        }
        // 渠道开关必须尊重
        $ch = self::channelField($channel);
        if ($ch !== '' && (int)($cfg[$ch] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => 'channel_closed'];
        }

        $inviter = self::inviterByCode($code);
        if ($inviter <= 0) {
            return ['ok' => false, 'reason' => 'invalid_code'];
        }

        $visitorKey = self::normVisitor($visitorKey);
        if ($visitorKey === '') {
            return ['ok' => false, 'reason' => 'invalid_visitor'];
        }

        // 已有同 visitorKey 的 pending 且未过期：直接复用，**不再检查窗口**。
        // 理由：这条归因是活动开启期间建立的，用户刷新页面不应该让它失效。
        // 复用不产生新的写入，所以不受「关闭期不写归因」约束。
        $exist = Db::name('peiyin_invite_attr')
            ->where('visitor_key', $visitorKey)
            ->where('status', 'pending')
            ->order('id', 'desc')
            ->find();
        if ($exist && strtotime((string)$exist['expires_at']) > time()) {
            return ['ok' => true, 'attrId' => (int)$exist['id'], 'reused' => true];
        }

        // ⚠️ 关键新增：只有真正「新建」归因时才要求活动处于开启态。
        // 用独立总开关 + 配置窗口双重判定（gate），任一不满足都不落库。
        $gate = InviteActivity::gate($cfg);
        if (!$gate['open']) {
            return ['ok' => false, 'reason' => (string)$gate['reason'], 'notWritten' => true];
        }

        $now = time();
        $id  = Db::name('peiyin_invite_attr')->insertGetId([
            'inviter_id'  => $inviter,
            // ⚠️ 未注册时必须写 NULL（不是 0）：uk_invitee 唯一索引对 0 也生效，
            // 写 0 会让全站只能存在一条 pending 归因。
            'invitee_id'  => null,
            'code'        => strtoupper(trim($code)),
            'visitor_key' => $visitorKey,
            'status'      => 'pending',
            'channel'     => $channel,
            'ip'          => $ip,
            'ua_hash'     => $ua !== '' ? hash('sha256', $ua) : '',
            'config_id'   => (int)$cfg['id'],
            'expires_at'  => date('Y-m-d H:i:s', $now + max(1, (int)$cfg['attr_ttl_days']) * 86400),
            'created_at'  => date('Y-m-d H:i:s', $now),
        ]);

        return ['ok' => true, 'attrId' => (int)$id, 'reused' => false];
    }

    private static function channelField(string $channel): string
    {
        return match ($channel) {
            'pc'    => 'channel_pc',
            'h5'    => 'channel_h5',
            'mp'    => 'channel_mp',
            default => '',
        };
    }

    private static function normVisitor(string $v): string
    {
        $v = strtolower(trim($v));
        return preg_match('/^[a-z0-9\-]{8,64}$/', $v) ? $v : '';
    }

    /**
     * 注册时绑定归因。**必须在 Auth::login 的事务内调用。**
     *
     * 规则（对应任务书 3.2 / 七）：
     *   - 只对**首次创建**的账号生效（$created 由调用方保证）；
     *   - 不允许邀请自己；
     *   - 一个被邀请人只能有一条归属，靠 uk_invitee 唯一索引兜底；
     *   - 归属过了有效期即作废，不追溯绑定；
     *   - 不因 IP 相同直接拒绝（只作为风控信号，交结算阶段评估）。
     *
     * @param array|null $ctx 落地时带来的上下文：code / visitorKey / channel / ip / ua
     * @return array{bound:bool, attrId:int, reason:string}
     */
    public static function bindOnRegister(int $inviteeId, ?array $ctx, string $ip, string $ua): array
    {
        $cfg = self::config();
        if (!$cfg) {
            return ['bound' => false, 'attrId' => 0, 'reason' => 'not_configured'];
        }

        // 已经有归属（理论上不可能，因为只有首次建号才调；防御性判断）
        $has = Db::name('peiyin_invite_attr')->where('invitee_id', $inviteeId)->find();
        if ($has) {
            return ['bound' => false, 'attrId' => 0, 'reason' => 'already_bound'];
        }

        if (!$ctx) {
            return ['bound' => false, 'attrId' => 0, 'reason' => 'no_context'];
        }

        $visitorKey = self::normVisitor((string)($ctx['visitorKey'] ?? ''));
        $code       = strtoupper(trim((string)($ctx['code'] ?? '')));
        $channel    = in_array($ctx['channel'] ?? 'h5', ['pc', 'h5', 'mp'], true) ? (string)$ctx['channel'] : 'h5';

        // 优先按 visitorKey 找那次点击的 pending 归因；找不到再按 code 兜一手
        $attr = null;
        if ($visitorKey !== '') {
            $attr = Db::name('peiyin_invite_attr')
                ->where('visitor_key', $visitorKey)
                ->where('status', 'pending')
                ->order('id', 'desc')
                ->find();
        }
        if (!$attr && $code !== '') {
            // 没有 visitorKey 的场景（如手动填邀请码）：允许按码建立即时归因，
            // 但归属有效期从此刻起算，且同样受 7 天窗口的语义约束（此处等于立即）。
            $inviter = self::inviterByCode($code);
            if ($inviter > 0) {
                $attr = [
                    'id'         => 0,
                    'inviter_id' => $inviter,
                    'code'       => $code,
                    'config_id'  => (int)$cfg['id'],
                ];
            }
        }

        if (!$attr) {
            return ['bound' => false, 'attrId' => 0, 'reason' => 'no_attr'];
        }

        if ((int)$attr['id'] > 0 && strtotime((string)($attr['expires_at'] ?? 'now')) <= time()) {
            Db::name('peiyin_invite_attr')->where('id', (int)$attr['id'])->update(['status' => 'expired']);
            return ['bound' => false, 'attrId' => 0, 'reason' => 'expired'];
        }

        // 不能邀请自己
        if ((int)$attr['inviter_id'] === $inviteeId) {
            if ((int)$attr['id'] > 0) {
                Db::name('peiyin_invite_attr')->where('id', (int)$attr['id'])->update(['status' => 'rejected']);
            }
            return ['bound' => false, 'attrId' => 0, 'reason' => 'self_invite'];
        }

        $now = date('Y-m-d H:i:s');

        if ((int)$attr['id'] > 0) {
            // 条件更新：只有仍为 pending 才能绑定，防并发双绑定
            $won = Db::name('peiyin_invite_attr')
                ->where('id', (int)$attr['id'])
                ->where('status', 'pending')
                ->update([
                    'invitee_id' => $inviteeId,
                    'status'     => 'bound',
                    'bound_at'   => $now,
                    'config_id'  => (int)$cfg['id'],
                ]);
            if ($won !== 1) {
                // 已被别人抢绑（同一 visitorKey 并发注册）：不覆盖已有归属
                return ['bound' => false, 'attrId' => 0, 'reason' => 'race_lost'];
            }
            return ['bound' => true, 'attrId' => (int)$attr['id'], 'reason' => 'ok'];
        }

        // 按码即时建立（无 visitorKey 场景）：直接写 bound 行，uk_invitee 兜底唯一
        try {
            $id = Db::name('peiyin_invite_attr')->insertGetId([
                'inviter_id'  => (int)$attr['inviter_id'],
                'invitee_id'  => $inviteeId,
                'code'        => (string)$attr['code'],
                'visitor_key' => $visitorKey,
                'status'      => 'bound',
                'channel'     => $channel,
                'ip'          => $ip,
                'ua_hash'     => $ua !== '' ? hash('sha256', $ua) : '',
                'config_id'   => (int)$cfg['id'],
                'expires_at'  => date('Y-m-d H:i:s', time() + max(1, (int)$cfg['attr_ttl_days']) * 86400),
                'bound_at'    => $now,
                'created_at'  => $now,
            ]);
            return ['bound' => true, 'attrId' => (int)$id, 'reason' => 'ok'];
        } catch (\think\db\exception\PDOException $e) {
            return ['bound' => false, 'attrId' => 0, 'reason' => 'duplicate'];
        }
    }

    /* =========================================================
     *  风控
     * ========================================================= */

    /**
     * 评估风险等级。
     *
     * 明确不做的事：
     *   - 不因相同 IP 自动封禁（同宿舍/同公司/同运营商出口非常常见）；
     *   - 不读取通讯录、不收集无关个人信息；
     *   - 前端任何参数都不参与判定。
     *
     * @return array{level:string, reasons:array<int,string>, signals:array}
     */
    public static function assessRisk(int $inviterId, int $inviteeId): array
    {
        $reasons = [];
        $signals = [];

        $inviter = Db::name('user')->where('id', $inviterId)->find();
        $invitee = Db::name('user')->where('id', $inviteeId)->find();
        if (!$inviter || !$invitee) {
            return ['level' => 'high', 'reasons' => ['user_missing'], 'signals' => []];
        }

        // 信号 1：邀请人「秒拉」——自己也刚注册就拉来新账号。
        // 阈值 120 秒：真实用户注册后分享给朋友、朋友几分钟后注册是常态，
        // 用 10 分钟会把大量正常邀请误判为高风险；2 分钟内双向注册才是脚本特征。
        // 注意：该信号**单独命中只定 medium**，不独立升级 high（见下方定级）。
        $inviterJoin = (int)($inviter['join_time'] ?? 0);
        $inviteeJoin = (int)($invitee['join_time'] ?? 0);
        $gapSec = ($inviterJoin && $inviteeJoin) ? ($inviteeJoin - $inviterJoin) : null;
        $signals['inviterAgeHours'] = $gapSec !== null ? round($gapSec / 3600, 2) : null;
        if ($gapSec !== null && $gapSec >= 0 && $gapSec < 120) {
            $reasons[] = 'inviter_too_new';
        }

        // 信号 2：注册 IP 相同（同一出口很常见 → 只算 medium，不封禁）
        $ipA = (string)($inviter['join_ip'] ?? '');
        $ipB = (string)($invitee['join_ip'] ?? '');
        $signals['sameIp'] = ($ipA !== '' && $ipA === $ipB);
        if ($signals['sameIp']) {
            $reasons[] = 'same_ip';
        }

        // 信号 3：该 IP 下已注册账号数（大量账号同 IP 才可疑）
        $ipCount = $ipB !== '' ? Db::name('user')->where('join_ip', $ipB)->count() : 0;
        $signals['ipAccountCount'] = (int)$ipCount;
        if ($ipCount >= 5) {
            $reasons[] = 'ip_many_accounts';
        }

        // 信号 4：被邀请人手机号号段异常集中度（同一邀请人拉来的号段高度雷同）
        $prefix = substr((string)($invitee['mobile'] ?? ''), 0, 7);
        $samePrefix = 0;
        if ($prefix !== '') {
            $rows = Db::name('peiyin_invite_attr')
                ->alias('a')
                ->join('user u', 'u.id = a.invitee_id')
                ->where('a.inviter_id', $inviterId)
                ->where('a.status', 'bound')
                ->whereLike('u.mobile', $prefix . '%')
                ->count();
            $samePrefix = (int)$rows;
        }
        $signals['sameMobilePrefix'] = $samePrefix;
        if ($samePrefix >= 3) {
            $reasons[] = 'mobile_prefix_cluster';
        }

        // 定级：纯「命中信号条数」定级，不存在单信号强制 high。
        //   0 条 → low（自动放行）
        //   1 条 → medium（按活动配置：默认转人工；同 IP 单独命中绝不会被判 high）
        //  ≥2 条 → high（必须人工审核）
        //
        // 为什么不允许单信号升到 high：任务书第七节明确要求
        // 「不允许仅凭相同 IP 自动封禁」。同 IP 是同宿舍/同公司/同 4G 出口的常态，
        // 任何单一信号单独都不足以定性为作弊，只有**多条信号叠加**才升级。
        $level = match (true) {
            count($reasons) >= 2 => 'high',
            count($reasons) === 1 => 'medium',
            default              => 'low',
        };

        return ['level' => $level, 'reasons' => $reasons, 'signals' => $signals];
    }

    /* =========================================================
     *  限额
     * ========================================================= */

    /** 邀请人当日/当月已获奖励数（只算已发放的） */
    public static function usedQuota(int $inviterId, ?int $nowTs = null): array
    {
        $now  = $nowTs ?? time();
        $day  = date('Y-m-d 00:00:00', $now);
        $mon  = date('Y-m-01 00:00:00', $now);

        $base = static fn () => Db::name('peiyin_invite_reward')
            ->where('inviter_id', $inviterId)
            ->whereIn('status', ['approved', 'granted']);

        return [
            'day'   => (clone $base())->where('created_at', '>=', $day)->count(),
            'month' => (clone $base())->where('created_at', '>=', $mon)->count(),
        ];
    }

    /* =========================================================
     *  结算
     * ========================================================= */

    /**
     * 为新绑定的归因结算奖励。
     *
     * 调用时机：注册事务提交之后（不在事务内，避免奖励失败连累建号）。
     * 幂等：peiyin_invite_reward.uk_attr + peiyin_grant.uk_issue_key 双保险。
     *
     * @return array{ok:bool, status:string, rewardId:int, reason:string}
     */
    /**
     * @param bool $allowTest 仅隔离测试脚本可置 true。生产链路一律走默认 false。
     */
    public static function settle(int $attrId, ?int $nowTs = null, bool $allowTest = false): array
    {
        $attr = Db::name('peiyin_invite_attr')->where('id', $attrId)->find();
        if (!$attr) {
            return ['ok' => false, 'status' => 'none', 'rewardId' => 0, 'reason' => 'attr_missing'];
        }
        if ((string)$attr['status'] !== 'bound' || (int)$attr['invitee_id'] <= 0) {
            return ['ok' => false, 'status' => 'none', 'rewardId' => 0, 'reason' => 'attr_not_bound'];
        }

        // 已结算过：直接回读（并发安全）
        $exist = Db::name('peiyin_invite_reward')->where('attr_id', $attrId)->find();
        if ($exist) {
            return ['ok' => true, 'status' => (string)$exist['status'], 'rewardId' => (int)$exist['id'], 'reason' => 'exists'];
        }

        $cfg = self::configById((int)$attr['config_id']) ?? self::config();
        if (!$cfg) {
            return ['ok' => false, 'status' => 'none', 'rewardId' => 0, 'reason' => 'not_configured'];
        }

        /*
         * ═══════════════════════════════════════════════════════════
         * 测试配置隔离硬闸（第三批 P0-3）
         *
         * 为什么需要这道闸：
         * `settle()` 按 attr.config_id 回读当时的配置，这是「不追溯」的正确做法；
         * 但 configById() 不像 config() 那样过滤 is_test —— 它必须能读到测试版本，
         * 否则隔离测试根本没法验证结算逻辑。
         *
         * 风险在于：一旦某条归因的 config_id 指向 is_test=1 的版本
         *（历史遗留、手工改库、或未来某个 bug），生产链路就会拿测试额度
         *（例如 30 天 / 99999 字符）给真实用户发奖。
         *
         * 所以这里加一道默认拒绝：只有显式传入 $allowTest=true 才允许测试配置结算。
         * 生产链路（Auth::login / Invitations::bind / 后台审核）都不传该参数，
         * 因此**默认永远拒绝**；只有隔离测试脚本会传 true。
         * 这样「隔离环境能测」与「生产不接受测试配置发放」同时成立，
         * 且不依赖调用方自觉 —— 默认值是安全的那一侧。
         * ═══════════════════════════════════════════════════════════
         */
        if ((int)($cfg['is_test'] ?? 0) === 1 && !$allowTest) {
            return [
                'ok'     => false,
                'status' => 'rejected',
                'rewardId' => 0,
                'reason' => 'test_config_forbidden',
            ];
        }

        $now     = $nowTs ?? time();
        $inviter = (int)$attr['inviter_id'];
        $invitee = (int)$attr['invitee_id'];

        /*
         * 活动窗口判定（第三批 P0-2 语义区分）
         *
         * 任务书第三节要求区分两件事：
         *   ① 停止接受**新的**邀请归因
         *   ② 关闭前已建立的**合法**邀请关系，按锁定规则继续结算
         *
         * 实现口径：到 settle 这一步，attr 已经是 bound（注册时绑上的），
         * 说明它在活动开启期间就已经建立。此时活动即便被关闭，
         * 也**不应该**把这一单判成 rejected —— 那是「关活动 = 撕毁已有承诺」，
         * 任务书明确禁止。
         *
         * 所以这里只对「配置版本自身的时间窗」做判定（活动结束/未开始属于
         * 该版本条款的组成部分，写在这一单的快照语境里），
         * 而**独立总开关的关闭不追罚已 bound 的单子** ——
         * 新归因在 recordVisit 那一层就已经被 gate 拦住了，不会走到这里。
         *
         * 若确需中止某笔已建立的奖励，走 review 驳回 / revoke 冲正，
         * 有管理员、时间、原因可审计，而不是靠关活动静默饿死。
         */
        $win = self::windowOpen($cfg, $now);

        // 风控
        $risk = self::assessRisk($inviter, $invitee);

        // 限额
        $quota = self::usedQuota($inviter, $now);
        $overDaily   = (int)$cfg['daily_limit'] > 0 && $quota['day'] >= (int)$cfg['daily_limit'];
        $overMonthly = (int)$cfg['monthly_limit'] > 0 && $quota['month'] >= (int)$cfg['monthly_limit'];

        // 状态决策
        $status = 'pending';
        $reasons = $risk['reasons'];

        /*
         * 只有「时间窗不成立」才把已绑定的单判成 rejected。
         *
         * ⚠️ 这里必须用**白名单**而不是 `reason !== 'disabled'`。
         * windowOpen() 现在会返回 activity_closed / paused / disabled /
         * not_started / ended / not_configured 六种原因，其中前三种属于
         * 「运营层的开关状态」，后两种属于「这一版条款的时间窗」。
         * 任务书第三节要求：停止接受**新的**归因，但关闭前已建立、且条款本身
         * 仍在有效期内的合法邀请必须继续结算。所以：
         *   - not_started / ended  → 这一单按条款本就不该发，判 rejected；
         *   - 其余（含 closed/paused/disabled）→ 不追罚已 bound 的单。
         * 第一版写成 `$win['reason'] !== 'disabled'`，结果「暂停」会把已建立的单
         * 全部打成 rejected —— 端到端场景 12 实测发现，正是任务书禁止的行为。
         */
        if (in_array($win['reason'], ['not_started', 'ended'], true)) {
            $status = 'rejected';
            $reasons[] = 'activity_' . $win['reason'];
        } elseif ($overDaily) {
            $status = 'rejected';
            $reasons[] = 'daily_limit';
        } elseif ($overMonthly) {
            $status = 'rejected';
            $reasons[] = 'monthly_limit';
        } else {
            // 低风险自动放行；达到门槛转人工
            $manualAt = (string)$cfg['risk_manual_level'];
            $rank = ['low' => 0, 'medium' => 1, 'high' => 2];
            if ((int)$cfg['risk_auto_approve'] === 1 && $rank[$risk['level']] < $rank[$manualAt]) {
                $status = 'approved';
            } else {
                $status = 'pending';
            }
        }

        $nowStr = date('Y-m-d H:i:s', $now);
        $rewardId = 0;
        try {
            $rewardId = Db::name('peiyin_invite_reward')->insertGetId([
                'attr_id'          => $attrId,
                'inviter_id'       => $inviter,
                'invitee_id'       => $invitee,
                'status'           => $status,
                'risk_level'       => $risk['level'],
                'risk_reasons'     => mb_substr(implode(',', array_unique($reasons)), 0, 250, 'UTF-8'),
                // 快照：此刻谈好的条款写死，后续改配置不影响这一单
                'days'             => (int)$cfg['reward_days'],
                'characters'       => (int)$cfg['reward_characters'],
                'char_expires_days' => (int)$cfg['char_expires_days'],
                'config_id'        => (int)$cfg['id'],
                'created_at'       => $nowStr,
                'updated_at'       => $nowStr,
            ]);
        } catch (\think\db\exception\PDOException $e) {
            // uk_attr 并发冲突：回读
            $again = Db::name('peiyin_invite_reward')->where('attr_id', $attrId)->find();
            if ($again) {
                return ['ok' => true, 'status' => (string)$again['status'], 'rewardId' => (int)$again['id'], 'reason' => 'exists'];
            }
            throw $e;
        }

        // 已被批准的立即发放
        if ($status === 'approved') {
            // ⚠️ 必须把 $allowTest 透传下去。
            // deliver() 里也有一道测试配置闸，若不透传，
            // 隔离测试会在 settle 通过后卡在 deliver 返回 test_config_forbidden，
            // 表现成「status=failed」——看起来像发放失败，实际是参数没传。
            $issue = self::deliver($rewardId, $now, $allowTest);
            return ['ok' => $issue['ok'], 'status' => $issue['ok'] ? 'granted' : 'failed', 'rewardId' => $rewardId, 'reason' => $issue['reason']];
        }

        return ['ok' => true, 'status' => $status, 'rewardId' => $rewardId, 'reason' => $status];
    }

    /**
     * 真正发放权益。可被「自动放行」与「人工审核通过」复用，也可用于失败重试。
     *
     * ═══════════════════════════════════════════════════════════════
     * V1.1 礼包模型：一次有效邀请 = 一份「体验礼包」。
     *
     * 礼包 = 一条 source='invite' 的 peiyin_grant 批次：
     *   characters = 礼包字符数（唯一可消耗额度）
     *   days       = 礼包使用期限，存进 snapshot.package.days
     *   starts_at / expires_at = **NULL**（「待启用」状态）
     *
     * 「任一用尽即结束」语义：
     *   - 字符用尽（characters - used - reserved <= 0）→ 已用尽，结束
     *   - 使用期限到（expires_at <= now）→ 已过期，结束
     *   两者互不延长，也不再有「会员天数顺延 + 30 天独立字符」的旧模型。
     *
     * 激活时机：礼包发放后 starts_at/expires_at 均为 NULL（待启用），
     * 首次「实际用礼包额度做合成」时由 InvitePackage::activate() 写入
     * starts_at=now、expires_at=now+days*86400，从那一刻才开始计时。
     * 这样用户不会因为「领了但没用」就白白损失时间。
     *
     * ⚠️ 已废除（V1.1 之前）：
     *   - snapshot.bonus_end_ts —— 旧「会员加成到期」字段，不再写入、不再读取；
     *   - char_expires_days 作为独立字符有效期 —— 礼包没有独立 30 天字符期。
     *
     * ⚠️ 状态前置校验（第二批 A 收口第三节第 3、4 条）：
     * 只有 pending / approved / failed 可以真正发放。特别地：
     *   - granted  → 幂等返回，不重复发（重复审核/重复点击）
     *   - rejected → **必须拒绝**。驳回后还能发奖，等于「驳回」形同虚设，
     *                运营点一下驳回、再点一下通过就能绕过风控。
     *   - revoked  → 必须拒绝，冲正过的奖励不能被静默复活。
     */
    public static function deliver(int $rewardId, ?int $nowTs = null, bool $allowTest = false): array
    {
        $r = Db::name('peiyin_invite_reward')->where('id', $rewardId)->find();
        if (!$r) {
            return ['ok' => false, 'reason' => 'reward_missing'];
        }
        $status = (string)$r['status'];
        if ($status === 'granted') {
            return ['ok' => true, 'reason' => 'already_granted'];
        }
        if (!in_array($status, ['pending', 'approved', 'failed'], true)) {
            return ['ok' => false, 'reason' => 'state_not_deliverable:' . $status];
        }

        /*
         * 与 settle() 同一道闸：按该单锁定的 config_id 复核是否测试配置。
         *
         * 为什么 deliver 也要查：人工审核通过会直接调 deliver，
         * 如果只在 settle 拦，一条已经躺在 pending 的测试单
         *（例如历史遗留数据）仍可能被后台点「通过」发出去。
         * 发奖是最后一步，必须自己再核一次，不能依赖上游是否拦过。
         */
        $cfgOfReward = self::configById((int)$r['config_id']);
        if ($cfgOfReward && (int)($cfgOfReward['is_test'] ?? 0) === 1 && !$allowTest) {
            return ['ok' => false, 'reason' => 'test_config_forbidden'];
        }

        $now  = $nowTs ?? time();
        $days = max(0, (int)$r['days']);

        // 非法礼包参数防线：使用期限天数 / 字符数 <= 0 时拒绝发放，
        // 不得产生「立即过期但仍可被消耗」的礼包（执行指令第二条第 2 款）。
        $chars = max(0, (int)$r['characters']);
        if ($days <= 0 || $chars <= 0) {
            Db::name('peiyin_invite_reward')->where('id', $rewardId)->update([
                'status'     => 'failed',
                'error'      => '礼包参数非法：使用期限或字符数必须大于 0',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => false, 'reason' => 'invalid_package_params'];
        }

        // 待启用保留期限：取该单锁定的配置版本（不可变）里的 package_keep_days，
        // 存进礼包快照，后续后台改保留期限不追溯已发放礼包。
        // 配置表按 version 追加不覆盖，configById 取到的就是发放时那版。
        $keepDays = max(0, (int)($cfgOfReward['package_keep_days'] ?? self::config()['package_keep_days'] ?? 30));

        $grantIds = [];
        try {
            // V1.1：创建「待启用」礼包。starts_at / expires_at 均为 NULL，
            // 首次使用才由 InvitePackage::activate() 激活计时。
            $g = Grants::issue([
                'user_id'    => (int)$r['inviter_id'],
                'source'     => 'invite',
                'characters' => $chars,
                'starts_at'  => 0,          // 0 → 落库为 NULL（待启用）
                'expires_at' => 0,          // 0 → 落库为 NULL（待启用）
                // 一单一个批次；uk_issue_key 保证重试不重复发
                'issue_key'  => 'invite:reward:' . $rewardId,
                'source_id'  => (int)$r['config_id'],
                'snapshot'   => [
                    'kind'      => 'invite',
                    'reward_id' => $rewardId,
                    'config_id' => (int)$r['config_id'],
                    // 礼包条款快照：使用期限天数 + 字符数 + 待启用保留期限，后续改配置不追溯
                    'package'   => [
                        'days'       => $days,
                        'characters' => $chars,
                        'keep_days'  => $keepDays,
                    ],
                    'invitee_id' => (int)$r['invitee_id'],
                ],
                'remark'     => '邀请体验礼包（' . $days . ' 天 / ' . $chars . ' 字符）',
            ]);
            $grantIds[] = (int)$g['grant_id'];

            $nowStr = date('Y-m-d H:i:s', $now);
            Db::name('peiyin_invite_reward')->where('id', $rewardId)->update([
                'status'     => 'granted',
                'grant_ids'  => implode(',', $grantIds),
                'granted_at' => $nowStr,
                'updated_at' => $nowStr,
                'error'      => '',
            ]);

            return ['ok' => true, 'reason' => 'ok', 'grantIds' => $grantIds];
        } catch (\Throwable $e) {
            Db::name('peiyin_invite_reward')->where('id', $rewardId)->update([
                'status'     => 'failed',
                'error'      => mb_substr($e->getMessage(), 0, 250, 'UTF-8'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => false, 'reason' => 'deliver_failed'];
        }
    }

    /**
     * 人工审核：通过则立即发放，驳回则标记。
     *
     * 幂等语义（第二批 A 收口第三节第 3 条「重复审核幂等」）：
     *   - granted 且本次也点「通过」→ 返回 already_granted，**不发第二次奖**
     *   - rejected 且本次也点「驳回」→ 返回 already_rejected，**不覆盖原审核人与原因**
     *   - 已 granted 却点「驳回」/ 已 rejected 却点「通过」→ 抛 409
     *     （方向相反的重复操作不能静默吞掉，运营需要知道状态已经变了）
     */
    public static function review(int $rewardId, bool $approve, int $adminId, string $reason): array
    {
        if (trim($reason) === '') {
            throw new PeiyinException('REASON_REQUIRED', '审核必须填写说明', 400);
        }
        // ⚠️ 必须校验操作人有效（第二批 A 收口第二节第 3 条「无权限不能审核」）。
        // 没有这道校验时，adminId=0 也能把单子审成 granted 并真发权益，
        // 留下一行 reviewed_by=0 / admin_name='' 的记录 —— 出了事根本查不到是谁批的。
        // 控制器层的登录校验是入口，但服务层是最后一道闸，任何脚本调用都绕不过。
        if ($adminId <= 0) {
            throw new PeiyinException('ADMIN_REQUIRED', '审核操作人无效，无法完成审核', 403);
        }
        if (!Db::name('admin')->where('id', $adminId)->where('status', 'enable')->find()) {
            throw new PeiyinException('ADMIN_INVALID', '审核操作人不存在或已禁用', 403);
        }

        $r = Db::name('peiyin_invite_reward')->where('id', $rewardId)->find();
        if (!$r) {
            throw new PeiyinException('REWARD_NOT_FOUND', '奖励记录不存在', 404);
        }

        $status = (string)$r['status'];

        // 同向重复：幂等返回，不改动原始审核记录（保留第一次的审核人/时间/原因）
        if ($approve && $status === 'granted') {
            return ['ok' => true, 'status' => 'granted', 'idempotent' => true];
        }
        if (!$approve && $status === 'rejected') {
            return ['ok' => true, 'status' => 'rejected', 'idempotent' => true];
        }
        // 反向操作：状态冲突，必须显式拒绝
        if (!in_array($status, ['pending', 'failed', 'approved'], true)) {
            throw new PeiyinException(
                'REWARD_STATE_INVALID',
                '当前状态不能' . ($approve ? '通过' : '驳回') . '：' . $status,
                409
            );
        }

        $now = date('Y-m-d H:i:s');
        Db::name('peiyin_invite_reward')->where('id', $rewardId)->update([
            'status'        => $approve ? 'approved' : 'rejected',
            'reviewed_by'   => $adminId,
            'review_reason' => mb_substr($reason, 0, 250, 'UTF-8'),
            'reviewed_at'   => $now,
            'updated_at'    => $now,
        ]);

        Grants::logAdmin($adminId, $approve ? 'invite_approve' : 'invite_reject', (int)$r['inviter_id'], 0,
            ['reward_id' => $rewardId], $reason);

        if ($approve) {
            $issue = self::deliver($rewardId);
            return ['ok' => $issue['ok'], 'status' => $issue['ok'] ? 'granted' : 'failed'];
        }
        return ['ok' => true, 'status' => 'rejected'];
    }

    /**
     * 冲正：撤销已发放的邀请奖励。
     *
     * 采用「把批次标为 revoked 并记录流水」，**不物理删除**：
     * 已消耗的字符不可能真正回滚，但剩余额度立即失效，且历史可审计。
     *
     * ⚠️ 冲正痕迹必须写独立字段（revoked_by / revoke_reason / revoked_at），
     * 不能复用 reviewed_by / review_reason / reviewed_at ——
     * 后者是「当初谁审核通过的凭据」，被冲正信息覆盖后审计链就断了
     *（第二批 A 收口第二节第 3 条：审核人/时间/原因完整记录）。
     *
     * 状态用独立的 'revoked'，不复用 'rejected'：
     * 「审核驳回」与「发完又冲正」是两个完全不同的业务事实，
     * 混用会让后台无法区分「从没发过」和「发过又收回」。
     */
    public static function revoke(int $rewardId, int $adminId, string $reason): array
    {
        if (trim($reason) === '') {
            throw new PeiyinException('REASON_REQUIRED', '冲正必须填写原因', 400);
        }
        // 同 review()：冲正是不可逆的收权操作，操作人必须可追溯
        if ($adminId <= 0) {
            throw new PeiyinException('ADMIN_REQUIRED', '冲正操作人无效，无法完成冲正', 403);
        }
        if (!Db::name('admin')->where('id', $adminId)->where('status', 'enable')->find()) {
            throw new PeiyinException('ADMIN_INVALID', '冲正操作人不存在或已禁用', 403);
        }

        $r = Db::name('peiyin_invite_reward')->where('id', $rewardId)->find();
        if (!$r) {
            throw new PeiyinException('REWARD_NOT_FOUND', '奖励记录不存在', 404);
        }
        if ((string)$r['status'] !== 'granted') {
            throw new PeiyinException('REWARD_STATE_INVALID', '只有已到账的奖励可以冲正', 409);
        }

        $ids = array_filter(array_map('intval', explode(',', (string)$r['grant_ids'])));
        foreach ($ids as $gid) {
            Db::name('peiyin_grant')->where('id', $gid)->update([
                'status' => 'revoked',
                'remark' => mb_substr('邀请奖励已冲正：' . $reason, 0, 250, 'UTF-8'),
            ]);
        }

        $now = date('Y-m-d H:i:s');
        Db::name('peiyin_invite_reward')->where('id', $rewardId)->update([
            'status'        => 'revoked',
            'revoked_by'    => $adminId,
            'revoke_reason' => mb_substr($reason, 0, 250, 'UTF-8'),
            'revoked_at'    => $now,
            'updated_at'    => $now,
        ]);

        Grants::logAdmin($adminId, 'invite_revoke', (int)$r['inviter_id'], 0,
            ['reward_id' => $rewardId, 'grant_ids' => $ids], $reason);

        return ['ok' => true];
    }

    /* =========================================================
     *  查询（前台）
     * ========================================================= */

    /** 邀请人视角的汇总 + 记录（全部来自服务端，前端不累计） */
    public static function overview(int $userId, int $page = 1, int $size = 20): array
    {
        $cfg = self::config();
        $win = self::windowOpen($cfg);

        $base = static fn () => Db::name('peiyin_invite_reward')->where('inviter_id', $userId);

        $counts = [
            'bound'   => Db::name('peiyin_invite_attr')->where('inviter_id', $userId)->where('status', 'bound')->count(),
            'granted' => (clone $base())->where('status', 'granted')->count(),
            'pending' => (clone $base())->whereIn('status', ['pending', 'approved'])->count(),
            'failed'  => (clone $base())->where('status', 'failed')->count(),
            'rejected' => (clone $base())->where('status', 'rejected')->count(),
        ];

        $sum = Db::name('peiyin_invite_reward')
            ->where('inviter_id', $userId)->where('status', 'granted')
            ->field('SUM(days) d, SUM(characters) c')->find();

        $quota = self::usedQuota($userId);

        $size = max(1, min(50, $size));
        $page = max(1, $page);
        $total = (clone $base())->count();
        $rows = (clone $base())
            ->order('id', 'desc')
            ->limit(($page - 1) * $size, $size)
            ->select()->toArray();

        $records = [];
        // V1.1：批量取关联礼包批次，读出礼包状态与激活后到期时间，
        // 不再用 char_expires_days 伪造一个「独立 30 天字符期」的到期日。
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
        foreach ($rows as $r) {
            $u = Db::name('user')->where('id', (int)$r['invitee_id'])->find();
            $g = null;
            foreach (explode(',', (string)$r['grant_ids']) as $gid) {
                if ((int)$gid > 0 && isset($grantMap[(int)$gid])) {
                    $g = $grantMap[(int)$gid];
                    break;
                }
            }
            $pkgState = $g ? InvitePackage::state($g) : '';
            $records[] = [
                'id'          => (string)$r['id'],
                // 只回脱敏手机号，绝不回完整号码/微信标识
                'phoneMasked' => $u ? Sessions::maskMobile((string)$u['mobile']) : '已注销',
                'joinedAt'    => $u ? date('c', (int)$u['join_time']) : null,
                'status'      => self::statusLabel((string)$r['status']),
                'statusCode'  => (string)$r['status'],
                // V1.1：礼包条款（整体一笔）
                'days'        => (int)$r['days'],
                'characters'  => (int)$r['characters'],
                'packageState'      => $pkgState,
                'packageStateLabel' => $pkgState ? (InvitePackage::STATE_LABEL[$pkgState] ?? $pkgState) : '',
                'grantedAt'   => $r['granted_at'] ? date('c', strtotime((string)$r['granted_at'])) : null,
                // 礼包激活后的到期时间；待启用（未激活）为 null
                'expiresAt'   => ($g && ($g['expires_at'] ?? null)) ? date('c', strtotime((string)$g['expires_at'])) : null,
                'note'        => self::publicNote((string)$r['status'], (string)$r['risk_reasons']),
            ];
        }

        return [
            // V1.1：enabled 反映独立总开关（InviteActivity），不再是配置版本自身的 enabled。
            // 二者已解耦：总开关才是「活动是否对外开启」的唯一权威。
            'enabled'  => InviteActivity::isOpen(),
            'window'   => $win,
            'code'     => $userId > 0 ? self::codeFor($userId) : '',
            'config'   => $cfg ? self::publicConfig($cfg) : null,
            'summary'  => [
                'invited'     => (int)$counts['bound'],
                'grantedCount' => (int)$counts['granted'],
                'pendingCount' => (int)$counts['pending'],
                'failedCount'  => (int)$counts['failed'],
                'rejectedCount' => (int)$counts['rejected'],
                'totalDays'   => (int)($sum['d'] ?? 0),
                'totalCharacters' => (int)($sum['c'] ?? 0),
                'todayUsed'   => (int)$quota['day'],
                'monthUsed'   => (int)$quota['month'],
                'dailyLimit'  => (int)($cfg['daily_limit'] ?? 0),
                'monthlyLimit' => (int)($cfg['monthly_limit'] ?? 0),
            ],
            'records'  => $records,
            'page'     => $page,
            'size'     => $size,
            'total'    => $total,
            // V1.1：当前用户拥有的邀请礼包（各状态），供「我的礼包」展示真实状态。
            // days 取自发放时快照 snapshot.package.days（首次启用确认弹窗要用的 X 天）。
            'packages' => $userId > 0 ? InvitePackage::listFor($userId) : [],
            // 礼包四态统计（待启用/使用中/已用尽/已过期），供紧凑成果栏展示。
            'packageStats' => $userId > 0 ? InvitePackage::statsFor($userId) : [
                'pending' => 0, 'active' => 0, 'exhausted' => 0, 'expired' => 0, 'total' => 0,
            ],
        ];
    }

    /**
     * 对外可见的配置（不含风控阈值等内部参数）
     *
     * ⚠️ 第三批 P0-1：`rules` 在这里**由服务端渲染后下发**，不再回原文。
     * 模板里的 {reward_days} 等变量按**本版本配置快照**求值，
     * 所以运营改数值 → 前台文案自动跟着变，不存在「文案与配置打架」。
     * 同时 `rulesTemplate` 也一并返回，仅供后台预览与排查，前台不展示原始变量。
     */
    public static function publicConfig(array $cfg): array
    {
        $rendered = InviteRules::render((string)($cfg['rules'] ?? ''), $cfg);

        return [
            'version'            => (int)$cfg['version'],
            'title'              => (string)$cfg['title'] !== '' ? (string)$cfg['title'] : '邀请好友，一起体验好声音',
            'subtitle'           => (string)$cfg['subtitle'],
            'rewardDays'         => (int)$cfg['reward_days'],
            'rewardCharacters'   => (int)$cfg['reward_characters'],
            'charExpiresDays'    => (int)$cfg['char_expires_days'],
            'packageKeepDays'    => (int)($cfg['package_keep_days'] ?? 30),
            'dailyLimit'         => (int)$cfg['daily_limit'],
            'monthlyLimit'       => (int)$cfg['monthly_limit'],
            'shareDesc'          => (string)$cfg['share_desc'],
            'shareCover'         => (string)$cfg['share_cover'],
            // 渲染后的最终文案。历史纯文本规则里没有占位符，渲染结果等于原文，
            // 因此升级模板不会改变旧版本对用户的承诺（不追溯）。
            'rules'              => $rendered,
            'startsAt'           => $cfg['starts_at'] ? date('c', strtotime((string)$cfg['starts_at'])) : null,
            'endsAt'             => $cfg['ends_at'] ? date('c', strtotime((string)$cfg['ends_at'])) : null,
            'channels'           => [
                'pc' => (int)$cfg['channel_pc'] === 1,
                'h5' => (int)$cfg['channel_h5'] === 1,
                'mp' => (int)$cfg['channel_mp'] === 1,
            ],
        ];
    }

    public static function statusLabel(string $s): string
    {
        return match ($s) {
            'pending'  => '待审核',
            'approved' => '待发放',
            'granted'  => '已到账',
            'rejected' => '未通过',
            'revoked'  => '已撤销',
            'failed'   => '发放失败',
            default    => '未知',
        };
    }

    /** 给用户看的说明：内部风控码不外露具体规则 */
    private static function publicNote(string $status, string $risk): string
    {
        if ($status === 'rejected') {
            if (str_contains($risk, 'daily_limit')) return '已达今日奖励上限';
            if (str_contains($risk, 'monthly_limit')) return '已达本月奖励上限';
            if (str_contains($risk, 'activity_')) return '活动已结束或未开始';
            return '未通过风控审核';
        }
        if ($status === 'pending') return '正在审核，审核通过后自动到账';
        if ($status === 'revoked') return '该奖励已撤销，如有疑问请联系客服';
        if ($status === 'failed') return '发放失败，客服会尽快处理';
        return '';
    }
}
