<?php

use think\migration\Migrator;

/**
 * 音色分类：后台可维护名称 / 排序 / 启用状态；音色挂一个主分类。
 *
 * - 不预置任何分类，也不改现有音色的分类归属（未分类的音色只出现在「全部」）；
 * - 分类只是浏览辅助，不影响音色可用性、账号、上游 ID、资源版本与验证状态。
 */
class PeiyinVoiceCategory extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_voice_category')) {
            $this->table('peiyin_voice_category', ['comment' => '音色分类'])
                ->addColumn('name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '分类名称'])
                ->addColumn('sort', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '排序（大的靠前）'])
                ->addColumn('status', 'integer', ['limit' => 1, 'null' => false, 'default' => 1, 'comment' => '1 启用 / 0 停用'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addColumn('updated_at', 'datetime', ['null' => true])
                ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
                ->create();
        }

        if ($this->hasTable('peiyin_voice')) {
            $fields = $this->fetchAll("SHOW COLUMNS FROM `ba_peiyin_voice` LIKE 'category_id'");
            if ($fields === []) {
                $this->execute("ALTER TABLE `ba_peiyin_voice` ADD COLUMN `category_id` INT NOT NULL DEFAULT 0 COMMENT '主分类 id（0=未分类）' AFTER `tags`");
                $this->execute("ALTER TABLE `ba_peiyin_voice` ADD INDEX `idx_category` (`category_id`)");
            }
        }
    }
}
