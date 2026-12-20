<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use app\common\service\peiyin\pay\EpayDriver;
use app\common\service\peiyin\pay\PayDriver;
use think\facade\Log;

/**
 * 支付渠道适配与购买开关。
 *
 * 四个状态必须分开，不能用「配置是否齐全」代表「能不能买」：
 *
 *   switch      显式购买开关（默认关闭，后台独立一项）
 *   configured  渠道配置是否齐全（网关/商家ID/密钥/通道）
 *   implemented 渠道实现是否完成（建单、验签、查询）
 *   terminals   是否授权了至少一个终端
 *   ready       = switch && configured && implemented && terminals
 *
 * 只要有一项不成立就不允许下单，也不用「配置检查通过」冒充「支付已接通」。
 *
 * ---- 终端授权 ----
 * 早期只有一个全局 checkout=true，开关一开全端都通，包括小程序。
 * 现在改为按终端逐项授权（见 PayConfig::TERMINALS），小程序强制关闭：
 * 小程序内没有能落地的收银链路，就不该出现「买了付不了」的入口。
 *
 * ---- 渠道 ----
 * 当前渠道为小豆「易支付协议兼容面」，驱动实现见 pay/EpayDriver.php。
 * 协议层与业务层（Orders/Campaign/Grants）完全解耦，换驱动不影响上层。
 */
class Payment
{
    /** 驱动实例：一次请求内复用，避免重复构造 */
    private static ?PayDriver $driver = null;

    /** 当前生效的驱动标识（写进订单 channel 字段） */
    public const DRIVER_EPAY = 'xiaodou-epay';

    /** 历史渠道名：保留常量避免旧代码引用崩掉，但不再有任何实现 */
    public const CHANNEL_WECHAT_VIRTUAL = 'wechat-virtual';
    public const CHANNEL_WECHAT_JSAPI   = 'wechat-jsapi';

    /** 旧开关键：仅为兼容读取保留，实际开关已迁到 peiyin_setting 的 pay.purchase */
    public const SWITCH_KEY = 'PEIYIN_CHECKOUT_ENABLED';

    // ---- 驱动 ----

    public static function driver(): PayDriver
    {
        return self::$driver ??= new EpayDriver();
    }

    public static function driverName(): string
    {
        return self::driver()->name();
    }

    /** 本驱动如实声明的能力，后台与排查都用它，不要凭猜测 */
    public static function capabilities(): array
    {
        return self::driver()->capabilities();
    }

    // ---- 状态 ----

    /** 购买是否开放：四项同时成立 */
    public static function ready(): bool
    {
        return PayConfig::status()['ready'];
    }

    /** 购买开关（后台独立项，默认关闭） */
    public static function switchOn(): bool
    {
        return PayConfig::status()['switch'];
    }

    /** 配置是否齐全 */
    public static function configured(): bool
    {
        return PayConfig::status()['configured'];
    }

    /** 渠道实现是否完成 */
    public static function implemented(): bool
    {
        return PayConfig::status()['implemented'];
    }

    /**
     * 对外状态：给后台诊断与排查用。
     * 用户侧不展示这里的技术细节，统一话术见 blockedMessage()。
     */
    public static function state(): array
    {
        return PayConfig::status() + ['driver' => self::driverName()];
    }

    /** 用户能看到的唯一一句话术（不含 501、配置缺失等技术内容） */
    public static function blockedMessage(): string
    {
        return '暂未开放购买';
    }

    /** 还缺哪些配置（中文名列表，不含任何密钥值） */
    public static function missingConfig(): array
    {
        return PayConfig::missing();
    }

    /**
     * 某终端是否可购买。前端据此决定是否显示购买入口，
     * 服务端在建单时**再判一次**——前端判断只是体验，不能当权限。
     */
    public static function terminalAllowed(string $terminal): bool
    {
        return PayConfig::terminalAllowed($terminal);
    }

    /** 该终端可用的通道（收银台按这个渲染，不自己发明分支） */
    public static function channelsFor(string $terminal): array
    {
        return PayConfig::allowedChannelsFor($terminal);
    }

    /**
     * 前端要的终端能力视图：下发给 /v1/config，
     * 让「暂未开放购买」这句话有明确出处，而不是前端猜。
     */
    public static function terminalView(string $terminal): array
    {
        $allowed = self::terminalAllowed($terminal) && self::ready();
        return [
            'allowed'  => $allowed,
            'channels' => $allowed ? self::channelsFor($terminal) : [],
            'reason'   => $allowed ? '' : self::reasonFor($terminal),
        ];
    }

    /** 该终端为什么不能买（给前端做提示，不含技术细节） */
    private static function reasonFor(string $terminal): string
    {
        if ($terminal === 'mpWeixin') {
            return '小程序暂不支持购买，请在浏览器中打开网页版购买';
        }
        return self::blockedMessage();
    }

    // ---- 业务动作 ----

    /**
     * 创建支付，返回收款材料。
     *
     * @param array  $order    订单行
     * @param string $type     通道（alipay|wxpay）
     * @param array  $ctx      terminal / notify_url / return_url
     */
    public static function create(array $order, string $type, array $ctx = []): array
    {
        self::assertReady($ctx['terminal'] ?? '');

        $type = strtolower(trim($type));
        if ($type === '') {
            // 未指定通道时取第一个可用通道，不静默失败
            $allowed = self::channelsFor((string)($ctx['terminal'] ?? ''));
            $type = (string)($allowed[0] ?? '');
        }
        if (!in_array($type, self::channelsFor((string)($ctx['terminal'] ?? '')), true)) {
            throw new PeiyinException('PAY_CHANNEL_UNSUPPORTED', '该支付方式暂不可用', 400);
        }

        $r = self::driver()->create($order, $type, $ctx);
        if (empty($r['ok'])) {
            Log::warning('[pay] create failed order=' . ($order['order_no'] ?? '') . ' code=' . ($r['errorCode'] ?? ''));
            throw new PeiyinException(
                (string)($r['errorCode'] ?: 'PAY_CREATE_FAILED'),
                (string)($r['errorMessage'] ?: '发起支付失败，请稍后重试'),
                502
            );
        }
        return $r;
    }

    /**
     * 渠道异步通知验签。未开放时一律拒绝，不接受任何伪造通知。
     * 返回结构与 Orders::confirmPaid 需要的字段对齐。
     */
    public static function verifyNotify(string $channel, array $params): array
    {
        // 通知不依赖购买开关：开关关掉之后，已经付过的单仍要能落账，
        // 否则用户付了钱却拿不到权益。这里只要求配置齐全。
        if (!PayConfig::status()['configured']) {
            throw new PeiyinException('PAY_NOT_CONFIGURED', '支付通道尚未配置完整', 503);
        }

        $r = self::driver()->verifyNotify($params, []);
        if (empty($r['verified'])) {
            throw new PeiyinException('PAY_NOTIFY_INVALID', '通知验签未通过', 401, (string)($r['reason'] ?? ''));
        }

        // 统一成 confirmPaid 认识的形状
        return [
            'verified' => true,
            'paid'     => (bool)$r['paid'],
            'orderNo'  => (string)$r['orderNo'],
            'tradeNo'  => (string)$r['tradeNo'],
            'paidFen'  => (int)$r['paidFen'],
            'status'   => (string)$r['status'],
            'channel'  => self::driverName(),
            'raw'      => $params,
        ];
    }

    /**
     * 主动查询支付结果：客户端回调只用来触发查询，不作为开通依据。
     * 未开放时明确返回「暂不可查询」，不返回假成功。
     */
    public static function query(array $order): array
    {
        if (!PayConfig::status()['configured']) {
            throw new PeiyinException('PAY_NOT_CONFIGURED', '支付通道尚未配置完整', 503);
        }

        $r = self::driver()->query($order, []);
        if (empty($r['ok'])) {
            // 查单失败=结果未知，不能当失败也不能当成功
            throw new PeiyinException(
                (string)($r['errorCode'] ?: 'PAY_QUERY_FAILED'),
                '暂时无法确认支付结果，请稍后在订单中查看',
                502
            );
        }

        return [
            'verified' => (bool)$r['paid'],
            'paid'     => (bool)$r['paid'],
            'paidFen'  => (int)$r['paidFen'],
            'tradeNo'  => (string)$r['tradeNo'],
            'channel'  => self::driverName(),
            'status'   => (bool)$r['paid'] ? 'TRADE_SUCCESS' : 'NOTPAY',
            'raw'      => $r['raw'] ?? [],
        ];
    }

    /**
     * 购买与终端校验。建单前必须过一次——前端隐藏入口只是体验，不是权限。
     */
    private static function assertReady(string $terminal): void
    {
        $st = PayConfig::status();
        if (!$st['ready']) {
            Log::info('[pay] checkout blocked: ' . implode(' / ', $st['reasons']));
            throw new PeiyinException('CHECKOUT_CLOSED', self::blockedMessage(), 503);
        }
        if ($terminal !== '' && !PayConfig::terminalAllowed($terminal)) {
            throw new PeiyinException('CHECKOUT_TERMINAL_BLOCKED', self::reasonFor($terminal), 403);
        }
    }
}
