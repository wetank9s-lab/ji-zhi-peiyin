<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Smsbao;

/**
 * 短信通道（短信宝）
 *
 * GET  peiyin/smsChannel/index           读取配置（凭据掩码）与通道状态
 * POST peiyin/smsChannel/save            保存账号/凭据类型/凭据/签名/产品ID/开关
 * POST peiyin/smsChannel/templateStatus  记录模板报备状态（平台侧状态）
 * POST peiyin/smsChannel/confirmDelivery 记录「用户确认已收到」的时间
 */
class SmsChannel extends Backend
{
    public function index(): void
    {
        $this->success('', [
            'config'  => Smsbao::publicConfig(),
            'status'  => Smsbao::status(),
            // 预览是最终下发内容：含当前签名，验证码位用 ******
            'preview' => Smsbao::preview(),
        ]);
    }

    public function save(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        try {
            $cfg = Smsbao::saveConfig([
                'account'         => $this->request->post('account', ''),
                'credential_type' => $this->request->post('credential_type', 'api_key'),
                'credential'      => $this->request->post('credential', ''),
                'signature'       => $this->request->post('signature', ''),
                'product_id'      => $this->request->post('product_id', ''),
                'enabled'         => (int)$this->request->post('enabled', 1) === 1,
            ]);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        Grants::logAdmin($adminId, 'save_sms_channel', 0, 0, ['account' => $cfg['account'], 'type' => $cfg['credential_type']], '保存短信宝通道配置');

        $this->success('短信通道配置已保存（凭据不会回显）', $cfg);
    }

    public function templateStatus(): void
    {
        $status = (string)$this->request->post('status', '');
        try {
            Smsbao::setTemplateStatus($status);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('模板报备状态已记录', Smsbao::status());
    }

    /** 只在用户真的收到短信后才调用，属于人工确认，不由平台返回推断 */
    public function confirmDelivery(): void
    {
        $note    = trim((string)$this->request->post('note', ''));
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        try {
            $r = Smsbao::confirmDelivery('admin:' . $adminId, $note);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        Grants::logAdmin($adminId, 'confirm_sms_delivery', 0, 0, ['record_id' => $r['record_id'], 'note' => $note], '登记短信收件确认');

        $this->success('已记录收件确认（关联记录 #' . $r['record_id'] . '）', Smsbao::status());
    }
}
