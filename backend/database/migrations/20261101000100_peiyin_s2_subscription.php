<?php

use think\migration\Migrator;

/**
 * S2 补充：正式会员订阅（周期发放的锚点与期数）。
 * 单独建表是为了让「当前第几期」「一共几期」可查询，而不是塞进 JSON 里。
 */
class PeiyinS2Subscription extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_subscription')) {
            $this->table('peiyin_subscription', ['comment' => '正式会员订阅（周期发放锚点）', 'row_format' => 'DYNAMIC'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '用户ID'])
                ->addColumn('plan_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '套餐ID'])
                ->addColumn('anchor_at', 'datetime', ['comment' => '原始生效日（锚点，周期一律由它推算）'])
                ->addColumn('periods', 'integer', ['signed' => false, 'default' => 1, 'comment' => '总期数（=套餐月数）'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'active', 'comment' => 'active/finished/cancelled'])
                ->addColumn('snapshot_json', 'text', ['null' => true, 'default' => null, 'comment' => '发放时的套餐规则快照'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['user_id', 'plan_id', 'anchor_at'], ['unique' => true, 'name' => 'uk_user_plan_anchor'])
                ->addIndex(['status'], ['name' => 'idx_status'])
                ->create();
        }

        if ($this->hasTable('peiyin_grant') && !$this->table('peiyin_grant')->hasColumn('subscription_id')) {
            $this->table('peiyin_grant')
                ->addColumn('subscription_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '订阅ID（正式会员周期发放）'])
                ->addIndex(['subscription_id'], ['name' => 'idx_subscription'])
                ->update();
        }
    }
}
