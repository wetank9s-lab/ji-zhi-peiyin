<?php

namespace app\admin\controller\sms;

use app\common\controller\Backend;
use think\facade\Config as sysConfig;

class Config extends Backend
{
    public static string $smsConfigFile = 'sms.php';

    public function getConfigKey(): void
    {
        $name = $this->request->get('name', '');
        if (!$name) {
            $this->error(__('Parameter error'));
        }
        if ($name == 'base') {
            $this->success('', [
                'timeout'  => sysConfig::get('sms.timeout'),
                'strategy' => sysConfig::get('sms.default.strategy'),
                'gateways' => sysConfig::get('sms.default.gateways'),
            ]);
        }
        $config = sysConfig::get('sms.gateways.' . $name);
        // 密钥类字段不返回明文，只返回掩码；前端原样提交掩码时视为「未修改」
        $safe = [];
        foreach ((array)$config as $k => $v) {
            $safe[$k] = self::isSecretKey((string)$k) && (string)$v !== '' ? self::maskSecret((string)$v) : $v;
        }
        $this->success('', [
            'config' => $safe,
        ]);
    }

    /** 哪些字段属于密钥（不返回明文） */
    protected static function isSecretKey(string $key): bool
    {
        return (bool)preg_match('/key|secret|token|password|passwd/i', $key);
    }

    protected static function maskSecret(string $value): string
    {
        $len = strlen($value);
        if ($len <= 4) {
            return '****';
        }
        return substr($value, 0, 2) . str_repeat('*', min(8, $len - 4)) . substr($value, -2);
    }

    public function saveConfig(): void
    {
        $type = $this->request->get('type', '');
        $data = $this->request->post();
        if (!$type) {
            $this->error(__('Parameter error'));
        }
        $sms              = sysConfig::get('sms');
        $smsConfigPath    = config_path() . self::$smsConfigFile;
        $smsConfigContent = @file_get_contents($smsConfigPath);

        if ($type == 'base') {
            $timeout                    = (int)$data['timeout'];
            $strategy                   = $data['strategy'] == 'order' ? 'Overtrue\EasySms\Strategies\OrderStrategy' : 'Overtrue\EasySms\Strategies\RandomStrategy';
            $sms['default']['strategy'] = str_replace('\\', '\\\\', $sms['default']['strategy']);

            $gatewaysText = '[';
            if ($data['gateways']) {
                foreach ($data['gateways'] as $gateway) {
                    $gatewaysText .= "'$gateway', ";
                }
            }
            $gatewaysText = rtrim($gatewaysText, ', ');
            $gatewaysText .= ']';

            $smsConfigContent = preg_replace("/'timeout'(\s+)=>(\s+)'{$sms['timeout']}'/", "'timeout'\$1=>\$2'$timeout'", $smsConfigContent);
            $smsConfigContent = preg_replace("/'strategy'(\s+)=>(\s+)'{$sms['default']['strategy']}'/", "'strategy'\$1=>\$2'$strategy'", $smsConfigContent);
            $smsConfigContent = preg_replace("/'gateways'(\s+)=>(\s+)\[.*?]/", "'gateways'\$1=>\$2$gatewaysText", $smsConfigContent);
        } elseif ($type == 'gateway') {
            $name = $this->request->get('name', '');
            if (!isset($sms['gateways'][$name]) || !is_array($sms['gateways'][$name])) {
                $this->error(__('Parameter error'));
            }
            foreach ($sms['gateways'][$name] as $key => $item) {
                $incoming = (string)($data[$key] ?? '');
                // 留空或提交的是掩码 → 保留原值，绝不把已保存的密钥清空
                if (self::isSecretKey((string)$key) && ($incoming === '' || strpos($incoming, '*') !== false)) {
                    continue;
                }
                $safeItem = str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$item);
                $smsConfigContent = preg_replace("/'$key'(\s+)=>(\s+)'$safeItem',#$name#/", "'$key'\$1=>\$2'{$incoming}',#$name#", $smsConfigContent);
            }
        }
        $result = @file_put_contents($smsConfigPath, $smsConfigContent);
        if (!$result) {
            $this->error(__('Configuration write failed: %s', ['config/' . self::$smsConfigFile]));
        }
        $this->success();
    }

}