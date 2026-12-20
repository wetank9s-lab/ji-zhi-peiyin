<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use app\common\service\peiyin\Membership;

/**
 * GET /v1/grants  当前用户的额度批次明细
 *
 * 每个批次单独返回自己的到期时间，界面上不能合并成一个"到期日"。
 */
class Grants extends Base
{
    public function index(): Response
    {
        return $this->run(function () {
            $user = $this->user();

            $summary = Membership::summary((int)$user['id']);

            return [
                'remaining' => \app\common\service\peiyin\Quota::available((int)$user['id']),
                'items'     => Membership::grantDetail((int)$user['id']),
                // 统一会员摘要：本期额度、会员结束时间、下次刷新时间都以此为准
                'member'    => $summary,
            ];
        });
    }
}
