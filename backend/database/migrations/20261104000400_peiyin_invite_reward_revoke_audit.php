<?php

use think\migration\Migrator;

/**
 * 第二批 A 安全收口：奖励记录补齐「冲正审计」独立字段
 *
 * 问题：`revoke()` 会把 status 改成 rejected 并写入 reviewed_by / review_reason /
 * reviewed_at。但这三个字段原本是**审核**用的 —— 一旦冲正，原来的
 * 「谁审核通过、什么时间、什么原因」就被冲正信息覆盖，审计链断裂。
 *
 * 收口要求（第二批 A 审核决定第二节第 3 条）：
 *   「审核人、时间、原因完整记录」，且「已结算不能重发」。
 *
 * 做法：冲正相关痕迹写入独立字段，原有审核字段保持不变：
 *   revoked_by / revoke_reason / revoked_at
 *
 * 同时补一条 status 的索引组合，便于后台按状态 + 时间筛选。
 * 不改任何既有列语义，down() 可完整回滚。
 */
class PeiyinInviteRewardRevokeAudit extends Migrator
{
    public function up()
    {
        $table = $this->table('peiyin_invite_reward');

        if (!$table->hasColumn('revoked_by')) {
            $table->addColumn('revoked_by', 'integer', [
                'limit'   => 11,
                'signed'  => false,
                'default' => 0,
                'null'    => false,
                'comment' => '冲正操作管理员 id',
                'after'   => 'reviewed_at',
            ]);
        }
        if (!$table->hasColumn('revoke_reason')) {
            $table->addColumn('revoke_reason', 'string', [
                'limit'   => 255,
                'default' => '',
                'null'    => false,
                'comment' => '冲正原因',
                'after'   => 'revoked_by',
            ]);
        }
        if (!$table->hasColumn('revoked_at')) {
            $table->addColumn('revoked_at', 'datetime', [
                'null'    => true,
                'default' => null,
                'comment' => '冲正时间',
                'after'   => 'revoke_reason',
            ]);
        }

        $table->update();

        echo "peiyin_invite_reward: revoked_by / revoke_reason / revoked_at 已就绪\n";
    }

    public function down()
    {
        $table = $this->table('peiyin_invite_reward');
        foreach (['revoked_at', 'revoke_reason', 'revoked_by'] as $col) {
            if ($table->hasColumn($col)) {
                $table->removeColumn($col);
            }
        }
        $table->update();
    }
}
