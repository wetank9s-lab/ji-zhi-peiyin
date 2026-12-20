<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;

/**
 * 后台受控发放（本阶段不接支付，正式会员只能这样发）。
 *
 *   php think peiyin:admin-grant --admin=1 --user=5 --plan=1 --reason="内测开通"
 *   php think peiyin:admin-grant --admin=1 --user=5 --characters=2000 --days=7 --reason="客服补偿"
 *
 * 必须填 --reason 与 --admin，操作会写入 peiyin_admin_log。
 */
class PeiyinAdminGrant extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:admin-grant')
            ->addOption('admin', null, Option::VALUE_REQUIRED, '操作管理员ID（必填）')
            ->addOption('user', null, Option::VALUE_REQUIRED, '目标用户ID（必填）')
            ->addOption('plan', null, Option::VALUE_REQUIRED, '套餐ID（发正式会员时必填）')
            ->addOption('characters', null, Option::VALUE_REQUIRED, '补偿字符数')
            ->addOption('days', null, Option::VALUE_REQUIRED, '补偿有效天数')
            ->addOption('reason', null, Option::VALUE_REQUIRED, '原因（必填）')
            ->addOption('now', null, Option::VALUE_REQUIRED, '用指定时间代替当前时间（测试用）')
            ->setDescription('后台发放正式会员或补偿额度（记操作者与原因）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $adminId = (int)$input->getOption('admin');
        $userId  = (int)$input->getOption('user');
        $planId  = (int)$input->getOption('plan');
        $chars   = (int)$input->getOption('characters');
        $days    = (int)$input->getOption('days');
        $reason  = trim((string)$input->getOption('reason'));
        $nowStr  = (string)$input->getOption('now');
        $now     = $nowStr !== '' ? strtotime($nowStr) : time();

        if ($adminId <= 0 || $userId <= 0) {
            $output->writeln('<error>--admin 与 --user 必填</error>');
            return 1;
        }
        if ($reason === '') {
            $output->writeln('<error>--reason 必填（后台发放必须留原因）</error>');
            return 1;
        }

        try {
            if ($planId > 0) {
                $r = Grants::issuePlan($userId, $planId, $adminId, $reason, $now);
                $output->writeln('<info>已发放正式会员：grant ' . $r['grant_id'] . '，订阅 ' . $r['subscription_id'] . ($r['created'] ? '' : '（已存在，未重复发放）') . '</info>');
                return 0;
            }

            if ($chars <= 0 || $days <= 0) {
                $output->writeln('<error>补偿需要同时给出 --characters 与 --days</error>');
                return 1;
            }

            $r = Grants::issueCompensation($userId, $chars, $days, $adminId, $reason, $now);
            $output->writeln('<info>已补偿：grant ' . $r['grant_id'] . '，' . $chars . ' 字符 / ' . $days . ' 天</info>');
            return 0;
        } catch (PeiyinException $e) {
            $output->writeln('<error>' . $e->bizCode . ' ' . $e->getMessage() . '</error>');
            return 2;
        }
    }
}
