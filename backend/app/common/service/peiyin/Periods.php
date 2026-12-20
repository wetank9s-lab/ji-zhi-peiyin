<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

/**
 * 周期计算：一律从「原始生效日（锚点）」推算，不逐月累加，避免日期漂移。
 * 例：1 月 31 日开通月度会员 → 2 月 28/29 日、3 月 31 日、4 月 30 日……不会变成 3 月 28 日后一直 28 日。
 */
class Periods
{
    /** 在给定时间戳上加 N 个自然月，日号超出当月则收敛到当月最后一天 */
    public static function addMonths(int $ts, int $months): int
    {
        $d     = new \DateTimeImmutable(date('Y-m-d H:i:s', $ts));
        $day   = (int)$d->format('j');
        $first = $d->modify('first day of this month');
        $target = $first->modify(($months >= 0 ? '+' : '') . $months . ' months');
        $lastDay = (int)$target->format('t');

        return $target->setDate(
            (int)$target->format('Y'),
            (int)$target->format('n'),
            min($day, $lastDay)
        )->getTimestamp();
    }

    public static function addDays(int $ts, int $days): int
    {
        return $ts + $days * 86400;
    }

    /**
     * 当前处在第几期（0 起）。锚点是各期起点，不累加。
     * 超过总期数时返回 $periods（表示已结束）。
     */
    public static function currentIndex(int $anchorTs, int $periods, int $nowTs): int
    {
        $i = 0;
        while ($i < $periods && self::addMonths($anchorTs, $i + 1) <= $nowTs) {
            $i++;
        }
        return $i;
    }

    /**
     * 第 $index 期的起止时间 [start, end)。
     *
     * 口径：**开始时刻包含、结束时刻不包含**。
     * end 直接取下一期起点，所以「上一期结束」与「下一期开始」是同一个时刻，不存在空档，
     * 也不会互相重叠。所有判断都用 now < end / now >= start，不再做 -1 秒的减法。
     *
     * 历史批次里存的是改造前算出的 end（下一期起点 -1 秒），
     * 只影响那些已过期批次的最后一秒，不做数据回写、不重发额度。
     */
    public static function window(int $anchorTs, int $index): array
    {
        $start = self::addMonths($anchorTs, $index);
        $end   = self::addMonths($anchorTs, $index + 1);

        return [$start, $end];
    }
}
