<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;
// 控制器与 Service 同名（WorksNotice），必须起别名：
// 直接用 WorksNotice 会让 `use` 覆盖当前类名，PHP 报「name is already in use」。
use app\common\service\peiyin\WorksNotice as WorksNoticeService;

/**
 * 作品保存提示（系统设置 → 作品提示，或配音管理下）
 *
 * GET  peiyin/worksNotice/index   读取当前配置 + 真实保存天数 + 图标候选 + 渲染预览
 * POST peiyin/worksNotice/save    保存（开关 / 文案 / 图标）
 *
 * 只改「怎么说」，不改「保存几天」。真实期限来自配置文件的 retentionDays，
 * 由清理任务与过期判定共同使用，本控制器没有任何入口能改它。
 */
class WorksNotice extends Backend
{
    public function index(): void
    {
        $this->success('', WorksNoticeService::adminView());
    }

    public function save(): void
    {
        $adminId = $this->adminId();
        try {
            $r = WorksNoticeService::save((array)$this->request->post());
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        Grants::logAdmin($adminId, 'save_works_notice', 0, 0, ['enabled' => $r['enabled']], '更新作品保存提示');
        $this->success('已保存，用户端刷新后生效', $r);
    }

    private function adminId(): int
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        return $adminId;
    }
}
