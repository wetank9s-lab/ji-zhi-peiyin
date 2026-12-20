<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;
use think\facade\Log;
use think\db\exception\PDOException;

/**
 * 订单：报价 → 下单 → 支付确认 → 权益发放。
 *
 * 约定：
 * - 所有金额都是**整数分**，服务端计算，前端只展示；
 * - 下单时冻结套餐与权益快照，后台改套餐不影响已创建订单；
 * - 支付状态（pay_status）与权益状态（grant_status）分开，权益失败可幂等补发；
 * - 首购资格只看「已成功支付的会员订单」，体验/后台赠送/补偿都不算；
 * - 同一用户同时只能有一张待支付订单，防重复首购。
 */
class Orders
{
    /** 待支付订单超时（分钟）：超时后可关闭，关闭后仍可能收到支付结果，按竞争处理 */
    public const PENDING_TTL_MINUTES = 30;

    /**
     * 服务端报价。前端只展示这里给的结果，不自己算价。
     */
    public static function quote(int $userId, int $planId, ?int $nowTs = null): array
    {
        $now  = $nowTs ?? time();
        $plan = Membership::plan($planId);
        if (!$plan) {
            throw new PeiyinException('PLAN_NOT_FOUND', '套餐不存在', 404);
        }
        if ((int)$plan['status'] !== 1) {
            throw new PeiyinException('PLAN_UNAVAILABLE', '该套餐已下架，不能购买', 409);
        }

        // 价格唯一来源：会员活动（不再读套餐上的 promotion_rate，避免二次打折）
        $pricing = Campaign::price($userId, $plan, $now);
        $list     = $pricing['listFen'];
        $pay      = $pricing['amountFen'];
        $discount = $pricing['discountFen'];
        $firstBuy = $pricing['discounted'];

        // 权益口径复用会员服务：本次是体验替换 / 正式续期 / 到期重开，以及预计有效期
        $entitle = Grants::planPreview($userId, $planId, $now);

        // 只把「稳定条件」算进摘要：起止时间、下次到账时间都是按当前时间推导的，
        // 一旦算进去，用户看完报价隔几秒下单就必然对不上——那不是条件变了，是时钟走了。
        $conditions = self::quoteConditions($userId, $plan, $pricing, $entitle);
        $token      = self::issueQuoteToken($conditions, $now);

        return [
            'planId'   => (int)$plan['id'],
            'planName' => (string)$plan['name'],
            'months'   => (int)$plan['months'],
            'charactersPerPeriod' => (int)$plan['characters_per_period'],
            'listFen'     => $list,
            'discountFen' => $discount,
            'amountFen'   => $pay,
            'promotionLabel' => $firstBuy ? $pricing['promotionLabel'] : '',
            'firstPurchase'  => $firstBuy,
            // 为什么不是活动价：给前端一句可展示的原因，不暴露内部规则细节
            'firstPurchaseBlocked' => $firstBuy ? '' : ($pricing['reason'] ?: '当前无可用优惠'),
            'campaignId'     => $pricing['campaignId'],
            'entitlement' => [
                'mode'      => $entitle['mode'],
                'modeLabel' => $entitle['modeLabel'],
                'startsAt'  => $entitle['startsAt'],
                'endsAt'    => $entitle['endsAt'],
                'nextRefreshAt' => $entitle['nextRefreshAt'],
                'trial'     => $entitle['trial'],
            ],
            'payable'  => Payment::ready(),
            // 不能购买时给一句统一话术，不暴露 501 / 配置缺失等技术内容
            'blockedReason' => Payment::ready() ? '' : Payment::blockedMessage(),
            // 服务端签发的报价凭证：带过期时间与条件摘要，下单时用它复核，客户端金额不参与定价
            'quoteFingerprint' => $token,
            'quoteExpiresAt'   => date('c', self::quoteExpiresAt($now)),
            // 条件摘要（不含签发时间）：同一条件下的多次报价相同，仅用于排错，不是幂等键
            'quoteConditions'  => $conditions,
        ];
    }

    /** 报价有效期：给用户看条款、选套餐、点确认的时间，不要求每次点击都重新报价 */
    public const QUOTE_TTL_SECONDS = 900;

    /**
     * 报价条件摘要：只算「实质条件」，不算按当前时间推导的起止时间。
     *
     * 覆盖：用户、套餐、时长、每期字数、原价/优惠/应付、活动（名称与 id）、生效方式；
     * 续费时额外带上本次开始时间——它等于现有会员到期时间，属于会员状态，变了就该重新确认。
     */
    private static function quoteConditions(int $userId, array $plan, array $pricing, array $entitle): string
    {
        $parts = [
            'v'         => 2,
            'user'      => $userId,
            'plan'      => (int)$plan['id'],
            'months'    => (int)$plan['months'],
            'chars'     => (int)$plan['characters_per_period'],
            'list'      => (int)$pricing['listFen'],
            'discount'  => (int)$pricing['discountFen'],
            'amount'    => (int)$pricing['amountFen'],
            'promotion' => $pricing['discounted'] ? (string)$pricing['promotionLabel'] : '',
            'campaign'  => (int)$pricing['campaignId'],
            'mode'      => (string)$entitle['mode'],
        ];
        if ((string)$entitle['mode'] === 'renew') {
            $parts['renewStart'] = (int)strtotime((string)$entitle['startsAt']);
        }
        ksort($parts);
        return sha1(json_encode($parts, JSON_UNESCAPED_UNICODE));
    }

    private static function quoteExpiresAt(int $nowTs): int
    {
        return $nowTs + self::QUOTE_TTL_SECONDS;
    }

    /**
     * 带走报价的凭证：q2.<过期时间戳>.<条件摘要前16位>.<签名>
     *
     * 签名只防「客户端把过期时间往后改」这类小动作；
     * 价格与权益永远由服务端重新算一遍再比，凭证本身不承担定价。
     */
    public static function issueQuoteToken(string $conditions, ?int $nowTs = null): string
    {
        $exp  = self::quoteExpiresAt($nowTs ?? time());
        $body = 'q2.' . $exp . '.' . substr($conditions, 0, 16);
        return $body . '.' . self::quoteSignature($body);
    }

    /**
     * 校验报价凭证。
     *
     * @return array{ok:bool,reason:string,conditions:string,expiresAt:int}
     */
    public static function verifyQuoteToken(string $token, ?int $nowTs = null): array
    {
        $now  = $nowTs ?? time();
        $bits = explode('.', $token);
        if (count($bits) !== 4 || $bits[0] !== 'q2') {
            return ['ok' => false, 'reason' => 'malformed', 'conditions' => '', 'expiresAt' => 0];
        }
        [$ver, $exp, $cond, $sig] = $bits;
        $body = $ver . '.' . $exp . '.' . $cond;
        if (!hash_equals(self::quoteSignature($body), $sig)) {
            return ['ok' => false, 'reason' => 'signature', 'conditions' => '', 'expiresAt' => 0];
        }
        $expTs = (int)$exp;
        if ($expTs <= $now) {
            return ['ok' => false, 'reason' => 'expired', 'conditions' => $cond, 'expiresAt' => $expTs];
        }
        return ['ok' => true, 'reason' => 'ok', 'conditions' => $cond, 'expiresAt' => $expTs];
    }

    private static function quoteSignature(string $body): string
    {
        return substr(hash_hmac('sha256', $body, self::requireQuoteSecret()), 0, 24);
    }

    /**
     * 签名密钥：只从 .env 的 PEIYIN_CRED_KEY 派生，**没有兜底、没有默认值**。
     *
     * 缺失或格式不合法时直接拒绝签发/校验，不生成新密钥、不改写 .env
     * （改密钥会让库里已加密的合成凭据全部解不开）。
     */
    private static function quoteSecret(): ?string
    {
        $master = SynthAccounts::masterKey();
        if ($master === null) {
            $why = trim((string)env('PEIYIN_CRED_KEY', '')) === ''
                ? '环境变量 PEIYIN_CRED_KEY 未配置'
                : '环境变量 PEIYIN_CRED_KEY 格式不合法（应为 32 字节原始值或 base64: 前缀）';
            Log::error('[peiyin][quote] 报价签名不可用：' . $why . '；已拒绝签发与校验报价凭证，未生成新密钥、未改写 .env');
            return null;
        }
        return hash_hmac('sha256', 'peiyin.quote', $master);
    }

    private static function requireQuoteSecret(): string
    {
        $secret = self::quoteSecret();
        if ($secret === null) {
            // 前端只看这一句，真正原因只进日志与运维
            throw new PeiyinException('QUOTE_SIGNING_UNAVAILABLE', '报价暂不可用，请稍后重试', 503);
        }
        return $secret;
    }

    /**
     * 创建订单。
     *
     * 并发控制：事务内对用户行加锁（SELECT ... FOR UPDATE），
     * 保证同一用户不会同时存在两张待支付订单，也就不会重复享受首购价。
     */
    public static function create(
        int $userId,
        int $planId,
        string $clientKey = '',
        ?int $nowTs = null,
        ?string $quoteToken = null,
        string $terminal = '',
        string $channelType = ''
    ): array {
        // 购买未开放：价格可以报价，但不能下单、更不能调渠道
        if (!Payment::ready()) {
            throw new PeiyinException('CHECKOUT_CLOSED', Payment::blockedMessage(), 503);
        }
        // 终端也要单独判：小程序本轮不放开，前端隐藏入口只是体验，这里才是权限
        if ($terminal !== '' && !Payment::terminalAllowed($terminal)) {
            throw new PeiyinException('CHECKOUT_TERMINAL_BLOCKED', '当前环境暂不支持购买', 403);
        }

        return self::createOrder($userId, $planId, $clientKey, $nowTs, $quoteToken, $terminal, $channelType);
    }

    /**
     * 建单实现。公开入口 create() 先过购买开关，再走这里；
     * 单独拆出来是为了让测试能覆盖「锁 + 幂等 + 超时」这些逻辑，而不是只能测到拒绝分支。
     */
    private static function createOrder(
        int $userId,
        int $planId,
        string $clientKey = '',
        ?int $nowTs = null,
        ?string $quoteToken = null,
        string $terminal = '',
        string $channelType = ''
    ): array {
        $now = $nowTs ?? time();

        return Db::transaction(function () use ($userId, $planId, $clientKey, $now, $quoteToken, $terminal, $channelType) {
            // 锁定用户，串行化同一用户的下单
            $user = Db::name('user')->where('id', $userId)->lock(true)->find();
            if (!$user) {
                throw new PeiyinException('USER_NOT_FOUND', '用户不存在', 404);
            }

            $plan = Membership::plan($planId);
            if (!$plan) {
                throw new PeiyinException('PLAN_NOT_FOUND', '套餐不存在', 404);
            }

            // 同一次下单操作的重试：同用户 + 同键 → 原样返回原订单，**包括已关闭/已退款的终态**。
            // 这里不校验报价凭证：请求可能已经建成单、只是响应没回去，重试不该被「报价已过期」挡掉。
            if ($clientKey !== '') {
                $exist = Db::name('peiyin_order')
                    ->where('user_id', $userId)
                    ->where('quote_key', $clientKey)
                    ->find();
                if ($exist) {
                    self::assertSameRequest($exist, (int)$plan['id'], $plan);
                    return self::toView($exist) + ['reused' => true, 'idempotent' => true];
                }
            }

            // 还有未支付的订单：同一套餐直接复用，换套餐或已过期则关掉重下
            $pending = Db::name('peiyin_order')->where('user_id', $userId)->where('status', 'pending')->find();
            if ($pending) {
                $alive = strtotime((string)$pending['created_at']) + self::PENDING_TTL_MINUTES * 60 > $now;
                if ($alive && (int)$pending['plan_id'] === $planId) {
                    return self::toView($pending) + ['reused' => true];
                }
                Db::name('peiyin_order')->where('id', (int)$pending['id'])->update([
                    'status' => 'closed', 'closed_at' => date('Y-m-d H:i:s', $now),
                    'close_reason' => $alive ? '更换套餐，原单关闭' : '超时未支付',
                    'updated_at' => date('Y-m-d H:i:s', $now),
                ]);
            }

            // 下单前重新核对：活动、资格、价格、权益条款都可能在上一次报价之后变了。
            // 必须带服务端签发的报价凭证，金额不再作为判断依据（同价也可能换了权益）。
            $token = is_string($quoteToken) ? trim($quoteToken) : '';
            if ($token === '') {
                throw new PeiyinException('QUOTE_REQUIRED', '请先获取报价，再确认开通', 409);
            }
            $verify = self::verifyQuoteToken($token, $now);
            if ($verify['reason'] === 'expired') {
                throw new PeiyinException('QUOTE_EXPIRED', '报价已过期，请重新获取报价', 409);
            }
            if (!$verify['ok']) {
                throw new PeiyinException('QUOTE_INVALID', '报价无效，请重新获取报价', 409);
            }

            $quote = self::quote($userId, $planId, $now);
            if (!hash_equals(substr((string)$quote['quoteConditions'], 0, 16), $verify['conditions'])) {
                throw new PeiyinException('QUOTE_CHANGED', '价格或权益已更新，请确认后重试', 409);
            }
            $orderNo = self::nextOrderNo($now);
            try {
                $id = Db::name('peiyin_order')->insertGetId([
                    'order_no'   => $orderNo,
                    'user_id'    => $userId,
                    'plan_id'    => (int)$plan['id'],
                    'plan_code'  => (string)$plan['code'],
                    'plan_name'  => (string)$plan['name'],
                    'months'     => (int)$plan['months'],
                    'characters_per_period' => (int)$plan['characters_per_period'],
                    'list_fen'   => $quote['listFen'],
                    'discount_fen' => $quote['discountFen'],
                    'amount_fen' => $quote['amountFen'],
                    'promotion_label' => $quote['promotionLabel'],
                    'first_purchase'  => $quote['firstPurchase'] ? 1 : 0,
                    'plan_snapshot_json' => json_encode([
                        'plan_id' => (int)$plan['id'],
                        'plan_code' => (string)$plan['code'],
                        'plan_name' => (string)$plan['name'],
                        'months' => (int)$plan['months'],
                        'characters_per_period' => (int)$plan['characters_per_period'],
                        'list_fen' => $quote['listFen'],
                        'amount_fen' => $quote['amountFen'],
                        'discount_fen' => $quote['discountFen'],
                        'promotion_label' => $quote['promotionLabel'],
                        'entitlement' => $quote['entitlement'],
                    ], JSON_UNESCAPED_UNICODE),
                    'status'     => 'pending',
                    'pay_status' => 'unpaid',
                    'grant_status' => 'none',
                    'quote_key'  => $clientKey !== '' ? $clientKey : null,
                    // 冻结建单时的支付配置版本与终端：事后能回答
                    // 「这单是拿哪一版配置、在哪个终端、用哪个通道收的钱」
                    'pay_config_version' => PayConfig::version(),
                    'pay_channel_type'   => $channelType,
                    'pay_terminal'       => $terminal,
                    'created_at' => date('Y-m-d H:i:s', $now),
                    'updated_at' => date('Y-m-d H:i:s', $now),
                ]);
            } catch (PDOException $e) {
                // 唯一约束兜底：并发下另一个请求刚好用同一个键插入成功 → 返回它，不重复建单
                if (!self::isDuplicateKey($e) || $clientKey === '') {
                    throw $e;
                }
                $dup = Db::name('peiyin_order')
                    ->where('user_id', $userId)
                    ->where('quote_key', $clientKey)
                    ->find();
                if (!$dup) {
                    throw new PeiyinException('IDEMPOTENCY_CONFLICT', '下单标识冲突，请重新发起', 409);
                }
                self::assertSameRequest($dup, (int)$plan['id'], $plan);
                return self::toView($dup) + ['reused' => true, 'idempotent' => true];
            }

            $order = Db::name('peiyin_order')->where('id', (int)$id)->find();
            return self::toView($order) + ['reused' => false];
        });
    }

    /**
     * 同键重试必须对应同一次请求：套餐、时长、每期字数都要对得上。
     * 价格不参与比较——订单创建时已冻结金额，重试只是把那张单原样取回。
     */
    private static function assertSameRequest(array $order, int $planId, array $plan): void
    {
        $same = (int)$order['plan_id'] === $planId
            && (int)$order['months'] === (int)$plan['months']
            && (int)$order['characters_per_period'] === (int)$plan['characters_per_period'];
        if (!$same) {
            throw new PeiyinException(
                'IDEMPOTENCY_CONFLICT',
                '这次提交与已生成的订单不是同一笔，请刷新后重新下单',
                409
            );
        }
    }

    private static function isDuplicateKey(PDOException $e): bool
    {
        if ((string)$e->getCode() === '23000') {
            return true;
        }
        return stripos($e->getMessage(), 'Duplicate entry') !== false;
    }

    /**
     * 确认支付成功并发权益。
     *
     * - 幂等：已支付的订单再进来直接返回，不重复发权益；
     * - 校验：金额必须与订单一致，否则不发权益并记 pay_mismatch；
     * - 竞争：订单已关闭但渠道确认已付款 → 接受支付并发放，记 close_pay_race（钱已经收了）。
     */
    public static function confirmPaid(string $orderNo, array $pay, ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();

        // 事务内只记录「要报什么错」，真正的异常在提交之后再抛：
        // 否则 try/catch 里的 throw 会把刚写的异常标记一起回滚，证据就丢了。
        $reject = null;

        $result = Db::transaction(function () use ($orderNo, $pay, $now, &$reject) {
            $order = Db::name('peiyin_order')->where('order_no', $orderNo)->lock(true)->find();
            if (!$order) {
                $reject = ['code' => 'ORDER_NOT_FOUND', 'msg' => '订单不存在', 'status' => 404];
                return [];
            }

            // 已支付：幂等返回，必要时补发权益
            if ((string)$order['status'] === 'paid' || (string)$order['pay_status'] === 'paid') {
                if ((string)$order['grant_status'] !== 'issued') {
                    $order = self::grantForOrder($order, $now);
                }
                return self::toView($order) + ['duplicated' => true];
            }

            if ((string)$order['status'] === 'refunded' || (string)$order['status'] === 'refunding') {
                $reject = ['code' => 'ORDER_REFUNDED', 'msg' => '订单已进入退款流程，不能再发放权益', 'status' => 409];
                return [];
            }

            // 没有渠道验签结论，一律不认账：不允许把订单标成已支付
            if (empty($pay['verified'])) {
                $reject = ['code' => 'PAY_UNVERIFIED', 'msg' => '未取得渠道支付确认，暂不能开通', 'status' => 409];
                return [];
            }

            $paidFen = (int)($pay['paidFen'] ?? 0);
            if ($paidFen !== (int)$order['amount_fen']) {
                Db::name('peiyin_order')->where('id', (int)$order['id'])->update([
                    'flags' => self::appendFlag((string)$order['flags'], 'pay_mismatch:' . $paidFen),
                    'remark' => mb_substr('金额不符：应付 ' . $order['amount_fen'] . ' 分，实收 ' . $paidFen . ' 分', 0, 250, 'UTF-8'),
                    'updated_at' => date('Y-m-d H:i:s', $now),
                ]);
                $reject = ['code' => 'PAY_AMOUNT_MISMATCH', 'msg' => '支付金额与订单不一致，已记录待人工核对', 'status' => 409];
                return [];
            }

            // 同一笔渠道交易只能对应一张订单，防止重放或串单
            $tradeNo = (string)($pay['tradeNo'] ?? '');
            if ($tradeNo !== '') {
                $dup = Db::name('peiyin_order')
                    ->where('channel_trade_no', $tradeNo)
                    ->where('pay_status', 'paid')
                    ->where('order_no', '<>', $order['order_no'])
                    ->find();
                if ($dup) {
                    Db::name('peiyin_order')->where('id', (int)$order['id'])->update([
                        'flags' => self::appendFlag((string)$order['flags'], 'trade_duplicated'),
                        'remark' => mb_substr('渠道交易号已被订单 ' . $dup['order_no'] . ' 使用', 0, 250, 'UTF-8'),
                        'updated_at' => date('Y-m-d H:i:s', $now),
                    ]);
                    $reject = ['code' => 'PAY_TRADE_DUPLICATED', 'msg' => '该支付交易号已被其它订单使用，已记录待核对', 'status' => 409];
                    return [];
                }
            }

            $isRace = (string)$order['status'] === 'closed';
            $flags  = (string)$order['flags'];
            if ($isRace) {
                $flags = self::appendFlag($flags, 'close_pay_race');
            }

            // 关单后才到账、而这张单用的是首购价：检查是否已有别的订单用了首购
            if ($isRace && (int)$order['first_purchase'] === 1) {
                $otherFirst = Db::name('peiyin_order')
                    ->where('user_id', (int)$order['user_id'])
                    ->where('pay_status', 'paid')
                    ->where('first_purchase', 1)
                    ->where('order_no', '<>', $order['order_no'])
                    ->find();
                if ($otherFirst) {
                    $flags = self::appendFlag($flags, 'first_purchase_conflict');
                }
            }

            Db::name('peiyin_order')->where('id', (int)$order['id'])->update([
                'status'      => 'paid',
                'pay_status'  => 'paid',
                'channel'     => (string)($pay['channel'] ?? ''),
                'channel_trade_no' => (string)($pay['tradeNo'] ?? ''),
                'paid_fen'    => $paidFen,
                'paid_at'     => date('Y-m-d H:i:s', $now),
                'flags'       => $flags,
                'updated_at'  => date('Y-m-d H:i:s', $now),
            ]);

            $order = Db::name('peiyin_order')->where('id', (int)$order['id'])->find();
            $order = self::grantForOrder($order, $now);
            return self::toView($order) + ['duplicated' => false];
        });

        if ($reject !== null) {
            // 走到这里事务已经提交，异常标记/备注已经落库
            throw new PeiyinException($reject['code'], $reject['msg'], (int)$reject['status']);
        }

        return $result;
    }

    /**
     * 按订单发权益。幂等：已 issued 直接返回。
     *
     * 权益落地时**重新计算**会员状态（支付期间可能已变化），
     * 但只会延长/替换，绝不覆盖用户已经获得的时间。
     */
    public static function grantForOrder(array $order, ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        if ((string)$order['grant_status'] === 'issued' && (int)$order['grant_id'] > 0) {
            return $order;
        }

        try {
            $r = Grants::issuePlan(
                (int)$order['user_id'],
                (int)$order['plan_id'],
                0,
                '订单支付成功：' . $order['order_no'],
                $now,
                null
            );
            Db::name('peiyin_order')->where('id', (int)$order['id'])->update([
                'grant_status'    => 'issued',
                'grant_id'        => (int)($r['grant_id'] ?? 0),
                'subscription_id' => (int)($r['subscription_id'] ?? 0),
                'remark'          => mb_substr('权益已发放：' . ($r['mode'] ?? ''), 0, 250, 'UTF-8'),
                'updated_at'      => date('Y-m-d H:i:s', $now),
            ]);
        } catch (\Throwable $e) {
            // 已支付但发权益失败：只记录，等待幂等补发，不让用户再付一次
            Db::name('peiyin_order')->where('id', (int)$order['id'])->update([
                'grant_status' => 'failed',
                'remark'       => mb_substr('权益发放失败：' . $e->getMessage(), 0, 250, 'UTF-8'),
                'updated_at'   => date('Y-m-d H:i:s', $now),
            ]);
        }

        return Db::name('peiyin_order')->where('id', (int)$order['id'])->find();
    }

    /** 关闭待支付订单（只关未支付的，已支付的不动） */
    public static function close(string $orderNo, string $reason, ?int $nowTs = null): array
    {
        $now   = $nowTs ?? time();
        $order = Db::name('peiyin_order')->where('order_no', $orderNo)->find();
        if (!$order) {
            throw new PeiyinException('ORDER_NOT_FOUND', '订单不存在', 404);
        }
        if ((string)$order['pay_status'] === 'paid') {
            throw new PeiyinException('ORDER_PAID', '订单已支付，不能关闭', 409);
        }
        if ((string)$order['status'] === 'closed') {
            return self::toView($order);
        }
        Db::name('peiyin_order')->where('id', (int)$order['id'])->update([
            'status' => 'closed', 'closed_at' => date('Y-m-d H:i:s', $now),
            'close_reason' => mb_substr($reason, 0, 80, 'UTF-8'),
            'updated_at' => date('Y-m-d H:i:s', $now),
        ]);
        return self::toView(Db::name('peiyin_order')->where('id', (int)$order['id'])->find());
    }

    /** 是否已有「成功支付」的会员订单（首购资格判据） */
    public static function hasPaidOrder(int $userId): bool
    {
        return (bool)Db::name('peiyin_order')
            ->where('user_id', $userId)
            ->where('pay_status', 'paid')
            ->count();
    }

    public static function findByNo(string $orderNo): ?array
    {
        return Db::name('peiyin_order')->where('order_no', $orderNo)->find();
    }

    public static function listByUser(int $userId, int $limit = 50): array
    {
        $rows = Db::name('peiyin_order')->where('user_id', $userId)
            ->order('id', 'desc')->limit($limit)->select()->toArray();
        return array_map([self::class, 'toView'], $rows);
    }

    /**
     * 用户端订单视图：不暴露渠道原始报文与内部标记细节。
     * $paymentReady 可外部传入（列表场景算一次即可），默认自行取。
     */
    public static function toView(array $o, ?bool $paymentReady = null): array
    {
        $ready = $paymentReady ?? Payment::ready();
        return [
            'orderNo'    => (string)$o['order_no'],
            'planName'   => (string)$o['plan_name'],
            'months'     => (int)$o['months'],
            'listFen'    => (int)$o['list_fen'],
            'discountFen'=> (int)$o['discount_fen'],
            'amountFen'  => (int)$o['amount_fen'],
            'firstPurchase' => (int)$o['first_purchase'] === 1,
            'promotionLabel' => (string)$o['promotion_label'],
            'status'     => (string)$o['status'],
            'payStatus'  => (string)$o['pay_status'],
            'grantStatus'=> (string)$o['grant_status'],
            'paidAt'     => $o['paid_at'] ? date('c', strtotime((string)$o['paid_at'])) : null,
            'createdAt'  => $o['created_at'] ? date('c', strtotime((string)$o['created_at'])) : null,
            // 「这笔单还能不能继续付」：只看订单自身状态 + 支付能力，
            // 不看全局开关单独作答。已付/已关/退款中的单一律 false，
            // 否则前端会出现「已支付」还挂着「继续支付」按钮的矛盾。
            'payable'    => self::canStillPay($o, $ready),
        ];
    }

    /**
     * 订单是否还能继续支付。
     *
     * 四件事同时成立才算：渠道可用、订单待付、未支付、未进入关闭/退款。
     * 注意：这里不看购买开关。开关关掉后，历史待付单仍应能付完，
     * 与 Payment::verifyNotify 的口径保持一致。
     */
    public static function canStillPay(array $o, ?bool $channelReady = null): bool
    {
        $ready = $channelReady ?? Payment::ready();
        if (!$ready) {
            return false;
        }
        if ((string)($o['status'] ?? '') !== 'pending') {
            return false;
        }
        return (string)($o['pay_status'] ?? '') === 'unpaid';
    }

    private static function nextOrderNo(int $now): string
    {
        return 'P' . date('YmdHis', $now) . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    }

    private static function appendFlag(string $flags, string $add): string
    {
        $list = array_filter(array_map('trim', explode(',', $flags)));
        if (!in_array($add, $list, true)) {
            $list[] = $add;
        }
        return implode(',', array_slice($list, 0, 8));
    }
}
