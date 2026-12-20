<?php

use think\migration\Migrator;

/**
 * S2：短信通道切换为短信宝，验证码表记录「谁发的、平台怎么回」。
 *
 * 加上 provider / result_code / result_msg 后，doctor 与后台能区分：
 *   已请求但平台拒绝、平台受理（返回 "0"）、成功下发（sent_at）。
 * 这三件事不能混为一谈，尤其不能用「平台受理」代表「用户收到」。
 */
class PeiyinS2SmsProvider extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_sms_code')) {
            return;
        }

        $table = $this->table('peiyin_sms_code');

        if (!$table->hasColumn('provider')) {
            $table->addColumn('provider', 'string', ['limit' => 16, 'default' => '', 'comment' => '发送通道：smsbao/yunpian', 'after' => 'ip'])
                ->update();
        }
        if (!$table->hasColumn('result_code')) {
            $table->addColumn('result_code', 'string', ['limit' => 16, 'default' => '', 'comment' => '平台返回码；0 表示受理', 'after' => 'provider'])
                ->update();
        }
        if (!$table->hasColumn('result_msg')) {
            $table->addColumn('result_msg', 'string', ['limit' => 100, 'default' => '', 'comment' => '平台返回说明（已脱敏）', 'after' => 'result_code'])
                ->update();
        }
    }
}
