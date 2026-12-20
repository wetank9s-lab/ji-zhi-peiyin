<?php

use think\migration\Migrator;

/**
 * S1：配音闭环最小模型（开发会话、额度批次、扣量流水、生成任务、作品）
 * 只建本阶段需要的表，后续阶段用新迁移扩展。
 */
class PeiyinS1 extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_session')) {
            $this->table('peiyin_session', ['comment' => '用户端会话（S1 仅开发会话）', 'row_format' => 'DYNAMIC'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '用户ID'])
                ->addColumn('token_hash', 'string', ['limit' => 64, 'default' => '', 'comment' => '令牌哈希'])
                ->addColumn('source', 'string', ['limit' => 20, 'default' => 'dev', 'comment' => 'dev/sms'])
                ->addColumn('expires_at', 'datetime', ['comment' => '过期时间'])
                ->addColumn('revoked_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '撤销时间'])
                ->addColumn('created_at', 'datetime', ['comment' => '创建时间'])
                ->addIndex(['token_hash'], ['unique' => true, 'name' => 'uk_token_hash'])
                ->addIndex(['user_id'], ['name' => 'idx_user'])
                ->create();
        }

        if (!$this->hasTable('peiyin_grant')) {
            $this->table('peiyin_grant', ['comment' => '额度批次', 'row_format' => 'DYNAMIC'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '用户ID'])
                ->addColumn('source', 'string', ['limit' => 20, 'default' => 'trial', 'comment' => '来源：trial/dev/invite/member'])
                ->addColumn('characters', 'integer', ['default' => 0, 'comment' => '本批总额度'])
                ->addColumn('used', 'integer', ['default' => 0, 'comment' => '已用'])
                ->addColumn('reserved', 'integer', ['default' => 0, 'comment' => '在途预占'])
                ->addColumn('starts_at', 'datetime', ['comment' => '生效时间'])
                ->addColumn('expires_at', 'datetime', ['comment' => '到期时间（到期即不可用）'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'active', 'comment' => 'active/expired'])
                ->addColumn('remark', 'string', ['limit' => 255, 'default' => '', 'comment' => '备注'])
                ->addColumn('created_at', 'datetime', ['comment' => '创建时间'])
                ->addIndex(['user_id', 'status', 'expires_at'], ['name' => 'idx_user_status_expire'])
                ->create();
        }

        if (!$this->hasTable('peiyin_ledger')) {
            $this->table('peiyin_ledger', ['comment' => '额度流水', 'row_format' => 'DYNAMIC'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '用户ID'])
                ->addColumn('grant_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '额度批次ID'])
                ->addColumn('task_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '任务ID'])
                ->addColumn('type', 'string', ['limit' => 16, 'default' => 'reserve', 'comment' => 'reserve/settle/refund'])
                ->addColumn('characters', 'integer', ['default' => 0, 'comment' => '字符数（正数）'])
                ->addColumn('balance_after', 'integer', ['default' => 0, 'comment' => '该批次剩余可用（不含在途）'])
                ->addColumn('remark', 'string', ['limit' => 255, 'default' => '', 'comment' => '备注'])
                ->addColumn('created_at', 'datetime', ['comment' => '创建时间'])
                ->addIndex(['task_id', 'type', 'grant_id'], ['unique' => true, 'name' => 'uk_task_type_grant'])
                ->addIndex(['user_id', 'id'], ['name' => 'idx_user'])
                ->create();
        }

        if (!$this->hasTable('peiyin_task')) {
            $this->table('peiyin_task', ['comment' => '生成任务', 'row_format' => 'DYNAMIC'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '用户ID'])
                ->addColumn('idem_key', 'string', ['limit' => 80, 'default' => '', 'comment' => '幂等键'])
                ->addColumn('request_hash', 'string', ['limit' => 64, 'default' => '', 'comment' => '请求内容哈希'])
                ->addColumn('text', 'text', ['null' => true, 'comment' => '文案'])
                ->addColumn('characters', 'integer', ['default' => 0, 'comment' => '计费字符数'])
                ->addColumn('voice_id', 'string', ['limit' => 40, 'default' => '', 'comment' => '音色标识'])
                ->addColumn('voice_name', 'string', ['limit' => 60, 'default' => '', 'comment' => '音色名称快照'])
                ->addColumn('params_json', 'string', ['limit' => 255, 'default' => '', 'comment' => '语速/音量/音调'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'queued', 'comment' => 'queued/running/succeeded/failed/uncertain'])
                ->addColumn('provider', 'string', ['limit' => 20, 'default' => 'volcano', 'comment' => '上游'])
                ->addColumn('provider_request_id', 'string', ['limit' => 100, 'default' => '', 'comment' => '上游请求ID'])
                ->addColumn('usage_characters', 'integer', ['default' => 0, 'comment' => '上游计费字符数'])
                ->addColumn('error_code', 'string', ['limit' => 60, 'default' => '', 'comment' => '错误码'])
                ->addColumn('error_message', 'string', ['limit' => 255, 'default' => '', 'comment' => '错误说明'])
                ->addColumn('work_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '作品ID'])
                ->addColumn('attempts', 'integer', ['default' => 0, 'comment' => '上游调用次数'])
                ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始时间'])
                ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间'])
                ->addColumn('created_at', 'datetime', ['comment' => '创建时间'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
                ->addIndex(['user_id', 'idem_key'], ['unique' => true, 'name' => 'uk_user_idem'])
                ->addIndex(['status'], ['name' => 'idx_status'])
                ->create();
        }

        if (!$this->hasTable('peiyin_work')) {
            $this->table('peiyin_work', ['comment' => '作品', 'row_format' => 'DYNAMIC'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '用户ID'])
                ->addColumn('task_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '任务ID'])
                ->addColumn('title', 'string', ['limit' => 120, 'default' => '', 'comment' => '标题'])
                ->addColumn('text', 'text', ['null' => true, 'comment' => '文案'])
                ->addColumn('voice_id', 'string', ['limit' => 40, 'default' => '', 'comment' => '音色标识'])
                ->addColumn('voice_name', 'string', ['limit' => 60, 'default' => '', 'comment' => '音色名称'])
                ->addColumn('characters', 'integer', ['default' => 0, 'comment' => '字符数'])
                ->addColumn('provider', 'string', ['limit' => 20, 'default' => '', 'comment' => '上游'])
                ->addColumn('disk', 'string', ['limit' => 10, 'default' => 'local', 'comment' => 'local/cos'])
                ->addColumn('storage_key', 'string', ['limit' => 255, 'default' => '', 'comment' => '存储键'])
                ->addColumn('size', 'integer', ['default' => 0, 'comment' => '字节数'])
                ->addColumn('mime', 'string', ['limit' => 40, 'default' => 'audio/mpeg', 'comment' => 'MIME'])
                ->addColumn('duration_ms', 'integer', ['default' => 0, 'comment' => '时长（毫秒，估算）'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'ready', 'comment' => 'ready/expired/deleted'])
                ->addColumn('created_at', 'datetime', ['comment' => '生成成功时间'])
                ->addColumn('expires_at', 'datetime', ['comment' => '到期时间（成功+30天）'])
                ->addIndex(['user_id', 'status'], ['name' => 'idx_user_status'])
                ->addIndex(['expires_at'], ['name' => 'idx_expires'])
                ->create();
        }
    }
}
