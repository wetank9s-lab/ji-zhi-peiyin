<?php

use think\migration\Migrator;

/**
 * S2 收尾：协议「撤回」与客服联系方式独立配置。
 *
 * 1) peiyin_legal_doc 增加撤回审计字段。
 *    撤回只改状态，不覆盖正文、不删除同意记录——已发布版本仍作为历史可查。
 * 2) peiyin_setting 增加客服联系方式（support.email / support.channel）。
 *    联系方式只能由这里配置，不从环境变量、测试账号或管理员账号推导。
 */
class PeiyinS2LegalWithdraw extends Migrator
{
    public function change(): void
    {
        if ($this->hasTable('peiyin_legal_doc')) {
            $table = $this->table('peiyin_legal_doc');

            if (!$table->hasColumn('withdrawn_at')) {
                $table->addColumn('withdrawn_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '撤回时间', 'after' => 'operator_name'])
                    ->addColumn('withdrawn_by', 'integer', ['signed' => false, 'default' => 0, 'comment' => '撤回操作者 admin id', 'after' => 'withdrawn_at'])
                    ->addColumn('withdraw_reason', 'string', ['limit' => 200, 'default' => '', 'comment' => '撤回原因', 'after' => 'withdrawn_by'])
                    ->update();
            }
        }

        if ($this->hasTable('peiyin_setting')) {
            $now  = date('Y-m-d H:i:s');
            $rows = [
                ['key_name' => 'support.email', 'value' => 'VoxPeak@163.com', 'remark' => '对外客服邮箱（协议与页面的联系方式来源）'],
                ['key_name' => 'support.channel', 'value' => '邮箱', 'remark' => '对外客服渠道说明，如 邮箱 / 微信 / 电话'],
            ];
            foreach ($rows as $row) {
                $exist = $this->fetchRow("SELECT id FROM `" . $this->getAdapter()->getOption('table_prefix') . "peiyin_setting` WHERE key_name = '{$row['key_name']}' LIMIT 1");
                if (!$exist) {
                    $row['updated_at'] = $now;
                    $this->table('peiyin_setting')->insert($row)->saveData();
                }
            }
        }
    }
}
