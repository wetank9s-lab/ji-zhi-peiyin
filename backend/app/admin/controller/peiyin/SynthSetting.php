<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\SynthSettings;

/**
 * 合成设置
 *
 * GET  peiyin/synthSetting/index  当前设置（含硬边界，供表单限制）
 * POST peiyin/synthSetting/save   保存；校验不超出供应商与音色能力
 */
class SynthSetting extends Backend
{
    public function index(): void
    {
        $this->success('', [
            'settings' => SynthSettings::get(),
            'hard'     => SynthSettings::HARD,
        ]);
    }

    public function save(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        try {
            $r = SynthSettings::save((array)$this->request->post(), $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('已保存，下一个任务起生效', $r);
    }
}
