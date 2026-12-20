<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use Overtrue\EasySms\EasySms;
use Overtrue\EasySms\Exceptions\NoGatewayAvailableException;
use think\facade\Db;
use think\facade\Log;

/**
 * 短信宝通道：配置读写、正文生成、发送与状态记录。
 *
 * 与云片的区别：
 *   - 不再需要 tpl_id，正文由服务端固定拼装，客户端无法传入任意短信内容；
 *   - 平台返回严格等于 "0" 才算受理，HTTP 200 不代表成功；
 *   - API Key 原样作为 p，只有登录密码才本地 MD5 一次；
 *   - 请求 URL 含 u/p/m/c，任何日志与异常都不得输出完整 URL。
 */
class Smsbao
{
    /** 固定正文（不含签名）；签名单独拼，保证只出现一次 */
    public const BODY = '您正在登录极致配音，验证码为{code}，5分钟内有效。请勿泄露，如非本人操作请忽略。';

    /** 默认签名 */
    public const DEFAULT_SIGNATURE = '【示例签名】';

    public const GATEWAY = 'smsbao';

    // ---- 配置 ----

    public static function defaults(): array
    {
        return [
            'account'         => '',
            'credential_type' => 'api_key',
            'credential'      => '',
            'signature'       => self::DEFAULT_SIGNATURE,
            'product_id'      => '',
            'enabled'         => true,
        ];
    }

    public static function config(): array
    {
        $file = config_path() . 'smsbao.php';
        $raw  = is_file($file) ? (array)(include $file) : [];

        return array_merge(self::defaults(), array_intersect_key($raw, self::defaults()));
    }

    /** 后台读取用：凭据掩码，其余原样 */
    public static function publicConfig(): array
    {
        return self::mask(self::config());
    }

    /**
     * 掩码并附状态。保存后必须用内存里的 $cfg 调它，
     * 不要再读文件——opcache 会让同一请求内的 include 读到旧内容。
     */
    public static function mask(array $cfg): array
    {
        $cred     = (string)($cfg['credential'] ?? '');
        $hasCred  = $cred !== '';

        $cfg['credential']     = $hasCred ? (mb_substr($cred, 0, 2) . str_repeat('*', 8) . mb_substr($cred, -2)) : '';
        $cfg['credential_set'] = $hasCred;
        $cfg['configured']     = $cfg['enabled'] && $cfg['account'] !== '' && $hasCred;
        $cfg['status']         = self::status();

        return $cfg;
    }

    /**
     * @param array $in account, credential_type, credential, signature, product_id, enabled
     */
    public static function saveConfig(array $in): array
    {
        $cfg = self::config();

        $account = trim((string)($in['account'] ?? ''));
        if ($account !== '' && !preg_match('/^[A-Za-z0-9_@.\-]{2,64}$/', $account)) {
            throw new PeiyinException('PARAM_INVALID', '短信宝账号格式不正确', 400);
        }

        $type = (string)($in['credential_type'] ?? 'api_key');
        if (!in_array($type, ['api_key', 'password'], true)) {
            throw new PeiyinException('PARAM_INVALID', '凭据类型只能是 api_key 或 password', 400);
        }

        // 凭据：留空或回传掩码值时保留原值
        $credInput = trim((string)($in['credential'] ?? ''));
        if ($credInput !== '' && !preg_match('/\*{6,}/', $credInput)) {
            $cfg['credential'] = $credInput;
        }

        if ($type === 'password' && $cfg['credential'] !== '' && !preg_match('/^[0-9a-fA-F]{32}$/', $cfg['credential'])) {
            // 登录密码允许明文保存（发送前才 MD5），这里仅提示不阻断
        }

        $signature = trim((string)($in['signature'] ?? self::DEFAULT_SIGNATURE));
        if (!preg_match('/^【[^【】]{2,10}】$/u', $signature)) {
            throw new PeiyinException('PARAM_INVALID', '短信签名格式不正确：应为【】包裹的 3~10 个字符', 400);
        }

        $productId = trim((string)($in['product_id'] ?? ''));
        if ($productId !== '' && !preg_match('/^[0-9]{1,20}$/', $productId)) {
            throw new PeiyinException('PARAM_INVALID', '产品 ID 只能是数字，留空表示使用通用产品', 400);
        }

        $cfg['account']         = $account;
        $cfg['credential_type'] = $type;
        $cfg['signature']       = $signature;
        $cfg['product_id']      = $productId;
        $cfg['enabled']         = (bool)($in['enabled'] ?? true);

        self::write($cfg);

        return self::mask($cfg);
    }

    private static function write(array $cfg): void
    {
        $file = config_path() . 'smsbao.php';
        $php  = "<?php\n"
            . "// +----------------------------------------------------------------------\n"
            . "// | 短信宝（smsbao.com）通道配置（运行时文件，含真实凭据）\n"
            . "// | 已被 backend/.gitignore 排除，不要提交；示例见 config/smsbao.php.example\n"
            . "// +----------------------------------------------------------------------\n\n"
            . "return " . var_export($cfg, true) . ";\n";

        if (file_put_contents($file, $php, LOCK_EX) === false) {
            throw new PeiyinException('CONFIG_WRITE_FAILED', '短信通道配置写入失败，请检查 config 目录权限', 500);
        }

        // opcache 未及时失效会让同一请求（以及紧随其后的读）拿到旧内容，
        // 进而把「留空保留」变成「留空清空」，必须显式失效。
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    public static function configured(): bool
    {
        $cfg = self::config();
        return (bool)$cfg['enabled'] && $cfg['account'] !== '' && $cfg['credential'] !== '';
    }

    // ---- 正文 ----

    /**
     * 拼装短信正文：签名 + 固定模板，签名只出现一次，验证码只由服务端生成。
     */
    public static function content(string $code): string
    {
        $cfg  = self::config();
        $text = self::compose((string)$cfg['signature'], $code);

        // 正文里除开头签名外不允许再出现【】：避免「包含两次签名」被平台判违规
        if (substr_count($text, '【') !== 1 || substr_count($text, '】') !== 1) {
            throw new PeiyinException('SMS_CONTENT_INVALID', '短信正文签名格式异常，已阻止发送', 500);
        }

        return $text;
    }

    private static function compose(string $signature, string $code): string
    {
        return $signature . str_replace('{code}', $code, self::BODY);
    }

    /**
     * 后台预览：与实际发送同样是「当前签名 + 固定模板」，验证码位置用 ****** 占位。
     * 只读配置，不改动报备正文，也不发送。
     */
    public static function preview(): string
    {
        $cfg = self::config();
        return self::compose((string)$cfg['signature'], '******');
    }

    // ---- 发送 ----

    /**
     * 发送验证码。
     *
     * @return array{accepted:bool,result:string,message:string,unknown:bool}
     *         accepted=true 表示平台受理（返回 "0"），**不等于用户已收到**；
     *         unknown=true 表示网络层失败，结果不明，调用方不得自动重试。
     */
    public static function send(string $mobile, string $code): array
    {
        if (!self::configured()) {
            throw new PeiyinException('SMS_NOT_CONFIGURED', '短信通道尚未配置，暂时无法发送验证码', 503);
        }

        $cfg     = self::config();
        $content = self::content($code);

        $easy = new EasySms([
            'timeout'  => 8,
            'default'  => ['gateways' => [self::GATEWAY], 'strategy' => \Overtrue\EasySms\Strategies\OrderStrategy::class],
            'gateways' => [
                self::GATEWAY => [
                    'account'         => $cfg['account'],
                    'credential_type' => $cfg['credential_type'],
                    'credential'      => $cfg['credential'],
                    'product_id'      => $cfg['product_id'],
                ],
            ],
        ]);
        $easy->extend(self::GATEWAY, fn(array $gwConfig) => new \app\common\library\sms\SmsbaoGateway($gwConfig));

        try {
            $easy->send($mobile, ['content' => $content]);
        } catch (NoGatewayAvailableException $e) {
            $inner = $e->getLastException();
            $code_ = (string)($inner->getCode() ?? '');
            $data  = method_exists($inner, 'getRaw') ? [] : [];
            $unknown = str_starts_with($code_, 'NETWORK_');

            // 只记录平台返回码与中文说明，不记录 URL、手机号与正文
            Log::warning('[peiyin] 短信宝发送失败 result=' . $code_ . ' msg=' . $inner->getMessage());

            return [
                'accepted' => false,
                'result'   => $code_ !== '' ? $code_ : 'error',
                'message'  => $inner->getMessage(),
                'unknown'  => $unknown,
            ];
        } catch (\Throwable $e) {
            Log::warning('[peiyin] 短信宝发送异常 ' . $e->getMessage());

            return ['accepted' => false, 'result' => 'exception', 'message' => $e->getMessage(), 'unknown' => true];
        }

        return ['accepted' => true, 'result' => '0', 'message' => '平台已受理', 'unknown' => false];
    }

    // ---- 状态记录（doctor 与后台展示用）----

    public static function status(): array
    {
        return [
            'last_result'            => Membership::setting('smsbao.last_result', ''),
            'last_result_at'         => Membership::setting('smsbao.last_result_at', ''),
            'accept_count'           => (int)Membership::setting('smsbao.accept_count', '0'),
            'template_status'        => Membership::setting('smsbao.template_status', 'unknown'),
            'delivery_confirmed_at'  => Membership::setting('smsbao.delivery_confirmed_at', ''),
            'delivery_confirmed_note' => Membership::setting('smsbao.delivery_confirmed_note', ''),
            'delivery_record_id'     => Membership::setting('smsbao.delivery_record_id', ''),
            'delivery_operator'      => Membership::setting('smsbao.delivery_operator', ''),
        ];
    }

    public static function recordResult(string $result, bool $accepted): void
    {
        Membership::putSetting('smsbao.last_result', $result, '最近一次平台返回码');
        Membership::putSetting('smsbao.last_result_at', date('Y-m-d H:i:s'), '最近一次发送时间');
        if ($accepted) {
            $count = (int)Membership::setting('smsbao.accept_count', '0') + 1;
            Membership::putSetting('smsbao.accept_count', (string)$count, '平台受理次数');
        }
    }

    public static function setTemplateStatus(string $status): void
    {
        if (!in_array($status, ['reported', 'unreported', 'unknown'], true)) {
            throw new PeiyinException('PARAM_INVALID', '模板报备状态不合法', 400);
        }
        Membership::putSetting('smsbao.template_status', $status, '短信宝模板报备状态');
    }

    /**
     * 记录签名核验结论（人工比对收到的签名与提交的签名）。
     *
     * 与「送达」「受理」都是不同事实，本方法只改签名状态，不动另外两项。
     */
    public static function setSignatureVerdict(int $recordId, string $status, string $note): void
    {
        if (!in_array($status, ['match', 'mismatch', 'unverified'], true)) {
            throw new PeiyinException('PARAM_INVALID', '签名核验状态不合法', 400);
        }

        $row = Db::name('peiyin_sms_code')->where('id', $recordId)->find();
        if (!$row) {
            throw new PeiyinException('RECORD_NOT_FOUND', '发送记录不存在', 404);
        }

        Db::name('peiyin_sms_code')->where('id', $recordId)->update([
            'signature_status' => $status,
            'signature_note'   => mb_substr($note, 0, 200),
        ]);
    }

    /**
     * 登记「用户已收到」。必须能对上一条平台受理成功的发送记录，
     * 否则不允许确认——受理记录是这条人工判断的唯一依据。
     */
    public static function confirmDelivery(string $operator, string $note = ''): array
    {
        $record = \think\facade\Db::name('peiyin_sms_code')
            ->where('result_code', '0')->whereNotNull('sent_at')
            ->order('id', 'desc')->find();

        if (!$record) {
            throw new PeiyinException('NO_ACCEPTED_RECORD', '还没有平台受理成功的发送记录，不能标记为已收到', 409);
        }
        if (trim($note) === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写收件确认备注（如：18:20 已收到）', 400);
        }

        $at = date('Y-m-d H:i:s');

        // 写到发送记录本身：这是「用户人工确认」的时间，不是平台送达时间
        Db::name('peiyin_sms_code')->where('id', $record['id'])->update([
            'delivery_confirmed_at' => $at,
            'delivery_operator'     => $operator,
            'delivery_note'         => mb_substr($note, 0, 200),
        ]);

        Membership::putSetting('smsbao.delivery_confirmed_at', $at, '用户确认收到验证码的时间');
        Membership::putSetting('smsbao.delivery_confirmed_note', $note, '收件确认备注');
        Membership::putSetting('smsbao.delivery_record_id', (string)$record['id'], '确认所关联的发送记录');
        Membership::putSetting('smsbao.delivery_operator', $operator, '执行收件确认的操作者');

        return [
            'record_id' => (int)$record['id'],
            'confirmed_at' => $at,
            'operator' => $operator,
            'note' => $note,
        ];
    }
}
