<?php

use think\migration\Migrator;

/**
 * S2 收尾：给短信验证码记录加「成功下发」时间。
 *
 * 只靠「配置里填了 Key」不能证明短信可用；有了 sent_at 才能区分
 * 「配置已填写」和「服务已验证」——自查命令据此如实汇报。
 */
class PeiyinS2SmsSent extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_sms_code')) {
            return;
        }

        $table = $this->table('peiyin_sms_code');
        if (!$table->hasColumn('sent_at')) {
            $table->addColumn('sent_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '服务商成功受理时间；空表示从未成功下发', 'after' => 'consumed_at'])
                ->update();
        }
    }
}
