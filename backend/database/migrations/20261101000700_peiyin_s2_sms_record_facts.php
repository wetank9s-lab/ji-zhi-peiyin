<?php

use think\migration\Migrator;

/**
 * S2：发送记录上分别留三类事实。
 *
 *   result_code / sent_at  —— 平台怎么回的（受理不等于送达）
 *   delivery_*            —— 用户人工确认收到（不是平台回执）
 *   signature_status      —— 签名核验结果（收到的签名与提交的是否一致）
 *
 * 三者分开存，避免用「已收到」直接推断「通道可用」。
 */
class PeiyinS2SmsRecordFacts extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_sms_code')) {
            return;
        }

        $table = $this->table('peiyin_sms_code');

        if (!$table->hasColumn('signature_status')) {
            $table->addColumn('signature_status', 'string', ['limit' => 16, 'default' => '', 'comment' => 'unverified/match/mismatch', 'after' => 'result_msg'])
                ->update();
        }
        if (!$table->hasColumn('signature_note')) {
            $table->addColumn('signature_note', 'string', ['limit' => 200, 'default' => '', 'comment' => '签名核验说明', 'after' => 'signature_status'])
                ->update();
        }
        if (!$table->hasColumn('delivery_confirmed_at')) {
            $table->addColumn('delivery_confirmed_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '用户人工确认收到的时间', 'after' => 'signature_note'])
                ->update();
        }
        if (!$table->hasColumn('delivery_operator')) {
            $table->addColumn('delivery_operator', 'string', ['limit' => 50, 'default' => '', 'comment' => '执行收件确认的操作者', 'after' => 'delivery_confirmed_at'])
                ->update();
        }
        if (!$table->hasColumn('delivery_note')) {
            $table->addColumn('delivery_note', 'string', ['limit' => 200, 'default' => '', 'comment' => '收件确认备注', 'after' => 'delivery_operator'])
                ->update();
        }
    }
}
