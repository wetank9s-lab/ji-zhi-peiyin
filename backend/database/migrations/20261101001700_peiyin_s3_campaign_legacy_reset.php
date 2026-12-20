<?php

use think\migration\Migrator;

/**
 * 旧折扣字段归零。
 *
 * 折扣从此只在 peiyin_campaign 维护，套餐表的 promotion_rate / promotion_label 不再参与报价；
 * 这里把它们重置为中性值，避免以后有人重新接上旧字段时被历史数据「悄悄打折」。
 */
class PeiyinS3CampaignLegacyReset extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('peiyin_plan')) {
            return;
        }
        $this->execute("UPDATE `ba_peiyin_plan` SET `promotion_rate` = 1, `promotion_label` = '' WHERE `promotion_rate` <> 1 OR `promotion_label` <> ''");
    }

    public function down(): void
    {
        // 不复原：旧值无语义，回滚也没有意义
    }
}
