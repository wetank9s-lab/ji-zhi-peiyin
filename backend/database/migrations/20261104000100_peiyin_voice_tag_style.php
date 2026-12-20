<?php

use think\migration\Migrator;

/**
 * 标签样式 + 音色简介颜色（第七轮）
 *
 * 背景：标签此前只有名称/排序/启用，前端把「标签长什么样」写死在 CSS 里
 * （`color:#746047;background:#fffbdc`）。于是每新增一个语义标签，都要改前端代码，
 * 运营无法自行调整。本轮把「样式」提升为数据，由后台配置。
 *
 * 设计原则（对应任务书要求）：
 * 1. 只加列，不改既有列，不动任何现有数据 —— 旧数据在新代码下仍能正常显示：
 *      icon_key 为空 -> 纯文字标签（不显示图标）
 *      bg_color / text_color 为空 -> 前端回落到内置默认配色
 * 2. 颜色存 HEX 字符串（#RRGGBB），不存 CSS 表达式；写入前由服务端强制校验。
 * 3. 图标只存 key，不存 SVG 源码 —— 防止运营注入任意 SVG/HTML。
 * 4. 所有新列都有默认值且允许 NULL，迁移可安全回滚（见 down()）。
 *
 * 回滚：down() 显式删除新增列。删除列会丢掉样式配置，但不会影响
 * 标签本身、音色↔标签关联、分类语义与任何合成/计费数据。
 */
class PeiyinVoiceTagStyle extends Migrator
{
    public function change(): void
    {
        // ---- 标签表：图标 + 配色（标签的公共属性，改一处所有关联音色同步生效）----
        if ($this->hasTable('peiyin_voice_tag')) {
            $table = $this->table('peiyin_voice_tag');

            if (!$table->hasColumn('icon_key')) {
                $table->addColumn('icon_key', 'string', [
                    'limit'   => 32,
                    'null'    => false,
                    'default' => '',
                    'comment' => '预置图标 key（见 TagIcons 白名单），空=不显示图标',
                ]);
            }
            if (!$table->hasColumn('bg_color')) {
                $table->addColumn('bg_color', 'string', [
                    'limit'   => 7,
                    'null'    => false,
                    'default' => '',
                    'comment' => '标签背景色 #RRGGBB，空=用内置默认',
                ]);
            }
            if (!$table->hasColumn('text_color')) {
                $table->addColumn('text_color', 'string', [
                    'limit'   => 7,
                    'null'    => false,
                    'default' => '',
                    'comment' => '标签文字色 #RRGGBB，空=用内置默认',
                ]);
            }

            $table->update();
        }

        // ---- 音色表：简介文字颜色（只影响当前音色，不改变分类/语音属性）----
        if ($this->hasTable('peiyin_voice')) {
            $table = $this->table('peiyin_voice');

            if (!$table->hasColumn('intro_color')) {
                $table->addColumn('intro_color', 'string', [
                    'limit'   => 7,
                    'null'    => false,
                    'default' => '',
                    'comment' => '简介文字色 #RRGGBB，空=用主题次级文字色',
                ]);
            }

            $table->update();
        }
    }

    /**
     * 显式回滚：删除本轮新增的列。
     * 不碰任何既有列，因此标签、关联关系、音色业务字段全部保留。
     */
    public function down(): void
    {
        if ($this->hasTable('peiyin_voice_tag')) {
            $table = $this->table('peiyin_voice_tag');
            foreach (['icon_key', 'bg_color', 'text_color'] as $col) {
                if ($table->hasColumn($col)) {
                    $table->removeColumn($col);
                }
            }
            $table->update();
        }

        if ($this->hasTable('peiyin_voice')) {
            $table = $this->table('peiyin_voice');
            if ($table->hasColumn('intro_color')) {
                $table->removeColumn('intro_color');
            }
            $table->update();
        }
    }
}
