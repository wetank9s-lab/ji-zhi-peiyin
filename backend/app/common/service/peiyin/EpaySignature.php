<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

/**
 * 小豆「易支付协议兼容面」的共享密钥签名。
 *
 * 规则（与 docs/13-epay-compat-integration.md §2.3 逐条对应）：
 *   1. 取所有参数，**排除 sign 与 sign_type**；
 *   2. **丢掉值为空**的参数（空字符串视为空；"0" 不是空）；
 *   3. 按键名的 **ASCII 顺序**排序；
 *   4. 拼成 `键=值&键=值` 的串，值**不做 URL 编码**，也不做任何转义；
 *   5. 串**直接接上**商户密钥（中间没有分隔符）；
 *   6. MD5，取**小写**十六进制。
 *
 * 三条容易踩的坑，这里都显式处理了：
 *   - 值里含 `&` 或 `=` 时不要编码——编码了平台就算不出同一个串，验签必挂；
 *   - 排序必须按**字节序**（strcmp），不能用 locale 相关的排序；
 *   - 空值判断只认 `''`，不要把数字 0 或字符串 "0" 当空丢掉。
 *
 * 注意：这是**共享密钥 + MD5** 的旧式协议，与原生七接口的 RSA2 三套签名
 * （XD-Signature-v1 / XD-Response-v1 / XD-Webhook-v1）完全是两套东西，
 * 不要把它和那三套混用，也不要试图复用它们的拼串代码。
 */
class EpaySignature
{
    /** 参与签名时必须剔除的键 */
    private const EXCLUDE = ['sign', 'sign_type'];

    /**
     * 生成待签名串（不含密钥）。单独暴露出来是为了在测试里逐字节比对。
     */
    public static function payload(array $params): string
    {
        $filtered = [];
        foreach ($params as $k => $v) {
            if (in_array((string)$k, self::EXCLUDE, true)) {
                continue;
            }
            if (is_array($v) || is_object($v)) {
                // 易支付协议没有嵌套参数；出现即视为调用方传错，直接跳过而不是序列化它
                continue;
            }
            $val = (string)$v;
            if ($val === '') {
                continue;
            }
            $filtered[(string)$k] = $val;
        }

        // 字节序排序：ksort 默认 SORT_REGULAR 对数字串会按数值排，必须显式用 SORT_STRING
        ksort($filtered, SORT_STRING);

        $pairs = [];
        foreach ($filtered as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }

        return implode('&', $pairs);
    }

    /** 计算签名（小写十六进制 MD5） */
    public static function sign(array $params, string $secret): string
    {
        return strtolower(md5(self::payload($params) . $secret));
    }

    /**
     * 验签。用 hash_equals 做常量时间比较，避免时序侧信道。
     * 缺 sign 一律视为不通过——不能把「没签名」当成「验签通过」。
     */
    public static function verify(array $params, string $secret): bool
    {
        $given = (string)($params['sign'] ?? '');
        if ($given === '') {
            return false;
        }
        // 平台下发的是小写，但比较前统一转小写，避免大小写差异造成误拒
        $expected = self::sign($params, $secret);
        return hash_equals($expected, strtolower($given));
    }

    /**
     * 验签失败时的诊断信息：只说明「哪一类不符」，**不含密钥、不含签名值**。
     * 排障只需要知道是缺签名、长度不对还是内容不符，把签名材料打进日志是红线。
     */
    public static function diagnose(array $params): string
    {
        $given = (string)($params['sign'] ?? '');
        if ($given === '') {
            return '缺少 sign 参数';
        }
        if (!preg_match('/^[0-9a-fA-F]{32}$/', $given)) {
            return 'sign 格式不是 32 位十六进制';
        }
        return '签名内容不符';
    }

    /**
     * 金额换算：内部一律整数分，易支付协议用「元」的十进制字符串。
     * 只做整数运算，避免浮点误差把钱算歪。
     */
    public static function fenToYuan(int $fen): string
    {
        $neg = $fen < 0;
        $fen = abs($fen);
        $s = intdiv($fen, 100) . '.' . str_pad((string)($fen % 100), 2, '0', STR_PAD_LEFT);
        return ($neg ? '-' : '') . $s;
    }

    /**
     * 「元」字符串转整数分。接受 "1"、"1.1"、"1.10"、"0.01"；非法返回 null。
     * 不用 (int)(floatval*100)——0.29 * 100 在浮点下会得到 28。
     */
    public static function yuanToFen(string $yuan): ?int
    {
        $yuan = trim($yuan);
        if (!preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', $yuan, $m)) {
            return null;
        }
        $int  = (int)$m[1];
        $dec  = isset($m[2]) ? str_pad($m[2], 2, '0', STR_PAD_RIGHT) : '00';
        return $int * 100 + (int)$dec;
    }
}
