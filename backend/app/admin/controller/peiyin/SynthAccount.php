<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\SynthAccounts;

/**
 * 合成账号（供应商账号 → 应用/密钥配置）
 *
 * GET  peiyin/synthAccount/index  列表（凭据只回掩码）
 * POST peiyin/synthAccount/save   新增 / 编辑（凭据留空表示保持原值）
 */
class SynthAccount extends Backend
{
    public function index(): void
    {
        $this->success('', [
            'list'      => SynthAccounts::adminList(),
            'providers' => SynthAccounts::providers(),
        ]);
    }

    public function save(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        try {
            $r = SynthAccounts::save((array)$this->request->post(), $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        // 凭据永远不回显，只回报版本号
        $this->success('已保存（凭据仅保存密文，不回显）', $r);
    }
}
