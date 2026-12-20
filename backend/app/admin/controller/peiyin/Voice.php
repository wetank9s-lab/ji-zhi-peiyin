<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\SynthAccounts;
use app\common\service\peiyin\Voices as VoiceCatalog;

/**
 * 音色管理
 *
 * GET  peiyin/voice/index   列表（含账号名与是否可用）
 * POST peiyin/voice/save    新增 / 编辑
 * GET  peiyin/voice/options 表单下拉（账号、provider）
 */
class Voice extends Backend
{
    public function index(): void
    {
        $this->success('', ['list' => VoiceCatalog::adminList()]);
    }

    public function options(): void
    {
        $this->success('', [
            'providers' => SynthAccounts::providers(),
            'accounts'  => SynthAccounts::adminList(),
            // 音色标签：编辑表单的多选候选（含停用项，回显时要能显示「已停用」）
            'tags'      => \app\common\service\peiyin\VoiceTags::adminList(),
        ]);
    }

    public function save(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        try {
            $r = VoiceCatalog::save((array)$this->request->post(), $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('已保存', $r);
    }

    /**
     * 测试合成：仅管理员主动点击时执行，会真实调用供应商并可能计费。
     * 不扣用户额度；成功才标记已验证，失败只记录。
     */
    public function testSynthesize(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少音色 id');
        }

        try {
            $r = \app\common\service\peiyin\SynthProbe::test($id, $adminId, true);
        } catch (PeiyinException $e) {
            // 同 SynthProbe：把真实错误码带给后台操作者，否则只看到「请稍后重试」无从下手
            $msg = $e->getMessage();
            if ($e->bizCode !== '') {
                $msg .= '（错误码 ' . $e->bizCode . '）';
            }
            $this->error('测试失败：' . $msg);
        }

        $this->success('测试通过，已标记为已验证', $r);
    }

    /** 管理员试听后主动选择：把这次测试音频用作该音色的试听素材 */
    public function useSample(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        $probeId = (int)$this->request->post('probe_id', 0);
        if ($probeId <= 0) {
            $this->error('缺少测试记录 id');
        }

        try {
            $r = \app\common\service\peiyin\SynthProbe::useAsSample($probeId, $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('已替换为该音色的试听素材', $r);
    }
}
