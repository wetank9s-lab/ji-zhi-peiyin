<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Log;
use think\facade\Db;
use app\common\service\peiyin\AudioProbe;
use app\common\service\peiyin\Mixer;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Storage;
use app\common\service\peiyin\SynthAccounts;
use app\common\service\peiyin\Tasks;
use app\common\service\peiyin\Tts;
use app\common\service\peiyin\Voices;
use app\common\service\peiyin\Works;

/**
 * 生成任务 worker：认领排队任务 → 调上游 → 存私有文件 → 结算；失败返还。
 * 用法：php think peiyin:worker [--once] [--limit=1]
 *
 * 收尾一律走 Tasks::finalizeWithWork / finalizeAsFailed 的条件更新，
 * 与 peiyin:cleanup 的超时回收互斥：谁先把 running 改掉，谁才有权处置额度。
 */
class PeiyinWorker extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:worker')
            ->addOption('once', null, Option::VALUE_NONE, '只处理一个任务后退出')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '最多处理多少个任务')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只解析并打印任务将使用的配置，不认领、不调用上游')
            ->setDescription('处理配音生成任务');
    }

    protected function execute(Input $input, Output $output): int
    {
        if ((bool)$input->getOption('dry-run')) {
            return $this->dryRun($output);
        }

        $once  = (bool)$input->getOption('once');
        $limit = (int)($input->getOption('limit') ?: 0);
        $done  = 0;

        // 停止信号：由「停止本项目服务」脚本放置，worker 处理完手头任务后自行退出，
        // 不用强杀，避免任务停在 running 导致预占额度悬挂。
        $runtimeDir = (string)app()->getRuntimePath();
        $stopFile   = $runtimeDir . 'peiyin-worker.stop';
        $pidFile    = $runtimeDir . 'peiyin-worker.pid';
        @file_put_contents($pidFile, (string)getmypid());

        try {
        while (true) {
            if (is_file($stopFile)) {
                @unlink($stopFile);
                $output->writeln('<comment>收到停止信号，已处理完当前任务，worker 退出</comment>');
                break;
            }

            $task = Tasks::claimNext();
            if (!$task) {
                if ($once || $limit > 0) {
                    break;
                }
                sleep(2);
                continue;
            }
            $this->runTask($task, $output);
            $done++;
            if (($once && $done >= 1) || ($limit > 0 && $done >= $limit)) {
                break;
            }
        }

        } finally {
            // 正常退出或被 Ctrl+C 打断都要清掉 pid，避免状态检查读到过期进程号
            @unlink($pidFile);
        }

        $output->writeln('<info>worker 结束，处理 ' . $done . ' 个任务</info>');
        return 0;
    }

    protected function runTask(array $task, Output $output): void
    {
        $taskId = (int)$task['id'];
        // 先按任务快照还原音色；只有迁移前的老任务没有快照时才回落到当前音色
        $voice = Tasks::voiceFromSnapshot($task) ?: Voices::find((string)$task['voice_id']);
        if (!$voice) {
            $this->fail($taskId, 'failed', 'VOICE_UNAVAILABLE', '该音色已不可用，请重新选择音色', $output);
            return;
        }

        $storageKey  = '';
        $intermediate = '';
        try {
            // 每个任务都重新读库：后台改完音色/账号/设置，下一单即生效，worker 不用重启。
            // 账号优先用任务提交时记下的快照，避免进行中的任务被后来的改动改到别的账号。
            $accountId = (int)($task['account_id'] ?? 0) ?: (int)($voice['account_id'] ?? 0);
            $version   = (int)($task['account_version'] ?? 0);
            $account   = $accountId > 0 ? SynthAccounts::resolveForCall($accountId, $version) : null;

            $params = json_decode((string)$task['params_json'], true) ?: [];

            // ---- 人声 ----
            // 恢复场景：上一轮已经合成过人声（混音阶段失败），直接复用，绝不重新调用收费接口。
            $reused = $this->reuseIntermediate($task, $output);
            if ($reused !== null) {
                $result       = $reused['result'];
                $intermediate = $reused['key'];
                $output->writeln('<comment>task ' . $taskId . ' 复用人声中间结果，不调用上游</comment>');
            } else {
                $result = Tts::synthesize($voice, (string)$task['text'], $params, (int)$task['user_id'], $account);
            }

            // ---- 背景音乐（有才做）----
            $result = $this->maybeMix($task, $result, $output, $intermediate);

            // 先落私有存储，成功后才有资格去抢状态转换
            $storageKey = Works::storeAudio($task, $result);

            if (!Tasks::finalizeWithWork($task, $result, $storageKey)) {
                // 任务已被超时回收（或已被其它 worker 处理）：不结算、不发布作品，
                // 刚写进去的音频必须删掉，避免留下可被直接访问的孤立文件。
                Storage::delete($storageKey);
                $output->writeln('<comment>task ' . $taskId . ' 已被回收，放弃结算并删除临时音频</comment>');
                return;
            }

            // 成品已落库：人声中间结果没用了，立刻清掉，不留私有垃圾
            if ($intermediate !== '') {
                Storage::delete($intermediate);
                Db::name('peiyin_task')->where('id', $taskId)
                    ->update(['voice_intermediate_key' => '', 'voice_intermediate_at' => null]);
            }

            $music = Tasks::musicFromSnapshot($task);
            $output->writeln('<info>task ' . $taskId . ' 成功：' . strlen($result['bytes']) . ' 字节'
                . ($music ? ' / 含背景音乐 ' . $music['name'] . '（' . $music['level'] . ' 级）' : ' / 无背景音乐')
                . '</info>');
        } catch (PeiyinException $e) {
            $this->logDetail($taskId, $e);
            $uncertain = in_array($e->bizCode, ['UPSTREAM_INTERRUPTED', 'UPSTREAM_TIMEOUT', 'UPSTREAM_INCOMPLETE'], true);
            $this->fail($taskId, $uncertain ? 'uncertain' : 'failed', $e->bizCode, $e->getMessage(), $output);
            if ($storageKey !== '') {
                Storage::delete($storageKey);
            }
        } catch (\Throwable $e) {
            Log::error('[peiyin] task ' . $taskId . ' 异常：' . $e->getMessage() . "\n" . $e->getTraceAsString());
            $this->fail($taskId, 'failed', 'SYSTEM_ERROR', '生成过程出现异常', $output);
            if ($storageKey !== '') {
                Storage::delete($storageKey);
            }
        }
    }

    /**
     * 混音阶段。
     *
     * 三条硬约束：
     * 1. 无背景音乐 → 原样返回，不额外转码（保持原有链路的字节与行为完全不变）；
     * 2. 混音前先把人声落成中间结果，混音失败后恢复时复用它，绝不重新调用收费接口；
     * 3. 混音没成功就不能把纯人声当成成功作品——调用方会把它终结为失败并返还额度。
     */
    private function maybeMix(array $task, array $result, Output $output, string &$intermediate): array
    {
        $music = Tasks::musicFromSnapshot($task);
        if ($music === null) {
            // 无背景音乐：原有链路，不转码、不改字节。
            // 但作品时长仍要如实写下来（前台进度条与列表都要用），
            // 这里只本地探测一次，不做任何编码，失败就当 0 不影响成功。
            if (empty($result['duration_ms'])) {
                $result['duration_ms'] = $this->probeDuration($result['bytes']);
            }

            return $result;
        }
        $taskId = (int)$task['id'];

        $cap = AudioProbe::capability();
        if (!$cap['ready']) {
            throw new PeiyinException(
                'MUSIC_CAPABILITY_MISSING',
                '背景音乐暂不可用，请关闭背景音乐后重新生成',
                503,
                '缺少 ' . implode('、', $cap['missing'])
            );
        }

        $dir = '';
        try {
            // 1) 先把人声落成受控本地文件：既是混音输入，也是失败恢复的中间结果
            $dir = AudioProbe::makeTempDir();
            $voicePath = $dir . DIRECTORY_SEPARATOR . 'voice.mp3';
            if (file_put_contents($voicePath, $result['bytes'], LOCK_EX) === false) {
                throw new PeiyinException('MIX_TEMP_FAILED', '背景音乐混音失败，请重试', 500);
            }

            $intermediate = $this->saveIntermediate($task, $result);

            // 2) 音乐落本地（COS 上要先下载；只处理受控本地文件，不接受 URL）
            $musicPath = $dir . DIRECTORY_SEPARATOR . 'music.mp3';
            $this->fetchMusic($music, $musicPath);

            // 3) 混音
            $outPath = $dir . DIRECTORY_SEPARATOR . 'mixed.mp3';
            $mix = Mixer::mix($voicePath, $musicPath, $outPath, $music);
            if (!$mix['ok']) {
                throw new PeiyinException('MIX_FAILED', '背景音乐处理失败，请稍后重试', 500, $mix['reason']);
            }

            $bytes = (string)file_get_contents($outPath);
            if ($bytes === '') {
                throw new PeiyinException('MIX_FAILED', '背景音乐处理失败，请稍后重试', 500, '输出为空');
            }

            // 4) 实际用的混音参数落库，事后能回答「这首是怎么混的」
            //    档位以任务快照为准（在途任务不受后台改默认值影响），
            //    其余字段（人声/音乐实测 LUFS、实际增益、采样率、淡入淡出）取自本次真实执行。
            Db::name('peiyin_task')->where('id', $taskId)->update([
                'mix_params_json' => mb_substr(json_encode(array_merge($mix, [
                    'params_version' => Mixer::PARAMS_VERSION,
                    'level'          => (int)$music['level'],
                    'level_label'    => Mixer::levelLabel((int)$music['level']),
                    'offset_db'      => Mixer::offsetFor((int)$music['level']),
                ]), JSON_UNESCAPED_UNICODE), 0, 1000, 'UTF-8'),
            ]);

            $output->writeln('<info>task ' . $taskId . ' 混音完成：' . $mix['durationMs'] . 'ms</info>');

            // 保持原 result 的其余字段（request_id / usage_characters 等）不变，只换音频与时长
            $result['bytes']       = $bytes;
            $result['duration_ms'] = $mix['durationMs'];

            return $result;
        } finally {
            if ($dir !== '') {
                AudioProbe::removeDir($dir);
            }
        }
    }

    /**
     * 只探测一段内存音频的时长（毫秒），不做任何转码。
     * 探测失败返回 0：时长缺失不该让一个已经合成成功的任务失败。
     */
    private function probeDuration(string $bytes): int
    {
        if ($bytes === '') {
            return 0;
        }
        $dir = '';
        try {
            $dir = AudioProbe::makeTempDir();
            $tmp = $dir . DIRECTORY_SEPARATOR . 'probe.mp3';
            if (file_put_contents($tmp, $bytes, LOCK_EX) === false) {
                return 0;
            }
            $p = AudioProbe::probe($tmp);

            return $p['ok'] ? (int)$p['durationMs'] : 0;
        } catch (\Throwable $e) {
            return 0;
        } finally {
            if ($dir !== '') {
                AudioProbe::removeDir($dir);
            }
        }
    }

    /** 人声中间结果：存私有存储 + 任务上记 key 与时间（清理依据） */
    private function saveIntermediate(array $task, array $result): string
    {
        $taskId = (int)$task['id'];
        $key = 'intermediate/' . date('Ymd') . '/' . (int)$task['user_id'] . '/' . $taskId . '_'
            . substr(bin2hex(random_bytes(4)), 0, 8) . '.mp3';
        Storage::put($key, $result['bytes'], 'audio/mpeg');
        Db::name('peiyin_task')->where('id', $taskId)->update([
            'voice_intermediate_key' => $key,
            'voice_intermediate_at'  => date('Y-m-d H:i:s'),
        ]);

        return $key;
    }

    /**
     * 恢复：任务上已有人声中间结果且文件还在 → 直接复用。
     * 返回 null 表示需要重新合成（正常首次执行）；
     * 中间结果读不出来也返回 null——此时宁可重合成，也不能拿半截音频混音。
     */
    private function reuseIntermediate(array $task, Output $output): ?array
    {
        $key = (string)($task['voice_intermediate_key'] ?? '');
        if ($key === '') {
            return null;
        }
        try {
            $bytes = Storage::read($key);
        } catch (\Throwable $e) {
            $output->writeln('<comment>task ' . (int)$task['id'] . ' 人声中间结果不可读，重新合成</comment>');

            return null;
        }
        if ($bytes === '') {
            return null;
        }

        return [
            'key'    => $key,
            'result' => [
                // 复用时不伪造上游流水号：保留任务上已记的，没有就留空
                'bytes'             => $bytes,
                'frames'            => 0,
                'request_id'        => (string)($task['provider_request_id'] ?? ''),
                'usage_characters'  => (int)($task['usage_characters'] ?? 0),
                'duration_ms'       => 0,
            ],
        ];
    }

    /** 把音乐落到本地受控路径：COS 先下载，本地直接拷；绝不把远程地址交给 ffmpeg */
    private function fetchMusic(array $music, string $target): void
    {
        $source = (string)($music['source'] ?? '');
        if ($source === 'library') {
            $id  = (int)($music['music_id'] ?? 0);
            $row = Db::name('peiyin_music')->where('id', $id)->find();
            // 版本必须与快照一致：不让后来的替换把在途任务的音乐换成新版本
            if (!$row || (int)$row['version'] !== (int)$music['version']) {
                throw new PeiyinException('MUSIC_UNAVAILABLE', '所选音乐已更新，请重新选择', 409);
            }
            // 提交时 Tasks::normalizeMusic 已经用 resolveLibrary 卡过一次可用性，
            // 这里再判一遍：任务从提交到混音之间，管理员可能把它停用、或它在
            // CLI 侧探测失败被清掉了。待确认（status=0 / duration_ms=0）的曲子
            // 尚未通过 ffprobe，绝不能因为「知道 id 和 version」就被拿去混音。
            if ((int)$row['status'] !== 1 || (int)$row['duration_ms'] <= 0) {
                throw new PeiyinException('MUSIC_UNAVAILABLE', '所选音乐已下架，请重新选择', 409);
            }
            $bytes = Storage::read((string)$row['storage_key']);
        } elseif ($source === 'upload') {
            $id  = (int)($music['upload_id'] ?? 0);
            $row = Db::name('peiyin_music_upload')->where('id', $id)->find();
            if (!$row || (string)$row['status'] !== 'ready') {
                throw new PeiyinException('MUSIC_UPLOAD_INVALID', '所选音乐已不可用，请重新上传', 409);
            }
            $bytes = Storage::read((string)$row['storage_key']);
        } else {
            throw new PeiyinException('MUSIC_UNAVAILABLE', '背景音乐来源不正确', 400);
        }

        if ($bytes === '') {
            throw new PeiyinException('MUSIC_UNAVAILABLE', '所选音乐文件不存在', 409);
        }
        if (file_put_contents($target, $bytes, LOCK_EX) === false) {
            throw new PeiyinException('MIX_TEMP_FAILED', '背景音乐处理失败，请重试', 500);
        }
    }

    /**
     * 只解析配置、不认领也不调用上游：用于验证「旧任务用旧配置、新任务用新配置」。
     */
    protected function dryRun(Output $output): int
    {
        $task = Tasks::claimNextForPreview();
        if (!$task) {
            $output->writeln('<comment>没有排队任务</comment>');
            return 0;
        }

        $voice   = Tasks::voiceFromSnapshot($task) ?: Voices::find((string)$task['voice_id']);
        $account = null;
        $error   = '';
        try {
            $accountId = (int)($task['account_id'] ?? 0) ?: (int)($voice['account_id'] ?? 0);
            $account   = $accountId > 0 ? SynthAccounts::resolveForCall($accountId, (int)($task['account_version'] ?? 0)) : null;
        } catch (PeiyinException $e) {
            $error = $e->bizCode . ' / ' . $e->getMessage();
        }

        $output->writeln('<info>' . json_encode([
            'task_id'         => (int)$task['id'],
            'voice_code'      => (string)($voice['code'] ?? ''),
            'voice_name'      => (string)($voice['name'] ?? ''),
            'speaker'         => (string)($voice['speaker'] ?? ''),
            'resource_id'     => (string)($voice['resource_id'] ?? ''),
            'params'          => json_decode((string)$task['params_json'], true),
            'account_id'      => (int)($task['account_id'] ?? 0),
            'account_version' => (int)($task['account_version'] ?? 0),
            'endpoint'        => $account['endpoint'] ?? '',
            'credential_version' => $account['key_version'] ?? 0,
            'account_error'   => $error,
            'music'           => Tasks::musicFromSnapshot($task),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</info>');
        return 0;
    }

    /** 失败/待核查收尾：只有抢到状态转换的一方才返还额度 */
    protected function fail(int $taskId, string $status, string $code, string $userMessage, Output $output): void
    {
        $won = Tasks::finalizeAsFailed($taskId, $status, $code, $userMessage);
        if ($won) {
            $output->writeln('<error>task ' . $taskId . ' 结束：' . $code . ' / ' . $userMessage . '</error>');
        } else {
            $output->writeln('<comment>task ' . $taskId . ' 已被其它路径处置，跳过返还（' . $code . '）</comment>');
        }
    }

    /** 内部诊断只进日志，不进用户可见文案 */
    protected function logDetail(int $taskId, PeiyinException $e): void
    {
        $line = '[peiyin] task ' . $taskId . ' ' . $e->bizCode . ' — ' . $e->getMessage();
        if ($e->detail !== '') {
            $line .= ' | detail: ' . $e->detail;
        }
        if ($e->status >= 500) {
            Log::error($line);
        } else {
            Log::warning($line);
        }
    }
}
