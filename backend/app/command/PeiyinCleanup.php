<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Log;
use app\common\service\peiyin\BgMusic;
use app\common\service\peiyin\Quota;
use app\common\service\peiyin\Tasks;
use app\common\service\peiyin\Storage;
use think\facade\Db;

/**
 * 到期清理：删除过期作品文件并标记 expired；把过期额度批次置为 expired；
 * 回收卡在 running 的僵尸任务；清理没有作品记录引用的孤立音频文件。
 * 可重复执行，重复执行不会再产生副作用。
 *
 * 用法：php think peiyin:cleanup [--dry-run] [--limit=200] [--stale-minutes=15] [--orphan-minutes=60]
 */
class PeiyinCleanup extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:cleanup')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出待处理条目不实际删除')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多处理作品数', '200')
            ->addOption('stale-minutes', null, Option::VALUE_REQUIRED, 'running 超过多少分钟判定为僵尸任务', '15')
            ->addOption('queued-minutes', null, Option::VALUE_REQUIRED, 'queued 超过多少分钟判定为无人消费', '30')
            ->addOption('orphan-minutes', null, Option::VALUE_REQUIRED, '无作品记录引用的音频文件超过多少分钟才清理', '60')
            ->setDescription('清理过期作品与额度批次，回收僵尸任务与孤立音频');
    }

    protected function execute(Input $input, Output $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');
        $limit  = (int)($input->getOption('limit') ?: 200);
        $now    = date('Y-m-d H:i:s');

        // ---- 1. 过期作品 ----
        $works = Db::name('peiyin_work')
            ->where('status', 'ready')
            ->where('expires_at', '<=', $now)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $deleted = 0;
        foreach ($works as $work) {
            if ($dryRun) {
                $output->writeln('待删除 work_id=' . $work['id'] . ' key=' . $work['storage_key']);
                continue;
            }
            $ok = Storage::delete((string)$work['storage_key']);
            Db::name('peiyin_work')->where('id', $work['id'])->update([
                'status' => $ok ? 'expired' : 'ready',
            ]);
            if ($ok) {
                $deleted++;
            }
        }

        // ---- 2. 过期额度批次 ----
        $grants = Db::name('peiyin_grant')->where('status', 'active')->where('expires_at', '<=', $now)->count();
        if (!$dryRun && $grants > 0) {
            Db::name('peiyin_grant')->where('status', 'active')->where('expires_at', '<=', $now)
                ->update(['status' => 'expired']);
        }

        // ---- 3. 僵尸任务回收 ----
        // worker 被杀后任务会一直停在 running，预扣的额度永远不会结算或返还。
        // 这里只做「状态不明 + 返还」，绝不自动重跑收费接口（重跑必须由用户显式发起）。
        $staleMinutes = max(1, (int)($input->getOption('stale-minutes') ?: 15));
        $staleBefore  = date('Y-m-d H:i:s', time() - $staleMinutes * 60);
        $stale = Db::name('peiyin_task')
            ->where('status', 'running')
            ->where('started_at', '<=', $staleBefore)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $reaped = 0;
        foreach ($stale as $task) {
            if ($dryRun) {
                $output->writeln('待回收 task_id=' . $task['id'] . ' started_at=' . $task['started_at'] . ' 字数=' . $task['characters']);
                continue;
            }
            if ($this->reapOne((int)$task['id'])) {
                $reaped++;
            }
        }

        // ---- 3.5 排队超时回收 ----
        // worker 长期不可用时任务会一直 queued，预扣额度既不动也不退。
        // 只回收「从未被认领」（started_at 为空）的，已经调用过上游的绝不回炉重跑。
        $queuedMinutes = max(1, (int)($input->getOption('queued-minutes') ?: 30));
        $queuedBefore  = date('Y-m-d H:i:s', time() - $queuedMinutes * 60);
        $stuckQueued = Db::name('peiyin_task')
            ->where('status', 'queued')
            ->whereNull('started_at')
            ->where('created_at', '<=', $queuedBefore)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $reclaimed = 0;
        foreach ($stuckQueued as $task) {
            if ($dryRun) {
                $output->writeln('待回收排队任务 task_id=' . $task['id'] . ' created_at=' . $task['created_at'] . ' 字数=' . $task['characters']);
                continue;
            }
            if (Tasks::reclaimQueued((int)$task['id'], 'QUEUE_TIMEOUT', '排队超时，请稍后重新提交')) {
                $reclaimed++;
            }
        }

        // ---- 4. 孤立音频 ----
        $orphanMinutes = max(1, (int)($input->getOption('orphan-minutes') ?: 60));
        $orphans = $dryRun || Storage::disk() === 'local'
            ? $this->sweepOrphans($orphanMinutes, $limit, $dryRun, $output)
            : 0;

        // ---- 5. 用户上传音乐 ----
        // 只清「超过保留期且没有任何任务引用」的素材；被引用的永远不动。
        $uploadStats = ['scanned' => 0, 'removed' => 0, 'keptInUse' => 0];
        if ($dryRun) {
            $uploadStats = $this->previewUploadCleanup($output);
        } else {
            try {
                $uploadStats = BgMusic::cleanupUploads(BgMusic::UPLOAD_RETENTION_DAYS, $limit);
            } catch (\Throwable $e) {
                Log::warning('[peiyin] cleanup 音乐素材清理失败：' . $e->getMessage());
            }
        }

        // ---- 6. 过期人声中间结果 ----
        // 混音失败留下的人声中间结果：超过保留时长且任务已终结的，删掉。
        // 仍处于 running 的绝不删——恢复时还要用。
        $inter = $dryRun ? 0 : $this->sweepIntermediate($limit);

        $output->writeln(($dryRun ? '<comment>[dry-run] </comment>' : '')
            . '过期作品处理 ' . $deleted . ' / ' . count($works)
            . '，过期额度批次 ' . $grants
            . '，僵尸任务回收 ' . $reaped . ' / ' . count($stale)
            . '，排队超时回收 ' . $reclaimed . ' / ' . count($stuckQueued)
            . '，孤立文件清理 ' . $orphans
            . '，音乐素材清理 ' . $uploadStats['removed'] . ' / ' . $uploadStats['scanned']
            . '（在用保留 ' . $uploadStats['keptInUse'] . '）'
            . '，人声中间结果清理 ' . $inter);
        return 0;
    }

    /** dry-run：只列出将被清理的音乐素材 */
    protected function previewUploadCleanup(Output $output): array
    {
        $cutoff = date('Y-m-d H:i:s', time() - BgMusic::UPLOAD_RETENTION_DAYS * 86400);
        $rows = Db::name('peiyin_music_upload')
            ->where('status', 'ready')->where('created_at', '<=', $cutoff)
            ->order('id', 'asc')->select()->toArray();
        $referenced = BgMusic::referencedUploadIds();
        $kept = 0;
        foreach ($rows as $r) {
            if (in_array((int)$r['id'], $referenced, true)) {
                $kept++;
                continue;
            }
            $output->writeln('待清理上传素材 id=' . $r['id'] . ' user=' . $r['user_id'] . ' created_at=' . $r['created_at']);
        }

        return ['scanned' => count($rows), 'removed' => count($rows) - $kept, 'keptInUse' => $kept];
    }

    /**
     * 清理过期的人声中间结果。
     * 只处理：key 非空、写入时间早于保留时长、且任务已不在 running。
     */
    protected function sweepIntermediate(int $limit): int
    {
        $hours  = max(1, (int)\think\facade\Config::get('peiyin.music.intermediate_hours', 24));
        $before = date('Y-m-d H:i:s', time() - $hours * 3600);
        $rows = Db::name('peiyin_task')
            ->where('voice_intermediate_key', '<>', '')
            ->where('voice_intermediate_at', '<=', $before)
            ->where('status', '<>', 'running')
            ->order('id', 'asc')->limit($limit)->select()->toArray();

        $n = 0;
        foreach ($rows as $t) {
            if (Storage::delete((string)$t['voice_intermediate_key'])) {
                Db::name('peiyin_task')->where('id', $t['id'])->update([
                    'voice_intermediate_key' => '',
                    'voice_intermediate_at'  => null,
                ]);
                $n++;
            }
        }

        return $n;
    }

    /**
     * 把一条 running 任务转成 uncertain 并返还额度。
     *
     * 与 worker 的完成路径互斥：两边都以 `WHERE id=? AND status='running'` 条件更新为准，
     * 受影响行数为 0 说明对方先到，本次必须放弃（不重复返还）。
     */
    protected function reapOne(int $taskId): bool
    {
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $won = Db::name('peiyin_task')
                ->where('id', $taskId)
                ->where('status', 'running')
                ->update([
                    'status'        => 'uncertain',
                    'error_code'    => 'WORKER_STALE',
                    'error_message' => '生成任务超时未回执，额度已返还，请重新生成',
                    'finished_at'   => $now,
                    'updated_at'    => $now,
                ]);

            if ($won !== 1) {
                Db::rollback();
                Log::info('[peiyin] cleanup 跳过 task ' . $taskId . '：已被 worker 抢先处置');
                return false;
            }

            Quota::refund($taskId);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('[peiyin] cleanup 回收 task ' . $taskId . ' 失败：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 清理没有作品记录引用的音频文件。
     *
     * 与「正常作品到期清理」是两条独立路径，互不替代：
     *   - 正常作品的删除只由 expires_at 驱动（step 1），这里**绝不**按文件年龄删有作品记录的音频；
     *   - 这里只处理「写了文件但最终没落库」的残留（worker 被回收、进程被杀等）。
     *
     * 只处理本地磁盘：本地目录可直接遍历。COS 侧没有本地 mtime，
     * 不能用同一套逻辑，也不建议用生命周期规则代替——见 07-REAL-INTEGRATION.md。
     */
    protected function sweepOrphans(int $minutes, int $limit, bool $dryRun, Output $output): int
    {
        if (Storage::disk() !== 'local') {
            $output->writeln('<comment>孤立文件清理跳过：当前存储不是本地磁盘</comment>');
            return 0;
        }

        $root = Storage::localRoot() . DIRECTORY_SEPARATOR . 'works';
        if (!is_dir($root)) {
            return 0;
        }

        // 下限保护：落盘与落库之间的窗口只有毫秒级，但不允许配置到 5 分钟以内，
        // 免得极慢的收尾把正在完成的作品文件当成孤立文件删掉。
        $minutes = max(5, $minutes);
        $cutoff  = time() - $minutes * 60;
        $count   = 0;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'mp3') {
                continue;
            }
            if ($file->getMTime() > $cutoff) {
                continue; // 可能是正在生成的临时文件，留到下一轮
            }
            if ($count >= $limit) {
                break;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(Storage::localRoot()) + 1));
            $exists = Db::name('peiyin_work')->where('storage_key', $relative)->count();
            if ($exists > 0) {
                continue;
            }

            if ($dryRun) {
                $output->writeln('待删除孤立文件 ' . $relative);
            } else {
                @unlink($file->getPathname());
                Log::warning('[peiyin] cleanup 删除孤立音频 ' . $relative);
            }
            $count++;
        }

        return $count;
    }
}
