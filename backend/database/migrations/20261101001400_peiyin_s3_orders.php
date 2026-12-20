<?php

use think\migration\Migrator;

/**
 * S3：订单表。
 *
 * 支付状态（pay_status）与权益发放状态（grant_status）分开记录：
 * 出现「已支付、权益失败」时可以只补发权益，不必要求用户重新付款。
 * 订单在创建时冻结套餐快照（plan_snapshot_json），后台改套餐不影响历史承诺。
 */
class PeiyinS3Orders extends Migrator
{
    public function change(): void
    {
        if ($this->hasTable('peiyin_order')) {
            return;
        }

        $this->table('peiyin_order')
            ->addColumn('order_no', 'string', ['limit' => 32, 'null' => false, 'comment' => '订单号（对外唯一）'])
            ->addColumn('user_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0])
            ->addColumn('plan_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0])
            ->addColumn('plan_code', 'string', ['limit' => 30, 'null' => false, 'default' => ''])
            ->addColumn('plan_name', 'string', ['limit' => 50, 'null' => false, 'default' => ''])
            ->addColumn('months', 'integer', ['limit' => 11, 'null' => false, 'default' => 1])
            ->addColumn('characters_per_period', 'integer', ['limit' => 11, 'null' => false, 'default' => 0])
            ->addColumn('list_fen', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '原价（分）'])
            ->addColumn('discount_fen', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '优惠金额（分）'])
            ->addColumn('amount_fen', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '应付金额（分）'])
            ->addColumn('promotion_label', 'string', ['limit' => 50, 'null' => false, 'default' => ''])
            ->addColumn('first_purchase', 'integer', ['limit' => 1, 'null' => false, 'default' => 0, 'comment' => '是否按首购价成交'])
            ->addColumn('plan_snapshot_json', 'text', ['null' => true, 'comment' => '下单时的套餐与权益快照'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending', 'comment' => 'pending|paid|closed|refunding|refunded'])
            ->addColumn('pay_status', 'string', ['limit' => 16, 'null' => false, 'default' => 'unpaid', 'comment' => 'unpaid|paid|refunded'])
            ->addColumn('grant_status', 'string', ['limit' => 16, 'null' => false, 'default' => 'none', 'comment' => 'none|issued|failed'])
            ->addColumn('grant_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0])
            ->addColumn('subscription_id', 'integer', ['limit' => 11, 'null' => false, 'default' => 0])
            ->addColumn('channel', 'string', ['limit' => 20, 'null' => false, 'default' => ''])
            ->addColumn('channel_trade_no', 'string', ['limit' => 64, 'null' => false, 'default' => ''])
            ->addColumn('paid_fen', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '渠道实收（分）'])
            ->addColumn('paid_at', 'datetime', ['null' => true])
            ->addColumn('closed_at', 'datetime', ['null' => true])
            ->addColumn('close_reason', 'string', ['limit' => 80, 'null' => false, 'default' => ''])
            ->addColumn('quote_key', 'string', ['limit' => 64, 'null' => true, 'comment' => '下单幂等键'])
            ->addColumn('flags', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '异常标记，如 pay_mismatch / close_pay_race'])
            ->addColumn('remark', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'datetime', ['null' => true])
            ->addColumn('updated_at', 'datetime', ['null' => true])
            ->addIndex(['order_no'], ['unique' => true, 'name' => 'uk_order_no'])
            ->addIndex(['quote_key'], ['unique' => true, 'name' => 'uk_quote_key'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }
}
