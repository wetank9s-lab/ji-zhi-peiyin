<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Workbench as WorkbenchService;
use think\facade\Cache;

/**
 * 运营数据工作台（只读）
 *
 * GET peiyin/workbench/index   一次取齐：核心指标 + 趋势 + 任务状态 + 待处理
 *
 * 权限：
 * - 进入本方法需 `peiyin/workbench/index`；
 * - 财务字段（支付订单/支付金额/退款金额/支付金额趋势）额外需要 `peiyin/workbench/finance`，
 *   **无权限时服务端不返回该字段（null）**，不是前端隐藏。
 *
 * 缓存：key 含日期范围 + 权限档次，不同权限不共用；TTL 60 秒，返回 updatedAt 供页面展示。
 */
class Workbench extends Backend
{
    /**
     * 一次性返回工作台全部数据。
     * 单次请求聚合所有指标，避免前端并发打 4 个接口、各自读一遍库。
     */
    public function index(): void
    {
        $preset = (string)$this->request->get('preset', 'today');
        $from   = (string)$this->request->get('from', '');
        $to     = (string)$this->request->get('to', '');

        try {
            $range = WorkbenchService::resolveRange($from, $to, $preset);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $canFinance = $this->canSeeFinance();
        // 权限档次进 key：否则无财务权限的管理员会拿到有权限的人的缓存
        $cacheKey = 'peiyin:workbench:' . $range['from'] . ':' . $range['to'] . ':' . ($canFinance ? 'full' : 'nofinance');

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            $this->success('', $cached);
        }

        $series = ['newUsers', 'voiceUsers', 'succeeded'];
        if ($canFinance) {
            $series[] = 'paidFen';
        }

        $data = [
            'range' => [
                'from'   => $range['from'],
                'to'     => $range['to'],
                'days'   => $range['days'],
                'preset' => $range['preset'],
            ],
            'core'       => WorkbenchService::core($range),
            'finance'    => $canFinance ? WorkbenchService::finance($range) : null,
            'canFinance' => $canFinance,
            'trend'      => WorkbenchService::trend($range, $series),
            'taskStatus' => WorkbenchService::taskStatus(),
            'pending'    => WorkbenchService::pending(),
            'updatedAt'  => date('Y-m-d H:i:s'),
        ];

        Cache::set($cacheKey, $data, WorkbenchService::CACHE_TTL);

        $this->success('', $data);
    }

    /**
     * 财务权限判断。
     *
     * 复用 Auth::check 的同一套规则（内部已处理超管），不另造权限体系。
     * 检查的是按钮权限点本身，与「能否进入工作台」是两件事。
     */
    private function canSeeFinance(): bool
    {
        return $this->auth->check('peiyin/workbench/finance');
    }
}
