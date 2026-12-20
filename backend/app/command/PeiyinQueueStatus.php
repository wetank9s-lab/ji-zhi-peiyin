<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

/**
 * 队列状态：给「检查运行状态」脚本读取，不对外暴露成 HTTP 接口。
 * 输出一行 JSON，便于脚本解析。
 */
class PeiyinQueueStatus extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:queue-status')->setDescription('输出队列与 worker 心跳状态（JSON）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $queued  = (int)Db::name('peiyin_task')->where('status', 'queued')->count();
        $running = (int)Db::name('peiyin_task')->where('status', 'running')->count();
        $oldest  = Db::name('peiyin_task')->where('status', 'queued')->order('id', 'asc')->value('created_at');

        $runtime  = (string)app()->getRuntimePath();
        $pidFile  = $runtime . 'peiyin-worker.pid';
        $pid      = is_file($pidFile) ? (int)trim((string)file_get_contents($pidFile)) : 0;

        $output->writeln(json_encode([
            'queued'          => $queued,
            'running'         => $running,
            'oldest_queued_at' => $oldest ?: null,
            'worker_pid_file' => $pid > 0 ? $pid : null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return 0;
    }
}
