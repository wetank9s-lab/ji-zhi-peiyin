<?php

use think\migration\Migrator;

/**
 * 会员活动（折扣活动）。
 *
 * 折扣存「折」：discount=5 表示按原价 50% 计算（运营直接填 5，不填 0.5）。
 * 同一时间只支持一个启用/预约中的活动：不做叠加、优先级、优惠券。
 * scope=all 表示「全部在售套餐」，包括活动创建之后新上架的套餐。
 */
class PeiyinS3Campaign extends Migrator
{
    public function change(): void
    {
        if ($this->hasTable('peiyin_campaign')) {
            return;
        }

        $this->table('peiyin_campaign')
            ->addColumn('name', 'string', ['limit' => 50, 'null' => false, 'default' => '', 'comment' => '活动名称（仅文案）'])
            ->addColumn('enabled', 'integer', ['limit' => 1, 'null' => false, 'default' => 1, 'comment' => '启用/停用'])
            ->addColumn('discount', 'decimal', ['precision' => 3, 'scale' => 1, 'null' => false, 'default' => 10, 'comment' => '折扣（折）：5 表示原价 50%'])
            ->addColumn('scope', 'string', ['limit' => 12, 'null' => false, 'default' => 'all', 'comment' => 'all=全部在售套餐，plans=指定套餐'])
            ->addColumn('plan_ids', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '指定套餐 id，逗号分隔'])
            ->addColumn('audience', 'string', ['limit' => 20, 'null' => false, 'default' => 'first_paid', 'comment' => '适用人群'])
            ->addColumn('starts_at', 'datetime', ['null' => true, 'comment' => '开始时间（北京时间），空=立即'])
            ->addColumn('ends_at', 'datetime', ['null' => true, 'comment' => '结束时间，空=手动结束'])
            ->addColumn('remark', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'datetime', ['null' => true])
            ->addColumn('updated_at', 'datetime', ['null' => true])
            ->addIndex(['enabled'], ['name' => 'idx_enabled'])
            ->create();
    }
}
