<?php

use think\migration\Migrator;

/**
 * 背景音乐：分类表 + 音乐库表 + 用户上传素材表 + 任务快照字段。
 *
 * 三个表的分工（刻意不合并）：
 * - `peiyin_music_category`：后台维护的分类（名称/排序/启用），「全部」是前端固定入口，不入表；
 * - `peiyin_music`：官方音乐库，一行 = 一个**版本**。替换文件不覆盖原行，
 *   而是把旧行置为停用并新插一行（`version` +1、`origin_id` 指向首版），
 *   这样在途任务快照引用的 `storage_key` 永远不会被别人覆盖；
 * - `peiyin_music_upload`：用户自己上传的 MP3。私有，仅本人可引用，
 *   不进入公共库；`status` 记录 待校验/可用/校验失败/已清理。
 *
 * 任务侧只加引用与快照字段，不改任何既有列，不改上游音色/账号/资源版本相关字段。
 */
class PeiyinBgMusic extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_music_category')) {
            $this->table('peiyin_music_category', ['comment' => '背景音乐分类'])
                ->addColumn('name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '分类名称'])
                ->addColumn('sort', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '排序（大的靠前）'])
                ->addColumn('status', 'integer', ['limit' => 1, 'null' => false, 'default' => 1, 'comment' => '1 启用 / 0 停用'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addColumn('updated_at', 'datetime', ['null' => true])
                ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
                ->addIndex(['name'], ['unique' => true, 'name' => 'uk_name'])
                ->create();
        }

        // 官方音乐库：一行一个版本
        if (!$this->hasTable('peiyin_music')) {
            $this->table('peiyin_music', ['comment' => '背景音乐库（一行一个版本）'])
                ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '音乐名称'])
                ->addColumn('category_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '分类 id；0 表示未分类（仍出现在「全部」）'])
                // 版本线：origin_id 指向首版 id；同一 origin_id 下 version 最大的启用行是当前版本
                ->addColumn('origin_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '首版 id；首版自身为 0'])
                ->addColumn('version', 'integer', ['limit' => 11, 'null' => false, 'default' => 1, 'comment' => '版本号，替换文件时 +1'])
                ->addColumn('storage_key', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => '私有存储对象键'])
                ->addColumn('size', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '字节数（服务端读取）'])
                ->addColumn('duration_ms', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '时长毫秒（服务端读取）'])
                ->addColumn('mime', 'string', ['limit' => 40, 'null' => false, 'default' => 'audio/mpeg', 'comment' => 'MIME'])
                ->addColumn('sort', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '排序（大的靠前）'])
                ->addColumn('status', 'integer', ['limit' => 1, 'null' => false, 'default' => 1, 'comment' => '1 启用 / 0 停用'])
                // 仅后台可见：授权来源与备注，不对前台输出
                ->addColumn('license_source', 'string', ['limit' => 120, 'null' => false, 'default' => '', 'comment' => '授权来源（仅后台）'])
                ->addColumn('license_note', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '授权备注（仅后台）'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addColumn('updated_at', 'datetime', ['null' => true])
                ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
                ->addIndex(['category_id', 'status'], ['name' => 'idx_cat_status'])
                ->addIndex(['origin_id'], ['name' => 'idx_origin'])
                ->create();
        }

        // 用户上传：私有，不进公共库
        if (!$this->hasTable('peiyin_music_upload')) {
            $this->table('peiyin_music_upload', ['comment' => '用户上传的背景音乐（私有）'])
                ->addColumn('user_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '上传者'])
                ->addColumn('storage_key', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => '私有存储对象键'])
                ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '展示名称（服务端生成，不用原文件名）'])
                ->addColumn('original_name', 'string', ['limit' => 120, 'null' => false, 'default' => '', 'comment' => '原文件名（仅诊断用，不参与路径）'])
                ->addColumn('size', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '字节数'])
                ->addColumn('duration_ms', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '时长毫秒'])
                ->addColumn('mime', 'string', ['limit' => 40, 'null' => false, 'default' => 'audio/mpeg', 'comment' => 'MIME'])
                // pending 落盘校验中 / ready 可用 / invalid 校验失败 / deleted 已清理
                ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending', 'comment' => 'pending/ready/invalid/deleted'])
                ->addColumn('error_message', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '校验失败原因（仅后台）'])
                ->addColumn('last_used_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次被任务引用时间'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addColumn('updated_at', 'datetime', ['null' => true])
                ->addIndex(['user_id', 'status'], ['name' => 'idx_user_status'])
                ->addIndex(['status', 'created_at'], ['name' => 'idx_status_created'])
                ->create();
        }

        // 任务侧：引用 + 快照。既有列一个不动。
        if ($this->hasTable('peiyin_task')) {
            $table = $this->table('peiyin_task');
            if (!$table->hasColumn('music_source')) {
                $table->addColumn('music_source', 'string', ['limit' => 16, 'null' => false, 'default' => 'none', 'comment' => 'none/library/upload', 'after' => 'config_snapshot'])->update();
            }
            if (!$table->hasColumn('music_snapshot')) {
                $table->addColumn('music_snapshot', 'text', ['null' => true, 'default' => null, 'comment' => '背景音乐快照 JSON', 'after' => 'music_source'])->update();
            }
            // 人声中间结果：混音失败后恢复时复用它，绝不重新调用收费语音接口
            if (!$table->hasColumn('voice_intermediate_key')) {
                $table->addColumn('voice_intermediate_key', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => '人声中间结果对象键', 'after' => 'music_snapshot'])->update();
            }
            if (!$table->hasColumn('voice_intermediate_at')) {
                $table->addColumn('voice_intermediate_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '人声中间结果写入时间（清理依据）', 'after' => 'voice_intermediate_key'])->update();
            }
            if (!$table->hasColumn('mix_params_json')) {
                $table->addColumn('mix_params_json', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '实际使用的混音参数 JSON（可追溯）', 'after' => 'voice_intermediate_at'])->update();
            }
        }

        // 作品侧：记录成品是否含背景音乐（不改任何计费/字符/标题字段）
        if ($this->hasTable('peiyin_work')) {
            $table = $this->table('peiyin_work');
            if (!$table->hasColumn('music_name')) {
                $table->addColumn('music_name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '背景音乐名称（无音乐为空）', 'after' => 'mime'])->update();
            }
            if (!$table->hasColumn('music_volume')) {
                $table->addColumn('music_volume', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '背景音乐音量档位 1-5；0 表示无音乐', 'after' => 'music_name'])->update();
            }
        }
    }
}
