<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Smsbao;
use think\facade\Db;

/**
 * 发送记录
 *
 * GET  peiyin/smsRecords/index      列表（手机号脱敏），带三类事实
 * POST peiyin/smsRecords/signature  记录签名核验结论
 *
 * 三类事实分开显示，禁止用「已收到」推断通道可用：
 *   平台受理   result_code / sent_at
 *   用户收件   delivery_confirmed_at / delivery_operator（人工确认，不是平台回执）
 *   签名核验   signature_status（match / mismatch / unverified）
 */
class SmsRecords extends Backend
{
    public function index(): void
    {
        $page  = max(1, (int)$this->request->get('page', 1));
        $limit = min(100, max(10, (int)$this->request->get('limit', 20)));

        $q = Db::name('peiyin_sms_code');
        $total = (int)$q->count();

        $rows = Db::name('peiyin_sms_code')
            ->field('id, mobile, scene, provider, result_code, result_msg, sent_at, signature_status, signature_note, delivery_confirmed_at, delivery_operator, delivery_note, created_at')
            ->order('id', 'desc')
            ->page($page, $limit)->select()->toArray();

        foreach ($rows as &$r) {
            $m = (string)$r['mobile'];
            $r['mobile'] = strlen($m) === 11 ? substr($m, 0, 3) . '****' . substr($m, -4) : '***';
            $r['accepted']   = ($r['result_code'] === '0');
            $r['delivered']  = !empty($r['delivery_confirmed_at']);
            $r['sig_status'] = $r['signature_status'] !== '' ? $r['signature_status'] : 'unverified';
        }

        $this->success('', ['list' => $rows, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    public function signature(): void
    {
        $id     = (int)$this->request->post('id', 0);
        $status = (string)$this->request->post('status', '');
        $note   = trim((string)$this->request->post('note', ''));

        if ($id <= 0) {
            $this->error('缺少发送记录 id');
        }
        if ($note === '') {
            $this->error('请填写核验说明（例如：实收签名与提交不一致的具体差异）');
        }

        try {
            Smsbao::setSignatureVerdict($id, $status, $note);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        Grants::logAdmin((int)$this->auth->id, 'sms_signature_verdict', 0, 0, ['record_id' => $id, 'status' => $status], '登记短信签名核验');

        $this->success('签名核验已记录');
    }
}
