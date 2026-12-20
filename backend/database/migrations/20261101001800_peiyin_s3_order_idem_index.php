<?php

use think\migration\Migrator;

/**
 * 幂等键的唯一约束按「用户 + 键」建立。
 *
 * 原索引是 quote_key 单列唯一：不同用户用同一个键会互相顶掉，
 * 而且语义上幂等只应该在同一次下单操作（同用户）内生效。
 */
class PeiyinS3OrderIdemIndex extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('peiyin_order')) {
            return;
        }

        $indexes = $this->fetchAll("SHOW INDEX FROM `ba_peiyin_order`");
        $names = [];
        foreach ($indexes as $row) {
            $names[(string)$row['Key_name']] = true;
        }

        if (isset($names['uk_quote_key'])) {
            $this->execute("ALTER TABLE `ba_peiyin_order` DROP INDEX `uk_quote_key`");
        }
        if (!isset($names['uk_user_quote'])) {
            $this->execute("ALTER TABLE `ba_peiyin_order` ADD UNIQUE KEY `uk_user_quote` (`user_id`, `quote_key`)");
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('peiyin_order')) {
            return;
        }
        $this->execute("ALTER TABLE `ba_peiyin_order` DROP INDEX `uk_user_quote`");
        $this->execute("ALTER TABLE `ba_peiyin_order` ADD UNIQUE KEY `uk_quote_key` (`quote_key`)");
    }
}
