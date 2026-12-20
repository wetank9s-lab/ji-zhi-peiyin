<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 运营数据工作台统计。
 *
 * 口径见 docs/WORKBENCH-METRICS.md —— 改这里的任何 SQL 前先读那份文档。
 *
 * 三条硬约束：
 * 1. **每条指标 1 条聚合 SQL**，绝不逐用户/逐订单循环；
 * 2. 日期边界统一「起含终不含」：`>= 起日 00:00:00` 且 `< 终日的次日 00:00:00`；
 * 3. 查询失败返回 null（前端显示「暂未获取」），**不吞成 0**——0 和「没查到」是两件事。
 *
 * 财务字段单独一组，由控制器按权限决定是否调用 finance()。
 */
class Workbench
{
    /** 自定义日期范围上限（天）。超长区间会拖慢业务库，直接拒绝而不是静默截断 */
    public const MAX_RANGE_DAYS = 366;

    /** 缓存时长（秒）。同一范围 + 同一权限档次内复用，页面显示更新时间 */
    public const CACHE_TTL = 60;

    /** 与 Orders::PENDING_TTL_MINUTES 保持一致：超过这个时长的待付单才算「结果待确认」 */
    public const PENDING_TTL_MINUTES = 30;

    /**
     * 解析日期范围。入参是 `Y-m-d` 或空（默认今日）。
     *
     * @return array{from:string,to:string,fromTs:int,toTs:int,days:int,preset:string}
     * @throws PeiyinException 范围非法或超过上限
     */
    public static function resolveRange(string $from, string $to, string $preset = 'today'): array
    {
        $today = date('Y-m-d');

        // 预设优先：前端只传 preset 时由后端算，避免两端各算一套导致跨零点不一致
        switch ($preset) {
            case 'today':
                $from = $to = $today;
                break;
            case 'yesterday':
                $from = $to = date('Y-m-d', strtotime('-1 day'));
                break;
            case 'last7':
                $from = date('Y-m-d', strtotime('-6 day'));
                $to   = $today;
                break;
            case 'last30':
                $from = date('Y-m-d', strtotime('-29 day'));
                $to   = $today;
                break;
            case 'custom':
                // 用调用方给的值
                break;
            default:
                // 未知预设置按今日处理，不让非法参数打到全表
                $preset = 'today';
                $from = $to = $today;
        }

        $from = trim($from);
        $to   = trim($to);
        if ($from === '' || $to === '') {
            throw new PeiyinException('RANGE_REQUIRED', '请选择开始和结束日期', 400);
        }
        if (!self::isDate($from) || !self::isDate($to)) {
            throw new PeiyinException('RANGE_INVALID', '日期格式应为 YYYY-MM-DD', 400);
        }

        $fromTs = strtotime($from . ' 00:00:00');
        $toTs   = strtotime($to . ' 00:00:00');
        if ($fromTs === false || $toTs === false) {
            throw new PeiyinException('RANGE_INVALID', '日期不存在', 400);
        }
        if ($fromTs > $toTs) {
            throw new PeiyinException('RANGE_REVERSED', '开始日期不能晚于结束日期', 400);
        }

        $days = (int)round(($toTs - $fromTs) / 86400) + 1;
        if ($days > self::MAX_RANGE_DAYS) {
            throw new PeiyinException(
                'RANGE_TOO_LONG',
                '查询范围最长 ' . self::MAX_RANGE_DAYS . ' 天，请缩小范围',
                400
            );
        }

        return [
            'from'   => $from,
            'to'     => $to,
            // 起含：起点 00:00:00；终不含：终日的次日 00:00:00
            'fromTs' => $fromTs,
            'toTs'   => $toTs + 86400,
            'days'   => $days,
            'preset' => $preset,
        ];
    }

    private static function isDate(string $s): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $s));

        return checkdate($m, $d, $y);
    }

    /** 把时间戳转成 SQL 用的 datetime 字面量（无时区凭据，纯本地时间字符串） */
    private static function dt(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * 核心指标（不含财务）。
     *
     * 每个指标包一层 safe()：单条失败 → null，不影响其他指标。
     */
    public static function core(array $range): array
    {
        $from = self::dt($range['fromTs']);
        $to   = self::dt($range['toTs']);

        return [
            // ba_user 的时间列是 create_time（bigint 秒级时间戳），不是 createtime。
            // 已用 SHOW COLUMNS 核实，避免按字段名猜测。
            'newUsers'    => self::safe('newUsers', fn() => (int)Db::name('user')
                ->where('create_time', '>=', $range['fromTs'])
                ->where('create_time', '<', $range['toTs'])
                ->count()),
            'voiceUsers'  => self::safe('voiceUsers', fn() => (int)Db::name('peiyin_task')
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $to)
                ->count('DISTINCT user_id')),
            'succeeded'   => self::safe('succeeded', fn() => (int)Db::name('peiyin_task')
                ->where('status', 'succeeded')
                ->where('finished_at', '>=', $from)
                ->where('finished_at', '<', $to)
                ->count()),
            // 配音字数取「实际结算」：ledger.type='settle' 才是真正扣掉的量
            'settledChars' => self::safe('settledChars', fn() => (int)Db::name('peiyin_ledger')
                ->where('type', 'settle')
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $to)
                ->sum('characters')),
        ];
    }

    /**
     * 财务指标。**调用方必须先校验权限**，本方法不做权限判断。
     */
    public static function finance(array $range): array
    {
        $from = self::dt($range['fromTs']);
        $to   = self::dt($range['toTs']);

        return [
            'paidOrders' => self::safe('paidOrders', fn() => (int)Db::name('peiyin_order')
                ->where('pay_status', 'paid')
                ->where('paid_at', '>=', $from)
                ->where('paid_at', '<', $to)
                ->count()),
            // 支付金额按渠道实收 paid_fen 汇总：应付与实收不一致时以实收为准
            'paidFen'    => self::safe('paidFen', fn() => (int)Db::name('peiyin_order')
                ->where('pay_status', 'paid')
                ->where('paid_at', '>=', $from)
                ->where('paid_at', '<', $to)
                ->sum('paid_fen')),
            // 退款单独给，绝不并入上面的支付金额
            'refundFen'  => self::safe('refundFen', fn() => (int)Db::name('peiyin_order')
                ->where('status', 'refunded')
                ->where('paid_at', '>=', $from)
                ->where('paid_at', '<', $to)
                ->sum('paid_fen')),
        ];
    }

    /**
     * 趋势：按天补零的连续序列。
     *
     * @param string[] $series 需要的序列，可选 newUsers/voiceUsers/succeeded/paidFen
     */
    public static function trend(array $range, array $series): array
    {
        $from = self::dt($range['fromTs']);
        $to   = self::dt($range['toTs']);
        $days = self::dayKeys($range);

        $out = [];
        foreach ($series as $key) {
            $rows = self::safe('trend:' . $key, function () use ($key, $from, $to) {
                return match ($key) {
                    'newUsers'   => Db::name('user')
                        ->where('create_time', '>=', strtotime($from))
                        ->where('create_time', '<', strtotime($to))
                        ->field("FROM_UNIXTIME(create_time, '%Y-%m-%d') AS d, COUNT(*) AS v")
                        ->group('d')->select()->toArray(),
                    'voiceUsers' => Db::name('peiyin_task')
                        ->where('created_at', '>=', $from)->where('created_at', '<', $to)
                        ->field("DATE(created_at) AS d, COUNT(DISTINCT user_id) AS v")
                        ->group('d')->select()->toArray(),
                    'succeeded'  => Db::name('peiyin_task')
                        ->where('status', 'succeeded')
                        ->where('finished_at', '>=', $from)->where('finished_at', '<', $to)
                        ->field("DATE(finished_at) AS d, COUNT(*) AS v")
                        ->group('d')->select()->toArray(),
                    'paidFen'    => Db::name('peiyin_order')
                        ->where('pay_status', 'paid')
                        ->where('paid_at', '>=', $from)->where('paid_at', '<', $to)
                        ->field("DATE(paid_at) AS d, SUM(paid_fen) AS v")
                        ->group('d')->select()->toArray(),
                    default      => [],
                };
            });

            if ($rows === null) {
                $out[$key] = null;
                continue;
            }

            $map = [];
            foreach ($rows as $r) {
                $map[(string)$r['d']] = (int)$r['v'];
            }
            // 缺失日期补 0，保证折线连续（跳过会让图看起来像数据断层）
            $pts = [];
            foreach ($days as $d) {
                $pts[] = ['date' => $d, 'value' => $map[$d] ?? 0];
            }
            $out[$key] = $pts;
        }

        return $out;
    }

    /** 区间内每一天的 `Y-m-d`，从起点到终点含两端 */
    private static function dayKeys(array $range): array
    {
        $out = [];
        for ($ts = $range['fromTs']; $ts < $range['toTs']; $ts += 86400) {
            $out[] = date('Y-m-d', $ts);
        }

        return $out;
    }

    /**
     * 生成任务状态快照。**不受日期范围影响**——回答的是「现在积压多少」。
     */
    public static function taskStatus(): array
    {
        $rows = self::safe('taskStatus', fn() => Db::name('peiyin_task')
            ->field('status, COUNT(*) AS c')
            ->whereIn('status', ['queued', 'running', 'failed', 'uncertain'])
            ->group('status')
            ->select()->toArray());

        $map = [];
        foreach ($rows ?? [] as $r) {
            $map[(string)$r['status']] = (int)$r['c'];
        }

        return [
            'queued'    => $rows === null ? null : ($map['queued'] ?? 0),
            'running'   => $rows === null ? null : ($map['running'] ?? 0),
            'failed'    => $rows === null ? null : ($map['failed'] ?? 0),
            'uncertain' => $rows === null ? null : ($map['uncertain'] ?? 0),
        ];
    }

    /**
     * 待处理事项。三条都基于**现有状态**，不新造判据。
     *
     * 关键：待付单只算「超过 PENDING_TTL_MINUTES 仍未支付」的，
     * 30 分钟内的属于正常下单流程，不能算异常。
     */
    public static function pending(): array
    {
        $staleBefore = self::dt(time() - self::PENDING_TTL_MINUTES * 60);

        return [
            'grantFailed' => self::safe('grantFailed', fn() => (int)Db::name('peiyin_order')
                ->where('pay_status', 'paid')
                ->where('grant_status', 'failed')
                ->count()),
            'payUnconfirmed' => self::safe('payUnconfirmed', fn() => (int)Db::name('peiyin_order')
                ->where('status', 'pending')
                ->where('pay_status', 'unpaid')
                ->where('created_at', '<', $staleBefore)
                ->count()),
            'taskUncertain' => self::safe('taskUncertain', fn() => (int)Db::name('peiyin_task')
                ->where('status', 'uncertain')
                ->count()),
        ];
    }

    /**
     * 统一降级：单条统计失败 → 记日志并返回 null，不抛给上层，更不返回 0。
     */
    private static function safe(string $name, callable $fn)
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::error('[peiyin][workbench] 统计失败 ' . $name . '：' . $e->getMessage());

            return null;
        }
    }
}
