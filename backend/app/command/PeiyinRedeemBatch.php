<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Redeem;

/**
 * 生成兑换码批次。明文只在本次输出一次，数据库只存摘要。
 *
 *   php think peiyin:redeem-batch --admin=1 --name="内测100人" --purpose=internal \
 *       --type=trial --days=7 --characters=2000 --quantity=5 --per-user=1
 *
 *   php think peiyin:redeem-batch --admin=1 --name="合作推广" --purpose=promo \
 *       --type=plan --plan=1 --months=1 --characters=20000 --quantity=3
 */
class PeiyinRedeemBatch extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:redeem-batch')
            ->addOption('admin', null, Option::VALUE_REQUIRED, '操作管理员ID（必填）')
            ->addOption('name', null, Option::VALUE_REQUIRED, '批次名称（必填）')
            ->addOption('purpose', null, Option::VALUE_REQUIRED, 'internal/compensation/promo', 'internal')
            ->addOption('type', null, Option::VALUE_REQUIRED, 'trial 或 plan', 'trial')
            ->addOption('plan', null, Option::VALUE_REQUIRED, 'type=plan 时的套餐ID')
            ->addOption('days', null, Option::VALUE_REQUIRED, 'type=trial 时的有效天数')
            ->addOption('months', null, Option::VALUE_REQUIRED, 'type=plan 时的月数')
            ->addOption('characters', null, Option::VALUE_REQUIRED, '额度字符数')
            ->addOption('quantity', null, Option::VALUE_REQUIRED, '数量', '1')
            ->addOption('per-user', null, Option::VALUE_REQUIRED, '每用户可兑换次数', '1')
            ->addOption('valid-until', null, Option::VALUE_REQUIRED, '兑换截止时间，如 "2026-12-31 23:59:59"')
            ->setDescription('批量生成兑换码（明文仅输出一次）');
    }

    protected function execute(Input $input, Output $output): int
    {
        try {
            $r = Redeem::createBatch([
                'name'           => (string)$input->getOption('name'),
                'purpose'        => (string)$input->getOption('purpose'),
                'member_type'    => (string)$input->getOption('type'),
                'plan_id'        => (int)$input->getOption('plan'),
                'days'           => (int)$input->getOption('days'),
                'months'         => (int)$input->getOption('months'),
                'characters'     => (int)$input->getOption('characters'),
                'quantity'       => (int)$input->getOption('quantity'),
                'per_user_limit' => (int)$input->getOption('per-user'),
                'valid_until'    => $input->getOption('valid-until') ?: null,
            ], (int)$input->getOption('admin'));
        } catch (PeiyinException $e) {
            $output->writeln('<error>' . $e->bizCode . ' ' . $e->getMessage() . '</error>');
            return 2;
        }

        $output->writeln('<info>批次 ' . $r['batch_id'] . ' 已生成，共 ' . count($r['codes']) . ' 个码</info>');
        $output->writeln('<comment>以下明文只显示这一次，库中只有摘要：</comment>');
        foreach ($r['codes'] as $c) {
            $output->writeln($c);
        }
        return 0;
    }
}
