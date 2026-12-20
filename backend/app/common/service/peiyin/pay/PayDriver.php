<?php
declare (strict_types=1);

namespace app\common\service\peiyin\pay;

/**
 * 支付渠道驱动接口。
 *
 * 为什么要这一层：小豆有**两套互不兼容**的接口形态
 *   - 易支付协议兼容面（共享密钥 + MD5，submit/mapi/api.php）—— 当前实现；
 *   - 原生七接口（RSA2 三套签名 + 六头 + eventId 事件）—— 以后可能启用。
 *
 * 上层的报价、建单、幂等、会员发放全部在 Orders/Payment 里，**与具体协议无关**。
 * 驱动只负责「把一笔订单变成收款材料」和「把渠道结果翻译成统一结构」，
 * 这样换协议时上层一行都不用改。
 *
 * 能力声明（capabilities）是**必须如实声明**的：驱动做不到的事要返回 false，
 * 由上层明确拒绝并给用户可理解的话术，而不是让调用方以为有、调用时才炸。
 */
interface PayDriver
{
    /** 驱动标识，写进订单 channel 字段，用于事后区分「这单走的是哪套协议」 */
    public function name(): string;

    /**
     * 本驱动实际支持的能力。查单/退款等前端与后台都会读这个结构。
     *
     * @return array{create:bool,query:bool,close:bool,refund:bool,refundQuery:bool,perOrderFee:bool,eventDedup:bool}
     */
    public function capabilities(): array;

    /**
     * 创建支付，返回收款材料。
     *
     * @param array  $order   订单行（含 order_no / amount_fen / plan_name / months）
     * @param string $type    通道（驱动自己决定取值含义，易支付为 alipay|wxpay）
     * @param array  $ctx     terminal(终端) / notify_url / return_url / client_ip
     * @return array{
     *   ok:bool, type:string, payUrl:string, qrCode:string, tradeNo:string,
     *   raw:array, errorCode:string, errorMessage:string
     * }
     */
    public function create(array $order, string $type, array $ctx): array;

    /**
     * 查询订单在渠道侧的真实状态。
     *
     * @return array{
     *   ok:bool, paid:bool, closed:bool, pending:bool,
     *   paidFen:int, tradeNo:string, type:string,
     *   raw:array, errorCode:string, errorMessage:string
     * }
     */
    public function query(array $order, array $ctx): array;

    /**
     * 校验并解析异步通知。
     * 只做「这是否真的是渠道发来的、说了什么」，**不做业务判断**。
     *
     * @param array  $params 渠道推来的全部参数（GET 或 POST 都归一到数组）
     * @return array{
     *   verified:bool, orderNo:string, tradeNo:string,
     *   paidFen:int, paid:bool, status:string,
     *   reason:string
     * }
     */
    public function verifyNotify(array $params, array $ctx): array;
}
