<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Config;
use think\facade\Db;
use app\common\service\peiyin\Membership;
use app\common\service\peiyin\SynthSettings;

/**
 * 把现有配置一次性迁进数据库（幂等）。
 *
 * 只做「没有就建」，已有行一律跳过，不覆盖后台后来的修改。
 * 用法：php think peiyin:synth-migrate
 */
class PeiyinSynthMigrate extends Command
{
    protected function configure(): void
    {
        $this->setName('peiyin:synth-migrate')->setDescription('把音色/合成账号/合成设置迁入数据库（幂等）');
    }

    protected function execute(Input $input, Output $output): int
    {
        foreach (['peiyin_voice', 'peiyin_synth_account'] as $t) {
            try {
                Db::name($t)->limit(1)->select();
            } catch (\Throwable $e) {
                $output->writeln('<error>缺少表 ' . $t . '，请先执行 php think migrate:run</error>');
                return 1;
            }
        }

        // 1) 合成账号：用现有 .env 的豆包 key 建一条，凭据加密入库
        $accountId = 0;
        $exist     = Db::name('peiyin_synth_account')->order('id', 'asc')->find();
        if ($exist) {
            $accountId = (int)$exist['id'];
            $output->writeln('<comment>合成账号已存在，跳过（id=' . $accountId . '）</comment>');
        } else {
            $key = trim((string)Config::get('peiyin.doubao.api_key', ''));
            if ($key === '') {
                $output->writeln('<comment>未读到 .env 的豆包 API Key，跳过账号创建（可在后台手工新增）</comment>');
            } else {
                $accountId = (int)Db::name('peiyin_synth_account')->insertGetId([
                    'name'           => '豆包语音 · 默认',
                    'owner'          => '极致配音',
                    'app_note'       => '由现有配置迁移',
                    'provider'       => 'doubao_v3',
                    'endpoint'       => (string)Config::get('peiyin.doubao.endpoint', ''),
                    'credential_enc' => \app\common\service\peiyin\SynthAccounts::encrypt($key),
                    'key_version'    => 1,
                    'resource_hint'  => '声音复刻 2.0 / seed-icl-2.0',
                    'status'         => 1,
                    'created_at'     => date('Y-m-d H:i:s'),
                    'updated_at'     => date('Y-m-d H:i:s'),
                ]);
                $output->writeln('<info>已创建合成账号 id=' . $accountId . '</info>');
            }
        }

        // 2) 音色：按现有 config/peiyin.php 建目录（对外 ID 不变）
        $voices = (array)Config::get('peiyin.voices', []);
        foreach ($voices as $v) {
            $code = (string)($v['id'] ?? '');
            if ($code === '' || Db::name('peiyin_voice')->where('code', $code)->find()) {
                $output->writeln('<comment>音色 ' . $code . ' 已存在，跳过</comment>');
                continue;
            }
            Db::name('peiyin_voice')->insert([
                'code'         => $code,
                'name'         => (string)($v['name'] ?? $code),
                'cover'        => '',
                'intro'        => (string)($v['description'] ?? ''),
                'tags'         => '',
                'sample_url'   => '',
                'sort'         => 100,
                'status'       => 1,
                'is_default'   => 1,
                'account_id'   => $accountId,
                'provider'     => (string)($v['provider'] ?? 'doubao_v3'),
                'speaker'      => (string)($v['speaker'] ?? ''),
                'resource_id'  => (string)($v['resource_id'] ?? ''),
                'model'        => (string)($v['model'] ?? ''),
                'capabilities' => json_encode($v['capabilities'] ?? ['speed' => true, 'volume' => true, 'pitch' => true], JSON_UNESCAPED_UNICODE),
                'license_note' => '现有已真实验证的音色',
                'verify_state' => 'validated',
                'created_at'   => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);
            $output->writeln('<info>已迁移音色 ' . $code . '</info>');
        }

        // 3) 合成设置：只在没写过时写入默认值
        if (Membership::setting(SynthSettings::MAX_CHARS, '') === '') {
            Membership::putSetting(SynthSettings::MAX_CHARS, (string)(int)Config::get('peiyin.public.maxTextLength', 2000), '单次最大字符数');
            Membership::putSetting(SynthSettings::DEFAULTS, json_encode(['speed' => 1.0, 'volume' => 1.0, 'pitch' => 0]), '语速/音量/音调默认值');
            Membership::putSetting(SynthSettings::LIMITS, json_encode([
                'speed'  => ['enabled' => true, 'min' => 0.5, 'max' => 2.0, 'step' => 0.1],
                'volume' => ['enabled' => true, 'min' => 0.5, 'max' => 2.0, 'step' => 0.1],
                'pitch'  => ['enabled' => true, 'min' => -12, 'max' => 12, 'step' => 1],
            ]), '每项是否可调与允许范围');
            Membership::putSetting(SynthSettings::MAX_RUNNING, '1', '每用户同时进行中的任务上限');
            $output->writeln('<info>已写入默认合成设置</info>');
        } else {
            $output->writeln('<comment>合成设置已存在，跳过</comment>');
        }

        $output->writeln('<info>迁移结束（可重复执行）</info>');
        return 0;
    }
}
