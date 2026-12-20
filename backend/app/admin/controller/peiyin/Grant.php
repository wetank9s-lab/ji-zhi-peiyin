<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use think\facade\Db;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;

/**
 * 用户权益：查询 + 发放/补偿
 *
 * GET  peiyin/grant/query   按用户查订阅、额度批次、流水与会员摘要
 * GET  peiyin/grant/preview  发放前预览（体验替换／正式续期／到期重开）
 * POST peiyin/grant/issue   发放正式会员（原因必填；可带预览指纹复查）
 * POST peiyin/grant/compensate 补偿额度（原因必填）
 *
 * 操作者一律取自登录态，不接受前端传入。
 */
class Grant extends Backend
{
    public function query(): void
    {
        $userId = (int)$this->request->get('user_id', 0);
        $mobile = trim((string)$this->request->get('mobile', ''));

        if ($userId <= 0 && $mobile !== '') {
            $userId = (int)Db::name('user')->where('mobile', $mobile)->value('id');
        }
        if ($userId <= 0) {
            $this->error('请提供用户ID或手机号');
        }

        $user = Db::name('user')->where('id', $userId)->find();
        if (!$user) {
            $this->error('用户不存在');
        }

        $now = date('Y-m-d H:i:s');

        $grants = Db::name('peiyin_grant')->where('user_id', $userId)->order('id', 'desc')->limit(100)->select()->toArray();
        $items  = [];
        foreach ($grants as $g) {
            // V1.1 邀请礼包：待启用时 starts_at/expires_at 为 NULL，不能 strtotime(NULL)。
            if ((string)$g['source'] === 'invite') {
                $pkgState = \app\common\service\peiyin\InvitePackage::state($g);
                $stateLabel = \app\common\service\peiyin\InvitePackage::STATE_LABEL[$pkgState] ?? $pkgState;
            } else {
                $expired    = (string)$g['status'] !== 'active' || strtotime((string)$g['expires_at']) <= time();
                $notStarted = strtotime((string)$g['starts_at']) > time();
                $stateLabel = $expired ? '已过期' : ($notStarted ? '未开始' : '有效');
            }
            $items[] = [
                'id'         => $g['id'],
                'source'     => $g['source'],
                'characters' => $g['characters'],
                'used'       => $g['used'],
                'reserved'   => $g['reserved'],
                'remaining'  => max(0, (int)$g['characters'] - (int)$g['used'] - (int)$g['reserved']),
                'starts_at'  => $g['starts_at'],
                'expires_at' => $g['expires_at'],
                'state'      => $stateLabel,
                'issue_key'  => $g['issue_key'],
                'remark'     => $g['remark'],
                'snapshot'   => $g['snapshot_json'],
            ];
        }

        $subs = Db::name('peiyin_subscription')->where('user_id', $userId)->order('id', 'desc')->select()->toArray();

        $ledger = Db::name('peiyin_ledger')->where('user_id', $userId)->order('id', 'desc')->limit(100)->select()->toArray();

        $this->success('', [
            'user'          => ['id' => $user['id'], 'username' => $user['username'], 'mobile' => $user['mobile'], 'status' => $user['status']],
            'grants'        => $items,
            'subscriptions' => $subs,
            'ledger'        => $ledger,
            'remaining'     => \app\common\service\peiyin\Quota::available($userId),
            // 统一会员摘要：后台与前台同一套口径
            'member'        => \app\common\service\peiyin\Membership::summary($userId),
        ]);
    }

    /**
     * 发放前预览：与正式提交同一套服务端规则（Grants::planPreview）。
     * 前端拿 fingerprint 原样带回，提交时服务端复查状态是否变化。
     */
    public function preview(): void
    {
        $userId = (int)$this->request->get('user_id', 0);
        $planId = (int)$this->request->get('plan_id', 0);

        if ($userId <= 0 || $planId <= 0) {
            $this->error('请选择用户与套餐');
        }

        try {
            $r = Grants::planPreview($userId, $planId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('', $r);
    }

    public function issue(): void
    {
        $userId = (int)$this->request->post('user_id', 0);
        $planId = (int)$this->request->post('plan_id', 0);
        $reason = trim((string)$this->request->post('reason', ''));

        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        if ($userId <= 0 || $planId <= 0) {
            $this->error('请选择用户与套餐');
        }
        if ($reason === '') {
            $this->error('请填写发放原因');
        }
        if (mb_strlen($reason) > 200) {
            $this->error('原因不能超过 200 字');
        }

        $fingerprint = trim((string)$this->request->post('fingerprint', ''));

        try {
            $r = Grants::issuePlan($userId, $planId, $adminId, $reason, null, $fingerprint ?: null);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $modeLabel = ['replace' => '体验替换', 'renew' => '正式续期', 'reopen' => '到期重新开通'][(string)($r['mode'] ?? '')] ?? '已发放';
        $this->success($modeLabel . '，批次 ' . $r['grant_id'], $r);
    }

    public function compensate(): void
    {
        $userId     = (int)$this->request->post('user_id', 0);
        $characters = (int)$this->request->post('characters', 0);
        $days       = (int)$this->request->post('days', 0);
        $reason     = trim((string)$this->request->post('reason', ''));

        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        if ($userId <= 0) {
            $this->error('请选择用户');
        }
        if ($characters <= 0 || $characters > 1000000) {
            $this->error('补偿字符数需在 1 到 1000000 之间');
        }
        if ($days <= 0 || $days > 365) {
            $this->error('补偿有效天数需在 1 到 365 之间');
        }
        if ($reason === '') {
            $this->error('请填写补偿原因');
        }

        try {
            $r = Grants::issueCompensation($userId, $characters, $days, $adminId, $reason);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('已补偿，批次 ' . $r['grant_id'], $r);
    }
}
