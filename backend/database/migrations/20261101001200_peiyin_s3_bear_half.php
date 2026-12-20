<?php

use think\migration\Migrator;

/**
 * 首页形象换为半身熊（/static/home/bear-half.png）。
 *
 * 只改「还停着旧默认全身图」的那一条配置；运营自己上传过的形象图不覆盖。
 */
class PeiyinS3BearHalf extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_setting')) {
            return;
        }

        $this->execute(
            "UPDATE `ba_peiyin_setting` SET value = '/static/home/bear-half.png', updated_at = NOW() " .
            "WHERE key_name = 'home.image_url' AND value = '/static/home/bear.png'"
        );
    }
}
