<?php

use think\migration\Migrator;
use think\facade\Db;

/**
 * 资源版本待确认标记 + 测试合成结果留存。
 *
 * - resource_pending=1 的音色：资源版本没核实，禁止上架、禁止标记验证成功、禁止测试；
 * - peiyin_voice_probe：每次「测试合成」的音频与上下文，供管理员试听后决定是否用作试听素材。
 */
class PeiyinS25VoiceProbe extends Migrator
{
    public function change(): void
    {
        if ($this->hasTable('peiyin_voice')) {
            $table = $this->table('peiyin_voice');
            if (!$table->hasColumn('resource_pending')) {
                $table->addColumn('resource_pending', 'integer', ['limit' => 1, 'default' => 0, 'comment' => '1 表示资源版本待确认', 'after' => 'resource_id'])->update();
            }
        }

        if (!$this->hasTable('peiyin_voice_probe')) {
            $this->table('peiyin_voice_probe', ['comment' => '音色测试合成结果', 'id' => 'id'])
                ->addColumn('voice_id', 'integer', ['limit' => 11, 'default' => 0])
                ->addColumn('voice_code', 'string', ['limit' => 40, 'default' => ''])
                ->addColumn('account_id', 'integer', ['limit' => 11, 'default' => 0])
                ->addColumn('account_version', 'integer', ['limit' => 11, 'default' => 0])
                ->addColumn('params_json', 'string', ['limit' => 255, 'default' => ''])
                ->addColumn('url', 'string', ['limit' => 255, 'default' => '', 'comment' => '试听音频地址'])
                ->addColumn('bytes', 'integer', ['limit' => 11, 'default' => 0])
                ->addColumn('duration_ms', 'integer', ['limit' => 11, 'default' => 0])
                ->addColumn('provider_request_id', 'string', ['limit' => 100, 'default' => ''])
                ->addColumn('result', 'string', ['limit' => 16, 'default' => 'ok', 'comment' => 'ok / failed'])
                ->addColumn('error_code', 'string', ['limit' => 60, 'default' => ''])
                ->addColumn('used_as_sample', 'integer', ['limit' => 1, 'default' => 0])
                ->addColumn('admin_id', 'integer', ['limit' => 11, 'default' => 0])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['voice_id', 'id'])
                ->create();
        }

        // 03/04 的资源版本没有依据：明确标成待确认，并压回下架 + 未验证
        if ($this->hasTable('peiyin_voice')) {
            foreach (['voice_03', 'voice_04'] as $code) {
                Db::name('peiyin_voice')->where('code', $code)->update([
                    'resource_pending' => 1,
                    'status'           => 0,
                    'verify_state'     => 'pending',
                    'verified_fingerprint' => '',
                    'updated_at'       => date('Y-m-d H:i:s'),
                ]);
            }
        }
    }
}
