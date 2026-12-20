<?php

use think\migration\Migrator;

/**
 * 小豆支付接入（易支付协议兼容面）所需的三张表。
 *
 * 1. peiyin_pay_attempt  支付尝试
 *    一次「发起支付」= 一条尝试。易支付的收银页地址（payUrl）与官方收款码
 *    只在**建单那一次的响应里**有效，查询接口拿不到码，过期旧码不可复用。
 *    所以必须把每次拿到的东西单独存一行，并记下它属于哪一版配置、哪个通道。
 *    这样「重新获取收款码」= 新建一条尝试，而不是拿旧的凑合。
 *
 * 2. peiyin_pay_notify  异步通知留证
 *    平台会重复投递、也可能乱序。原始参数必须原样留证（排障与对账都靠它），
 *    但**不存签名值以外的密钥材料**。按 (out_trade_no, trade_no) 判重。
 *
 * 3. peiyin_pay_config_version  支付配置版本
 *    每次实质变更存一版。订单冻结建单时用的版本号，事后能回答
 *    「这单是拿哪一版配置、哪个通道、哪个 PID 收的钱」。
 *
 * 另外给订单表补两列：
 *    pay_config_version  建单时冻结的配置版本
 *    pay_channel_type    易支付的 type 值（alipay/wxpay），与 channel 分开记
 */
class PeiyinS4Pay extends Migrator
{
    public function up(): void
    {
        // ---- 支付尝试 ----
        if (!$this->hasTable('peiyin_pay_attempt')) {
            $this->table('peiyin_pay_attempt')
                ->addColumn('order_no', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '所属订单号'])
                ->addColumn('attempt_no', 'string', ['limit' => 40, 'null' => false, 'default' => '', 'comment' => '尝试号（同一订单内递增）'])
                ->addColumn('seq', 'integer', ['limit' => 11, 'null' => false, 'default' => 1, 'comment' => '第几次拉起'])
                ->addColumn('channel_type', 'string', ['limit' => 12, 'null' => false, 'default' => '', 'comment' => '易支付 type：alipay|wxpay'])
                ->addColumn('terminal', 'string', ['limit' => 24, 'null' => false, 'default' => '', 'comment' => '发起时的终端'])
                ->addColumn('pay_url', 'text', ['null' => true, 'comment' => '收银页地址（仅建单响应有效）'])
                ->addColumn('qr_code', 'text', ['null' => true, 'comment' => '官方收款码内容（仅支付宝、仅建单响应有效）'])
                ->addColumn('amount_fen', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '该次尝试的应付金额（分）'])
                ->addColumn('config_version', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '建单时使用的支付配置版本'])
                ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'created', 'comment' => 'created|success|failed|expired'])
                ->addColumn('expires_at', 'datetime', ['null' => true, 'comment' => '本地失效时间（不代渠道付款窗口）'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addColumn('updated_at', 'datetime', ['null' => true])
                ->addIndex(['order_no', 'seq'], ['unique' => true, 'name' => 'uk_order_seq'])
                ->addIndex(['attempt_no'], ['unique' => true, 'name' => 'uk_attempt_no'])
                ->addIndex(['status', 'expires_at'], ['name' => 'idx_status_exp'])
                ->create();
        }

        // ---- 通知留证 ----
        if (!$this->hasTable('peiyin_pay_notify')) {
            $this->table('peiyin_pay_notify')
                ->addColumn('order_no', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '我方订单号 out_trade_no'])
                ->addColumn('trade_no', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '平台交易号 trade_no'])
                ->addColumn('trade_status', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '平台给的 trade_status'])
                ->addColumn('money', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => '平台给的金额（元，原样）'])
                ->addColumn('params_json', 'text', ['null' => true, 'comment' => '原始参数（不含 sign 值）'])
                ->addColumn('sign_ok', 'integer', ['limit' => 1, 'null' => false, 'default' => 0, 'comment' => '验签是否通过'])
                ->addColumn('result', 'string', ['limit' => 24, 'null' => false, 'default' => '', 'comment' => 'applied|duplicate|rejected:*|ignored:*'])
                ->addColumn('reason', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '不落账的原因（不含密钥）'])
                ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => ''])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addIndex(['order_no', 'trade_no'], ['name' => 'idx_order_trade'])
                ->addIndex(['trade_status'], ['name' => 'idx_trade_status'])
                ->create();
        }

        // ---- 支付配置版本 ----
        if (!$this->hasTable('peiyin_pay_config_version')) {
            $this->table('peiyin_pay_config_version')
                ->addColumn('version', 'integer', ['limit' => 11, 'null' => false, 'default' => 0])
                ->addColumn('gateway', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
                ->addColumn('pid', 'string', ['limit' => 32, 'null' => false, 'default' => ''])
                ->addColumn('name', 'string', ['limit' => 64, 'null' => false, 'default' => ''])
                ->addColumn('secret_set', 'integer', ['limit' => 1, 'null' => false, 'default' => 0])
                ->addColumn('secret_changed', 'integer', ['limit' => 1, 'null' => false, 'default' => 0, 'comment' => '本次是否换了密钥'])
                ->addColumn('channels', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
                ->addColumn('terminals', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
                ->addColumn('purchase', 'integer', ['limit' => 1, 'null' => false, 'default' => 0])
                ->addColumn('admin_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addIndex(['version'], ['unique' => true, 'name' => 'uk_version'])
                ->create();
        }

        // ---- 订单表补列 ----
        if ($this->hasTable('peiyin_order')) {
            $this->addOrderColumn('pay_config_version', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '建单时冻结的支付配置版本']);
            $this->addOrderColumn('pay_channel_type', 'string', ['limit' => 12, 'null' => false, 'default' => '', 'comment' => '易支付 type：alipay|wxpay']);
            $this->addOrderColumn('pay_terminal', 'string', ['limit' => 24, 'null' => false, 'default' => '', 'comment' => '发起支付的终端']);
        }
    }

    public function down(): void
    {
        foreach (['peiyin_pay_attempt', 'peiyin_pay_notify', 'peiyin_pay_config_version'] as $t) {
            if ($this->hasTable($t)) {
                $this->dropTable($t);
            }
        }
    }

    /** 幂等补列：已存在就跳过，避免重复执行迁移时炸掉 */
    private function addOrderColumn(string $name, string $type, array $options): void
    {
        $cols = $this->fetchAll('SHOW COLUMNS FROM `ba_peiyin_order`');
        foreach ($cols as $c) {
            if ((string)$c['Field'] === $name) {
                return;
            }
        }
        $this->execute(
            'ALTER TABLE `ba_peiyin_order` ADD COLUMN `' . $name . '` '
            . ($type === 'integer' ? 'INT(11)' : 'VARCHAR(' . (int)($options['limit'] ?? 12) . ')')
            . ' NOT NULL DEFAULT ' . ($type === 'integer' ? (string)(int)($options['default'] ?? 0) : "'" . (string)($options['default'] ?? '') . "'")
            . " COMMENT '" . (string)($options['comment'] ?? '') . "'"
        );
    }
}
