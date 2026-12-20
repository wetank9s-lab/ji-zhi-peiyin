<?php

use think\migration\Migrator;

/**
 * 首页设置 + 套餐首购优惠。
 *
 * - peiyin_plan 增加 promotion_label / promotion_rate：活动条上的折扣必须来自真实套餐规则，
 *   不能是写死的装饰文案。
 * - peiyin_setting 写入 home.* 默认值（主视觉、形象图、活动条、输入区），
 *   后台「系统设置 → 首页设置」可改，保存后前端刷新即生效。
 */
class PeiyinS3HomeSettings extends Migrator
{
    public function change(): void
    {
        if ($this->hasTable('peiyin_plan')) {
            $table = $this->table('peiyin_plan');
            if (!$table->hasColumn('promotion_label')) {
                $table->addColumn('promotion_label', 'string', ['limit' => 50, 'default' => '', 'comment' => '优惠文案，如「新用户首购 5 折」', 'after' => 'description'])->update();
            }
            if (!$table->hasColumn('promotion_rate')) {
                $table->addColumn('promotion_rate', 'decimal', ['precision' => 4, 'scale' => 2, 'default' => 1.00, 'comment' => '首购折扣系数，0.50 表示 5 折', 'after' => 'promotion_label'])->update();
            }
        }

        if (!$this->hasTable('peiyin_setting')) {
            return;
        }

        $defaults = [
            // 主视觉
            'home.hero_enabled'   => ['1', '首页主视觉显示开关'],
            'home.hero_kicker'    => ['好声音，装进盒子里', '主视觉小标题'],
            'home.hero_title'     => ["让文字\n好好说话。", '主视觉主标题（换行用 \\n）'],
            'home.hero_subtitle'  => ['', '主视觉副标题'],
            // 形象
            'home.image_enabled'  => ['1', '首页形象图显示开关'],
            'home.image_url'      => ['/static/home/bear.png', '首页形象图地址'],
            // 活动条
            'home.promo_enabled'  => ['1', '活动条显示开关'],
            'home.promo_label'    => ['新用户首购 5 折', '活动条左侧文案'],
            'home.promo_cta'      => ['月会员 ¥{price} ›', '活动条右侧入口文案，{price} 自动替换为首购价'],
            'home.promo_plan_id'  => ['1', '活动条关联的会员套餐 ID'],
            'home.promo_target'   => ['member', '活动条跳转目标'],
            // 输入区
            'home.input_placeholder' => ['把想说的话放进来，让好声音替你表达。', '输入框提示文案'],
            'home.sample_enabled'    => ['1', '是否显示「试试示例」'],
            'home.sample_text'       => ['欢迎使用极致配音，把文字变成声音。', '「试试示例」填入的正文'],
        ];

        $now = date('Y-m-d H:i:s');
        foreach ($defaults as $key => $conf) {
            $exist = $this->fetchRow("SELECT id FROM `ba_peiyin_setting` WHERE key_name = '{$key}' LIMIT 1");
            if ($exist) {
                continue; // 已存在的不覆盖，保留运营在后台改过的值
            }
            $value = str_replace("'", "''", $conf[0]);
            $remark = str_replace("'", "''", $conf[1]);
            $this->execute("INSERT INTO `ba_peiyin_setting` (key_name, value, remark, updated_at) VALUES ('{$key}', '{$value}', '{$remark}', '{$now}')");
        }
    }
}
