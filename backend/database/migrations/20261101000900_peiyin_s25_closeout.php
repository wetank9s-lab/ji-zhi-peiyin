<?php

use think\migration\Migrator;
use think\facade\Db;

/**
 * S2.5 收尾：
 * 1) 凭据按版本留存（任务按 account_id + version 读取，旧任务不会被新 Key 顶掉）；
 * 2) 音色验证绑定「配置指纹」，改 speaker/资源/账号后自动回到未验证。
 */
class PeiyinS25Closeout extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_credential_version')) {
            $this->table('peiyin_credential_version', ['comment' => '合成账号凭据版本', 'id' => 'id'])
                ->addColumn('account_id', 'integer', ['limit' => 11, 'default' => 0])
                ->addColumn('version', 'integer', ['limit' => 11, 'default' => 1])
                ->addColumn('credential_enc', 'text', ['null' => true, 'default' => null, 'comment' => '该版本的密文'])
                ->addColumn('note', 'string', ['limit' => 120, 'default' => '', 'comment' => '轮换说明'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['account_id', 'version'], ['unique' => true])
                ->create();
        }

        if ($this->hasTable('peiyin_voice')) {
            $table = $this->table('peiyin_voice');
            if (!$table->hasColumn('verified_fingerprint')) {
                $table->addColumn('verified_fingerprint', 'string', ['limit' => 64, 'default' => '', 'comment' => '验证通过时的配置指纹', 'after' => 'verify_state'])->update();
            }
            if (!$table->hasColumn('verified_at')) {
                $table->addColumn('verified_at', 'datetime', ['null' => true, 'default' => null, 'after' => 'verified_fingerprint'])->update();
            }
            if (!$table->hasColumn('verify_note')) {
                $table->addColumn('verify_note', 'string', ['limit' => 200, 'default' => '', 'after' => 'verified_at'])->update();
            }
        }

        // 回填：已有账号的当前密文补一条版本记录；已验证音色补指纹，避免把既有证据作废
        if ($this->hasTable('peiyin_synth_account') && $this->hasTable('peiyin_credential_version')) {
            foreach (Db::name('peiyin_synth_account')->select()->toArray() as $acc) {
                if ((string)$acc['credential_enc'] === '') {
                    continue;
                }
                $exists = Db::name('peiyin_credential_version')
                    ->where('account_id', $acc['id'])->where('version', $acc['key_version'])->find();
                if (!$exists) {
                    Db::name('peiyin_credential_version')->insert([
                        'account_id'     => (int)$acc['id'],
                        'version'        => (int)$acc['key_version'],
                        'credential_enc' => (string)$acc['credential_enc'],
                        'note'           => '由现有账号回填',
                        'created_at'     => (string)($acc['created_at'] ?: date('Y-m-d H:i:s')),
                    ]);
                }
            }
        }
        if ($this->hasTable('peiyin_voice')) {
            foreach (Db::name('peiyin_voice')->where('verify_state', 'validated')->select()->toArray() as $v) {
                if ((string)($v['verified_fingerprint'] ?? '') !== '') {
                    continue;
                }
                $fp = \app\common\service\peiyin\Voices::fingerprintFor([
                    'provider'    => (string)$v['provider'],
                    'speaker'     => (string)$v['speaker'],
                    'resource_id' => (string)$v['resource_id'],
                    'account_id'  => (int)$v['account_id'],
                ]);
                Db::name('peiyin_voice')->where('id', $v['id'])->update([
                    'verified_fingerprint' => $fp,
                    'verified_at'          => (string)($v['updated_at'] ?: date('Y-m-d H:i:s')),
                    'verify_note'          => '迁移前的既有验证记录',
                ]);
            }
        }
    }
}
