<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Legal;
use app\common\service\peiyin\Membership;
use app\common\service\peiyin\Smsbao;
use think\facade\Config;

/**
 * 基础设置（只读展示）
 *
 * GET peiyin/settings/index  运行参数与开关现状
 *
 * 这里的值多数来自服务端配置文件，改动需要随版本发布；
 * 后台可改的项都在「注册体验」「会员套餐」「品牌与客服」「短信通道」里。
 */
class Settings extends Backend
{
    public function index(): void
    {
        $trial  = Membership::trialConfig();
        $legal  = Legal::currentVersions();
        $support = Membership::support();

        $this->success('', [
            'brand'          => (string)Config::get('peiyin.public.brand', ''),
            'maxTextLength'  => (int)Config::get('peiyin.public.maxTextLength', 0),
            'retentionDays'  => (int)Config::get('peiyin.public.retentionDays', 0),
            'sessionHours'   => (int)Config::get('peiyin.auth.session_hours', 0),
            'trial'          => $trial,
            'smsEnabled'     => (bool)Config::get('peiyin.auth.sms_enabled', false),
            'smsConfigured'  => Smsbao::configured(),
            'legal'          => $legal,
            'supportReady'   => $support['ready'],
            'downloadRequiresLogin' => true,
        ]);
    }
}
