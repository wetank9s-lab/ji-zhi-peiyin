<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use app\common\service\peiyin\Redeem;
use app\common\service\peiyin\UserView;

/**
 * POST /v1/redemptions  兑换码兑换
 * 返回兑换后的用户结构（前端直接把返回值当作最新 User）。
 */
class Redemptions extends Base
{
    public function create(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            $code = (string)$this->request->post('code', '');

            if ((string)\think\facade\Config::get('peiyin.public.capabilities.redeem', '1') === '0') {
                throw new \app\common\service\peiyin\PeiyinException('REDEEM_DISABLED', '兑换功能暂未开放', 503);
            }

            Redeem::redeem((int)$user['id'], $code);

            return UserView::payload((int)$user['id']);
        });
    }
}
