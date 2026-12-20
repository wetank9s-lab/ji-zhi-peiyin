<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use app\common\service\peiyin\Invites;
use app\common\service\peiyin\PeiyinException;

/**
 * 邀请奖励前台接口
 *
 * GET  /v1/invitations              邀请中心：配置 + 汇总 + 记录（需登录）
 * GET  /v1/invitations/landing      落地页：校验邀请码并记录归因（**不需要登录**）
 * POST /v1/invitations/bind         登录后补绑（仅限从未绑定过的账号，需登录）
 *
 * 设计要点：
 *   - landing 允许游客调用，因为落地页必须先把邀请来源存下来，
 *     否则用户点进注册流程一刷新，邀请码就丢了；
 *   - 记录归因与「发不发奖」完全无关，前端拿到的只是一个 attrId，
 *     真正是否发奖由服务端在注册时与结算时判定；
 *   - 不向前端返回任何被邀请人的完整手机号或微信标识。
 */
class Invitations extends Base
{
    /** GET /v1/invitations */
    public function index(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            $page = max(1, (int)$this->request->get('page', 1));
            $size = (int)$this->request->get('size', 20);
            return Invites::overview((int)$user['id'], $page, $size);
        });
    }

    /**
     * GET /v1/invitations/landing?code=XXXX&visitor=xxx&channel=h5
     * 游客可调用。只记录归因，不发奖、不建号。
     */
    public function landing(): Response
    {
        return $this->run(function () {
            $code    = trim((string)$this->request->get('code', ''));
            $visitor = trim((string)$this->request->get('visitor', ''));
            $channel = trim((string)$this->request->get('channel', 'h5'));

            if ($code === '') {
                throw new PeiyinException('INVITE_CODE_REQUIRED', '邀请码不能为空', 400);
            }

            $res = Invites::recordVisit(
                $code,
                $visitor,
                $channel,
                (string)$this->request->ip(),
                (string)$this->request->header('user-agent', '')
            );

            $cfg = Invites::config();
            $win = Invites::windowOpen($cfg);

            // 无论归因是否成功，落地页都要能正常渲染：
            // 活动关闭/活动结束/码无效 都要给出明确原因，而不是让用户看到白屏或错误页。
            return [
                'valid'    => (bool)$res['ok'],
                'reason'   => (string)($res['reason'] ?? 'ok'),
                'attrId'   => (int)($res['attrId'] ?? 0),
                'window'   => $win,
                'config'   => $cfg ? Invites::publicConfig($cfg) : null,
            ];
        });
    }

    /**
     * POST /v1/invitations/bind  登录后补绑（备用流程）
     * 仅对「从未绑定过任何归因」的账号生效，不能覆盖已有归属。
     */
    public function bind(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            $code = trim((string)$this->request->post('code', ''));
            if ($code === '') {
                throw new PeiyinException('INVITE_CODE_REQUIRED', '邀请码不能为空', 400);
            }

            $res = Invites::bindOnRegister(
                (int)$user['id'],
                [
                    'code'       => $code,
                    'visitorKey' => (string)$this->request->post('visitorKey', ''),
                    'channel'    => (string)$this->request->post('channel', 'h5'),
                ],
                (string)$this->request->ip(),
                (string)$this->request->header('user-agent', '')
            );

            if (!$res['bound']) {
                $msg = match ($res['reason']) {
                    'already_bound' => '该账号已绑定邀请关系，不能重复绑定',
                    'self_invite'   => '不能使用自己的邀请码',
                    'expired'       => '邀请链接已过期',
                    'no_attr'       => '邀请码无效',
                    default         => '绑定失败：' . $res['reason'],
                };
                throw new PeiyinException('INVITE_BIND_FAILED', $msg, 409);
            }

            // 补绑成功后立即结算（同样只记结果，不影响本次请求成功）
            $settle = null;
            try {
                $settle = Invites::settle((int)$res['attrId']);
            } catch (\Throwable $e) {
                $settle = ['status' => 'error'];
            }

            return ['bound' => true, 'reward' => $settle ? ['status' => $settle['status']] : null];
        });
    }
}
