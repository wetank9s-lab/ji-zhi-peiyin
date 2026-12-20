<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use think\facade\Db;
use app\common\service\peiyin\Campaign as CampaignService;
use app\common\service\peiyin\Membership;
use app\common\service\peiyin\PeiyinException;

/**
 * 会员活动（折扣）
 *
 * GET  peiyin/campaign/index    列表（状态由开关 + 时间共同计算）
 * POST peiyin/campaign/preview  保存前价格预览
 * POST peiyin/campaign/save     新增/编辑（同一时间只允许一个启用/预约中）
 * POST peiyin/campaign/toggle   启用/停用
 */
class Campaign extends Backend
{
    public function index(): void
    {
        $list = CampaignService::listAll();
        $this->success('', ['list' => $list, 'plans' => $this->plans()]);
    }

    public function preview(): void
    {
        $data = $this->request->post();
        $this->success('', CampaignService::preview([
            'discount' => $data['discount'] ?? 10,
            'scope'    => $data['scope'] ?? CampaignService::SCOPE_ALL,
            'plan_ids' => $this->planIds($data),
            'audience' => $data['audience'] ?? CampaignService::AUDIENCE_FIRST_PAID,
            'starts_at'=> $this->timeOrNull($data['starts_at'] ?? null),
            'ends_at'  => $this->timeOrNull($data['ends_at'] ?? null),
        ]));
    }

    public function save(): void
    {
        $id       = (int)$this->request->post('id', 0);
        $name     = trim((string)$this->request->post('name', ''));
        $discount = (float)$this->request->post('discount', 0);
        $enabled  = (int)$this->request->post('enabled', 1) === 1 ? 1 : 0;
        $scope    = (string)$this->request->post('scope', CampaignService::SCOPE_ALL);
        $audience = (string)$this->request->post('audience', CampaignService::AUDIENCE_FIRST_PAID);
        $planIds  = $this->planIds($this->request->post());
        $startsAt = $this->timeOrNull($this->request->post('starts_at', null));
        $endsAt   = $this->timeOrNull($this->request->post('ends_at', null));
        $remark   = trim((string)$this->request->post('remark', ''));

        if ($name === '') {
            $this->error('请填写活动名称');
        }
        if (mb_strlen($name) > 50) {
            $this->error('活动名称不能超过 50 字');
        }
        if ($discount <= 0 || $discount >= 10) {
            $this->error('折扣请填 0 到 10 之间的数字，例如 5 表示按原价 50% 计算');
        }
        if (!in_array($scope, [CampaignService::SCOPE_ALL, CampaignService::SCOPE_PLANS], true)) {
            $this->error('适用套餐不合法');
        }
        if ($scope === CampaignService::SCOPE_PLANS && !$planIds) {
            $this->error('请选择适用的套餐');
        }
        if ($startsAt && $endsAt && strtotime($endsAt) <= strtotime($startsAt)) {
            $this->error('结束时间必须晚于开始时间');
        }

        // 同一时间只允许一个启用/预约中的活动
        if ($enabled === 1) {
            $conflict = Db::name('peiyin_campaign')->where('enabled', 1);
            if ($id > 0) {
                $conflict->where('id', '<>', $id);
            }
            $other = $conflict->find();
            if ($other && CampaignService::phase($other) !== 'ended') {
                $this->error('已存在启用或预约中的活动「' . $other['name'] . '」，请先停用它再启用本活动');
            }
        }

        $now = date('Y-m-d H:i:s');
        $row = [
            'name'      => $name,
            'enabled'   => $enabled,
            'discount'  => $discount,
            'scope'     => $scope,
            'plan_ids'  => $scope === CampaignService::SCOPE_PLANS ? implode(',', $planIds) : '',
            'audience'  => $audience,
            'starts_at' => $startsAt,
            'ends_at'   => $endsAt,
            'remark'    => $remark,
            'updated_at'=> $now,
        ];

        if ($id > 0) {
            Db::name('peiyin_campaign')->where('id', $id)->update($row);
        } else {
            $row['created_at'] = $now;
            $id = (int)Db::name('peiyin_campaign')->insertGetId($row);
        }

        \app\common\service\peiyin\Grants::logAdmin((int)$this->auth->id, 'campaign_save', 0, 0, [
            'campaign_id' => $id, 'name' => $name, 'discount' => $discount, 'scope' => $scope,
            'plan_ids' => $planIds, 'enabled' => $enabled,
        ], '保存会员活动');

        $this->success('已保存', ['id' => $id]);
    }

    public function toggle(): void
    {
        $id      = (int)$this->request->post('id', 0);
        $enabled = (int)$this->request->post('enabled', 0) === 1 ? 1 : 0;
        if ($id <= 0) {
            $this->error('请选择活动');
        }
        $row = Db::name('peiyin_campaign')->where('id', $id)->find();
        if (!$row) {
            $this->error('活动不存在');
        }
        if ($enabled === 1) {
            $other = Db::name('peiyin_campaign')->where('enabled', 1)->where('id', '<>', $id)->find();
            if ($other && CampaignService::phase($other) !== 'ended') {
                $this->error('已存在启用或预约中的活动「' . $other['name'] . '」，请先停用它');
            }
        }
        Db::name('peiyin_campaign')->where('id', $id)->update([
            'enabled' => $enabled, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->success($enabled === 1 ? '已启用' : '已停用');
    }

    private function plans(): array
    {
        $out = [];
        foreach (Membership::plans(true) as $p) {
            $out[] = ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'months' => (int)$p['months'], 'priceFen' => (int)$p['price_fen']];
        }
        return $out;
    }

    private function planIds(array $data): array
    {
        $ids = $data['plan_ids'] ?? [];
        if (is_string($ids)) {
            $ids = array_filter(explode(',', $ids));
        }
        return array_values(array_unique(array_map('intval', (array)$ids)));
    }

    private function timeOrNull($v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') {
            return null;
        }
        $ts = strtotime($v);
        return $ts === false ? null : date('Y-m-d H:i:s', $ts);
    }
}
