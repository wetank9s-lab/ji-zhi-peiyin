<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;
use app\common\service\peiyin\AudioProbe;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\Storage;

/**
 * 背景音乐：补齐待确认的上传记录（正式探测）。
 *
 * 为什么会存在「待确认」记录：生产 PHP-FPM 的 disable_functions 禁用了
 * proc_open，HTTP 请求里跑不了 ffprobe。后台上传因此只做文件头初筛 + 落盘，
 * 以 status=0 建记录；由本命令在 CLI 侧补上真正的探测结论：
 *
 *   - 探测通过 → 写入真实 size / duration_ms，并把记录置为可用（status=1）
 *   - 探测失败 → 删除已落盘的文件、删除该条记录（不留「看似有效」的空壳）
 *
 * 这样既不放开 FPM 的危险函数，也没有跳过音频探测。
 *
 * 用法：
 *   php think peiyin:music-probe               处理全部待确认记录
 *   php think peiyin:music-probe --id=12       只处理指定 id
 *   php think peiyin:music-probe --dry-run     只检查不落库
 *   php think peiyin:music-probe --watch=30    每 30 秒轮询一次（常驻）
 */
class PeiyinMusicProbe extends Command
{
    /** 一次处理的上限，避免单次命令跑太久 */
    private const BATCH = 20;

    /**
     * 「待校验」最长容忍时间（分钟）。超过就判失败并写明原因。
     *
     * 正常路径下 crontab 每分钟跑一次，一条记录几秒内就出结果；
     * 这里的 TTL 只为兜住「ffprobe 用不了 / 存储读不出 / 反复异常」这类
     * 永远好不了的情况，避免记录无限停在「校验中」。
     */
    private const PENDING_TTL = 10;

    protected function configure(): void
    {
        $this->setName('peiyin:music-probe')
            ->addOption('id', null, Option::VALUE_REQUIRED, '只处理指定音乐 id')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只检查不落库')
            ->addOption('watch', null, Option::VALUE_REQUIRED, '常驻轮询间隔秒数')
            ->setDescription('补齐背景音乐上传的待确认记录（ffprobe 正式探测）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!AudioProbe::canExec()) {
            $output->writeln('<error>当前环境无法执行外部程序（proc_open 被禁用），本命令只能在 CLI 侧运行</error>');

            return 1;
        }

        $id     = (int)$input->getOption('id');
        $dryRun = (bool)$input->getOption('dry-run');
        $watch  = (int)$input->getOption('watch');

        if ($watch > 0) {
            $output->writeln('常驻模式，每 ' . max(5, $watch) . ' 秒检查一次待确认记录（Ctrl-C 退出）');
            while (true) {
                $this->runBatch($output, 0, $dryRun);
                $this->sweep($output, $dryRun);
                sleep(max(5, $watch));
            }
        }

        // 单次模式走 crontab（每分钟一次）。上一轮还没跑完时直接退出，
        // 避免两轮同时 materialize 同一个对象、并发改同一条记录。
        //
        // 锁文件建不出来（目录只读、属主不对）时**不放弃干活**，只是失去防重叠：
        // 探测失败会让音乐卡在「校验中」，比偶发并发更严重。
        $lockFile = rtrim((string)app()->getRuntimePath(), '/\\')
            . DIRECTORY_SEPARATOR . 'peiyin-music-probe.lock';
        $fp = @fopen($lockFile, 'c');
        if ($fp === false) {
            Log::warning('[peiyin] music-probe 无法创建锁文件，本轮不防重叠：' . $lockFile);
        } elseif (!flock($fp, LOCK_EX | LOCK_NB)) {
            $output->writeln('<comment>上一轮仍在运行，本次跳过</comment>');
            fclose($fp);

            return 0;
        }

        try {
            $n = $this->runBatch($output, $id, $dryRun);

            // 超时收口：只查 --id 时不动全局，避免误伤
            if ($id <= 0) {
                $n += $this->sweep($output, $dryRun);
            }

            $output->writeln('处理完成，共 ' . $n . ' 条');
        } finally {
            if ($fp !== false) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        }

        return 0;
    }

    /**
     * @return int 处理条数
     */
    private function runBatch(Output $output, int $onlyId, bool $dryRun): int
    {
        return $this->runLibrary($output, $onlyId, $dryRun)
             + $this->runUserUploads($output, $onlyId, $dryRun);
    }

    /** 官方音乐库：失败即删除（后台可见、无归属人，留空壳没有意义） */
    private function runLibrary(Output $output, int $onlyId, bool $dryRun): int
    {
        $q = Db::name('peiyin_music')->where('status', 0)->where('duration_ms', 0);
        if ($onlyId > 0) {
            $q->where('id', $onlyId);
        }
        $rows = $q->order('id', 'asc')->limit(self::BATCH)->select()->toArray();

        if ($rows === []) {
            return 0;
        }

        $done = 0;
        foreach ($rows as $row) {
            $id  = (int)$row['id'];
            $key = (string)$row['storage_key'];
            $tmp = '';

            try {
                // 探测需要真实本地文件：从存储取回到临时目录
                $tmp = $this->materialize($key);
                if ($tmp === '') {
                    // 读不到文件说明存储已丢失，这条记录没有意义，清掉
                    $output->writeln('  <error>music#' . $id . ' 存储文件缺失 → 删除记录</error>');
                    if (!$dryRun) {
                        Db::name('peiyin_music')->where('id', $id)->delete();
                        $this->audit('music', $id, '存储文件缺失');
                    }
                    $done++;
                    continue;
                }

                $probe = AudioProbe::probe($tmp);
                if (!$probe['ok'] || !AudioProbe::isMp3Container($probe)) {
                    $reason = (string)($probe['reason'] ?: '不是可用的 MP3');
                    $output->writeln('  <error>music#' . $id . ' 探测未通过：' . $reason . ' → 删除记录与文件</error>');
                    if (!$dryRun) {
                        Storage::delete($key);
                        Db::name('peiyin_music')->where('id', $id)->delete();
                        $this->audit('music', $id, $reason);
                    }
                    $done++;
                    continue;
                }

                if ((int)$probe['durationMs'] <= 0) {
                    $output->writeln('  <error>music#' . $id . ' 读不到时长 → 删除记录与文件</error>');
                    if (!$dryRun) {
                        Storage::delete($key);
                        Db::name('peiyin_music')->where('id', $id)->delete();
                        $this->audit('music', $id, '读不到时长');
                    }
                    $done++;
                    continue;
                }

                $output->writeln('  <info>music#' . $id . ' 通过：' . $probe['durationMs'] . 'ms / '
                    . $probe['size'] . ' 字节 / ' . $probe['codec'] . ' → 置为可用</info>');

                if (!$dryRun) {
                    // 只回填 size/duration 并置为启用。注意这里不碰「管理员原本设为停用」的情况：
                    // 待确认记录的 status=0 是「还没校验」，不是「管理员停用」，
                    // 两者都表现为 status=0，靠 duration_ms=0 区分。校验通过后置 1 是对的；
                    // 管理员若在等待期间把它停用，那也是从这次置 1 之后再手动停用，
                    // 不会被本命令「自动启用」——因为本命令只处理 duration_ms=0 的行。
                    Db::name('peiyin_music')->where('id', $id)->update([
                        'size'        => (int)$probe['size'],
                        'duration_ms' => (int)$probe['durationMs'],
                        'status'      => 1,
                        'updated_at'  => date('Y-m-d H:i:s'),
                    ]);
                }
                $done++;
            } catch (\Throwable $e) {
                Log::error('[peiyin] music-probe music#' . $id . ' 异常：' . get_class($e) . ' '
                    . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
                $output->writeln('  <error>music#' . $id . ' 异常：' . $e->getMessage() . '</error>');
                if (!$dryRun) {
                    // 异常不吞：标为待重试状态，交给超时兜底，不让它无限「校验中」
                    $this->touchPending($id);
                }
            } finally {
                if ($tmp !== '' && is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }

        return $done;
    }

    /** 用户上传：失败标记 invalid 并写原因（用户自己要看到为什么不行） */
    private function runUserUploads(Output $output, int $onlyId, bool $dryRun): int
    {
        $q = Db::name('peiyin_music_upload')->where('status', 'pending');
        if ($onlyId > 0) {
            $q->where('id', $onlyId);
        }
        $rows = $q->order('id', 'asc')->limit(self::BATCH)->select()->toArray();

        if ($rows === []) {
            return 0;
        }

        $done = 0;
        foreach ($rows as $row) {
            $id  = (int)$row['id'];
            $key = (string)$row['storage_key'];
            $tmp = '';

            try {
                $tmp = $this->materialize($key);
                if ($tmp === '') {
                    $output->writeln('  <error>upload#' . $id . ' 存储文件缺失 → 标记无效</error>');
                    if (!$dryRun) {
                        $this->markUploadInvalid($id, '文件已丢失，请重新上传');
                        $this->audit('upload', $id, '存储文件缺失');
                    }
                    $done++;
                    continue;
                }

                $probe = AudioProbe::probe($tmp);
                if (!$probe['ok'] || !AudioProbe::isMp3Container($probe) || (int)$probe['durationMs'] <= 0) {
                    $reason = (string)($probe['reason'] ?: '音频无法解码');
                    $output->writeln('  <error>upload#' . $id . ' 探测未通过：' . $reason . ' → 标记无效</error>');
                    if (!$dryRun) {
                        $this->markUploadInvalid($id, $reason);
                        $this->audit('upload', $id, $reason);
                    }
                    $done++;
                    continue;
                }

                $output->writeln('  <info>upload#' . $id . ' 通过：' . $probe['durationMs'] . 'ms / '
                    . $probe['size'] . ' 字节 → 置为可用</info>');

                if (!$dryRun) {
                    Db::name('peiyin_music_upload')->where('id', $id)->update([
                        'size'          => (int)$probe['size'],
                        'duration_ms'   => (int)$probe['durationMs'],
                        'status'        => 'ready',
                        'error_message' => '',
                        'updated_at'    => date('Y-m-d H:i:s'),
                    ]);
                }
                $done++;
            } catch (\Throwable $e) {
                Log::error('[peiyin] music-probe upload#' . $id . ' 异常：' . get_class($e) . ' '
                    . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
                $output->writeln('  <error>upload#' . $id . ' 异常：' . $e->getMessage() . '</error>');
                if (!$dryRun) {
                    $this->touchUploadPending($id);
                }
            } finally {
                if ($tmp !== '' && is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }

        return $done;
    }

    /** 校验失败：保留记录与文件，写明原因，让用户看到具体问题并可重新上传 */
    private function markUploadInvalid(int $id, string $reason): void
    {
        Db::name('peiyin_music_upload')->where('id', $id)->update([
            'status'        => 'invalid',
            'error_message' => mb_substr($reason, 0, 200, 'UTF-8'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /** 把存储里的对象取到本地临时文件，返回路径；失败返回空串 */
    private function materialize(string $key): string
    {
        $bin = Storage::tryRead($key);
        if ($bin === '') {
            return '';
        }
        $dir = rtrim((string)app()->getRootPath(), '/\\')
            . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'peiyin-music-probe';
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return '';
        }
        $path = $dir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(6)) . '.mp3';
        if (@file_put_contents($path, $bin, LOCK_EX) === false) {
            return '';
        }

        return $path;
    }

    /** 探测失败留一条后台审计，便于事后追查 */
    private function audit(string $kind, int $id, string $reason): void
    {
        try {
            Grants::logAdmin(0, 'reject_music', 0, 0, [
                'kind'   => $kind,
                'id'     => $id,
                'reason' => mb_substr($reason, 0, 120, 'UTF-8'),
            ], '上传音乐探测未通过');
        } catch (\Throwable $e) {
            // 审计失败不影响主流程，但要在日志里留痕
            Log::warning('[peiyin] music-probe 审计写入失败：' . $e->getMessage());
        }
    }

    /**
     * 异常时的兜底：刷新 updated_at，让「待重试多久」可观测。
     *
     * 不能只是 continue —— 那样记录会永远停在「校验中」，用户看着一个
     * 既不可用、也不报错的条目。这里不直接判失败（可能是临时 IO 抖动），
     * 但 updated_at 会被超时扫描（sweep）用来兜底收口。
     */
    private function touchPending(int $id): void
    {
        try {
            Db::name('peiyin_music')->where('id', $id)
                ->update(['updated_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            Log::warning('[peiyin] music-probe touchPending #' . $id . ' 失败：' . $e->getMessage());
        }
    }

    private function touchUploadPending(int $id): void
    {
        try {
            Db::name('peiyin_music_upload')->where('id', $id)
                ->update(['updated_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            Log::warning('[peiyin] music-probe touchUploadPending #' . $id . ' 失败：' . $e->getMessage());
        }
    }

    /**
     * 超时收口：超过 PENDING_TTL 分钟仍是「待校验」的，判定为失败并写明原因。
     *
     * 触发条件很窄（只有真正卡住的才会命中）：
     *   - 官方库：status=0 且 duration_ms=0 且 updated_at 早于 TTL
     *     → 说明 ffprobe 始终跑不通（如 ffprobe 被卸载、存储读不出），
     *       删记录 + 删文件，不留「校验中」空壳。
     *   - 用户上传：status='pending' 且 updated_at 早于 TTL
     *     → 标记 invalid 并写 error_message，用户能看到原因。
     */
    private function sweep(Output $output, bool $dryRun): int
    {
        $deadline = date('Y-m-d H:i:s', time() - self::PENDING_TTL * 60);
        $n = 0;

        $lib = Db::name('peiyin_music')
            ->where('status', 0)->where('duration_ms', 0)
            ->where('updated_at', '<', $deadline)
            ->select()->toArray();
        foreach ($lib as $row) {
            $id = (int)$row['id'];
            $output->writeln('  <error>music#' . $id . ' 超过 ' . self::PENDING_TTL . ' 分钟仍待校验 → 判失败并清理</error>');
            if (!$dryRun) {
                try { Storage::delete((string)$row['storage_key']); } catch (\Throwable $e) {
                    Log::warning('[peiyin] sweep 删除存储失败 music#' . $id . '：' . $e->getMessage());
                }
                Db::name('peiyin_music')->where('id', $id)->delete();
                $this->audit('music', $id, '校验超时');
            }
            $n++;
        }

        $ups = Db::name('peiyin_music_upload')
            ->where('status', 'pending')->where('updated_at', '<', $deadline)
            ->select()->toArray();
        foreach ($ups as $row) {
            $id = (int)$row['id'];
            $output->writeln('  <error>upload#' . $id . ' 超过 ' . self::PENDING_TTL . ' 分钟仍待校验 → 标记无效</error>');
            if (!$dryRun) {
                $this->markUploadInvalid($id, '校验超时，请重新上传');
                $this->audit('upload', $id, '校验超时');
            }
            $n++;
        }

        return $n;
    }
}
