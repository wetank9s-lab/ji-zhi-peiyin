<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\service\peiyin\AudioProbe;
use app\common\service\peiyin\BgMusic;
use app\common\service\peiyin\Mixer;
use app\common\service\peiyin\Storage;

/**
 * 背景音乐：处理能力检查 + 混音自检。
 *
 * 为什么必须是命令而不是接口：本机 PHP-FPM 的 disable_functions 禁用了
 * proc_open / exec / shell_exec / popen / system，只有 CLI 能执行外部程序。
 * 混音与探测都靠 ffmpeg，所以它们只能跑在 worker / 命令里。
 * HTTP 侧读这里写下的缓存结果，不自己去探测。
 *
 * 用法：
 *   php think peiyin:music-capability                检查并写缓存
 *   php think peiyin:music-capability --refresh      强制重查（忽略缓存）
 *   php think peiyin:music-capability --selftest     用合成音频跑一遍真实混音
 */
class PeiyinMusicCapability extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:music-capability')
            ->addOption('refresh', null, Option::VALUE_NONE, '忽略缓存，强制重新检查')
            ->addOption('selftest', null, Option::VALUE_NONE, '用合成音频跑一次真实混音')
            ->setDescription('检查背景音乐处理能力并写入缓存');
    }

    protected function execute(Input $input, Output $output): int
    {
        $refresh = (bool)$input->getOption('refresh');

        $cap = AudioProbe::capability($refresh);
        $output->writeln('==== 处理能力 ====');
        $output->writeln('  ' . BgMusic::capabilityReason($cap));
        $output->writeln('  ffmpeg : ' . ($cap['ffmpeg'] ?: '（未找到）'));
        $output->writeln('  ffprobe: ' . ($cap['ffprobe'] ?: '（未找到）'));
        $output->writeln('  版本   : ' . ($cap['version'] ?: '-'));
        $output->writeln('  编码器 : ' . ($cap['encoder'] ? 'libmp3lame 可用' : 'libmp3lame 不可用'));
        if ($cap['filters'] !== []) {
            $ok = array_keys(array_filter($cap['filters']));
            $ng = array_keys(array_filter($cap['filters'], static fn($v) => !$v));
            $output->writeln('  滤镜   : 可用 ' . implode(',', $ok));
            if ($ng !== []) {
                $output->writeln('           缺失 ' . implode(',', $ng));
            }
        }
        $output->writeln('  缓存   : ' . AudioProbe::capCacheFile() . ($cap['fromCache'] ? '（本次读缓存）' : '（本次已写入）'));
        $output->writeln('  参数版本: ' . Mixer::PARAMS_VERSION
            . '，增益表 ' . implode('/', Mixer::GAINS));

        if ((bool)$input->getOption('selftest')) {
            $output->writeln('');
            $output->writeln('==== 混音自检（合成音频，不读写任何用户数据）====');
            if (!$cap['ready']) {
                $output->writeln('<error>处理能力不完整，跳过自检</error>');

                return 1;
            }
            $ok = $this->selfTest($output);
            if (!$ok) {
                return 1;
            }
        }

        if (!$cap['ready']) {
            $output->writeln('');
            $output->writeln('<comment>提示：混音能力未就绪时，后台不允许开启背景音乐功能。</comment>');

            return 1;
        }

        return 0;
    }

    /**
     * 自检：临时生成 3 秒人声与 1 秒音乐，跑一遍真实 Mixer。
     * 只写到 runtime 临时目录，结束时整目录删除，不触碰生产数据与对象存储。
     */
    private function selfTest(Output $output): bool
    {
        $dir = '';
        try {
            $dir = AudioProbe::makeTempDir();
            $voice = $dir . DIRECTORY_SEPARATOR . 'v.mp3';
            $music = $dir . DIRECTORY_SEPARATOR . 'm.mp3';
            $out   = $dir . DIRECTORY_SEPARATOR . 'o.mp3';
            $ff = AudioProbe::ffmpeg();

            // 人声 3s（440Hz），音乐 1s（220Hz）—— 短于人生，走循环分支
            [$c1] = AudioProbe::run([$ff, '-hide_banner', '-nostdin', '-y', '-f', 'lavfi',
                '-i', 'sine=frequency=440:duration=3', '-codec:a', 'libmp3lame', '-b:a', '128k', $voice], 60);
            [$c2] = AudioProbe::run([$ff, '-hide_banner', '-nostdin', '-y', '-f', 'lavfi',
                '-i', 'sine=frequency=220:duration=1', '-codec:a', 'libmp3lame', '-b:a', '128k', $music], 60);
            if ($c1 !== 0 || $c2 !== 0) {
                $output->writeln('<error>生成测试音频失败</error>');

                return false;
            }

            $snap = Mixer::snapshot(['name' => '自检'], Mixer::DEFAULT_LEVEL, 'library', 0, 1);
            $r = Mixer::mix($voice, $music, $out, $snap);
            if (!$r['ok']) {
                $output->writeln('<error>混音自检失败：' . $r['reason'] . '</error>');

                return false;
            }
            $output->writeln('  人声 3000ms + 音乐 1000ms → 成品 ' . $r['durationMs'] . 'ms，'
                . $r['size'] . ' 字节，档位 ' . $snap['level'] . '，参数版本 ' . $snap['params_version']);
            $output->writeln('<info>混音自检通过</info>');

            return true;
        } catch (\Throwable $e) {
            $output->writeln('<error>自检异常：' . $e->getMessage() . '</error>');

            return false;
        } finally {
            if ($dir !== '') {
                AudioProbe::removeDir($dir);
            }
            // 自检不应在存储里留下任何东西；这里只清理可能出现的空目录
            if (Storage::disk() === 'local' && is_dir(Storage::localRoot() . '/intermediate')) {
                // 不删数据，只报告存在
                $output->writeln('  （存在 intermediate 目录：' . Storage::localRoot() . '/intermediate）');
            }
        }
    }
}
