<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Samples;

/**
 * 配音示例管理（配音管理 → 配音示例）
 *
 * GET  peiyin/sample/index      列表（含草稿）+ 分类下拉 + 图标候选 + 终端候选
 * POST peiyin/sample/save       新增 / 编辑草稿
 * POST peiyin/sample/status     发布 / 下架
 * POST peiyin/sample/delete     删除
 *
 * 这里只维护「可选文案列表」本身。示例被选中后如何填进编辑框、
 * 是否覆盖已有文案、能不能撤销，全在用户端处理，不涉及合成与计费。
 */
class Sample extends Backend
{
    public function index(): void
    {
        $filter = [
            'status'   => $this->request->get('status', ''),
            'category' => (string)$this->request->get('category', ''),
            'keyword'  => (string)$this->request->get('keyword', ''),
        ];

        $icons = [];
        foreach (Samples::ICON_KEYS as $key => $label) {
            $icons[] = ['value' => $key, 'label' => $label];
        }
        $terminals = [];
        foreach (Samples::TERMINALS as $key => $label) {
            $terminals[] = ['value' => $key, 'label' => $label];
        }

        $this->success('', [
            'list'           => Samples::adminList($filter),
            'categories'     => Samples::adminCategories(),
            'icons'          => $icons,
            'terminals'      => $terminals,
            'maxTitle'       => Samples::MAX_TITLE,
            'maxSummary'     => Samples::MAX_SUMMARY,
            'maxContent'     => Samples::MAX_CONTENT,
        ]);
    }

    public function save(): void
    {
        $adminId = $this->adminId();
        try {
            $r = Samples::save((array)$this->request->post());
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        Grants::logAdmin($adminId, 'save_sample', 0, 0, ['sample_id' => $r['id'] ?? 0], '保存配音示例');
        $this->success('已保存', $r);
    }

    public function status(): void
    {
        $adminId = $this->adminId();
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少示例 id');
        }
        try {
            $r = Samples::setStatus($id, (int)$this->request->post('status', 0));
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        Grants::logAdmin($adminId, 'status_sample', 0, 0, ['sample_id' => $id, 'status' => $r['status']], '切换配音示例状态');
        $this->success($r['status'] === 1 ? '已发布' : '已下架', $r);
    }

    public function delete(): void
    {
        $adminId = $this->adminId();
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少示例 id');
        }
        try {
            Samples::delete($id);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        Grants::logAdmin($adminId, 'delete_sample', 0, 0, ['sample_id' => $id], '删除配音示例');
        $this->success('已删除');
    }

    private function adminId(): int
    {
        // 前台应用与后台应用的 Auth 不是同一个类；这里必须用后台的
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        return $adminId;
    }
}
