<?php

use think\migration\Migrator;

/**
 * S2.5：把「合成账号 / 音色目录」搬进数据库，并给任务加配置快照。
 *
 * 只加表和列，不动已有任务链、额度、存储与超时口径。
 * 凭据只存密文（AES-256-GCM），主密钥在 .env 的 PEIYIN_CRED_KEY。
 */
class PeiyinS25Synth extends Migrator
{
    public function change(): void
    {
        // 合成账号（供应商账号 → 应用/密钥）
        if (!$this->hasTable('peiyin_synth_account')) {
            $this->table('peiyin_synth_account', ['comment' => '配音合成账号', 'id' => 'id'])
                ->addColumn('name', 'string', ['limit' => 60, 'default' => '', 'comment' => '内部名称'])
                ->addColumn('owner', 'string', ['limit' => 60, 'default' => '', 'comment' => '账号归属'])
                ->addColumn('app_note', 'string', ['limit' => 120, 'default' => '', 'comment' => '应用备注'])
                ->addColumn('provider', 'string', ['limit' => 20, 'default' => 'doubao_v3', 'comment' => '供应商，白名单'])
                ->addColumn('endpoint', 'string', ['limit' => 200, 'default' => '', 'comment' => '端点，按 provider 固定'])
                ->addColumn('credential_enc', 'text', ['null' => true, 'default' => null, 'comment' => '加密后的凭据'])
                ->addColumn('key_version', 'integer', ['limit' => 11, 'default' => 1, 'comment' => '凭据版本，用于轮换追溯'])
                ->addColumn('resource_hint', 'string', ['limit' => 200, 'default' => '', 'comment' => '资源关联说明'])
                ->addColumn('status', 'integer', ['limit' => 1, 'default' => 1, 'comment' => '1 启用 0 停用'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['provider'])
                ->create();
        }

        // 音色目录
        if (!$this->hasTable('peiyin_voice')) {
            $this->table('peiyin_voice', ['comment' => '配音音色目录', 'id' => 'id'])
                ->addColumn('code', 'string', ['limit' => 40, 'default' => '', 'comment' => '对外 ID'])
                ->addColumn('name', 'string', ['limit' => 60, 'default' => ''])
                ->addColumn('cover', 'string', ['limit' => 255, 'default' => '', 'comment' => '封面地址'])
                ->addColumn('intro', 'string', ['limit' => 255, 'default' => '', 'comment' => '简介'])
                ->addColumn('tags', 'string', ['limit' => 120, 'default' => '', 'comment' => '标签，逗号分隔'])
                ->addColumn('sample_url', 'string', ['limit' => 255, 'default' => '', 'comment' => '试听音频'])
                ->addColumn('sort', 'integer', ['limit' => 11, 'default' => 0, 'comment' => '越大越靠前'])
                ->addColumn('status', 'integer', ['limit' => 1, 'default' => 1, 'comment' => '1 上架 0 下架'])
                ->addColumn('is_default', 'integer', ['limit' => 1, 'default' => 0, 'comment' => '默认音色'])
                ->addColumn('account_id', 'integer', ['limit' => 11, 'default' => 0, 'comment' => '所属合成账号'])
                ->addColumn('provider', 'string', ['limit' => 20, 'default' => 'doubao_v3'])
                ->addColumn('speaker', 'string', ['limit' => 60, 'default' => '', 'comment' => '上游 speaker'])
                ->addColumn('resource_id', 'string', ['limit' => 60, 'default' => '', 'comment' => '上游 resource_id'])
                ->addColumn('model', 'string', ['limit' => 60, 'default' => ''])
                ->addColumn('capabilities', 'text', ['null' => true, 'default' => null, 'comment' => '参数能力 JSON'])
                ->addColumn('license_note', 'string', ['limit' => 255, 'default' => '', 'comment' => '授权备注'])
                ->addColumn('verify_state', 'string', ['limit' => 16, 'default' => 'pending', 'comment' => 'pending/validated'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['code'], ['unique' => true])
                ->addIndex(['status', 'sort'])
                ->create();
        }

        // 任务配置快照
        if ($this->hasTable('peiyin_task')) {
            $table = $this->table('peiyin_task');
            if (!$table->hasColumn('account_id')) {
                $table->addColumn('account_id', 'integer', ['limit' => 11, 'default' => 0, 'comment' => '提交时使用的合成账号', 'after' => 'provider'])->update();
            }
            if (!$table->hasColumn('account_version')) {
                $table->addColumn('account_version', 'integer', ['limit' => 11, 'default' => 0, 'comment' => '提交时的凭据版本', 'after' => 'account_id'])->update();
            }
            if (!$table->hasColumn('voice_snapshot')) {
                $table->addColumn('voice_snapshot', 'text', ['null' => true, 'default' => null, 'comment' => '音色快照 JSON', 'after' => 'params_json'])->update();
            }
            if (!$table->hasColumn('config_snapshot')) {
                $table->addColumn('config_snapshot', 'text', ['null' => true, 'default' => null, 'comment' => '账号与参数快照 JSON', 'after' => 'voice_snapshot'])->update();
            }
        }
    }
}
