<?php
declare (strict_types=1);

namespace app\common\library\sms;

use Overtrue\EasySms\Contracts\MessageInterface;
use Overtrue\EasySms\Contracts\PhoneNumberInterface;
use Overtrue\EasySms\Exceptions\GatewayErrorException;
use Overtrue\EasySms\Gateways\Gateway;
use Overtrue\EasySms\Support\Config;

/**
 * 短信宝网关（自定义，覆盖 easy-sms 2.7.1 自带实现的四点不兼容）。
 *
 * 自带 Overtrue\EasySms\Gateways\SmsbaoGateway 与当前 API 的差异：
 *   1. 端点写死 http://，本项目要求只用 HTTPS；
 *   2. p 一律 md5(password)，而本项目优先用 API Key，Key 不能再做 MD5；
 *   3. 不支持专用通道产品 ID（参数 g）；
 *   4. 返回结果未去空白即比较，且错误码表缺 51，未知码会取到不存在的下标。
 *
 * 因此这里只做「薄网关」：拼参数、发 GET、按文档判定 "0"、错误码转中文。
 * 不记录、不抛出完整请求 URL（URL 内含 u/p/m/c，会泄露凭据、手机号与验证码）。
 *
 * @see https://www.smsbao.com/openapi/213.html
 */
class SmsbaoGateway extends Gateway
{
    /** 只走 HTTPS 安全接口 */
    public const ENDPOINT = 'https://api.smsbao.com/sms';

    /** 平台受理时返回的严格值 */
    public const ACCEPTED = '0';

    /** 平台返回码 → 说明（文档 213 的错误码表 + 常见补充） */
    public const RESULTS = [
        '0'  => '平台已受理',
        '-1' => '参数不全',
        '-2' => '服务器不支持 curl/fsocket',
        '30' => '账号或密码错误',
        '40' => '账号不存在',
        '41' => '余额不足',
        '42' => '账号已过期',
        '43' => 'IP 地址限制',
        '50' => '内容含敏感词',
        '51' => '手机号码不正确',
    ];

    public function send(PhoneNumberInterface $to, MessageInterface $message, Config $config)
    {
        $content = (string)$message->getContent($this);
        if (trim($content) === '') {
            throw new GatewayErrorException('短信内容为空', 'EMPTY_CONTENT');
        }

        $params = [
            'u' => (string)$config->get('account'),
            'p' => $this->buildCredential($config),
            'm' => $to->getNumber(),
            'c' => $content,
        ];

        // 仅当账号实际配置了专用通道产品时才带 g
        $productId = trim((string)$config->get('product_id', ''));
        if ($productId !== '') {
            $params['g'] = $productId;
        }

        $result = $this->request($params);

        if ($result !== self::ACCEPTED) {
            throw new GatewayErrorException(
                self::RESULTS[$result] ?? ('平台返回未知结果（' . $result . '）'),
                $result,
                ['result' => $result]
            );
        }

        return ['result' => $result];
    }

    /**
     * 凭据处理：API Key 原样使用；只有登录密码才本地 MD5 一次。
     */
    protected function buildCredential(Config $config): string
    {
        $type  = (string)$config->get('credential_type', 'api_key');
        $value = (string)$config->get('credential');

        return $type === 'password' ? md5($value) : $value;
    }

    /**
     * 发 GET 请求，返回去掉首尾空白后的响应体。
     *
     * 网络层失败（超时、DNS、证书）抛 GatewayNetworkException 的语义由调用方处理；
     * 这里统一抛 GatewayErrorException，并把「是否超时」放进 data，便于上层判定结果不明。
     */
    protected function request(array $params): string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => self::ENDPOINT . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => (int)($this->timeout ?: 8),
            CURLOPT_SSL_VERIFYPEER => true,   // 保留 TLS 校验，不退回到不校验
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,  // 不跟随跳转，避免凭据被带去别处
            CURLOPT_USERAGENT      => 'peiyin-box/1.0',
        ]);

        $body  = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            $timedOut = in_array($errno, [CURLE_OPERATION_TIMEDOUT], true);
            throw new GatewayErrorException(
                $timedOut ? '网络超时，发送结果不明' : '网络异常，发送结果不明',
                'NETWORK_' . $errno,
                ['timeout' => $timedOut, 'result' => 'unknown']
            );
        }

        return trim((string)$body);
    }

    public function getName()
    {
        return 'smsbao';
    }
}
