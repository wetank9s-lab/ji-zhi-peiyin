<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 会员配置：体验参数（键值配置）+ 正式套餐（多行）。
 * 后台改这里只影响后续发放；已发权益保存的是发放时的快照，不追改。
 */
class Membership
{
    public const TRIAL_DAYS       = 'trial.days';
    public const TRIAL_CHARACTERS = 'trial.characters';
    public const TRIAL_ENABLED    = 'trial.enabled';
    public const LEGAL_TERMS      = 'legal.terms';
    public const LEGAL_PRIVACY    = 'legal.privacy';
    public const SUPPORT_EMAIL    = 'support.email';
    public const SUPPORT_CHANNEL  = 'support.channel';

    /**
     * 对外客服联系方式：只来自后台配置，不从环境变量、测试账号或管理员账号推导。
     */
    public static function support(): array
    {
        $email   = trim(self::setting(self::SUPPORT_EMAIL, ''));
        $channel = trim(self::setting(self::SUPPORT_CHANNEL, ''));

        return [
            'email'   => $email,
            'channel' => $channel !== '' ? $channel : ($email !== '' ? '邮箱' : ''),
            'label'   => $email !== '' ? $email : '暂未提供',
            'ready'   => $email !== '',
        ];
    }

    public static function setSupport(string $email, string $channel): void
    {
        self::putSetting(self::SUPPORT_EMAIL, $email, '对外客服邮箱（协议与页面的联系方式来源）');
        self::putSetting(self::SUPPORT_CHANNEL, $channel, '对外客服渠道说明，如 邮箱 / 微信 / 电话');
    }

    public static function setting(string $key, string $default = ''): string
    {
        $row = Db::name('peiyin_setting')->where('key_name', $key)->find();
        return $row ? (string)$row['value'] : $default;
    }

    public static function putSetting(string $key, string $value, string $remark = ''): void
    {
        $now = date('Y-m-d H:i:s');
        $row = Db::name('peiyin_setting')->where('key_name', $key)->find();
        if ($row) {
            Db::name('peiyin_setting')->where('id', $row['id'])->update(['value' => $value, 'updated_at' => $now]);
        } else {
            Db::name('peiyin_setting')->insert([
                'key_name' => $key, 'value' => $value, 'remark' => $remark, 'updated_at' => $now,
            ]);
        }
    }

    public static function trialConfig(): array
    {
        return [
            'days'       => max(0, (int)self::setting(self::TRIAL_DAYS, '3')),
            'characters' => max(0, (int)self::setting(self::TRIAL_CHARACTERS, '1000')),
            'enabled'    => self::setting(self::TRIAL_ENABLED, '1') === '1',
        ];
    }

    public static function setTrial(int $days, int $characters, bool $enabled): void
    {
        self::putSetting(self::TRIAL_DAYS, (string)max(0, $days), '注册体验天数');
        self::putSetting(self::TRIAL_CHARACTERS, (string)max(0, $characters), '注册体验累计字符');
        self::putSetting(self::TRIAL_ENABLED, $enabled ? '1' : '0', '注册体验是否启用');
    }

    /** 上架套餐（前台展示用），按 sort 排序 */
    public static function plans(bool $onlyEnabled = true): array
    {
        $q = Db::name('peiyin_plan');
        if ($onlyEnabled) {
            $q->where('status', 1);
        }
        return $q->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
    }

    public static function plan(int $id): ?array
    {
        return Db::name('peiyin_plan')->where('id', $id)->find() ?: null;
    }

    /** 对外公开的套餐结构（金额为整数分，购买能力仍关闭） */
    public static function toPublic(array $plan): array
    {
        return [
            'id'                => (string)$plan['id'],
            'code'              => (string)$plan['code'],
            'name'              => (string)$plan['name'],
            'months'            => (int)$plan['months'],
            'priceFen'          => (int)$plan['price_fen'],
            'monthlyCharacters' => (int)$plan['characters_per_period'],
        ];
    }

    /**
     * 当前用户会员状态。
     * - trial  : 只有体验批次
     * - paid   : 存在正式会员（plan 来源）且未过期
     * - expired: 曾有正式会员但已全部过期
     * - none   : 没有任何有效批次
     */
    /**
     * 统一会员摘要：首页、我的、会员页、后台共用同一份计算。
     *
     * 口径（与产品规则一致）：
     * - 会员身份与额度周期分开：身份有效期来自订阅（锚点 + 快照月数），额度周期来自批次窗口；
     * - 正式会员生效后，摘要不再选体验；体验被正式会员替代时记为「已替代」，剩余不结转；
     * - 当前只取「当前身份对应的那一期」额度作为本期额度；人工补偿单列，不当成第二份会员额度；
     * - 未来生效、已撤销、已替代、已过期的一律不计入当前权益；
     * - 不取「最早到期批次」，也不无条件取所有记录里的最大日期。
     */
    public static function summary(int $userId, ?int $nowTs = null): array
    {
        $nowTs = $nowTs ?? time();

        // ---- 1. 正式订阅：身份有效 = status=active 且 当前时刻 < 锚点 + 快照月数 ----
        $subs = Db::name('peiyin_subscription')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->order('anchor_at', 'desc')
            ->select()->toArray();

        $covering = [];   // 当前时刻被它覆盖的订阅
        $renewals = [];   // 将来才生效的订阅（已安排的续费时段）
        foreach ($subs as $sub) {
            $snap   = json_decode((string)$sub['snapshot_json'], true) ?: [];
            $months = max(1, (int)($snap['months_total'] ?? $sub['periods']));
            $anchor = strtotime((string)$sub['anchor_at']);
            $end    = Periods::addMonths($anchor, $months);
            $item = [
                'subscriptionId'      => (int)$sub['id'],
                'planId'              => (int)$sub['plan_id'],
                'planCode'            => (string)($snap['plan_code'] ?? ''),
                'planName'            => (string)($snap['plan_name'] ?? ''),
                'monthsTotal'         => $months,
                'charactersPerPeriod' => (int)($snap['characters_per_period'] ?? 0),
                'startedAt'           => date('c', $anchor),
                'endsAt'              => date('c', $end),
                'anchorTs'            => $anchor,
                'endTs'               => $end,
            ];
            if ($anchor <= $nowTs && $nowTs < $end) {
                $covering[] = $item;   // anchor 已按 desc 排序：第一个就是最新开始的那份
            } elseif ($anchor > $nowTs) {
                $renewals[] = $item;
            }
        }
        $current = $covering[0] ?? null;

        // 连续有效的正式会员结束时间：把已安排、且与当前时段衔接的续费段接上。
        // 「当前这一段的结束时间」与「连续有效结束时间」是两回事，分开返回。
        $currentEndTs = $current ? (int)$current['endTs'] : 0;
        $chainEndTs   = $currentEndTs;
        if ($current) {
            $chain = $renewals;
            usort($chain, static fn ($a, $b) => $a['anchorTs'] <=> $b['anchorTs']);
            foreach ($chain as $r) {
                if ((int)$r['anchorTs'] <= $chainEndTs) {
                    $chainEndTs = (int)$r['endTs'];
                } else {
                    break;
                }
            }
        }

        // ---- 2. 额度批次：本期周期额度与人工补偿分开 ----
        $rows = Db::name('peiyin_grant')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->order('id', 'asc')
            ->select()->toArray();

        $trialBatch = null;
        $extras     = [];   // 人工补偿 / 兑换 / 开发夹具：可用，但不当作会员周期额度
        $planBatch  = null; // 当前正式会员这一期的额度
        foreach ($rows as $g) {
            $src = (string)$g['source'];

            /*
             * V1.1 礼包：邀请礼包不参与「会员身份 / 到期时间」的判定，
             * 它只提供可消耗的字符额度（进 extras）。
             * 礼包的 starts_at/expires_at 为 NULL（待启用）或已激活（使用中），
             * 无论是哪种，都**不**走下面「未生效/已过期 → 跳过」的逻辑 ——
             * 那个逻辑面向 plan/trial 的固定窗口，对礼包不适用。
             * 礼包的可用性由 InvitePackage 单独判定，这里只负责把它放进 extras。
             */
            if ($src === 'invite') {
                $extras[] = $g;
                continue;
            }

            $start = strtotime((string)$g['starts_at']);
            $end   = strtotime((string)$g['expires_at']);
            if ($start > $nowTs || $end <= $nowTs) {
                continue;   // 未生效或已过期：不计入当前权益
            }
            if ($src === 'plan') {
                if ($current && (int)$g['subscription_id'] === $current['subscriptionId']) {
                    $planBatch = $g;
                }
                continue;
            }
            if ($src === 'trial') {
                if ($trialBatch === null) {
                    $trialBatch = $g;
                }
                continue;
            }
            $extras[] = $g;
        }

        // ---- 3. 当前身份 ----
        // V1.1：会员到期时间只由「订阅链 / 体验批次」决定，邀请礼包不参与。
        if ($current) {
            $level      = 'paid';
            $levelLabel = '正式会员';
            $startedAt  = $current['startedAt'];
            $endsAt     = date('c', $chainEndTs);
            $planName   = $current['planName'];
            $period     = $planBatch ? self::periodOf($planBatch, $current, $nowTs) : null;
        } elseif ($trialBatch) {
            $level      = 'trial';
            $levelLabel = '体验会员';
            $startedAt  = date('c', strtotime((string)$trialBatch['starts_at']));
            $endsAt     = date('c', strtotime((string)$trialBatch['expires_at']));
            $planName   = '注册体验';
            $period     = self::periodOf($trialBatch, null, $nowTs);
        } else {
            $level      = 'none';
            $levelLabel = '无会员权益';
            $startedAt  = null;
            $endsAt     = null;
            $planName   = '';
            $period     = null;
        }

        // 体验被正式会员替代：不再计入当前权益，只留一条说明
        $trialReplaced = false;
        if ($level === 'paid') {
            $trialReplaced = (bool)Db::name('peiyin_grant')
                ->where('user_id', $userId)->where('source', 'trial')
                ->whereIn('status', ['active', 'superseded'])
                ->count();
        }

        $available = $period ? (int)$period['available'] : 0;
        $extraOut  = [];
        foreach ($extras as $g) {
            // V1.1：邀请礼包的时间语义与固定窗口批次不同（待启用时 starts_at/expires_at 为 NULL），
            // 不能用 periodOf() 的固定窗口结构。礼包单独渲染，其余 extras 仍走 periodOf()。
            if ((string)$g['source'] === 'invite') {
                $extraOut[] = self::packageOf($g);
                // 只有「使用中」的礼包字符才计入可用余额；待启用礼包尚未激活计时，
                // 不应提前计入（避免「领了没用也能抵扣」的错觉，也与激活时机一致）。
                if (InvitePackage::state($g) === InvitePackage::STATE_ACTIVE) {
                    $available += max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']);
                }
                continue;
            }
            $p = self::periodOf($g, null, $nowTs);
            $extraOut[] = $p;
            $available += (int)$p['available'];
        }

        // ---- 4. 下次额度刷新 ----
        $nextRefreshAt = null;
        if ($current) {
            $index = Periods::currentIndex((int)$current['anchorTs'], (int)$current['monthsTotal'], $nowTs);
            if ($index + 1 < (int)$current['monthsTotal']) {
                $nextRefreshAt = date('c', Periods::addMonths((int)$current['anchorTs'], $index + 1));
            } elseif ($renewals) {
                $nextRefreshAt = (string)$renewals[0]['startedAt'];
            }
        }

        $renewalOut = [];
        foreach ($renewals as $r) {
            $renewalOut[] = [
                'planName' => $r['planName'],
                'months'    => (int)$r['monthsTotal'],
                'startsAt'  => $r['startedAt'],
                'endsAt'    => $r['endsAt'],
            ];
        }

        return [
            'level'          => $level,
            'levelLabel'     => $levelLabel,
            'planId'         => $current['planId'] ?? null,
            'planCode'       => $current['planCode'] ?? '',
            'planName'       => $planName,
            'monthsTotal'    => $current['monthsTotal'] ?? 0,
            'startedAt'      => $startedAt,
            'endsAt'         => $endsAt,
            'currentEndsAt'  => $currentEndTs ? date('c', $currentEndTs) : null,
            'period'         => $period,
            'nextRefreshAt'  => $nextRefreshAt,
            'renewals'       => $renewalOut,
            'available'      => $available,
            'extras'         => $extraOut,
            'trialReplaced'  => $trialReplaced,
            'subscriptionId' => $current['subscriptionId'] ?? 0,
        ];
    }

    /** 批次 → 本期额度结构 */
    private static function periodOf(array $g, ?array $subscription, int $nowTs): array
    {
        $characters = (int)$g['characters'];
        $used       = (int)$g['used'];
        $reserved   = (int)$g['reserved'];
        $available  = max(0, $characters - $used - $reserved);
        $index      = 0;
        if ($subscription) {
            $index = Periods::currentIndex((int)$subscription['anchorTs'], (int)$subscription['monthsTotal'], $nowTs);
        }
        return [
            'grantId'     => (int)$g['id'],
            'source'      => (string)$g['source'],
            'sourceLabel' => self::sourceLabel((string)$g['source']),
            'characters'  => $characters,
            'used'        => $used,
            'reserved'    => $reserved,
            'available'   => $available,
            'startsAt'    => date('c', strtotime((string)$g['starts_at'])),
            'endsAt'      => date('c', strtotime((string)$g['expires_at'])),
            'index'       => $index,
            'total'       => $subscription ? (int)$subscription['monthsTotal'] : 1,
        ];
    }

    /**
     * 邀请体验礼包 → 对外结构（V1.1）。
     *
     * 与 periodOf() 不同：礼包是「X 天 + XX 字符」的整体，待启用时
     * starts_at/expires_at 为 NULL，不能套用固定窗口的时间换算。
     * 这里用 InvitePackage 的状态机渲染，字符是否可用取决于礼包状态。
     */
    private static function packageOf(array $g): array
    {
        $snap      = json_decode((string)($g['snapshot_json'] ?? ''), true) ?: [];
        $state     = InvitePackage::state($g);
        $remaining = max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']);

        return [
            'grantId'     => (int)$g['id'],
            'source'      => 'invite',
            'sourceLabel' => self::sourceLabel('invite'),
            // 礼包状态（待启用/使用中/已用尽/已过期）
            'state'       => $state,
            'stateLabel'  => InvitePackage::STATE_LABEL[$state] ?? $state,
            'days'        => (int)($snap['package']['days'] ?? 0),
            'characters'  => (int)$g['characters'],
            'used'        => (int)$g['used'],
            'reserved'    => (int)$g['reserved'],
            // 只有「使用中」的礼包字符才算可用余额
            'available'   => $state === InvitePackage::STATE_ACTIVE ? $remaining : 0,
            'remaining'   => $remaining,
            'startsAt'    => ($g['starts_at'] ?? null) ? date('c', strtotime((string)$g['starts_at'])) : null,
            'endsAt'      => ($g['expires_at'] ?? null) ? date('c', strtotime((string)$g['expires_at'])) : null,
        ];
    }

    /**
     * 兼容旧字段的会员状态。expiresAt 现在是「真实会员结束时间」，不是额度批次到期日。
     */
    public static function stateFor(int $userId, ?int $nowTs = null): array
    {
        $sum = self::summary($userId, $nowTs);

        return [
            'membership' => $sum['level'] === 'none' ? self::expiredLevel($userId) : $sum['level'],
            'hasTrial'   => $sum['level'] === 'trial',
            'expiresAt'  => $sum['endsAt'] ? date('Y-m-d H:i:s', strtotime((string)$sum['endsAt'])) : null,
            'remaining'  => $sum['available'],
            'summary'    => $sum,
        ];
    }

    /** 曾经有正式会员但已过期 → expired；从来没有 → none */
    private static function expiredLevel(int $userId): string
    {
        $everPaid = (bool)Db::name('peiyin_grant')->where('user_id', $userId)->where('source', 'plan')->count();
        return $everPaid ? 'expired' : 'none';
    }

    /** 用户可见的额度明细（每个批次独立到期日，不合并成一个日期） */
    public static function grantDetail(int $userId, int $limit = 50): array
    {
        $now  = date('Y-m-d H:i:s');
        $rows = Db::name('peiyin_grant')
            ->where('user_id', $userId)
            ->order('status', 'asc')->order('expires_at', 'asc')
            ->limit($limit)->select()->toArray();

        $out = [];
        foreach ($rows as $g) {
            $remaining = max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']);

            // V1.1 邀请礼包：待启用时 starts_at/expires_at 为 NULL，不能套用下面的
            // strtotime(NULL)（会把 null 算成 1970，误判成「已过期 + 0 可用」）。
            // 礼包走 InvitePackage 状态机，另行渲染。
            if ((string)$g['source'] === 'invite') {
                $state = InvitePackage::state($g);
                $out[] = [
                    'id'          => (string)$g['id'],
                    'source'      => 'invite',
                    'sourceLabel' => self::sourceLabel('invite'),
                    'characters'  => (int)$g['characters'],
                    'used'        => (int)$g['used'],
                    // 待启用礼包不显示为可用（尚未激活计时）
                    'remaining'   => $state === InvitePackage::STATE_ACTIVE ? $remaining : 0,
                    'expiresAt'   => ($g['expires_at'] ?? null) ? date('c', strtotime((string)$g['expires_at'])) : '',
                    'startsAt'    => ($g['starts_at'] ?? null) ? date('c', strtotime((string)$g['starts_at'])) : '',
                    'expired'     => $state === InvitePackage::STATE_EXPIRED,
                    'notStarted'  => $state === InvitePackage::STATE_PENDING,
                    'remark'      => (string)$g['remark'],
                    'status'      => (string)$g['status'],
                    'packageState' => $state,
                    'packageStateLabel' => InvitePackage::STATE_LABEL[$state] ?? $state,
                    'createdAt'   => date('c', strtotime((string)$g['created_at'])),
                ];
                continue;
            }

            $expired   = (string)$g['status'] !== 'active' || strtotime((string)$g['expires_at']) <= strtotime($now);
            $notStarted = strtotime((string)$g['starts_at']) > strtotime($now);
            $out[] = [
                'id'          => (string)$g['id'],
                'source'      => (string)$g['source'],
                'sourceLabel' => self::sourceLabel((string)$g['source']),
                'characters'  => (int)$g['characters'],
                'used'        => (int)$g['used'],
                // 未到生效时间的批次不显示为可用（避免"提前领取下一期"的错觉）
                'remaining'   => ($expired || $notStarted) ? 0 : $remaining,
                'expiresAt'   => date('c', strtotime((string)$g['expires_at'])),
                'startsAt'    => date('c', strtotime((string)$g['starts_at'])),
                'expired'     => $expired,
                'notStarted'  => $notStarted,
                'remark'      => (string)$g['remark'],
                'status'      => (string)$g['status'],
                'createdAt'   => date('c', strtotime((string)$g['created_at'])),
            ];
        }
        return $out;
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            'trial'  => '注册体验',
            'plan'   => '正式会员',
            'redeem' => '兑换码',
            'admin'  => '后台发放',
            'invite' => '邀请奖励',
            'dev'    => '开发夹具',
            default  => '其它',
        };
    }

    /**
     * 已发布的用户协议 / 隐私政策正文。
     * 未在后台配置正文时返回空数组——不生成任何占位或虚假文本。
     */
    public static function legalDocs(): array
    {
        // 只认已发布的版本；草稿不会让登录变为可用
        return Legal::publishedBundle();
    }

    public static function legalPublished(): bool
    {
        return self::legalDocs() !== [];
    }

    /** 登录是否可用：两份协议均已发布 + 短信通道已配置 */
    public static function loginAvailable(): bool
    {
        if (!self::legalPublished()) {
            return false;
        }
        return (bool)\think\facade\Config::get('peiyin.auth.sms_enabled', false)
            && self::smsGatewayConfigured();
    }

    public static function smsGatewayConfigured(): bool
    {
        // 通道已切换为短信宝：账号、凭据、开关齐备才算配置完成
        return Smsbao::configured();
    }

    /** 未满足登录前置条件时，明确拒绝，不做“假装能登录” */
    public static function assertLoginAvailable(): void
    {
        if (!self::legalPublished()) {
            throw new PeiyinException(
                'LEGAL_NOT_PUBLISHED',
                '用户协议与隐私政策尚未发布，暂时无法登录',
                503
            );
        }
        if (!self::smsGatewayConfigured()) {
            throw new PeiyinException(
                'SMS_NOT_CONFIGURED',
                '短信服务尚未配置，暂时无法发送验证码',
                503
            );
        }
    }
}
