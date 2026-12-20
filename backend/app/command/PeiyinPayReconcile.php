<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\common\service\peiyin\OrderPay;
use app\common\service\peiyin\Orders;
use app\common\service\peiyin\Payment;
use app\common\service\peiyin\PayConfig;

/**
 * 支付对账与补偿。
 *
 * php think peiyin:pay-reconcile [--limit=50] [--age=2] [--dry-run]
 *
 * 为什么必须有这个任务：易支付的通知是「最多 8 次」的有限重投，丢了就真丢了。
 * 通知丢失、乱序、我方处理异常（回了非 success）都会让订单停在待支付，
 * 而用户的钱可能已经付了。查单是唯一能把状态补齐的路径。
 *
 * 三条纪律：
 *   1. **有界**：一次最多处理 N 条；只处理创建时间早于 age 分钟的订单，
 *      刚下单的用户正在付款，查也查不出结果，只会浪费请求；
 *   2. **限速**：每条之间 sleep，避免把上游打出 429；
 *   3. **终态不查**：已支付/已退款已发放完毕的订单不再查；
 *      本地关闭的订单仍会查一段时间（渠道侧可能仍收得到钱，需要收敛）。
 */
class PeiyinPayReconcile extends Command
{
    /** 本地关闭后仍继续查的天数：覆盖「关了但还是被付了」的收敛窗口 */
    private const CLOSED_LOOKBACK_DAYS = 7;

    protected function configure(): void
    {
        $this->setName('peiyin:pay-reconcile')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '本次最多处理多少条', 50)
            ->addOption('age', null, Option::VALUE_OPTIONAL, '只查创建超过多少分钟的订单', 2)
            ->addOption('gap', null, Option::VALUE_OPTIONAL, '每条之间间隔毫秒', 300)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出要查的订单，不调上游')
            ->setDescription('支付查单补偿：把停在不一致状态的订单收敛到渠道真实结果');
    }

    protected function execute(Input $input, Output $output): int
    {
        $limit = max(1, min(200, (int)$input->getOption('limit')));
        $age   = max(0, (int)$input->getOption('age'));
        $gap   = max(0, (int)$input->getOption('gap'));
        $dry   = (bool)$input->getOption('dry-run');

        if (!PayConfig::status()['configured']) {
            $output->writeln('<error>支付配置不完整，无法查单：' . implode('、', PayConfig::missing()) . '</error>');
            return 1;
        }

        // 顺手把本地过期的尝试标掉：只影响展示，不代表渠道已关
        if (!$dry) {
            $n = OrderPay::expireStale();
            if ($n > 0) {
                $output->writeln('  ~ 标记过期支付尝试 ' . $n . ' 条');
            }
        }

        $candidates = $this->candidates($limit, $age);

        if ($candidates === []) {
            $output->writeln('没有需要补偿的订单');
            return 0;
        }

        $output->writeln('待查订单 ' . count($candidates) . ' 条' . ($dry ? '（dry-run）' : ''));
        if ($dry) {
            foreach ($candidates as $o) {
                $output->writeln('  - ' . $o['order_no'] . '  ' . $o['status'] . '/' . $o['pay_status'] . '  ' . $o['created_at']);
            }
            return 0;
        }

        $paid = 0;
        $still = 0;
        $error = 0;

        foreach ($candidates as $order) {
            try {
                $r = Payment::query($order);
                if (!empty($r['paid'])) {
                    $res = Orders::confirmPaid((string)$order['order_no'], $r);
                    OrderPay::markSuccess((string)$order['order_no']);
                    $paid++;
                    $output->writeln('  + ' . $order['order_no'] . ' 已补齐支付，权益=' . ($res['grantStatus'] ?? '?'));
                } else {
                    $still++;
                    $output->writeln('  = ' . $order['order_no'] . ' 仍未支付');
                }
            } catch (\Throwable $e) {
                // 单条失败不影响其余：查单失败属于「结果未知」，下次再收敛，不判死
                $error++;
                $output->writeln('  ! ' . $order['order_no'] . ' 查单失败：' . $e->getMessage());
            }

            if ($gap > 0) {
                usleep($gap * 1000);
            }
        }

        $output->writeln('');
        $output->writeln("补齐 {$paid} 条，未支付 {$still} 条，失败 {$error} 条");

        return 0;
    }

    /**
     * 挑出需要查的订单：
     *   - pending/unpaid：待支付，可能用户已付但通知丢了；
     *   - closed/unpaid 且关闭时间在近 7 天内：本地关了但渠道可能仍收款，要收敛；
     *   - paid 但 grant_status=failed：钱收了权益没发，补发走 confirmPaid 的幂等路径。
     */
    private function candidates(int $limit, int $age): array
    {
        $before = date('Y-m-d H:i:s', time() - $age * 60);
        $closedSince = date('Y-m-d H:i:s', time() - self::CLOSED_LOOKBACK_DAYS * 86400);

        return Db::name('peiyin_order')
            ->where(function ($q) use ($before, $closedSince) {
                $q->where(function ($q2) use ($before) {
                    // 待支付
                    $q2->where('status', 'pending')->where('pay_status', 'unpaid')->where('created_at', '<', $before);
                })->whereOr(function ($q2) use ($closedSince) {
                    // 本地已关但渠道侧可能仍收款
                    $q2->where('status', 'closed')->where('pay_status', 'unpaid')->where('closed_at', '>', $closedSince);
                })->whereOr(function ($q2) use ($before) {
                    // 已付款但权益没发出
                    $q2->where('pay_status', 'paid')->where('grant_status', 'failed')->where('created_at', '<', $before);
                });
            })
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();
    }
}
