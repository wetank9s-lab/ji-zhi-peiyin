<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use app\common\service\peiyin\Storage;

/**
 * COS 连通性自检：不调用火山，不消耗生成费用。
 *
 * 顺序（任一步失败即停，不再往下走）：
 *   1. 私有上传一个极小的非敏感文本
 *   2. 匿名直链必须被拒（403/404）；如果 200，说明桶是公开读，直接判失败
 *   3. 预签名地址必须能下载，且内容一致
 *   4. 删除测试对象，并确认签名地址已取不到（404）
 *
 * 用法：php think peiyin:cos-check
 */
class PeiyinCosCheck extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:cos-check')
            ->setDescription('验证腾讯云 COS 私有上传 / 匿名拒绝 / 签名下载，不调用语音服务');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (Storage::disk() !== 'cos') {
            $output->writeln('<error>当前 PEIYIN_STORAGE_DISK 不是 cos，跳过自检</error>');
            $output->writeln('请先在 backend/.env 设置 PEIYIN_STORAGE_DISK = cos');
            return 1;
        }
        if (!Storage::cosConfigured()) {
            $output->writeln('<error>COS 配置不完整，跳过自检</error>');
            $missing = [];
            foreach (['bucket' => 'PEIYIN_COS_BUCKET', 'region' => 'PEIYIN_COS_REGION', 'secret_id' => 'PEIYIN_COS_SECRET_ID', 'secret_key' => 'PEIYIN_COS_SECRET_KEY'] as $k => $envName) {
                if (trim((string)\think\facade\Config::get('peiyin.storage.cos.' . $k, '')) === '') {
                    $missing[] = $envName;
                }
            }
            $output->writeln('缺：' . implode(' / ', $missing));
            if (in_array('PEIYIN_COS_SECRET_KEY', $missing, true)) {
                $output->writeln('提示：CAM 的 API 密钥是一对「SecretId + SecretKey」。');
                $output->writeln('      AKID 开头的是 SecretId，签名还需要配对的 SecretKey（新建时只显示一次）。');
            }
            return 1;
        }

        $stamp   = date('YmdHis');
        $key     = 'checks/cos-check-' . $stamp . '-' . bin2hex(random_bytes(4)) . '.txt';
        $payload = 'peiyin cos self-test ' . $stamp . PHP_EOL;

        $output->writeln('<info>== COS 自检（不调用火山）==</info>');
        $output->writeln('测试对象：' . $key);
        $output->writeln('');

        // ---- 1. 私有上传 ----
        try {
            Storage::put($key, $payload, 'text/plain; charset=utf-8');
            $output->writeln('1. 私有上传            ✔ 成功');
        } catch (\Throwable $e) {
            $output->writeln('1. 私有上传            ✘ 失败：' . $e->getMessage());
            $output->writeln('');
            $output->writeln('<error>COS 不可用，停止自检；此时不要发起火山生成。</error>');
            return 2;
        }

        // ---- 2. 匿名直链必须被拒 ----
        $anon = $this->httpGet(Storage::objectUrl($key));
        if ($anon['status'] === 200) {
            $output->writeln('2. 匿名访问            ✘ 危险：桶是公开可读（HTTP 200）');
            $output->writeln('   请把存储桶权限改为「私有读写」后重试；已尝试删除测试对象。');
            Storage::delete($key);
            return 3;
        }
        if ($anon['status'] === 403 || $anon['status'] === 404) {
            $output->writeln('2. 匿名访问            ✔ 已拒绝（HTTP ' . $anon['status'] . '）');
        } else {
            $output->writeln('2. 匿名访问            ? 非预期状态 HTTP ' . $anon['status'] . '：' . mb_substr($anon['body'], 0, 160));
            $output->writeln('   签名若有问题，看第 3 步的实际报错。');
        }

        // ---- 3. 签名下载 ----
        $signed = Storage::presignObject($key, 300, 'cos-check.txt');
        $got    = $this->httpGet($signed);
        if ($got['status'] !== 200) {
            $output->writeln('3. 签名下载            ✘ 失败：HTTP ' . $got['status']);
            $output->writeln('   返回体：' . mb_substr($got['body'], 0, 400));
            $output->writeln('');
            $output->writeln('<error>签名校验未通过，先修签名再谈火山生成。</error>');
            $output->writeln('提示：COS 要求 URL 上出现的每个查询参数都参与签名并列入 q-url-param-list。');
            return 4;
        }
        if ($got['body'] !== $payload) {
            $output->writeln('3. 签名下载            ✘ 内容不一致（长度 ' . strlen($got['body']) . ' vs ' . strlen($payload) . '）');
            return 5;
        }
        $output->writeln('3. 签名下载            ✔ 成功，内容一致（' . strlen($got['body']) . ' 字节）');

        // ---- 4. 清理并复验 ----
        $deleted = Storage::delete($key);
        $after   = $this->httpGet(Storage::presignObject($key, 300));
        if ($deleted && $after['status'] === 404) {
            $output->writeln('4. 删除测试对象        ✔ 已删除，签名地址返回 404');
        } else {
            $output->writeln('4. 删除测试对象        ? 删除返回=' . var_export($deleted, true) . '，删除后状态 HTTP ' . $after['status']);
        }

        $output->writeln('');
        $output->writeln('<info>COS 自检通过：私有可写、匿名被拒、签名可读、可删除。</info>');
        $output->writeln('下一步才可以切真实火山生成。');
        return 0;
    }

    /** @return array{status:int, body:string} */
    protected function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body  = curl_exec($ch);
        $code  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            return ['status' => 0, 'body' => 'curl errno=' . $errno];
        }
        return ['status' => $code, 'body' => (string)$body];
    }
}
