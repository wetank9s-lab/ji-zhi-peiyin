<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Membership;

/**
 * 体验配置 + 客服联系方式
 *
 * GET  peiyin/trial/index   读取当前体验配置与客服联系方式
 * POST peiyin/trial/save    保存体验配置
 * POST peiyin/trial/support 保存客服联系方式（独立配置，不从测试/管理员账号取值）
 */
class Trial extends Backend
{
    public function index(): void
    {
        $this->success('', Membership::trialConfig() + ['support' => Membership::support()]);
    }

    public function save(): void
    {
        $days       = (int)$this->request->post('days', 3);
        $characters = (int)$this->request->post('characters', 1000);
        $enabled    = (int)$this->request->post('enabled', 1) === 1;

        if ($days < 0 || $days > 365) {
            $this->error('体验天数需在 0 到 365 之间');
        }
        if ($characters < 0 || $characters > 1000000) {
            $this->error('体验字符数需在 0 到 1000000 之间');
        }

        Membership::setTrial($days, $characters, $enabled);

        $this->success(__('Operation successful'), Membership::trialConfig() + ['support' => Membership::support()]);
    }

}
