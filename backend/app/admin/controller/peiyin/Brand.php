<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\Membership;
use app\common\service\peiyin\PeiyinException;
use think\facade\Config;

/**
 * 品牌与客服
 *
 * GET  peiyin/brand/index    品牌名（只读）与客服联系方式
 * POST peiyin/brand/support  保存客服邮箱与渠道说明
 *
 * 品牌名来自服务端配置，改动需要发布动作，因此这里只读展示，避免后台随手改出不一致。
 */
class Brand extends Backend
{
    public function index(): void
    {
        $this->success('', [
            'brand'   => (string)Config::get('peiyin.public.brand', ''),
            'support' => Membership::support(),
            'sms'     => [
                'signature' => (string)\app\common\service\peiyin\Smsbao::config()['signature'],
            ],
        ]);
    }

    public function support(): void
    {
        $email   = trim((string)$this->request->post('email', ''));
        $channel = trim((string)$this->request->post('channel', ''));

        if ($email === '') {
            $this->error('客服邮箱必填：空值会让协议里的联系方式变成占位符');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('客服邮箱格式不正确');
        }
        if (mb_strlen($email) > 100) {
            $this->error('客服邮箱过长');
        }
        if ($channel !== '' && mb_strlen($channel) > 20) {
            $this->error('客服渠道说明不超过 20 字');
        }

        Membership::setSupport($email, $channel !== '' ? $channel : '邮箱');

        Grants::logAdmin((int)$this->auth->id, 'save_support', 0, 0, ['email' => $email], '保存客服联系方式');

        $this->success('客服联系方式已保存；协议正文里的联系方式需同步修订后发布新版本', Membership::support());
    }
}
