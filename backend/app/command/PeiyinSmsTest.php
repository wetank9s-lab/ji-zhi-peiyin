<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\service\peiyin\SmsAuth;
use app\common\service\peiyin\Smsbao;
use app\common\service\peiyin\Voices;

/**
 * 本机短信通道验证（协议未发布时也能验证发送链路）。
 *
 * 与线上接口的区别：不写 peiyin_sms_code、不做频控、不要求协议已发布；
 * 其余完全一致（同一份正文拼装、同一个网关、同一套返回判定），
 * 所以它验证的是「通道是否通」，不能替代真实登录。
 *
 * 用法：
 *   php think peiyin:sms-test --mobile=150****8184 --dry-run
 *   php think peiyin:sms-test --mobile=150****8184
 *   php think peiyin:sms-test --confirm-received="已收到"
 */
class PeiyinSmsTest extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:sms-test')
            ->addOption('mobile', null, Option::VALUE_REQUIRED, '接收测试短信的手机号')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只打印将发送的正文（验证码脱敏），不真正发送')
            ->addOption('confirm-received', null, Option::VALUE_REQUIRED, '记录「用户已收到」的确认备注')
            ->setDescription('短信宝通道一次性验证（本机专用，生产禁用）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!Voices::devToolsEnabled()) {
            $output->writeln('<error>当前环境不允许（生产或已关闭 dev_tools）</error>');
            return 1;
        }

        $note = (string)$input->getOption('confirm-received');
        if ($note !== '') {
            try {
                $r = Smsbao::confirmDelivery('cli:' . (get_current_user() ?: 'local'), $note);
            } catch (\Throwable $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');
                return 1;
            }
            $output->writeln('<info>已记录收件确认：记录 #' . $r['record_id'] . ' @ ' . $r['confirmed_at'] . '，操作者 ' . $r['operator'] . '</info>');
            return 0;
        }

        $cfg = Smsbao::publicConfig();
        $output->writeln('短信宝通道');
        $output->writeln('  开关        = ' . ($cfg['enabled'] ? '开启' : '关闭'));
        $output->writeln('  账号        = ' . ($cfg['account'] !== '' ? $cfg['account'] : '未配置'));
        $output->writeln('  凭据类型    = ' . $cfg['credential_type']);
        $output->writeln('  凭据        = ' . ($cfg['credential_set'] ? $cfg['credential'] : '未配置'));
        $output->writeln('  签名        = ' . $cfg['signature']);
        $output->writeln('  产品ID      = ' . ($cfg['product_id'] !== '' ? $cfg['product_id'] : '未填（走通用产品）'));

        if (!$cfg['configured']) {
            $output->writeln('');
            $output->writeln('<error>通道未配置：请在后台「短信通道」填账号与凭据后再试</error>');
            return 1;
        }

        $mobile = trim((string)$input->getOption('mobile'));
        if ($mobile === '') {
            $output->writeln('');
            $output->writeln('<error>请用 --mobile 指定接收号码</error>');
            return 1;
        }

        $code    = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $content = Smsbao::content($code);

        if ($input->getOption('dry-run')) {
            $output->writeln('');
            $output->writeln('将发送的正文（验证码已脱敏）：');
            $output->writeln('  ' . str_replace($code, '******', $content));
            $output->writeln('  正文长度 = ' . mb_strlen($content) . ' 字；签名出现次数 = ' . substr_count($content, '【'));
            return 0;
        }

        $output->writeln('');
        $output->writeln('正在发送到 ' . substr($mobile, 0, 3) . '****' . substr($mobile, -4) . ' …');

        $result = Smsbao::send($mobile, $code);
        Smsbao::recordResult((string)$result['result'], (bool)$result['accepted']);

        $recordId = SmsAuth::logTestSend($mobile, $code, (string)$result['result'], (string)$result['message'], (bool)$result['accepted']);

        $output->writeln('  平台返回    = ' . var_export($result['result'], true));
        $output->writeln('  说明        = ' . $result['message']);
        $output->writeln('  发送记录    = #' . $recordId . '（scene=test，已作废，不能用于登录）');

        if ($result['accepted']) {
            $output->writeln('');
            $output->writeln('<info>平台已受理（返回 "0"）。受理不等于送达，请等待手机是否真的收到。</info>');
            $output->writeln('收到后再执行：php think peiyin:sms-test --confirm-received="已收到"');
            return 0;
        }

        if (!empty($result['unknown'])) {
            $output->writeln('');
            $output->writeln('<error>结果不明（网络层失败）。按规则不自动重发，请稍后人工确认是否收到。</error>');
            return 2;
        }

        $output->writeln('');
        $output->writeln('<error>平台拒绝，按规则停止，不轮换内容重试。</error>');
        return 1;
    }
}
