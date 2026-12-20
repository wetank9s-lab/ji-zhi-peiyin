<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\common\service\peiyin\Grants;

/**
 * 正式会员周期发放。
 *
 * 幂等：同一订阅同一期只会发一次（issue_key 唯一索引兜底），命令重复运行无副作用。
 * 不补发：只发「当前所处的那一期」，错过多期不会一次补成多月累计额度。
 *
 * 用法：php think peiyin:grant-periods [--now="2026-12-01 00:00:00"] [--dry-run]
 */
class PeiyinGrantPeriods extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:grant-periods')
            ->addOption('now', null, Option::VALUE_REQUIRED, '用指定时间代替当前时间（测试用）')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只打印将要发放的期数，不写库')
            ->setDescription('按订阅锚点发放正式会员当期额度（幂等）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');
        $nowStr = (string)$input->getOption('now');
        $now    = $nowStr !== '' ? strtotime($nowStr) : time();

        if ($now === false) {
            $output->writeln('<error>--now 时间格式不正确</error>');
            return 1;
        }

        $subs = Db::name('peiyin_subscription')->where('status', 'active')->order('id', 'asc')->select()->toArray();

        $issued = 0;
        $skip   = 0;
        $finish = 0;

        foreach ($subs as $sub) {
            if ($dryRun) {
                $output->writeln('订阅 ' . $sub['id'] . ' 用户 ' . $sub['user_id'] . ' 锚点 ' . $sub['anchor_at'] . ' 共 ' . $sub['periods'] . ' 期');
                $skip++;
                continue;
            }
            $r = Grants::issueNextPeriod((int)$sub['id'], $now);
            if (!empty($r['ok'])) {
                if (!empty($r['created'])) {
                    $issued++;
                    $output->writeln('<info>订阅 ' . $sub['id'] . ' 发放第 ' . ($r['period'] + 1) . ' 期（grant ' . $r['grant_id'] . '）</info>');
                } else {
                    $skip++;
                }
            } else {
                if (($r['reason'] ?? '') === 'finished') {
                    $finish++;
                } else {
                    $skip++;
                }
            }
        }

        $output->writeln(($dryRun ? '[dry-run] ' : '') . '发放 ' . $issued . '，跳过（已发/未到期）' . $skip . '，结束 ' . $finish);
        return 0;
    }
}
