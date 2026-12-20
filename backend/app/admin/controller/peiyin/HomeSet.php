<?php
declare (strict_types=1);

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\HomePage;
use app\common\service\peiyin\PeiyinException;

/**
 * 首页设置：主视觉、形象图、活动条、输入区。
 * 一个普通配置页，不做装修系统。
 */
class HomeSet extends Backend
{
    public function index(): void
    {
        $this->success('', HomePage::adminView());
    }

    public function save(): void
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        try {
            $r = HomePage::save((array)$this->request->post(), $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已保存，前台刷新后生效', $r);
    }

    /** 预览：返回前台真正会用到的结构（含实时算出的活动价） */
    public function preview(): void
    {
        $device = strtolower(trim((string)$this->request->get('device', 'pc')));
        if ($device !== 'h5') {
            $device = 'pc';
        }
        $this->success('', HomePage::publicView(0, $device));
    }
}
