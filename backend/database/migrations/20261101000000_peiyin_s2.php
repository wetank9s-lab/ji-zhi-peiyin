<?php

use think\migration\Migrator;
use think\facade\Db;

/**
 * S2：会员配置、正式套餐、权益发放幂等键、兑换码、短信验证码、后台操作日志。
 * 只做增量，不改 S1 已有字段语义。
 */
class PeiyinS2 extends Migrator
{
    public function change(): void
    {
        // ---- 会员配置（键值）----
        if (!$this->hasTable('peiyin_setting')) {
            $this->table('peiyin_setting', ['comment' => '会员/权益配置（键值）', 'row_format' => 'DYNAMIC'])
                ->addColumn('key_name', 'string', ['limit' => 50, 'default' => '', 'comment' => '配置键'])
                ->addColumn('value', 'string', ['limit' => 255, 'default' => '', 'comment' => '配置值'])
                ->addColumn('remark', 'string', ['limit' => 255, 'default' => '', 'comment' => '说明'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['key_name'], ['unique' => true, 'name' => 'uk_key_name'])
                ->create();
        }

        // ---- 正式套餐 ----
        if (!$this->hasTable('peiyin_plan')) {
            $this->table('peiyin_plan', ['comment' => '正式会员套餐', 'row_format' => 'DYNAMIC'])
                ->addColumn('code', 'string', ['limit' => 30, 'default' => '', 'comment' => '套餐标识'])
                ->addColumn('name', 'string', ['limit' => 50, 'default' => '', 'comment' => '名称'])
                ->addColumn('months', 'integer', ['signed' => false, 'default' => 1, 'comment' => '时长（月）'])
                ->addColumn('price_fen', 'integer', ['signed' => false, 'default' => 0, 'comment' => '售价（分）'])
                ->addColumn('characters_per_period', 'integer', ['signed' => false, 'default' => 20000, 'comment' => '每会员月字符数'])
                ->addColumn('status', 'integer', ['signed' => false, 'default' => 1, 'comment' => '1上架 0下架'])
                ->addColumn('sort', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('remark', 'string', ['limit' => 255, 'default' => ''])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['code'], ['unique' => true, 'name' => 'uk_plan_code'])
                ->create();
        }

        // ---- 额度批次新增：发放幂等键、规则快照、来源记录ID ----
        if ($this->hasTable('peiyin_grant')) {
            $grant = $this->table('peiyin_grant');
            $changed = false;
            if (!$this->table('peiyin_grant')->hasColumn('issue_key')) {
                $grant = $grant->addColumn('issue_key', 'string', ['limit' => 80, 'null' => true, 'default' => null, 'comment' => '发放幂等键（唯一）']);
                $changed = true;
            }
            if (!$this->table('peiyin_grant')->hasColumn('snapshot_json')) {
                $grant = $grant->addColumn('snapshot_json', 'text', ['null' => true, 'default' => null, 'comment' => '发放时的规则快照']);
                $changed = true;
            }
            if (!$this->table('peiyin_grant')->hasColumn('source_id')) {
                $grant = $grant->addColumn('source_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '来源ID（套餐/兑换批次）']);
                $changed = true;
            }
            if ($changed) {
                $grant->addIndex(['issue_key'], ['unique' => true, 'name' => 'uk_issue_key'])->update();
            }
        }

        // ---- 兑换码批次 ----
        if (!$this->hasTable('peiyin_redeem_batch')) {
            $this->table('peiyin_redeem_batch', ['comment' => '兑换码批次', 'row_format' => 'DYNAMIC'])
                ->addColumn('name', 'string', ['limit' => 80, 'default' => '', 'comment' => '批次名称'])
                ->addColumn('purpose', 'string', ['limit' => 20, 'default' => 'internal', 'comment' => 'internal/compensation/promo'])
                ->addColumn('member_type', 'string', ['limit' => 16, 'default' => 'trial', 'comment' => 'trial/plan'])
                ->addColumn('plan_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => 'member_type=plan 时的套餐'])
                ->addColumn('days', 'integer', ['signed' => false, 'default' => 0, 'comment' => 'member_type=trial 时的天数'])
                ->addColumn('months', 'integer', ['signed' => false, 'default' => 0, 'comment' => 'member_type=plan 时的月数'])
                ->addColumn('characters', 'integer', ['signed' => false, 'default' => 0, 'comment' => '额度（体验为累计，正式为每期）'])
                ->addColumn('valid_from', 'datetime', ['null' => true, 'default' => null, 'comment' => '兑换开始时间'])
                ->addColumn('valid_until', 'datetime', ['null' => true, 'default' => null, 'comment' => '兑换截止时间'])
                ->addColumn('quantity', 'integer', ['signed' => false, 'default' => 0, 'comment' => '生成数量'])
                ->addColumn('per_user_limit', 'integer', ['signed' => false, 'default' => 1, 'comment' => '每用户可兑换次数'])
                ->addColumn('status', 'integer', ['signed' => false, 'default' => 1, 'comment' => '1启用 0停用'])
                ->addColumn('remark', 'string', ['limit' => 255, 'default' => ''])
                ->addColumn('created_by', 'integer', ['signed' => false, 'default' => 0, 'comment' => '创建管理员ID'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['status'], ['name' => 'idx_status'])
                ->create();
        }

        // ---- 兑换码（只存摘要）----
        if (!$this->hasTable('peiyin_redeem_code')) {
            $this->table('peiyin_redeem_code', ['comment' => '兑换码（仅存摘要）', 'row_format' => 'DYNAMIC'])
                ->addColumn('batch_id', 'integer', ['signed' => false, 'default' => 0, 'comment' => '批次ID'])
                ->addColumn('code_hash', 'string', ['limit' => 64, 'default' => '', 'comment' => '码的摘要'])
                ->addColumn('code_mask', 'string', ['limit' => 20, 'default' => '', 'comment' => '掩码展示，如 AB12****'])
                ->addColumn('status', 'string', ['limit' => 12, 'default' => 'unused', 'comment' => 'unused/used/void'])
                ->addColumn('used_by', 'integer', ['signed' => false, 'default' => 0, 'comment' => '兑换用户'])
                ->addColumn('used_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['code_hash'], ['unique' => true, 'name' => 'uk_code_hash'])
                ->addIndex(['batch_id', 'status'], ['name' => 'idx_batch_status'])
                ->create();
        }

        // ---- 兑换记录 ----
        if (!$this->hasTable('peiyin_redeem_record')) {
            $this->table('peiyin_redeem_record', ['comment' => '兑换记录', 'row_format' => 'DYNAMIC'])
                ->addColumn('code_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('batch_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('grant_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('characters', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['code_id'], ['unique' => true, 'name' => 'uk_code_id'])
                ->addIndex(['user_id'], ['name' => 'idx_user'])
                ->create();
        }

        // ---- 短信验证码 ----
        if (!$this->hasTable('peiyin_sms_code')) {
            $this->table('peiyin_sms_code', ['comment' => '短信验证码（仅存摘要）', 'row_format' => 'DYNAMIC'])
                ->addColumn('mobile', 'string', ['limit' => 11, 'default' => '', 'comment' => '手机号'])
                ->addColumn('scene', 'string', ['limit' => 20, 'default' => 'login', 'comment' => '场景'])
                ->addColumn('code_hash', 'string', ['limit' => 64, 'default' => '', 'comment' => '验证码摘要'])
                ->addColumn('expires_at', 'datetime', ['comment' => '过期时间'])
                ->addColumn('attempts', 'integer', ['signed' => false, 'default' => 0, 'comment' => '已失败次数'])
                ->addColumn('max_attempts', 'integer', ['signed' => false, 'default' => 5, 'comment' => '最大失败次数'])
                ->addColumn('consumed_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '核销时间'])
                ->addColumn('ip', 'string', ['limit' => 45, 'default' => '', 'comment' => '请求IP'])
                ->addColumn('created_at', 'datetime', ['comment' => '创建时间'])
                ->addIndex(['mobile', 'scene', 'created_at'], ['name' => 'idx_mobile_scene'])
                ->addIndex(['ip', 'created_at'], ['name' => 'idx_ip_time'])
                ->create();
        }

        // ---- 后台操作日志（补偿必须留原因与操作者）----
        if (!$this->hasTable('peiyin_admin_log')) {
            $this->table('peiyin_admin_log', ['comment' => '后台权益操作日志', 'row_format' => 'DYNAMIC'])
                ->addColumn('admin_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('admin_name', 'string', ['limit' => 50, 'default' => ''])
                ->addColumn('action', 'string', ['limit' => 40, 'default' => '', 'comment' => 'issue/compensate/redeem_batch...'])
                ->addColumn('target_user_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('grant_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('payload_json', 'text', ['null' => true, 'default' => null])
                ->addColumn('reason', 'string', ['limit' => 255, 'default' => '', 'comment' => '原因（必填）'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['target_user_id'], ['name' => 'idx_target_user'])
                ->create();
        }

        // ---- 手机号唯一（用户端账号以手机号为唯一标识）----
        if ($this->hasTable('user')) {
            $prefix = (string)config('database.connections.mysql.prefix');
            $indexes = Db::query('SHOW INDEX FROM `' . $prefix . 'user`');
            $hasMobileUnique = false;
            foreach ($indexes as $row) {
                if (($row['Column_name'] ?? '') === 'mobile' && (int)($row['Non_unique'] ?? 1) === 0) {
                    $hasMobileUnique = true;
                    break;
                }
            }
            if (!$hasMobileUnique) {
                $this->table('user')
                    ->addIndex(['mobile'], ['unique' => true, 'name' => 'uk_mobile'])
                    ->update();
            }
        }

        // ---- 默认数据 ----
        $now = date('Y-m-d H:i:s');
        foreach ([
            ['trial.days', '3', '注册体验天数'],
            ['trial.characters', '1000', '注册体验累计字符'],
            ['trial.enabled', '1', '注册体验是否启用：1启用 0关闭'],
        ] as [$k, $v, $r]) {
            if (!Db::name('peiyin_setting')->where('key_name', $k)->find()) {
                Db::name('peiyin_setting')->insert(['key_name' => $k, 'value' => $v, 'remark' => $r, 'updated_at' => $now]);
            }
        }

        foreach ([
            ['month', '月度会员', 1, 3900],
            ['quarter', '季度会员', 3, 10900],
            ['year', '年度会员', 12, 39900],
        ] as $i => [$code, $name, $months, $price]) {
            if (!Db::name('peiyin_plan')->where('code', $code)->find()) {
                Db::name('peiyin_plan')->insert([
                    'code' => $code, 'name' => $name, 'months' => $months, 'price_fen' => $price,
                    'characters_per_period' => 20000, 'status' => 1, 'sort' => $i,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
