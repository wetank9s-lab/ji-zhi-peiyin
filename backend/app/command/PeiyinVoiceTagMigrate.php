<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\common\service\peiyin\VoiceTags;

/**
 * 旧数据迁移：分类 + 自由文本标签 → 音色标签关联。
 *
 * 规则（保守，不猜）：
 * 1) 旧分类：同名标签不存在才创建（沿用原分类的名称/排序/状态），然后把挂了该分类的音色转成关联；
 * 2) 旧自由文本标签：只有**与标签完全同名**的项才转成关联；
 *     其余值一律原样留在 `peiyin_voice.tags`，不删除、不自动建标签、不猜测归类；
 * 3) 整个过程幂等，可重复执行；不动音色的上架/默认/验证/合成参数。
 *
 * 用法：php think peiyin:voice-tag-migrate [--dry-run]
 */
class PeiyinVoiceTagMigrate extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:voice-tag-migrate')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只打印将要做的事，不写库')
            ->setDescription('把旧分类与同名自由标签迁移为音色标签关联');
    }

    protected function execute(Input $input, Output $output): int
    {
        $dry = (bool)$input->getOption('dry-run');

        if (!VoiceTags::tableReady()) {
            $output->writeln('<error>标签表还没建，请先执行迁移：php think migrate:run</error>');
            return 1;
        }

        // 先补齐预置标签（幂等，不影响运营已改过的行）
        $seed = $dry ? ['created' => []] : VoiceTags::seedPresets();
        if (!$dry && $seed['created'] !== []) {
            $output->writeln('  + 预置标签：' . implode('、', $seed['created']));
        }

        $now = date('Y-m-d H:i:s');

        // ---- 1. 旧分类 → 标签 ----
        $catMap = [];   // 旧分类 id => 标签 id
        if ($this->hasTable('peiyin_voice_category')) {
            $cats = Db::name('peiyin_voice_category')->order('id asc')->select()->toArray();
            foreach ($cats as $c) {
                $name = trim((string)$c['name']);
                if ($name === '') {
                    continue;
                }
                $tag = Db::name('peiyin_voice_tag')->where('name', $name)->find();
                if ($tag) {
                    $catMap[(int)$c['id']] = (int)$tag['id'];
                    $output->writeln('  = 分类已存在同名标签：' . $name);
                    continue;
                }
                if ($dry) {
                    $output->writeln('  + 将由分类创建标签：' . $name);
                    $catMap[(int)$c['id']] = 0;
                    continue;
                }
                $tid = (int)Db::name('peiyin_voice_tag')->insertGetId([
                    'name' => $name, 'sort' => (int)$c['sort'], 'status' => (int)$c['status'],
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $catMap[(int)$c['id']] = $tid;
                $output->writeln('  + 由分类创建标签：' . $name);
            }
        }

        // ---- 2. 遍历音色 ----
        $voices = Db::name('peiyin_voice')->field('id,code,name,tags,category_id')->select()->toArray();
        $linked = 0; $skipped = [];
        foreach ($voices as $v) {
            $vid = (int)$v['id'];
            $want = [];

            $cid = (int)($v['category_id'] ?? 0);
            if ($cid > 0 && !empty($catMap[$cid])) {
                $want[] = $catMap[$cid];
            }

            $tokens = array_values(array_filter(array_map('trim', explode(',', (string)($v['tags'] ?? ''))), fn($s) => $s !== ''));
            foreach ($tokens as $token) {
                $tag = Db::name('peiyin_voice_tag')->where('name', $token)->find();
                if ($tag) {
                    $want[] = (int)$tag['id'];
                } else {
                    // 记录未匹配项：保留在旧字段，不建标签
                    $skipped[$token][] = $v['code'] . '/' . $v['name'];
                }
            }

            $want = array_values(array_unique($want));
            $before = $dry ? [] : array_map('intval', Db::name('peiyin_voice_tag_rel')->where('voice_id', $vid)->column('tag_id'));
            if ($want === $before) {
                continue;
            }
            if ($dry) {
                if ($want !== []) {
                    $output->writeln('  ~ 将关联 ' . $v['code'] . ' → ' . implode(',', $want));
                }
                continue;
            }
            VoiceTags::syncVoice($vid, $want);
            $linked++;
        }

        // ---- 3. 处理结果汇总 ----
        $output->writeln('');
        $output->writeln('==== 迁移结果 ====');
        $output->writeln('旧分类数：' . count($catMap) . ($dry ? '（dry-run 未写入）' : ''));
        $output->writeln('本次更新关联的音色数：' . $linked);
        $output->writeln('未匹配的自由文本标签（已原样保留在 peiyin_voice.tags）：');
        if ($skipped === []) {
            $output->writeln('  （无）');
        }
        foreach ($skipped as $token => $who) {
            $output->writeln('  - ' . $token . '  ← ' . implode('、', array_slice($who, 0, 5)) . (count($who) > 5 ? ' 等' : ''));
        }

        if (!$dry) {
            $output->writeln('');
            $output->writeln('标签与关联总数：tag=' . Db::name('peiyin_voice_tag')->count()
                . '，rel=' . Db::name('peiyin_voice_tag_rel')->count());
        }

        return 0;
    }

    private function hasTable(string $short): bool
    {
        try {
            Db::name($short)->limit(1)->select();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
