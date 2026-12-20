<?php
declare (strict_types=1);

namespace app\common\service\peiyin\pay;

use app\common\service\peiyin\EpaySignature;
use app\common\service\peiyin\PayConfig;
use think\facade\Log;

/**
 * 小豆「易支付协议兼容面」驱动。
 *
 * 协议入口（同一域名下三条，参数与签名规则完全一致）：
 *   POST mapi.php  程序化建单，返回 JSON（含 payUrl；支付宝还会带官方收款码）
 *   GET/POST submit.php  表单建单，返回 302 到收银页
 *   GET/POST api.php    查单，act=order
 *
 * 本实现统一走 **mapi.php + api.php**：JSON 往返最可判定，
 * 不依赖 302 跳转的解析，也不会把浏览器语义混进服务端调用。
 *
 * 三条硬约束（写死在代码里，不靠注释提醒）：
 *   1. 密钥只在拼签名那一刻出现在内存里，**不进任何日志、不进任何异常消息**；
 *   2. 建单参数里金额由**服务端订单**算出，调用方无法传价格；
 *   3. 查单返回的「已支付」必须同时满足 trade_status=TRADE_SUCCESS **且** 金额与订单一致，
 *      否则一律不认账（金额核对在 Orders::confirmPaid 里还会再做一次）。
 */
class EpayDriver implements PayDriver
{
    /** 允许的通道 */
    public const TYPES = ['alipay', 'wxpay'];

    /** 视为支付成功的 status 值（api.php 用 1 表示已支付） */
    private const STATUS_PAID = '1';

    /** 通知里的成功状态 */
    private const TRADE_SUCCESS = 'TRADE_SUCCESS';

    /** 上游超时（秒）：建单允许慢一点，查单必须快，避免拖住用户请求 */
    private const TIMEOUT_CREATE = 20;
    private const TIMEOUT_QUERY  = 10;

    public function name(): string
    {
        return 'xiaodou-epay';
    }

    public function capabilities(): array
    {
        return [
            'create'      => true,
            'query'       => true,
            // 易支付兼容面**没有关单接口**：订单到期只能本地标记关闭，
            // 渠道侧的实际状态要靠查单确认。这里如实声明 false。
            'close'       => false,
            // **没有退款接口**：退款只能去小豆商家后台操作。
            'refund'      => false,
            'refundQuery' => false,
            // 没有逐单费用投影，服务费口径固定 SELLER 且不对外返回明细。
            'perOrderFee' => false,
            // 没有 eventId，只能按 (out_trade_no, trade_no) 业务幂等。
            'eventDedup'  => false,
        ];
    }

    // ---------------------------------------------------------------- 建单

    public function create(array $order, string $type, array $ctx): array
    {
        $type = strtolower($type);
        if (!in_array($type, self::TYPES, true)) {
            return $this->fail('PARAM_INVALID', '不支持的支付方式');
        }

        $amountFen = (int)($order['amount_fen'] ?? 0);
        if ($amountFen <= 0) {
            return $this->fail('ORDER_AMOUNT_INVALID', '订单金额异常，无法发起支付');
        }

        $params = [
            'pid'          => PayConfig::pid(),
            'type'         => $type,
            'out_trade_no' => (string)$order['order_no'],
            // 金额只从订单来，调用方无法指定
            'money'        => EpaySignature::fenToYuan($amountFen),
            'name'         => $this->productName($order),
            'notify_url'   => (string)($ctx['notify_url'] ?? ''),
            'return_url'   => (string)($ctx['return_url'] ?? ''),
            // 透传订单号：通知与回跳会原样带回，便于交叉核对
            'param'        => (string)$order['order_no'],
        ];

        if ($params['notify_url'] === '') {
            return $this->fail('PAY_NOT_CONFIGURED', '通知地址未配置，无法发起支付');
        }

        $signed = $this->signParams($params);

        $resp = $this->post(PayConfig::gateway() . '/' . PayConfig::EP_MAPI, $signed, self::TIMEOUT_CREATE);
        if (!$resp['ok']) {
            return $this->fail($resp['errorCode'], $resp['errorMessage']);
        }

        $data = $resp['json'];
        if (!is_array($data)) {
            return $this->fail('PAY_UPSTREAM_BAD_RESPONSE', '支付通道返回内容无法识别，请稍后重试');
        }

        // 易支付的失败信封通常是 code!=1 或带 msg；成功时 code=1
        $code = (string)($data['code'] ?? '1');
        if ($code !== '1' && $code !== '0' && isset($data['msg']) && !isset($data['payurl'])) {
            return $this->fail('PAY_UPSTREAM_REJECTED', $this->safeMessage((string)$data['msg']));
        }

        $payUrl  = (string)($data['payurl'] ?? '');
        $qrCode  = (string)($data['qrcode'] ?? '');
        $tradeNo = (string)($data['trade_no'] ?? '');

        if ($payUrl === '' && $qrCode === '') {
            return $this->fail('PAY_UPSTREAM_NO_MATERIAL', '支付通道没有返回收款材料，请稍后重试');
        }

        return [
            'ok'           => true,
            'type'         => $type,
            'payUrl'       => $payUrl,
            'qrCode'       => $this->sanitizeQrCode($qrCode),
            'tradeNo'      => $tradeNo,
            'raw'          => $this->scrub($data),
            'errorCode'    => '',
            'errorMessage' => '',
        ];
    }

    // ---------------------------------------------------------------- 查单

    public function query(array $order, array $ctx): array
    {
        $params = [
            'act'          => 'order',
            'pid'          => PayConfig::pid(),
            'out_trade_no' => (string)$order['order_no'],
        ];

        $signed = $this->signParams($params);
        $resp = $this->get(PayConfig::gateway() . '/' . PayConfig::EP_API, $signed, self::TIMEOUT_QUERY);

        if (!$resp['ok']) {
            // 查单失败不能当成「没支付」，也不能当成「已支付」——返回 unknown
            return [
                'ok' => false, 'paid' => false, 'closed' => false, 'pending' => false,
                'paidFen' => 0, 'tradeNo' => '', 'type' => '',
                'raw' => [],
                'errorCode' => $resp['errorCode'],
                'errorMessage' => $resp['errorMessage'],
            ];
        }

        $data = $resp['json'];
        if (!is_array($data)) {
            return [
                'ok' => false, 'paid' => false, 'closed' => false, 'pending' => false,
                'paidFen' => 0, 'tradeNo' => '', 'type' => '',
                'raw' => [],
                'errorCode' => 'PAY_UPSTREAM_BAD_RESPONSE',
                'errorMessage' => '支付通道返回内容无法识别',
            ];
        }

        $status = (string)($data['status'] ?? '');
        $paid   = $status === self::STATUS_PAID;

        // 金额：平台给的 money 是「元」，转整数分；解析失败按 0 处理，
        // 交给 Orders::confirmPaid 判 amount mismatch，不在这里擅自放宽
        $money   = (string)($data['money'] ?? '');
        $paidFen = EpaySignature::yuanToFen($money) ?? 0;

        return [
            'ok'      => true,
            'paid'    => $paid,
            // 易支付查单不返回「已关闭」语义，只有 status=1 已付 / 其它未付
            'closed'  => false,
            'pending' => !$paid,
            'paidFen' => $paidFen,
            'tradeNo' => (string)($data['trade_no'] ?? ''),
            'type'    => (string)($data['type'] ?? ''),
            'raw'     => $this->scrub($data),
            'errorCode' => '',
            'errorMessage' => '',
        ];
    }

    // ---------------------------------------------------------------- 通知

    public function verifyNotify(array $params, array $ctx): array
    {
        $secret = '';
        try {
            $secret = PayConfig::secretForCall();
        } catch (\Throwable $e) {
            // 未配置密钥时不可能验签通过；明确拒绝而不是放行
            return [
                'verified' => false, 'orderNo' => '', 'tradeNo' => '',
                'paidFen' => 0, 'paid' => false, 'status' => '',
                'reason' => '商户密钥未配置',
            ];
        }

        if (!EpaySignature::verify($params, $secret)) {
            return [
                'verified' => false, 'orderNo' => '', 'tradeNo' => '',
                'paidFen' => 0, 'paid' => false, 'status' => '',
                'reason' => EpaySignature::diagnose($params),
            ];
        }

        $orderNo = (string)($params['out_trade_no'] ?? '');
        $tradeNo = (string)($params['trade_no'] ?? '');
        $status  = (string)($params['trade_status'] ?? '');
        $money   = (string)($params['money'] ?? '');

        if ($orderNo === '') {
            return [
                'verified' => true, 'orderNo' => '', 'tradeNo' => $tradeNo,
                'paidFen' => 0, 'paid' => false, 'status' => $status,
                'reason' => '通知缺少 out_trade_no',
            ];
        }

        $paidFen = EpaySignature::yuanToFen($money);
        if ($paidFen === null) {
            return [
                'verified' => true, 'orderNo' => $orderNo, 'tradeNo' => $tradeNo,
                'paidFen' => 0, 'paid' => false, 'status' => $status,
                'reason' => '通知金额格式无法解析',
            ];
        }

        return [
            'verified' => true,
            'orderNo'  => $orderNo,
            'tradeNo'  => $tradeNo,
            'paidFen'  => $paidFen,
            'paid'     => $status === self::TRADE_SUCCESS,
            'status'   => $status,
            'reason'   => '',
        ];
    }

    // ---------------------------------------------------------------- HTTP

    /**
     * 签名：加 sign / sign_type 后返回完整参数。
     * 注意 sign 必须在算完之后加，否则会把自己算进去。
     */
    private function signParams(array $params): array
    {
        $secret = PayConfig::secretForCall();
        $params['sign'] = EpaySignature::sign($params, $secret);
        $params['sign_type'] = 'MD5';
        return $params;
    }

    /** @return array{ok:bool,json:mixed,errorCode:string,errorMessage:string,httpCode:int} */
    private function post(string $url, array $data, int $timeout): array
    {
        $body = http_build_query($data);
        return $this->request($url, $timeout, [
            'method'  => 'POST',
            'body'    => $body,
            'headers' => [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
        ]);
    }

    /** @return array{ok:bool,json:mixed,errorCode:string,errorMessage:string,httpCode:int} */
    private function get(string $url, array $query, int $timeout): array
    {
        $sep = str_contains($url, '?') ? '&' : '?';
        return $this->request($url . $sep . http_build_query($query), $timeout, [
            'method'  => 'GET',
            'headers' => ['Accept: application/json'],
        ]);
    }

    /**
     * 统一请求。要点：
     *   - 不跟随跳转：mapi/api 都应直接返回 JSON，跟随跳转会掩盖「参数被拒」；
     *   - 不把响应原文写进异常消息：可能含上游内部信息；
     *   - 失败只记录 status 与 requestId（易支付没有 requestId，就记订单号）。
     */
    private function request(string $url, int $timeout, array $opt): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => $opt['headers'] ?? [],
        ]);
        if (($opt['method'] ?? 'GET') === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string)($opt['body'] ?? ''));
        }

        $raw    = curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            // 只记错误码，不记 URL（URL 含 sign 与 pid）
            Log::warning('[pay] 上游请求失败 errno=' . $errno . ' host=' . parse_url($url, PHP_URL_HOST));

            return [
                'ok' => false, 'json' => null, 'httpCode' => $status,
                'errorCode' => 'PAY_UPSTREAM_UNREACHABLE',
                'errorMessage' => '支付通道暂时无法连接，请稍后重试',
            ];
        }

        if ($status >= 500) {
            Log::warning('[pay] 上游 5xx status=' . $status . ' host=' . parse_url($url, PHP_URL_HOST));
            return [
                'ok' => false, 'json' => null, 'httpCode' => $status,
                'errorCode' => 'PAY_UPSTREAM_ERROR',
                'errorMessage' => '支付通道暂时不可用，请稍后重试',
            ];
        }

        $json = json_decode((string)$raw, true);
        if ($json === null) {
            Log::warning('[pay] 上游返回非 JSON status=' . $status . ' len=' . strlen((string)$raw));
            return [
                'ok' => false, 'json' => null, 'httpCode' => $status,
                'errorCode' => 'PAY_UPSTREAM_BAD_RESPONSE',
                'errorMessage' => '支付通道返回内容无法识别，请稍后重试',
            ];
        }

        return ['ok' => true, 'json' => $json, 'httpCode' => $status, 'errorCode' => '', 'errorMessage' => ''];
    }

    // ---------------------------------------------------------------- 辅助

    /** 收银页商品名：套餐名 + 时长，控制在平台允许的长度内 */
    private function productName(array $order): string
    {
        $base = PayConfig::productName();
        $plan = (string)($order['plan_name'] ?? '');
        $months = (int)($order['months'] ?? 0);

        $name = $base;
        if ($plan !== '') {
            $name = $base . '-' . $plan;
        }
        if ($months > 0) {
            $name .= '（' . $months . '个月）';
        }
        return mb_substr($name, 0, 40, 'UTF-8');
    }

    /**
     * 官方收款码防呆复检：只接受官方前缀。
     * 不通过就返回空串——前端拿不到码会回退到收银页中转链，
     * **不报错、不打印内容**（平台红线：非法值不得渲染、不得打印）。
     */
    private function sanitizeQrCode(string $qr): string
    {
        if ($qr === '') {
            return '';
        }
        $ok = (bool)preg_match('#^https://qr\.alipay\.com/#', $qr)
            || (bool)preg_match('#^https://[a-z0-9.\-]*alipay\.com/#i', $qr);
        if (!$ok) {
            Log::warning('[pay] 收款码前缀非官方，已丢弃不渲染');
            return '';
        }
        return $qr;
    }

    /** 上游返回体脱敏：去掉可能回显的签名/密钥字段，其余保留用于排障 */
    private function scrub(array $data): array
    {
        foreach (['sign', 'sign_type', 'key', 'secret', 'password'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = '***';
            }
        }
        return $data;
    }

    /** 上游给的话术做长度与字符收敛，不原样透出 */
    private function safeMessage(string $msg): string
    {
        $msg = trim(preg_replace('/\s+/u', ' ', $msg) ?? '');
        if ($msg === '') {
            return '支付通道拒绝了本次请求，请稍后重试';
        }
        return mb_substr($msg, 0, 80, 'UTF-8');
    }

    private function fail(string $code, string $msg): array
    {
        return [
            'ok' => false, 'type' => '', 'payUrl' => '', 'qrCode' => '', 'tradeNo' => '',
            'raw' => [], 'errorCode' => $code, 'errorMessage' => $msg,
        ];
    }
}
