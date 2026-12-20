<?php

use think\migration\Migrator;

/**
 * 音色标签：一张标签表 + 一张音色↔标签关联表（多对多）。
 *
 * 与旧的「分类 + 自由文本标签」的关系：
 * - 旧的 `peiyin_voice_category` 与 `peiyin_voice.category_id` 先保留（不删表、不清数据），
 *   本轮起不再参与前台展示与筛选；数据迁移由 `php think peiyin:voice-tag-migrate` 完成；
 * - 旧的 `peiyin_voice.tags` 自由文本保留原值，只在迁移时把「与预置标签完全同名」的项转成关联，
 *   其余值原样留在旧字段，不删除、不猜测归类、不自动建标签。
 *
 * 标签只做浏览与推荐辅助，不影响上架、授权、账号、资源版本、验证与合成参数。
 */
class PeiyinVoiceTag extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_voice_tag')) {
            $this->table('peiyin_voice_tag', ['comment' => '音色标签'])
                ->addColumn('name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '标签名称'])
                ->addColumn('sort', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '排序（大的靠前）'])
                ->addColumn('status', 'integer', ['limit' => 1, 'null' => false, 'default' => 1, 'comment' => '1 启用 / 0 停用'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addColumn('updated_at', 'datetime', ['null' => true])
                ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
                ->addIndex(['name'], ['unique' => true, 'name' => 'uk_name'])
                ->create();
        }

        if (!$this->hasTable('peiyin_voice_tag_rel')) {
            $this->table('peiyin_voice_tag_rel', ['comment' => '音色↔标签关联'])
                ->addColumn('voice_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '音色 id'])
                ->addColumn('tag_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '标签 id'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addIndex(['voice_id', 'tag_id'], ['unique' => true, 'name' => 'uk_voice_tag'])
                ->addIndex(['tag_id'], ['name' => 'idx_tag'])
                ->create();
        }

        // 预置三个标签：只补缺失，不覆盖运营后续改名/排序/停用；不绑定任何真实音色
        if ($this->hasTable('peiyin_voice_tag')) {
            $now = date('Y-m-d H:i:s');
            foreach (['推荐' => 100, '男声' => 90, '女声' => 80] as $name => $sort) {
                $exist = $this->fetchRow("SELECT id FROM `ba_peiyin_voice_tag` WHERE name = '{$name}' LIMIT 1");
                if ($exist) {
                    continue;
                }
                $this->execute(
                    "INSERT INTO `ba_peiyin_voice_tag` (name, sort, status, created_at, updated_at) "
                    . "VALUES ('{$name}', {$sort}, 1, '{$now}', '{$now}')"
                );
            }
        }
    }
}
