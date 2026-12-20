<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use app\common\service\peiyin\UserView;

/**
 * GET /v1/me
 * 实时汇总当前用户的有效额度与到期时间（来自额度批次与流水，不用客户端数字）。
 */
class Me extends Base
{
    public function index(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            return UserView::payload((int)$user['id']);
        });
    }
}
