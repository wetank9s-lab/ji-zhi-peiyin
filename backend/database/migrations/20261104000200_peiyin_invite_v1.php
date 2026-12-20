<?php

use think\migration\Migrator;

/**
 * 邀请奖励系统（第九轮 V1.0 第一阶段）
 *
 * 背景（见审计结论）：前端 `src/pages/invite/index.vue` 早已写好并调用
 * `GET /v1/invitations`，但**后端从未实现**，该接口一直 404，
 * 页面在生产永远显示「活动暂未开放」。`ba_peiyin_grant.source` 的列注释
 * 里也早已写着 `invite`，只是从未使用过。
 *
 * 本迁移只建「邀请」所需的表，**不改动任何既有表结构**：
 *   - ba_user / ba_peiyin_grant / ba_peiyin_subscription / ba_peiyin_plan
 *     一行一列都不动，会员与额度体系的现有语义完全保留。
 *   - 邀请奖励的「字符」复用 ba_peiyin_grant（source='invite'），
 *     靠 issue_key 唯一索引天然幂等；「天数」用同一批次的
 *     starts_at/expires_at 表达，由 Membership::summary 作为「加成」参与
 *     到期时间计算（不参与会员等级判定）。
 *
 * 四张表：
 *   peiyin_invite_code   邀请码（每用户一条，随机不可猜）
 *   peiyin_invite_attr   归因（点击时 pending，注册时绑定，一被邀请人仅一条）
 *   peiyin_invite_reward 奖励结算单（状态机 + 风控结论 + 版本快照）
 *   peiyin_invite_config 活动配置版本（不可变，改配置=新增版本）
 *
 * 设计要点（对应任务书第七节反作弊）：
 *   1. 一个被邀请账号只能有一条有效归属 —— uk_invitee 唯一索引兜底
 *   2. 邀请关系不得指向自己 —— 服务层强校验，DB 层用 CHECK 不可靠，靠代码
 *   3. 一个邀请人一次结算只有一条奖励 —— uk_attr 唯一索引兜底
 *   4. 配置版本不可变，已承诺的奖励按快照结算，不追改
 */
class PeiyinInviteV1 extends Migrator
{
    /**
     * 注意：这里用 up()/down() 而不是 change()。
     * think-migration 在 change() 与 up()/down() 共存时会输出
     * 「Ignoring up() and down()」并**忽略 down()**，
     * 导致 down() 里写的回滚逻辑完全不生效——建表迁移必须能回滚，
     * 所以这里显式只用 up()/down() 这一对。
     */
    public function up(): void
    {
        /* ---------------- 1. 邀请码 ---------------- */
        // 每用户一条，码本身随机不可预测（不是 user_id 的编码），
        // 由服务端生成并唯一索引保证不重复。
        if (!$this->hasTable('peiyin_invite_code')) {
            $this->table('peiyin_invite_code', [
                'engine'  => 'InnoDB',
                'comment' => '邀请码（每用户一条）',
            ])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '归属用户'])
                ->addColumn('code', 'string', ['limit' => 16, 'default' => '', 'comment' => '邀请码（大写字母数字，去掉易混字符）'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'active', 'comment' => 'active/disabled'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['user_id'], ['unique' => true, 'name' => 'uk_user'])
                ->addIndex(['code'], ['unique' => true, 'name' => 'uk_code'])
                ->create();
        }

        /* ---------------- 2. 邀请归因 ---------------- */
        // 点击链接时写一条 pending（带 7 天有效期），注册时绑定为 bound。
        // 一个被邀请人只能有一条记录：uk_invitee 唯一索引兜底「重复注册/多码争抢」。
        if (!$this->hasTable('peiyin_invite_attr')) {
            $this->table('peiyin_invite_attr', [
                'engine'  => 'InnoDB',
                'comment' => '邀请归因（一被邀请人仅一条）',
            ])
                ->addColumn('inviter_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '邀请人用户ID'])
                // ⚠️ 必须 NULL 而非 0：uk_invitee 唯一索引对 0 也生效，
                // 若用默认 0，全局只能存在一条 pending（未注册）归因，第二条必撞键。
                // MySQL 唯一索引允许多个 NULL，从而实现「一个真实被邀请人仅一条归属」。
                ->addColumn('invitee_id', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '被邀请人用户ID，NULL=尚未注册'])
                ->addColumn('code', 'string', ['limit' => 16, 'default' => '', 'comment' => '落地时使用的邀请码'])
                ->addColumn('visitor_key', 'string', ['limit' => 64, 'default' => '', 'comment' => '未注册访客标识（匿名指纹，不含个人信息）'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'pending', 'comment' => 'pending/bound/rejected/expired'])
                ->addColumn('channel', 'string', ['limit' => 16, 'default' => 'h5', 'comment' => '来源渠道 pc/h5/mp'])
                ->addColumn('ip', 'string', ['limit' => 50, 'default' => '', 'comment' => '点击时 IP（风控信号，不单独封禁）'])
                ->addColumn('ua_hash', 'string', ['limit' => 64, 'default' => '', 'comment' => 'UA 哈希（风控信号）'])
                ->addColumn('config_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '绑定时生效的活动配置版本'])
                ->addColumn('expires_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '归属有效期（点击 +7 天）'])
                ->addColumn('bound_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '绑定时间'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['invitee_id'], ['unique' => true, 'name' => 'uk_invitee'])
                ->addIndex(['inviter_id', 'status'], ['name' => 'idx_inviter'])
                ->addIndex(['visitor_key'], ['name' => 'idx_visitor'])
                ->create();
        }

        /* ---------------- 3. 奖励结算单 ---------------- */
        // 与 peiyin_grant 分表：grant 记「发了什么权益」，本表记「为什么发、审核结论」。
        // uk_attr 保证一条归因只结算一次（并发/重试幂等）。
        if (!$this->hasTable('peiyin_invite_reward')) {
            $this->table('peiyin_invite_reward', [
                'engine'  => 'InnoDB',
                'comment' => '邀请奖励结算单',
            ])
                ->addColumn('attr_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '归因ID'])
                ->addColumn('inviter_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '邀请人'])
                ->addColumn('invitee_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '被邀请人'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'pending', 'comment' => 'pending/approved/granted/rejected/failed'])
                ->addColumn('risk_level', 'string', ['limit' => 16, 'default' => 'low', 'comment' => 'low/medium/high（低风险自动放行）'])
                ->addColumn('risk_reasons', 'string', ['limit' => 255, 'default' => '', 'comment' => '命中规则，逗号分隔'])
                ->addColumn('days', 'integer', ['default' => 0, 'comment' => '本次奖励会员天数（快照）'])
                ->addColumn('characters', 'integer', ['default' => 0, 'comment' => '本次奖励字符（快照）'])
                ->addColumn('char_expires_days', 'integer', ['default' => 0, 'comment' => '字符有效期天数（快照）'])
                ->addColumn('config_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '结算所用配置版本'])
                ->addColumn('grant_ids', 'string', ['limit' => 128, 'default' => '', 'comment' => '实际产生的 grant 批次ID，逗号分隔'])
                ->addColumn('error', 'string', ['limit' => 255, 'default' => '', 'comment' => '失败原因'])
                ->addColumn('reviewed_by', 'integer', ['signed' => false, 'default' => 0, 'comment' => '审核管理员ID'])
                ->addColumn('review_reason', 'string', ['limit' => 255, 'default' => '', 'comment' => '审核说明'])
                ->addColumn('reviewed_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('granted_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['attr_id'], ['unique' => true, 'name' => 'uk_attr'])
                ->addIndex(['inviter_id', 'status'], ['name' => 'idx_inviter'])
                ->addIndex(['status', 'created_at'], ['name' => 'idx_status'])
                ->create();
        }

        /* ---------------- 4. 活动配置版本 ---------------- */
        // 不可变：每次保存=插入新行并递增 version，历史行永不修改。
        // 已结算的奖励保存 config_id，按快照结算，不追溯削减。
        if (!$this->hasTable('peiyin_invite_config')) {
            $this->table('peiyin_invite_config', [
                'engine'  => 'InnoDB',
                'comment' => '邀请活动配置（版本不可变）',
            ])
                ->addColumn('version', 'integer', ['default' => 1, 'comment' => '版本号，递增'])
                ->addColumn('enabled', 'integer', ['limit' => 1, 'default' => 0, 'comment' => '活动启停'])
                ->addColumn('starts_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '活动开始，空=立即'])
                ->addColumn('ends_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '活动结束，空=不限'])
                ->addColumn('reward_days', 'integer', ['default' => 3, 'comment' => '奖励会员天数'])
                ->addColumn('reward_characters', 'integer', ['default' => 1000, 'comment' => '奖励字符'])
                ->addColumn('char_expires_days', 'integer', ['default' => 30, 'comment' => '奖励字符有效期天数'])
                ->addColumn('daily_limit', 'integer', ['default' => 3, 'comment' => '每人每日可奖励人数，0=不限'])
                ->addColumn('monthly_limit', 'integer', ['default' => 10, 'comment' => '每人每月可奖励人数，0=不限'])
                ->addColumn('attr_ttl_days', 'integer', ['default' => 7, 'comment' => '邀请归属有效期天数'])
                ->addColumn('invitee_bonus', 'integer', ['limit' => 1, 'default' => 0, 'comment' => '被邀请人是否额外奖励，默认关'])
                ->addColumn('invitee_days', 'integer', ['default' => 0, 'comment' => '被邀请人奖励天数'])
                ->addColumn('invitee_characters', 'integer', ['default' => 0, 'comment' => '被邀请人奖励字符'])
                ->addColumn('title', 'string', ['limit' => 100, 'default' => '', 'comment' => '活动标题'])
                ->addColumn('subtitle', 'string', ['limit' => 255, 'default' => '', 'comment' => '活动副标题'])
                ->addColumn('share_desc', 'string', ['limit' => 255, 'default' => '', 'comment' => '分享文案'])
                ->addColumn('share_cover', 'string', ['limit' => 255, 'default' => '', 'comment' => '分享封面 URL'])
                ->addColumn('channel_pc', 'integer', ['limit' => 1, 'default' => 1, 'comment' => 'PC 渠道开放'])
                ->addColumn('channel_h5', 'integer', ['limit' => 1, 'default' => 1, 'comment' => 'H5 渠道开放'])
                ->addColumn('channel_mp', 'integer', ['limit' => 1, 'default' => 0, 'comment' => '小程序渠道开放（须合规审核）'])
                ->addColumn('rules', 'text', ['null' => true, 'default' => null, 'comment' => '活动规则正文'])
                ->addColumn('risk_auto_approve', 'integer', ['limit' => 1, 'default' => 1, 'comment' => '低风险是否自动放行'])
                ->addColumn('risk_manual_level', 'string', ['limit' => 16, 'default' => 'medium', 'comment' => '达到该等级转人工'])
                ->addColumn('created_by', 'integer', ['signed' => false, 'default' => 0, 'comment' => '操作管理员'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['version'], ['unique' => true, 'name' => 'uk_version'])
                ->addIndex(['enabled'], ['name' => 'idx_enabled'])
                ->create();
        }
    }

    /**
     * 回滚：只删本轮新建的四张表。
     * 不 touch 任何既有表，因此会员、额度、订单、音色、标签全部不受影响。
     * 注意：已发放的 invite 批次仍在 peiyin_grant 里（source='invite'），
     * 删表后这些批次会退化为「来源未知的可用额度」，权益不会凭空消失。
     */
    public function down(): void
    {
        foreach (['peiyin_invite_reward', 'peiyin_invite_attr', 'peiyin_invite_code', 'peiyin_invite_config'] as $t) {
            if ($this->hasTable($t)) {
                $this->table($t)->drop()->save();
            }
        }
    }
}
