<?php

use think\migration\Migrator;

/**
 * 首页排版微调：
 * - 小标题增加显示开关，本次默认关闭（文案保留在库里，随时可在后台重新打开）；
 * - 输入提示统一为「把想说的话放进来，让好声音替你表达。」。
 *
 * 只动这两项，不覆盖标题、活动条、形象图等其它配置。
 */
class PeiyinS3HeroTune extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_setting')) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        $exist = $this->fetchRow("SELECT id FROM `ba_peiyin_setting` WHERE key_name = 'home.hero_kicker_enabled' LIMIT 1");
        if (!$exist) {
            $this->execute(
                "INSERT INTO `ba_peiyin_setting` (key_name, value, remark, updated_at) " .
                "VALUES ('home.hero_kicker_enabled', '0', '首页主视觉小标题显示开关', '{$now}')"
            );
        }

        $placeholder = str_replace("'", "''", '把想说的话放进来，让好声音替你表达。');
        $this->execute(
            "UPDATE `ba_peiyin_setting` SET value = '{$placeholder}', updated_at = '{$now}' " .
            "WHERE key_name = 'home.input_placeholder'"
        );
    }
}
