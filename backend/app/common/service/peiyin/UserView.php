<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 用户对外结构（/v1/me、登录返回、兑换返回共用一份，避免字段漂移）。
 */
class UserView
{
    public static function payload(int $userId): array
    {
        $user = Db::name('user')->where('id', $userId)->find();
        if (!$user) {
            throw new PeiyinException('USER_NOT_FOUND', '用户不存在', 404);
        }

        $state = Membership::stateFor($userId);

        return [
            'id'                  => (string)$user['id'],
            'phoneMasked'         => Sessions::maskMobile((string)$user['mobile']),
            'membership'          => $state['membership'],
            'remainingCharacters' => $state['remaining'],
            // 真实会员结束时间（不是本期额度到期日）
            'expiresAt'           => $state['expiresAt'] ? date('c', strtotime($state['expiresAt'])) : null,
            'nextGrantAt'         => $state['summary']['nextRefreshAt'],
            // 统一会员摘要：首页、我的、会员页共用
            'member'              => $state['summary'],
        ];
    }
}
