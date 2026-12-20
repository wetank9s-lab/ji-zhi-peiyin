<?php

use think\migration\Migrator;

/**
 * 第三批 P0-2：邀请活动独立总开关 + 启停审计
 *
 * 为什么不能复用 `peiyin_invite_config.enabled`
 * ─────────────────────────────────────────────────────────────
 * `enabled` 是**配置版本自己的字段**，改它就得存一个新版本。
 * 这带来两个真实风险：
 *
 *   1. `restoreConfig()` 恢复历史版本时会把那个版本的 enabled 一起带过来。
 *      v24/v25/v26 都是 enabled=1 的历史行 —— 运营点一下「恢复」，
 *      活动就被顺带打开了，而操作人以为自己只是在「回滚数值」。
 *   2. 活动开关和奖励数值绑在同一条记录上，没法做到
 *      「保持关闭、但先改好数值备着」这种正常运营节奏。
 *
 * 所以把「活动是否对外开启」独立成一张单行状态表：
 *   - 与配置版本完全解耦，恢复任何历史版本都不会触碰它；
 *   - 开启必须是一次**独立的授权调用**，带前置校验与二次确认文案；
 *   - 每次状态变化都写一条审计行（谁、何时、从什么到什么、为什么）。
 *
 * 语义区分（任务书第三节）
 * ─────────────────────────────────────────────────────────────
 *   status = 'open'    → 正常接受新归因与结算
 *   status = 'closed'  → **停止接受新的邀请归因**；
 *                        但关闭前已建立的合法归因（attr.status='bound'）
 *                        仍按该 attr 锁定的 config_id 继续结算，不追溯取消。
 *   status = 'paused'  → 同 closed，用于「临时中止」，语义更明确。
 *
 * 这个区分是硬要求：「不能简单关闭活动就取消已经产生的合法奖励承诺」。
 * 实现上体现为 settle() 只在**新归因**上拦窗口，对已 bound 的 attr 不拦。
 */
class PeiyinInviteActivitySwitch extends Migrator
{
    public function up()
    {
        if (!$this->hasTable('peiyin_invite_activity')) {
            /*
             * ⚠️ 踩坑记录：不要既写 table(['primary_key'=>'id']) 又给列加 identity。
             * Phinx 的 create() 会按 primary_key 自动补一列 id，
             * 再 addColumn('id', ...) 就撞成 "Duplicate column name 'id'"（实测两次）。
             * 正确写法：让 create() 自动建自增主键，不要再手动 addColumn('id')。
             */
            $this->table('peiyin_invite_activity', [
                'engine'      => 'InnoDB',
                'comment'     => '邀请活动总开关（单行，与配置版本解耦）',
                'id'          => 'id',
                'primary_key' => 'id',
            ])
                ->addColumn('status', 'string', [
                    'limit'   => 16,
                    'default' => 'closed',
                    'null'    => false,
                    'comment' => 'open / closed / paused',
                ])
                ->addColumn('reason', 'string', [
                    'limit'   => 255,
                    'default' => '',
                    'null'    => false,
                    'comment' => '最近一次状态变化原因',
                ])
                ->addColumn('operator_id', 'integer', [
                    'limit'   => 11,
                    'signed'  => false,
                    'default' => 0,
                    'null'    => false,
                    'comment' => '最近一次操作的管理员 id',
                ])
                ->addColumn('changed_at', 'datetime', [
                    'null'    => true,
                    'default' => null,
                    'comment' => '最近一次状态变化时间',
                ])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->create();
            echo "peiyin_invite_activity 已创建\n";
        } else {
            echo "peiyin_invite_activity 已存在，跳过\n";
        }

        // 审计表：只追加，不更新不删除
        if (!$this->hasTable('peiyin_invite_activity_log')) {
            $this->table('peiyin_invite_activity_log', [
                'engine'      => 'InnoDB',
                'comment'     => '邀请活动启停审计（append-only）',
                'id'          => 'id',
                'primary_key' => 'id',
            ])
                ->addColumn('from_status', 'string', ['limit' => 16, 'default' => '', 'null' => false])
                ->addColumn('to_status', 'string', ['limit' => 16, 'default' => '', 'null' => false])
                ->addColumn('operator_id', 'integer', ['limit' => 11, 'signed' => false, 'default' => 0, 'null' => false])
                ->addColumn('operator_name', 'string', ['limit' => 64, 'default' => '', 'null' => false])
                ->addColumn('reason', 'string', ['limit' => 255, 'default' => '', 'null' => false])
                ->addColumn('config_version', 'integer', ['limit' => 11, 'default' => 0, 'null' => false, 'comment' => '操作时生效配置版本'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['created_at'], ['name' => 'idx_created'])
                ->create();
            echo "peiyin_invite_activity_log 已创建\n";
        } else {
            echo "peiyin_invite_activity_log 已存在，跳过\n";
        }

        // 初始化单行状态：默认 closed。
        // ⚠️ 这是「默认关闭」的落地实现 —— 新建库、迁移后都必须是关闭态，
        // 不能因为某个版本的 enabled=1 就默认打开。
        $row = \think\facade\Db::name('peiyin_invite_activity')->where('id', 1)->find();
        if (!$row) {
            \think\facade\Db::name('peiyin_invite_activity')->insert([
                'id'          => 1,
                'status'      => 'closed',
                'reason'      => '初始状态：默认关闭',
                'operator_id' => 0,
                'changed_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
            echo "peiyin_invite_activity 初始化为 closed\n";
        } else {
            echo "peiyin_invite_activity 已存在状态行，保持原值：" . $row['status'] . "\n";
        }
    }

    public function down()
    {
        if ($this->hasTable('peiyin_invite_activity_log')) {
            $this->table('peiyin_invite_activity_log')->drop()->update();
        }
        if ($this->hasTable('peiyin_invite_activity')) {
            $this->table('peiyin_invite_activity')->drop()->update();
        }
    }
}
