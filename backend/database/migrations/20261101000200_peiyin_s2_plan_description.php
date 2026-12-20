<?php

use think\migration\Migrator;

/**
 * S2 补充：正式套餐增加展示说明字段；状态语义扩展为 0下架 / 1上架 / 2草稿。
 * status 是 int，新增取值不需要改类型。
 */
class PeiyinS2PlanDescription extends Migrator
{
    public function change(): void
    {
        if ($this->hasTable('peiyin_plan') && !$this->table('peiyin_plan')->hasColumn('description')) {
            $this->table('peiyin_plan')
                ->addColumn('description', 'string', ['limit' => 255, 'default' => '', 'comment' => '展示说明'])
                ->update();
        }
    }
}
