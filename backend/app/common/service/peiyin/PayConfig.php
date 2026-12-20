<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 支付配置：小豆（易支付协议兼容面）的网关、商家 ID、共享密钥、通道与终端授权。
 *
 * 设计要点（与 SmsChannel / SynthAccounts 保持同一套纪律）：
 *   - 共享密钥用 AES-256-GCM 存密文，主密钥在 .env 的 PEIYIN_CRED_KEY，明文只进调用上游的那一刻；
 *   - 后台读取一律掩码，密文不出服务层；留空保存 = 保留原值，不会因为「忘填」把收款打断；
 *   - 每次保存写一条配置版本记录，订单创建时冻结当时用的版本号，事后能查「这单是拿哪一版配置收的钱」；
 *   - 保存配置**不会**自动打开购买开关，购买开关是独立的一项，必须显式打开。
 *
 * 关于「终端授权」：不再用一个全局 checkout=true，而是按终端逐项授权。
 * 小程序本轮明确不放开，H5 也要逐端确认，避免「开关一开全端都通」。
 */
class PayConfig
{
    // ---- 设置键 ----
    public const K_GATEWAY      = 'pay.gateway';        // 网关基址（不含 /submit.php）
    public const K_PID          = 'pay.pid';            // 商家 ID（8 位数字）
    public const K_NAME         = 'pay.name';           // 收银页上显示的商品名
    public const K_SECRET_ENC   = 'pay.secret_enc';     // 共享密钥密文
    public const K_SECRET_MARK  = 'pay.secret_saved_at';// 密钥最后保存时间（用于提示轮换）
    public const K_CHANNELS     = 'pay.channels';       // 通道开关 {"alipay":true,"wxpay":true}
    public const K_TERMINALS    = 'pay.terminals';      // 终端授权
    public const K_PURCHASE     = 'pay.purchase';       // 购买总闸（默认 0）
    public const K_NOTIFY_URL   = 'pay.notify_url';     // 覆盖用的通知地址（留空=自动推导）
    public const K_RETURN_BASE  = 'pay.return_base';    // 回跳基址（留空=自动推导）
    public const K_VERSION      = 'pay.config_version'; // 当前配置版本号
    public const K_LAST_CHECK   = 'pay.last_check';     // 最近一次接入检查结果 JSON

    /** 易支付兼容面的固定入口后缀 */
    public const EP_SUBMIT = 'submit.php';
    public const EP_MAPI   = 'mapi.php';
    public const EP_API    = 'api.php';

    /** 通道：易支付用 alipay / wxpay 两个 type 值 */
    public const CHANNELS = [
        'alipay' => '支付宝',
        'wxpay'  => '微信支付',
    ];

    /**
     * 终端授权键。每项都要显式打开；默认全关。
     * 说明：pc / mobileOutsideWechat / mobileInsideWechat 都属 H5 承载；
     * mpWeixin 是小程序原生端，本轮固定不放开（见 terminals() 里的强制关闭）。
     */
    public const TERMINALS = [
        'pc'                  => '电脑浏览器',
        'mobileOutsideWechat' => '手机浏览器（微信外）',
        'mobileInsideWechat'  => '手机微信内',
        'mpWeixin'            => '微信小程序',
    ];

    /** 小程序本轮不放开：无论后台怎么勾，这里强制为 false */
    private const TERMINAL_FORCED_OFF = ['mpWeixin'];

    // ---- 读 ----

    public static function defaults(): array
    {
        return [
            'gateway'     => 'https://pay.example.com',
            'pid'         => '',
            'name'        => '极致配音会员',
            'channels'    => ['alipay' => true, 'wxpay' => true],
            'terminals'   => array_fill_keys(array_keys(self::TERMINALS), false),
            'purchase'    => false,
            'notifyUrl'   => '',
            'returnBase'  => '',
        ];
    }

    /** 原始配置（含密文，不含明文密钥）。只在服务层内部流转。 */
    public static function raw(): array
    {
        $d = self::defaults();

        return [
            'gateway'    => self::trimOrDefault(Membership::setting(self::K_GATEWAY, ''), $d['gateway']),
            'pid'        => trim(Membership::setting(self::K_PID, '')),
            'name'       => self::trimOrDefault(Membership::setting(self::K_NAME, ''), $d['name']),
            'secretEnc'  => Membership::setting(self::K_SECRET_ENC, ''),
            'secretSavedAt' => Membership::setting(self::K_SECRET_MARK, ''),
            'channels'   => self::jsonOr(Membership::setting(self::K_CHANNELS, ''), $d['channels']),
            'terminals'  => self::jsonOr(Membership::setting(self::K_TERMINALS, ''), $d['terminals']),
            'purchase'   => Membership::setting(self::K_PURCHASE, '0') === '1',
            'notifyUrl'  => trim(Membership::setting(self::K_NOTIFY_URL, '')),
            'returnBase' => trim(Membership::setting(self::K_RETURN_BASE, '')),
            'version'    => (int)Membership::setting(self::K_VERSION, '0'),
            'lastCheck'  => self::jsonOr(Membership::setting(self::K_LAST_CHECK, ''), []),
        ];
    }

    /**
     * 后台读取用：密钥掩码、附就绪状态。
     * 不返回任何能还原密钥的字段。
     */
    public static function publicView(): array
    {
        $c = self::raw();

        $hasSecret = $c['secretEnc'] !== '';
        $mask = '';
        if ($hasSecret) {
            // 掩码只展示长度与首尾，且不解密——解密只在上游调用那一刻做
            $len = strlen($c['secretEnc']);
            $mask = str_repeat('*', 12) . '（已保存，共加密 ' . $len . ' 字节）';
        }

        $c['secretEnc'] = '';                 // 密文不出服务层
        $c['secretSet'] = $hasSecret;
        $c['secretMask'] = $mask;
        $c['channels']  = self::normalizeChannels((array)$c['channels']);
        $c['terminals'] = self::normalizeTerminals((array)$c['terminals']);
        $c['status']    = self::status();

        return $c;
    }

    // ---- 写 ----

    /**
     * @param array $in gateway, pid, name, secret, channels, terminals, purchase, notifyUrl, returnBase
     *                  另可带 rotateSecret=true 强制清空旧密钥（要求同时提供新密钥）
     */
    public static function save(array $in, int $adminId): array
    {
        $cur = self::raw();

        $gateway = self::cleanGateway((string)($in['gateway'] ?? $cur['gateway']));
        $pid     = trim((string)($in['pid'] ?? $cur['pid']));
        $name    = trim((string)($in['name'] ?? $cur['name']));

        if ($pid !== '' && !preg_match('/^[0-9]{1,20}$/', $pid)) {
            throw new PeiyinException('PARAM_INVALID', '商家 ID 只能是数字', 400);
        }
        if ($name === '' || mb_strlen($name) > 40) {
            throw new PeiyinException('PARAM_INVALID', '商品名需填写，且不超过 40 个字', 400);
        }

        $notify = trim((string)($in['notifyUrl'] ?? $cur['notifyUrl']));
        if ($notify !== '' && !self::isHttps($notify)) {
            throw new PeiyinException('PARAM_INVALID', '通知地址必须是 https 开头的完整地址', 400);
        }
        $returnBase = trim((string)($in['returnBase'] ?? $cur['returnBase']));
        if ($returnBase !== '' && !self::isHttps($returnBase)) {
            throw new PeiyinException('PARAM_INVALID', '回跳基址必须是 https 开头的完整地址', 400);
        }

        // ---- 密钥：留空=保留；回传掩码值=保留；显式重置时必须给新值 ----
        $secretIn = trim((string)($in['secret'] ?? ''));
        $rotate   = (bool)($in['rotateSecret'] ?? false);
        $secretEnc = $cur['secretEnc'];
        $secretSavedAt = $cur['secretSavedAt'];

        if ($rotate && $secretIn === '') {
            throw new PeiyinException('PARAM_INVALID', '重置密钥需要同时填写新的共享密钥', 400);
        }
        $isMaskedInput = $secretIn !== '' && (bool)preg_match('/\*{6,}/', $secretIn);
        if ($secretIn !== '' && !$isMaskedInput) {
            if (strlen($secretIn) < 16 || strlen($secretIn) > 128) {
                throw new PeiyinException('PARAM_INVALID', '共享密钥长度不合规（16~128 字符），请从小豆后台整串复制', 400);
            }
            $secretEnc = SynthAccounts::encrypt($secretIn);
            $secretSavedAt = date('Y-m-d H:i:s');
        }

        $channels  = self::normalizeChannels((array)($in['channels'] ?? $cur['channels']));
        $terminals = self::normalizeTerminals((array)($in['terminals'] ?? $cur['terminals']));

        // 购买开关：只有显式传 1 才打开。保存配置不会顺带打开它。
        $purchase = array_key_exists('purchase', $in)
            ? (bool)$in['purchase']
            : $cur['purchase'];

        $next = [
            'gateway'    => $gateway,
            'pid'        => $pid,
            'name'       => $name,
            'secretEnc'  => $secretEnc,
            'secretSavedAt' => $secretSavedAt,
            'channels'   => $channels,
            'terminals'  => $terminals,
            'purchase'   => $purchase,
            'notifyUrl'  => $notify,
            'returnBase' => $returnBase,
        ];

        // 配置版本：内容有实质变化才升版本，避免「点一次保存就变一版」
        $changed = self::fingerprint($next) !== self::fingerprint($cur);
        $version = $changed ? $cur['version'] + 1 : $cur['version'];

        Db::startTrans();
        try {
            Membership::putSetting(self::K_GATEWAY, $gateway, '支付网关基址');
            Membership::putSetting(self::K_PID, $pid, '小豆商家 ID（PID）');
            Membership::putSetting(self::K_NAME, $name, '收银页商品名');
            Membership::putSetting(self::K_SECRET_ENC, $secretEnc, '共享密钥密文（AES-256-GCM）');
            Membership::putSetting(self::K_SECRET_MARK, $secretSavedAt, '密钥最后保存时间');
            Membership::putSetting(self::K_CHANNELS, self::encode($channels), '通道开关');
            Membership::putSetting(self::K_TERMINALS, self::encode($terminals), '终端授权');
            Membership::putSetting(self::K_PURCHASE, $purchase ? '1' : '0', '购买总闸（默认关闭）');
            Membership::putSetting(self::K_NOTIFY_URL, $notify, '通知地址覆盖（留空自动推导）');
            Membership::putSetting(self::K_RETURN_BASE, $returnBase, '回跳基址覆盖（留空自动推导）');
            Membership::putSetting(self::K_VERSION, (string)$version, '支付配置版本号');

            if ($changed) {
                Db::name('peiyin_pay_config_version')->insert([
                    'version'      => $version,
                    'gateway'      => $gateway,
                    'pid'          => $pid,
                    'name'         => $name,
                    'secret_set'   => $secretEnc !== '' ? 1 : 0,
                    'secret_changed' => $secretEnc !== $cur['secretEnc'] ? 1 : 0,
                    'channels'     => self::encode($channels),
                    'terminals'    => self::encode($terminals),
                    'purchase'     => $purchase ? 1 : 0,
                    'admin_id'     => $adminId,
                    'created_at'   => date('Y-m-d H:i:s'),
                ]);
            }

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        Grants::logAdmin($adminId, 'save_pay_config', 0, 0, [
            'version'    => $version,
            'pid'        => $pid,
            'secret_set' => $secretEnc !== '',
            'changed'    => $changed,
            'purchase'   => $purchase,
        ], '保存支付配置');

        return self::publicView();
    }

    /** 只读连通性检查结果落库（不建单、不扣费、不动订单） */
    public static function recordCheck(array $result): void
    {
        Membership::putSetting(self::K_LAST_CHECK, self::encode($result), '最近一次支付接入检查');
    }

    // ---- 状态判定 ----

    /**
     * 四态分开：开关 / 配置齐 / 实现完整 / 可用。
     * 只有四者同时成立才算「可以真的收钱」，任何一项不满足都明确拒绝，不假装成功。
     */
    public static function status(): array
    {
        $c = self::raw();

        $switchOn     = $c['purchase'];
        $missing      = self::missing();
        $configured   = $missing === [];
        $implemented  = self::implemented();
        $terminalsOk  = self::anyTerminalAllowed($c['terminals']);

        return [
            'switch'      => $switchOn,
            'configured'  => $configured,
            'implemented' => $implemented,
            'terminals'   => $terminalsOk,
            'ready'       => $switchOn && $configured && $implemented && $terminalsOk,
            'missing'     => $missing,
            'version'     => $c['version'],
            'reasons'     => self::reasons($switchOn, $missing, $implemented, $terminalsOk),
        ];
    }

    /** 缺哪些必填项（给后台和排查用；不含任何密钥内容） */
    public static function missing(): array
    {
        $c = self::raw();
        $missing = [];
        if ($c['gateway'] === '')                     { $missing[] = '网关地址'; }
        if ($c['pid'] === '')                         { $missing[] = '商家 ID'; }
        if ($c['secretEnc'] === '')                   { $missing[] = '共享密钥'; }
        if (self::normalizeChannels($c['channels']) === []) { $missing[] = '至少开启一个支付通道'; }
        return $missing;
    }

    /** 本实现覆盖的通道（易支付兼容面两条通道都已实现） */
    public static function implemented(): bool
    {
        return true;
    }

    private static function reasons(bool $switchOn, array $missing, bool $implemented, bool $terminalsOk): array
    {
        $out = [];
        if (!$switchOn)     { $out[] = '购买开关未打开'; }
        if ($missing)       { $out[] = '还缺：' . implode('、', $missing); }
        if (!$implemented)  { $out[] = '当前通道实现未完成'; }
        if (!$terminalsOk)  { $out[] = '没有授权任何终端'; }
        return $out;
    }

    // ---- 终端与通道 ----

    /** 规范化通道：只保留已知键，强制 bool */
    public static function normalizeChannels(array $in): array
    {
        $out = [];
        foreach (self::CHANNELS as $key => $_) {
            if (!empty($in[$key])) {
                $out[$key] = true;
            }
        }
        return $out;
    }

    /** 规范化终端：只保留已知键，小程序强制关闭 */
    public static function normalizeTerminals(array $in): array
    {
        $out = [];
        foreach (self::TERMINALS as $key => $_) {
            $on = !empty($in[$key]) && !in_array($key, self::TERMINAL_FORCED_OFF, true);
            $out[$key] = $on;
        }
        return $out;
    }

    public static function anyTerminalAllowed(array $terminals): bool
    {
        foreach (self::normalizeTerminals($terminals) as $on) {
            if ($on) { return true; }
        }
        return false;
    }

    /**
     * 某终端是否允许购买。
     * 小程序永远 false；其余按终端授权，且要求该终端下至少有一个通道开着。
     */
    public static function terminalAllowed(string $terminal): bool
    {
        $c = self::raw();
        $t = self::normalizeTerminals($c['terminals']);
        if (empty($t[$terminal])) {
            return false;
        }
        return self::normalizeChannels($c['channels']) !== [];
    }

    /** 当前终端可用的通道列表（收银台据此渲染，不自己发明分支） */
    public static function allowedChannelsFor(string $terminal): array
    {
        if (!self::terminalAllowed($terminal)) {
            return [];
        }
        return array_keys(self::normalizeChannels(self::raw()['channels']));
    }

    // ---- 地址推导 ----

    /**
     * 通知地址：后台留空时按当前请求域名推导。
     * 必须是绝对 https、公网可达、path 非裸 /，否则平台不会产生任何事件。
     */
    public static function notifyUrl(?string $autoBase = null): string
    {
        $c = self::raw();
        if ($c['notifyUrl'] !== '') {
            return $c['notifyUrl'];
        }
        return self::joinBase($autoBase, '/v1/pay/notify/xiaodou');
    }

    /** 回跳基址：买家付完点「返回商家」落地的页面前缀 */
    public static function returnBase(?string $autoBase = null): string
    {
        $c = self::raw();
        if ($c['returnBase'] !== '') {
            return $c['returnBase'];
        }
        return self::joinBase($autoBase, '/#/pages/pay/result');
    }

    /** 收银页地址前缀：小豆返回的 payUrl 会被放进二维码或用于跳转 */
    public static function gateway(): string
    {
        return self::raw()['gateway'];
    }

    public static function pid(): string
    {
        return self::raw()['pid'];
    }

    public static function productName(): string
    {
        return self::raw()['name'];
    }

    /** 当前配置版本号：下单时冻结进订单，事后可追溯到具体哪一版配置 */
    public static function version(): int
    {
        return self::raw()['version'];
    }

    /**
     * 取出共享密钥明文。**只允许在发起上游请求的那一刻调用**，
     * 调用方不得把它写日志、返回前端或拼进任何可打印的错误信息。
     */
    public static function secretForCall(): string
    {
        $enc = self::raw()['secretEnc'];
        if ($enc === '') {
            throw new PeiyinException('PAY_NOT_CONFIGURED', '支付通道尚未配置完整', 503);
        }
        return SynthAccounts::decrypt($enc);
    }

    // ---- 内部 ----

    private static function trimOrDefault(string $v, string $d): string
    {
        $v = trim($v);
        return $v === '' ? $d : $v;
    }

    private static function jsonOr(string $raw, array $default): array
    {
        if ($raw === '') {
            return $default;
        }
        $v = json_decode($raw, true);
        return is_array($v) ? $v : $default;
    }

    private static function encode(array $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** 网关基址去掉尾斜杠与多余的 /submit.php 等后缀，只留基址 */
    private static function cleanGateway(string $in): string
    {
        $in = trim($in);
        if ($in === '') {
            return '';
        }
        $in = rtrim($in, '/');
        foreach ([self::EP_SUBMIT, self::EP_MAPI, self::EP_API] as $tail) {
            if (str_ends_with($in, '/' . $tail)) {
                $in = substr($in, 0, -strlen('/' . $tail));
            }
        }
        if (!preg_match('#^https://[A-Za-z0-9.\-:]+(/[A-Za-z0-9._\-/]*)?$#', $in)) {
            throw new PeiyinException('PARAM_INVALID', '网关地址必须是 https 地址，例如 https://pay.example.com', 400);
        }
        return rtrim($in, '/');
    }

    private static function isHttps(string $url): bool
    {
        return (bool)preg_match('#^https://[A-Za-z0-9.\-:]+(/[^\s]*)?$#', $url);
    }

    private static function joinBase(?string $base, string $path): string
    {
        $base = $base !== null ? rtrim($base, '/') : '';
        return $base . $path;
    }

    /** 配置指纹：用于判断是否需要升版本，不含密钥明文 */
    private static function fingerprint(array $c): string
    {
        return hash('sha256', json_encode([
            'gateway'    => $c['gateway'] ?? '',
            'pid'        => $c['pid'] ?? '',
            'name'       => $c['name'] ?? '',
            'secretEnc'  => $c['secretEnc'] ?? '',
            'channels'   => self::normalizeChannels((array)($c['channels'] ?? [])),
            'terminals'  => self::normalizeTerminals((array)($c['terminals'] ?? [])),
            'purchase'   => (bool)($c['purchase'] ?? false),
            'notifyUrl'  => $c['notifyUrl'] ?? '',
            'returnBase' => $c['returnBase'] ?? '',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
