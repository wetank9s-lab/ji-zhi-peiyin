<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PayConfig;
use app\common\service\peiyin\Payment;
use app\common\service\peiyin\PeiyinException;
use think\facade\Db;

/**
 * 支付设置（小豆 · 易支付协议兼容面）
 *
 * GET  peiyin/paySetting/index          读取配置（密钥掩码）、状态、能力、版本记录
 * POST peiyin/paySetting/save           保存基础配置与密钥（留空保留原值）
 * POST peiyin/paySetting/purchase       单独开关购买（与保存分开，避免「保存顺带开通」）
 * POST peiyin/paySetting/rotateSecret   重置密钥（要求同时给新密钥）
 * POST peiyin/paySetting/check          只读连通性检查（不建单、不扣费、不动订单）
 *
 * 三条纪律：
 *   1. 保存配置**不会**自动打开购买；购买是独立动作，且打开前会校验前置条件。
 *   2. 密钥永远不会回显；只返回「已配置」与掩码。
 *   3. 检查按钮只做只读探测，绝不创建支付订单。
 */
class PaySetting extends Backend
{
    public function index(): void
    {
        $this->success('', [
            'config'      => PayConfig::publicView(),
            'status'      => Payment::state(),
            'capabilities' => Payment::capabilities(),
            'gatewayUrls' => [
                'submit' => PayConfig::gateway() . '/' . PayConfig::EP_SUBMIT,
                'mapi'   => PayConfig::gateway() . '/' . PayConfig::EP_MAPI,
                'api'    => PayConfig::gateway() . '/' . PayConfig::EP_API,
            ],
            'autoUrls'    => [
                'notify' => PayConfig::notifyUrl($this->domain()),
                'return' => PayConfig::returnBase($this->domain()),
            ],
            'channels'    => PayConfig::CHANNELS,
            'terminals'   => PayConfig::TERMINALS,
            'versions'    => $this->versions(),
            'egressIp'    => $this->egressIp(),
        ]);
    }

    public function save(): void
    {
        $adminId = $this->adminId();

        try {
            $cfg = PayConfig::save([
                'gateway'    => $this->request->post('gateway', ''),
                'pid'        => $this->request->post('pid', ''),
                'name'       => $this->request->post('name', ''),
                'secret'     => $this->request->post('secret', ''),
                'channels'   => (array)$this->request->post('channels', []),
                'terminals'  => (array)$this->request->post('terminals', []),
                'notifyUrl'  => $this->request->post('notifyUrl', ''),
                'returnBase' => $this->request->post('returnBase', ''),
            ], $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('支付配置已保存（密钥不会回显）。购买开关未受影响。', $cfg);
    }

    /**
     * 购买开关。独立动作：打开前必须确认前置条件全部成立，
     * 否则不允许「开了但收不了钱」的假开通。
     */
    public function purchase(): void
    {
        $adminId = $this->adminId();
        $on = (int)$this->request->post('enabled', 0) === 1;

        if ($on) {
            $st = Payment::state();
            $blockers = [];
            if (!$st['configured']) { $blockers[] = '还缺：' . implode('、', $st['missing']); }
            if (!$st['implemented']) { $blockers[] = '通道实现未完成'; }
            if (!$st['terminals'])   { $blockers[] = '没有授权任何终端'; }
            if ($blockers !== []) {
                $this->error('还不能打开购买：' . implode('；', $blockers));
            }
        }

        try {
            PayConfig::save(['purchase' => $on], $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        Grants::logAdmin($adminId, 'toggle_pay_purchase', 0, 0, ['enabled' => $on ? 1 : 0], $on ? '打开购买开关' : '关闭购买开关');

        $this->success($on ? '购买已打开' : '购买已关闭', Payment::state());
    }

    /** 重置密钥：必须给新值，旧值立即作废（小豆后台重置后旧密钥会失效，两边要同时换） */
    public function rotateSecret(): void
    {
        $adminId = $this->adminId();
        $secret  = trim((string)$this->request->post('secret', ''));

        if ($secret === '') {
            $this->error('请填写新的共享密钥');
        }

        try {
            PayConfig::save(['secret' => $secret, 'rotateSecret' => true], $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        Grants::logAdmin($adminId, 'rotate_pay_secret', 0, 0, [], '重置支付共享密钥');

        $this->success('密钥已更新。请确认小豆后台已同步重置，否则签名会全部失败。');
    }

    /**
     * 只读连通性检查。
     *
     * 做什么：用配置好的凭据查一笔**确定不存在**的订单号。
     *   - 返回 404/订单不存在 → 说明能连上、商家 ID 与密钥被认可 → 通过
     *   - 返回 401/签名错误 → 密钥或 PID 不对 → 不通过
     *   - 连不上 → 网络或网关地址不对 → 不通过
     *
     * 不做什么：不建单、不扣费、不动任何订单、不产生支付尝试。
     * 注意本检查只验证「配置能否被上游认可」，**不代表真实支付已接通**。
     */
    public function check(): void
    {
        $adminId = $this->adminId();
        $st = Payment::state();

        $result = [
            'at'      => date('Y-m-d H:i:s'),
            'ok'      => false,
            'steps'   => [],
            'summary' => '',
        ];

        // 步骤 1：本地配置齐全性
        $result['steps'][] = [
            'name' => '配置完整性',
            'ok'   => $st['configured'],
            'note' => $st['configured'] ? '网关、商家 ID、密钥、通道均已填写' : '还缺：' . implode('、', $st['missing']),
        ];

        if (!$st['configured']) {
            $result['summary'] = '配置不完整，未发起连通性探测';
            PayConfig::recordCheck($result);
            $this->success('检查完成', $result);
        }

        // 步骤 2：上游可达 + 凭据被认可（只读查一笔不存在的订单）
        $probeOrderNo = 'PROBE' . date('YmdHis') . random_int(100, 999);
        try {
            $driver = Payment::driver();
            $r = $driver->query(['order_no' => $probeOrderNo, 'amount_fen' => 1], []);

            // 查单返回 ok 但 paid=false → 上游认了我们的签名（只是这笔不存在）
            $reachable = !empty($r['ok']);
            $result['steps'][] = [
                'name' => '上游可达与凭据',
                'ok'   => $reachable,
                'note' => $reachable
                    ? '网关可访问，商家 ID 与密钥已被接受'
                    : ('失败：' . ($r['errorMessage'] ?? '未知原因') . '（错误码 ' . ($r['errorCode'] ?? '-') . '）'),
            ];

            $result['ok'] = $reachable;
            $result['summary'] = $reachable
                ? '配置检查通过。这不等于真实支付已接通——请用一笔小额真实订单验收。'
                : '连通性检查未通过，请核对网关地址、商家 ID 与密钥';
        } catch (PeiyinException $e) {
            $result['steps'][] = ['name' => '上游可达与凭据', 'ok' => false, 'note' => $e->getMessage()];
            $result['summary'] = '连通性检查未通过';
        } catch (\Throwable $e) {
            $result['steps'][] = ['name' => '上游可达与凭据', 'ok' => false, 'note' => '执行异常，详见服务端日志'];
            $result['summary'] = '连通性检查异常';
        }

        // 步骤 3：终端与开关（只陈述，不影响探测结论）
        $result['steps'][] = [
            'name' => '购买状态',
            'ok'   => $st['ready'],
            'note' => $st['ready']
                ? '购买开关已打开，终端已授权'
                : ('未就绪：' . implode('；', $st['reasons'])),
        ];

        PayConfig::recordCheck($result);
        Grants::logAdmin($adminId, 'check_pay_config', 0, 0, ['ok' => $result['ok']], '支付接入检查');

        $this->success('检查完成', $result);
    }

    // ---- 辅助 ----

    private function adminId(): int
    {
        $id = (int)$this->auth->id;
        if ($id <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        return $id;
    }

    /** 当前站点域名，用于推导通知/回跳地址 */
    private function domain(): string
    {
        $host = (string)$this->request->host(true);
        return $host !== '' ? $host : 'https://' . (string)$this->request->host();
    }

    /** 出口 IP 提示：平台按边缘观测到的对端地址判白名单，这里只给参考值 */
    private function egressIp(): string
    {
        $ip = (string)$this->request->ip();
        return $ip;
    }

    private function versions(): array
    {
        $rows = Db::name('peiyin_pay_config_version')->order('version', 'desc')->limit(20)->select()->toArray();
        return array_map(static fn (array $r): array => [
            'version'        => (int)$r['version'],
            'gateway'        => (string)$r['gateway'],
            'pid'            => (string)$r['pid'],
            'name'           => (string)$r['name'],
            'secretSet'      => (int)$r['secret_set'] === 1,
            'secretChanged'  => (int)$r['secret_changed'] === 1,
            'channels'       => json_decode((string)$r['channels'], true) ?: [],
            'terminals'      => json_decode((string)$r['terminals'], true) ?: [],
            'purchase'       => (int)$r['purchase'] === 1,
            'adminId'        => (int)$r['admin_id'],
            'createdAt'      => (string)$r['created_at'],
        ], $rows);
    }
}
