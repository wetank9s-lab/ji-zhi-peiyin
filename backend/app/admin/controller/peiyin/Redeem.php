<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use think\facade\Db;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Redeem as RedeemService;

/**
 * 兑换码批次
 *
 * GET  peiyin/redeem/index     批次列表
 * POST peiyin/redeem/create    创建批次（返回明文，仅此一次）
 * POST peiyin/redeem/disable   停用（不删除历史）
 * GET  peiyin/redeem/records   兑换记录
 */
class Redeem extends Backend
{
    public function index(): void
    {
        $list = Db::name('peiyin_redeem_batch')->order('id', 'desc')->select()->toArray();

        foreach ($list as &$row) {
            $row['used_count']  = Db::name('peiyin_redeem_code')->where('batch_id', $row['id'])->where('status', 'used')->count();
            $row['total_count'] = Db::name('peiyin_redeem_code')->where('batch_id', $row['id'])->count();
        }

        $this->success('', ['list' => $list]);
    }

    public function create(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        // 防重复提交：同一管理员 + 同一秒内的完全相同请求只处理一次
        $fingerprint = md5(json_encode([
            $adminId,
            (string)$this->request->post('name', ''),
            (string)$this->request->post('type', ''),
            (string)$this->request->post('quantity', ''),
            (string)$this->request->post('characters', ''),
        ], JSON_UNESCAPED_UNICODE));
        $cacheKey = 'peiyin_redeem_create_' . $fingerprint;
        if (\think\facade\Cache::get($cacheKey)) {
            $this->error('请求正在处理或刚刚已创建，请勿重复提交');
        }
        \think\facade\Cache::set($cacheKey, 1, 5);

        try {
            $r = RedeemService::createBatch([
                'name'           => (string)$this->request->post('name', ''),
                'purpose'        => (string)$this->request->post('purpose', 'internal'),
                'member_type'    => (string)$this->request->post('type', 'trial'),
                'plan_id'        => (int)$this->request->post('plan_id', 0),
                'days'           => (int)$this->request->post('days', 0),
                'months'         => (int)$this->request->post('months', 0),
                'characters'     => (int)$this->request->post('characters', 0),
                'quantity'       => (int)$this->request->post('quantity', 1),
                'per_user_limit' => (int)$this->request->post('per_user_limit', 1),
                'valid_until'    => $this->request->post('valid_until') ?: null,
            ], $adminId);
        } catch (PeiyinException $e) {
            \think\facade\Cache::delete($cacheKey);
            $this->error($e->getMessage());
        }

        $this->success('已生成 ' . count($r['codes']) . ' 个兑换码，明文仅显示这一次', $r);
    }

    public function disable(): void
    {
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('参数错误');
        }

        $batch = Db::name('peiyin_redeem_batch')->where('id', $id)->find();
        if (!$batch) {
            $this->error('批次不存在');
        }

        Db::name('peiyin_redeem_batch')->where('id', $id)->update(['status' => 0]);

        $adminId = (int)$this->auth->id;
        \app\common\service\peiyin\Grants::logAdmin($adminId, 'redeem_disable', 0, 0, ['batch_id' => $id], '停用兑换码批次：' . $batch['name']);

        $this->success(__('Operation successful'));
    }

    public function records(): void
    {
        $batchId = (int)$this->request->get('batch_id', 0);

        $q = Db::name('peiyin_redeem_record')->order('id', 'desc')->limit(200);
        if ($batchId > 0) {
            $q->where('batch_id', $batchId);
        }
        $rows = $q->select()->toArray();

        $batchNames = Db::name('peiyin_redeem_batch')->column('name', 'id');
        $mobiles    = Db::name('user')->column('mobile', 'id');

        foreach ($rows as &$row) {
            $row['batch_name'] = $batchNames[$row['batch_id']] ?? '';
            $mobile = (string)($mobiles[$row['user_id']] ?? '');
            $row['mobile_masked'] = $mobile !== ''
                ? substr($mobile, 0, 3) . '****' . substr($mobile, -4)
                : '';
        }

        $this->success('', ['list' => $rows]);
    }
}
