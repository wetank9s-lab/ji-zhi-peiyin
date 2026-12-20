<?php

use think\migration\Migrator;

/**
 * 把现有「新用户首购 5 折」迁移成统一活动。
 *
 * - 折扣 5 折，适用范围改为「全部在售套餐」（月度/季度/年度都按整张总价打折）；
 * - 适用人群：首次付费用户；
 * - 用户未提供结束时间 → ends_at 留空，按「手动结束」处理，不编造日期；
 * - 套餐表的 promotion_rate 不再参与报价（保留字段仅作兼容，避免二次打折）。
 */
class PeiyinS3CampaignSeed extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_campaign')) {
            return;
        }

        $exist = $this->fetchRow("SELECT id FROM `ba_peiyin_campaign` WHERE name = '新用户首购5折' LIMIT 1");
        if ($exist) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->execute(
            "INSERT INTO `ba_peiyin_campaign` (name, enabled, discount, scope, plan_ids, audience, starts_at, ends_at, remark, created_at, updated_at) VALUES (" .
            "'新用户首购5折', 1, 5.0, 'all', '', 'first_paid', '{$now}', NULL, " .
            "'由套餐首购折扣迁移；未设结束时间，按手动结束处理', '{$now}', '{$now}')"
        );
    }
}
