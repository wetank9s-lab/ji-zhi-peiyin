<?php
declare (strict_types=1);

namespace app\command;

use app\common\service\peiyin\BuildInfo;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 生成构建版本号：写入 runtime/build.json。
 *
 * 为什么需要它：线上没有 git，无法靠仓库元数据判断「跑的是哪一版」。
 * 部署完成后执行一次本命令，版本号就固化在服务器上，/v1/config 会返回它。
 *
 * 用法：
 *   php think peiyin:build-info                      # 自动探测版本与 commit
 *   php think peiyin:build-info --ver=0.3.0          # 手工指定版本
 *   php think peiyin:build-info --commit=585a7f4     # 手工指定 commit
 *   php think peiyin:build-info --show               # 只查看当前值，不写
 *
 * 注意：`version`/`help` 等是框架保留选项，所以版本号参数名用 `ver`。
 */
class PeiyinBuildInfo extends Command
{
    protected function configure()
    {
        $this->setName('peiyin:build-info')
            ->addOption('ver', null, Option::VALUE_OPTIONAL, '手工指定版本号，默认取 package.json')
            ->addOption('commit', null, Option::VALUE_OPTIONAL, '手工指定 commit，默认读 git HEAD')
            ->addOption('branch', null, Option::VALUE_OPTIONAL, '手工指定分支名')
            ->addOption('show', null, Option::VALUE_NONE, '只显示当前版本信息，不写入')
            ->setDescription('生成并写入构建版本号（runtime/build.json）');
    }

    protected function execute(Input $input, Output $output)
    {
        if ($input->getOption('show')) {
            $info = BuildInfo::info();
            $output->writeln('<info>当前构建版本信息</info>');
            $output->writeln('  文件路径 : ' . BuildInfo::file()
                . (is_file(BuildInfo::file()) ? '（存在）' : '（不存在）'));
            $output->writeln('  取值来源 : ' . $info['source']);
            foreach (['version' => '版本号', 'commit' => '提交号', 'branch' => '分支',
                      'builtAt' => '构建时间', 'buildId' => '构建标识', 'deployedAt' => '部署时间'] as $k => $label) {
                $output->writeln(sprintf('  %-8s : %s', $label, $info[$k] !== '' ? $info[$k] : '—'));
            }
            return 0;
        }

        $version = (string)($input->getOption('ver') ?? '');
        if ($version === '') {
            $version = self::detectVersion();
        }

        $commit = (string)($input->getOption('commit') ?? '');
        if ($commit === '') {
            $commit = self::detectCommit();
        }

        $branch = (string)($input->getOption('branch') ?? '');
        if ($branch === '') {
            $branch = self::detectBranch();
        }

        $now     = date('c');
        $builtAt = $now;
        $buildId = date('Ymd-His') . ($commit !== '' ? '-' . substr($commit, 0, 7) : '');

        // 保留原有的 builtAt（如果之前已经记过），避免每次部署都把"构建时间"刷成"部署时间"
        $prev = BuildInfo::info();
        if ($prev['source'] === 'build.json' && $prev['builtAt'] !== '' && $prev['version'] === $version) {
            $builtAt = $prev['builtAt'];
        }

        $data = [
            'version'    => $version,
            'commit'     => $commit,
            'branch'     => $branch,
            'builtAt'    => $builtAt,
            'buildId'    => $buildId,
            'deployedAt' => $now,
        ];

        if (!BuildInfo::write($data)) {
            $output->writeln('<error>写入失败：' . BuildInfo::file() . '</error>');
            $output->writeln('原因：' . (BuildInfo::$lastError ?? '未知'));
            $output->writeln('请确认 runtime 目录存在且对 PHP 进程可写（属主通常为 www）');
            return 1;
        }

        $output->writeln('<info>构建版本号已写入</info>');
        $output->writeln('  版本号   : ' . $version);
        $output->writeln('  提交号   : ' . ($commit !== '' ? $commit : '—'));
        $output->writeln('  分支     : ' . ($branch !== '' ? $branch : '—'));
        $output->writeln('  构建标识 : ' . $buildId);
        $output->writeln('  文件     : ' . BuildInfo::file());
        $output->writeln('');
        $output->writeln('提示：如果开启了配置缓存，执行 php think clear 使 /v1/config 立即生效');
        return 0;
    }

    /** 版本号：优先根目录 package.json（前端版本），其次 backend/composer.json */
    private static function detectVersion(): string
    {
        $candidates = [
            root_path() . '../package.json',
            root_path() . 'composer.json',
        ];
        foreach ($candidates as $f) {
            if (!is_file($f)) {
                continue;
            }
            $j = json_decode((string)@file_get_contents($f), true);
            if (is_array($j) && !empty($j['version'])) {
                return (string)$j['version'];
            }
        }
        return 'unknown';
    }

    private static function detectCommit(): string
    {
        $head = root_path() . '../.git/HEAD';
        if (is_file($head)) {
            $ref = trim((string)@file_get_contents($head));
            if (str_starts_with($ref, 'ref:')) {
                $refFile = root_path() . '../.git/' . trim(substr($ref, 4));
                if (is_file($refFile)) {
                    return substr(trim((string)@file_get_contents($refFile)), 0, 40);
                }
            } elseif (preg_match('/^[0-9a-f]{40}$/', $ref)) {
                return $ref; // detached HEAD
            }
        }
        return '';
    }

    private static function detectBranch(): string
    {
        $head = root_path() . '../.git/HEAD';
        if (is_file($head)) {
            $ref = trim((string)@file_get_contents($head));
            if (str_starts_with($ref, 'ref:')) {
                return basename(trim(substr($ref, 4)));
            }
        }
        return '';
    }
}
