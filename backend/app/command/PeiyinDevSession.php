<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\service\peiyin\Sessions;
use app\common\service\peiyin\Voices;
use think\facade\Config;
use think\facade\Db;

/**
 * 仅本机开发使用的开发会话：创建测试用户 + 真实额度批次 + 短期会话。
 * 生产环境（APP_ENV=production）直接拒绝；不伪造手机号验证，不触发邀请奖励。
 *
 * 用法：php think peiyin:dev-session --mobile=19900000001 --characters=5000 --days=7
 */
class PeiyinDevSession extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:dev-session')
            ->addOption('mobile', null, Option::VALUE_REQUIRED, '测试手机号（仅标识用）', '19900000001')
            ->addOption('characters', null, Option::VALUE_REQUIRED, '本次发放字符数', '5000')
            ->addOption('days', null, Option::VALUE_REQUIRED, '额度有效天数', '7')
            ->addOption('source', null, Option::VALUE_REQUIRED, '额度来源标记', 'dev')
            ->setDescription('创建本机开发用户与会话（生产禁用）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!Voices::devToolsEnabled()) {
            $output->writeln('<error>当前环境不允许创建开发会话（生产或已关闭 dev_tools）</error>');
            return 1;
        }

        $mobile     = (string)$input->getOption('mobile');
        $characters = (int)$input->getOption('characters');
        $days       = (int)$input->getOption('days');
        $source     = (string)$input->getOption('source');
        if ($characters <= 0 || $days <= 0) {
            $output->writeln('<error>字符数与天数必须大于 0</error>');
            return 1;
        }

        $now  = date('Y-m-d H:i:s');
        $user = Db::name('user')->where('mobile', $mobile)->find();
        if (!$user) {
            $id = Db::name('user')->insertGetId([
                'group_id'  => 1,
                'username'  => 'dev_' . $mobile,
                'nickname'  => '开发测试用户',
                'mobile'    => $mobile,
                'status'    => 'enable',
                'join_time' => time(),
                'join_ip'   => '127.0.0.1',
            ]);
            $user = Db::name('user')->where('id', $id)->find();
        }

        $grantId = Db::name('peiyin_grant')->insertGetId([
            'user_id'    => (int)$user['id'],
            'source'     => $source,
            'characters' => $characters,
            'used'       => 0,
            'reserved'   => 0,
            'starts_at'  => $now,
            'expires_at' => date('Y-m-d H:i:s', time() + $days * 86400),
            'status'     => 'active',
            'remark'     => '本机开发额度',
            'created_at' => $now,
        ]);

        $session = Sessions::create((int)$user['id'], (int)Config::get('peiyin.dev_tools.session_hours', 24), 'dev');

        $output->writeln('<info>user_id=' . $user['id'] . ' mobile=' . $mobile . ' grant_id=' . $grantId . ' characters=' . $characters . '</info>');
        $output->writeln('<info>session_expires_at=' . $session['expires_at'] . '</info>');
        $output->writeln('token=' . $session['token']);
        $output->writeln('<comment>仅在本机调试使用；不要写入前端源码、URL、报告或提交记录。</comment>');
        return 0;
    }
}
