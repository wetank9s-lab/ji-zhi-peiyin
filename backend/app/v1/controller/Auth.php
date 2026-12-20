<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\Response;
use think\facade\Config;
use think\facade\Db;
use app\common\service\peiyin\Context;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\Legal;
use app\common\service\peiyin\Membership;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Sessions;
use app\common\service\peiyin\SmsAuth;
use app\common\service\peiyin\UserView;

/**
 * GET  /v1/auth/captcha 图形验证码（发码前必须通过）
 * POST /v1/auth/sms     发送登录验证码
 * POST /v1/auth/login   手机号 + 验证码登录（未注册则开户）
 * POST /v1/auth/logout  退出登录
 *
 * 短信正文由 Smsbao 服务端固定拼装，客户端无法指定内容。
 */
class Auth extends Base
{
    /**
     * 图形验证码：复用的就是 BuildAdmin 自带的 ba\Captcha（与后台登录同一套实现）。
     * 短信宝文档要求网页手机验证必须加图形验证，这里在服务端强制校验，不依赖前端。
     */
    public function captcha(): Response
    {
        return $this->run(function () {
            $id = trim((string)$this->request->get('id', ''));
            if (!preg_match('/^[A-Za-z0-9]{8,64}$/', $id)) {
                $id = bin2hex(random_bytes(16));
            }

            $png = $this->captchaInstance()->entry($id)->getContent();

            return [
                'captchaId' => $id,
                'image'     => 'data:image/png;base64,' . base64_encode((string)$png),
                'expiresIn' => 300,
            ];
        });
    }

    public function sms(): Response
    {
        return $this->run(function () {
            $phone = trim((string)$this->request->post('phone', ''));
            $ip    = (string)$this->request->ip();

            SmsAuth::validateMobile($phone);

            // 图形验证：服务端强校验，失败即拒绝，不进入频控与发送。
            // 校验一旦发生，这张图就作废（成功由 reset 删除，失败由服务方法重新生成覆盖），
            // 响应里明确回传核销状态，前端据此决定「保留当前图」还是「换图并重新填写」。
            $this->consumeCaptcha(
                trim((string)$this->request->post('captchaId', '')),
                strtoupper(trim((string)$this->request->post('captchaCode', '')))
            );

            try {
                $result = SmsAuth::send($phone, $ip);
            } catch (PeiyinException $e) {
                // 图形码已经核销，后续任何失败（频控、通道失败、结果未知）都要换新图
                throw $e->withData(['captchaConsumed' => true, 'captchaState' => 'consumed']);
            }

            return $result + ['captchaConsumed' => true, 'captchaState' => 'passed'];
        });
    }

    /**
     * 图形验证码校验 + 一次性核销。
     *
     * 约定（前端按 captchaConsumed 决策，不再靠"有响应就当核销"的猜测）：
     *   - 没填图形码：captchaConsumed=false，图未使用，可以继续填；
     *   - 校验通过：captchaConsumed=true（该 id 已删除）；
     *   - 校验失败/过期：同样作废这张图（同 id 重新生成用户不可能知道的码），
     *     captchaConsumed=true，前端必须换图并清空输入。
     */
    private function consumeCaptcha(string $id, string $code): void
    {
        if ($id === '' || $code === '') {
            throw new PeiyinException(
                'CAPTCHA_REQUIRED',
                '请先完成图形验证',
                400,
                '',
                ['captchaConsumed' => false, 'captchaState' => 'missing']
            );
        }

        $captcha = $this->captchaInstance();

        if (!$captcha->check($code, $id, \ba\Captcha::GRAPHIC_CAPTCHA)) {
            // 失败即作废，避免同一张图在 5 分钟内被反复试
            $captcha->create($id);
            throw new PeiyinException(
                'CAPTCHA_INVALID',
                '图形验证码不正确或已过期',
                400,
                '',
                ['captchaConsumed' => true, 'captchaState' => 'invalid']
            );
        }
    }

    /** 图形验证码实例：生成与校验必须用同一套参数 */
    private function captchaInstance(): \ba\Captcha
    {
        return new \ba\Captcha([
            'codeSet'  => '123456789',
            'fontSize' => 22,
            'useCurve' => false,
            'useNoise' => true,
            'length'   => 4,
            'bg'       => [255, 255, 255],
            'reset'    => true, // 校验通过即失效，避免同一张图被反复使用
        ]);
    }

    public function login(): Response
    {
        return $this->run(function () {
            $phone = trim((string)$this->request->post('phone', ''));
            $code  = trim((string)$this->request->post('code', ''));

            // 协议未发布 / 短信未配置时直接拒绝，不制造"登录成功"的假象
            Membership::assertLoginAvailable();

            // 客户端回报的是它实际展示过的协议版本；不能替用户"同意"没看过的版本。
            // 版本号必须是当前线上版本，且此校验要在消耗验证码之前完成。
            $termsVersion   = (int)$this->request->post('termsVersion', 0);
            $privacyVersion = (int)$this->request->post('privacyVersion', 0);
            Legal::assertAcceptedVersions($termsVersion, $privacyVersion);

            SmsAuth::verify($phone, $code);

            $ip  = (string)$this->request->ip();
            $now = time();

            $created = false;

            // 邀请落地上下文（由前端在登录请求里带回，服务端只做校验不做信任）：
            //   inviteCode   落地链接里的邀请码
            //   visitorKey   匿名访客标识（localStorage 随机串，不含个人信息）
            //   inviteChannel pc / h5 / mp
            $inviteCtx = null;
            $inviteCode = strtoupper(trim((string)$this->request->post('inviteCode', '')));
            if ($inviteCode !== '') {
                $inviteCtx = [
                    'code'       => $inviteCode,
                    'visitorKey' => trim((string)$this->request->post('visitorKey', '')),
                    'channel'    => trim((string)$this->request->post('inviteChannel', 'h5')),
                ];
            }

            $inviteBound = ['bound' => false, 'attrId' => 0, 'reason' => 'skipped'];

            $userId = Db::transaction(function () use ($phone, $ip, $now, &$created, $inviteCtx, &$inviteBound) {
                $user = Db::name('user')->where('mobile', $phone)->find();

                if (!$user) {
                    $id = Db::name('user')->insertGetId([
                        'group_id'        => 1,
                        'username'        => 'u' . $phone,
                        'nickname'        => '用户' . substr($phone, -4),
                        'email'           => '',
                        'mobile'          => $phone,
                        'avatar'          => '',
                        'gender'          => 0,
                        'money'           => 0,
                        'score'           => 0,
                        'last_login_time' => $now,
                        'last_login_ip'   => $ip,
                        'login_failure'   => 0,
                        'join_ip'         => $ip,
                        'join_time'       => $now,
                        'motto'           => '',
                        'password'        => '',
                        'salt'            => '',
                        'status'          => 'enable',
                        'update_time'     => $now,
                        'create_time'     => $now,
                    ]);
                    $created = true;
                    $user = Db::name('user')->where('id', $id)->find();
                } else {
                    Db::name('user')->where('id', $user['id'])->update([
                        'last_login_time' => $now,
                        'last_login_ip'   => $ip,
                        'login_failure'   => 0,
                        'update_time'     => $now,
                    ]);
                }

                if ((string)$user['status'] !== 'enable') {
                    throw new \app\common\service\peiyin\PeiyinException('USER_DISABLED', '该账号已被禁用，请联系客服', 403);
                }

                // 注册体验：同一用户只会发一次（issue_key 唯一约束兜底）
                Grants::issueTrial((int)$user['id'], $now);

                // 邀请归因：只在「首次建号」时绑定，并且**必须在这个事务里**，
                // 否则会出现「建号成功但归因丢失」的窗口（用户已存在就再也补不上了）。
                // 奖励结算不在这里做：发奖失败不能连累建号，放到事务提交后。
                if ($created) {
                    $inviteBound = \app\common\service\peiyin\Invites::bindOnRegister(
                        (int)$user['id'],
                        $inviteCtx,
                        $ip,
                        (string)$this->request->header('user-agent', '')
                    );
                }

                return (int)$user['id'];
            });

            // 事务已提交：结算邀请奖励。
            // 失败只记录，不影响登录 —— 用户能看到「待审核/发放失败」，后台可重试。
            $settle = null;
            if (($inviteBound['bound'] ?? false) && (int)($inviteBound['attrId'] ?? 0) > 0) {
                try {
                    $settle = \app\common\service\peiyin\Invites::settle((int)$inviteBound['attrId'], $now);
                } catch (\Throwable $e) {
                    $settle = ['ok' => false, 'status' => 'error', 'reason' => 'settle_exception'];
                }
            }

            $hours  = (int)Config::get('peiyin.auth.session_hours', 720);
            $issued = Sessions::create($userId, $hours, 'sms');

            // 记录用户实际同意的两个版本（版本号必须对应真实存在过的发布版本）
            \app\common\service\peiyin\Legal::recordConsent($userId, 'terms', $termsVersion, $ip);
            \app\common\service\peiyin\Legal::recordConsent($userId, 'privacy', $privacyVersion, $ip);

            $user = Db::name('user')->where('id', $userId)->find();

            return [
                'token' => $issued['token'],
                'user'  => UserView::payload($userId),
                'isNew' => $created,
                // 邀请只对新用户有意义；老用户回 false 与否都不改变其归属。
                'invite' => $created ? [
                    'bound'  => (bool)($inviteBound['bound'] ?? false),
                    'reason' => (string)($inviteBound['reason'] ?? ''),
                    'reward' => $settle ? ['status' => (string)($settle['status'] ?? ''), 'ok' => (bool)($settle['ok'] ?? false)] : null,
                ] : null,
            ];
        });
    }

    public function logout(): Response
    {
        return $this->run(function () {
            $token = Context::token();
            if ($token !== '') {
                Sessions::revoke($token);
            }
            return ['ok' => true];
        });
    }
}
