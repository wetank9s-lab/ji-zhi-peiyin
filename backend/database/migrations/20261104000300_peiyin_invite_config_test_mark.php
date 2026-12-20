<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * 第二批 A 安全收口：给配置版本加「历史测试版本」标记
 *
 * 背景：第一批 T15/T16 用例需要验证「大额度奖励」，在测试过程中
 * 保存了若干 30 天 / 99999 字符的高奖励配置版本（v7、v15、v23 等）。
 * 这些版本**不是**业务配置，但混在版本历史里，运营人员有误恢复的风险。
 *
 * 收口要求（第二批 A 审核决定第二节第 1 条）：
 *   - 保留审计历史，**不物理删除**；
 *   - 标记为历史测试版本；
 *   - 禁止其被普通运营流程恢复为生效版本。
 *
 * 实现：
 *   1. 新增 `is_test`（1=历史测试版本）与 `test_note`（标记原因）两列；
 *   2. 按「无任何奖励/归因引用 + 奖励额度超常」自动识别存量测试版本；
 *   3. 服务层 `Invites::config()` 取最新版本时**跳过** is_test=1；
 *      即便被手工改成最高 version，也不会成为生效配置。
 *
 * 不改动任何既有列语义，down() 可完整回滚。
 */
class PeiyinInviteConfigTestMark extends Migrator
{
    public function up()
    {
        $table = $this->table('peiyin_invite_config');

        if (!$table->hasColumn('is_test')) {
            $table->addColumn('is_test', 'integer', [
                'limit'   => 1,
                'default' => 0,
                'null'    => false,
                'comment' => '1=历史测试版本，不参与生效配置选取',
                'after'   => 'risk_manual_level',
            ]);
        }
        if (!$table->hasColumn('test_note')) {
            $table->addColumn('test_note', 'string', [
                'limit'   => 255,
                'default' => '',
                'null'    => false,
                'comment' => '测试版本标记原因',
                'after'   => 'is_test',
            ]);
        }
        $table->addIndex(['is_test'], [
            'name' => 'idx_is_test',
        ]);
        $table->update();

        // ---- 存量识别：无引用 + 奖励额度超常 ----
        // 业务上「会员天数」合理上限 365（控制器已校验），但测试用例曾用到 30 天；
        // 「字符数」合理上限 1000000，测试用例曾用到 99999。
        // 判定条件刻意收窄为「同时满足：无引用 + 命中测试特征值」，
        // 避免把正常的高额度配置误标。
        $rows = \think\facade\Db::name('peiyin_invite_config')
            ->field('id, version, reward_days, reward_characters')
            ->select()
            ->toArray();

        $rewardUsed = \think\facade\Db::name('peiyin_invite_reward')
            ->group('config_id')->column('COUNT(*)', 'config_id');
        $attrUsed = \think\facade\Db::name('peiyin_invite_attr')
            ->group('config_id')->column('COUNT(*)', 'config_id');

        $marked = [];
        foreach ($rows as $r) {
            $cid  = (int)$r['id'];
            $used = (int)($rewardUsed[$cid] ?? 0) + (int)($attrUsed[$cid] ?? 0);
            if ($used > 0) {
                continue; // 有业务引用，绝不能标
            }
            $days  = (int)$r['reward_days'];
            $chars = (int)$r['reward_characters'];
            // 测试特征：99999 字符（T15/T16 用例写死值）或 30 天会员（用例写死值）
            if ($chars === 99999 || $days === 30) {
                \think\facade\Db::name('peiyin_invite_config')->where('id', $cid)->update([
                    'is_test'   => 1,
                    'test_note' => sprintf(
                        '历史测试版本：%d 天 / %d 字符，无业务引用，由第二批 A 收口自动标记',
                        $days,
                        $chars
                    ),
                ]);
                $marked[] = 'v' . $r['version'];
            }
        }

        echo $marked
            ? '已标记历史测试版本: ' . implode(', ', $marked) . "\n"
            : "未发现需标记的测试版本\n";
    }

    public function down()
    {
        $table = $this->table('peiyin_invite_config');
        if ($table->hasColumn('is_test')) {
            $table->removeIndexByName('idx_is_test');
            $table->removeColumn('is_test');
            $table->removeColumn('test_note');
            $table->update();
        }
    }
}
