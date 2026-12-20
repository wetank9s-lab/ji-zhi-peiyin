<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\InviteActivity;
use app\common\service\peiyin\InviteAdmin;
use app\common\service\peiyin\InviteRules;
use app\common\service\peiyin\Invites;
use app\common\service\peiyin\PeiyinException;

/**
 * 邀请奖励管理（用户与会员 → 邀请奖励）
 *
 * GET  peiyin/invite/config       当前生效配置 + 版本历史 + 各版本引用数
 * POST peiyin/invite/configSave   保存配置（新增版本，历史不可变）
 * GET  peiyin/invite/attrs        邀请记录列表
 * GET  peiyin/invite/rewards      奖励发放流水（会员时长 / 字符分列）
 * GET  peiyin/invite/stats        运营统计（全部真实数据）
 * POST peiyin/invite/review       风控审核（通过 / 驳回，必须填说明）
 * POST peiyin/invite/revoke       冲正已发放的奖励
 *
 * 安全约束：
 *   - 全部继承 Backend，未登录或无节点权限会被拦截；
 *   - 手机号一律脱敏返回，不在列表里暴露完整号码；
 *   - 不触碰会员表、订单表、支付配置。
 */
class Invite extends Backend
{
    /** 配置：当前生效 + 历史版本 + 活动总开关 + 启停审计 */
    public function config(): void
    {
        $this->adminId();
        $cur = Invites::config();
        $win = Invites::windowOpen($cur);
        $usage = InviteAdmin::configUsage();

        $history = InviteAdmin::configHistory(30);
        foreach ($history as &$h) {
            $h['usedByRewards'] = $usage[$h['id']] ?? 0;
        }
        unset($h);

        $act = InviteActivity::state();

        $this->success('', [
            'current' => $cur ? [
                'id'                => (int)$cur['id'],
                'version'           => (int)$cur['version'],
                'enabled'           => (int)$cur['enabled'],
                'rewardDays'        => (int)$cur['reward_days'],
                'rewardCharacters'  => (int)$cur['reward_characters'],
                'charExpiresDays'   => (int)$cur['char_expires_days'],
                'packageKeepDays'   => (int)($cur['package_keep_days'] ?? 30),
                'dailyLimit'        => (int)$cur['daily_limit'],
                'monthlyLimit'      => (int)$cur['monthly_limit'],
                'attrTtlDays'       => (int)$cur['attr_ttl_days'],
                'inviteeBonus'      => (int)$cur['invitee_bonus'],
                'startsAt'          => $cur['starts_at'],
                'endsAt'            => $cur['ends_at'],
                'title'             => (string)$cur['title'],
                'subtitle'          => (string)$cur['subtitle'],
                'shareDesc'         => (string)$cur['share_desc'],
                'shareCover'        => (string)$cur['share_cover'],
                // 规则：原文模板 + 渲染结果都给，后台据此做预览与排查
                'rules'             => (string)$cur['rules'],
                'rulesRendered'     => InviteRules::render((string)$cur['rules'], $cur),
                'channelPc'         => (int)$cur['channel_pc'],
                'channelH5'         => (int)$cur['channel_h5'],
                'channelMp'         => (int)$cur['channel_mp'],
                'riskAutoApprove'   => (int)$cur['risk_auto_approve'],
                'riskManualLevel'   => (string)$cur['risk_manual_level'],
                'createdAt'         => $cur['created_at'],
            ] : null,
            'window'   => $win,
            // 活动总开关：与配置版本解耦，默认 closed
            'activity' => [
                'status'      => (string)$act['status'],
                'reason'      => (string)$act['reason'],
                'operatorId'  => (int)$act['operator_id'],
                'changedAt'   => $act['changed_at'],
                'isOpen'      => (string)$act['status'] === InviteActivity::OPEN,
                // 开启前校验结果，让运营在点之前就知道能不能开
                'precheck'    => InviteActivity::precheckOpen(),
                'confirmText' => InviteActivity::CONFIRM_TEXT,
            ],
            'activityLogs' => InviteActivity::logs(30),
            'history'  => $history,
        ]);
    }

    /**
     * 活动总开关：开启 / 关闭 / 暂停。
     *
     * 这是**唯一**能改变活动对外状态的入口。
     * 与 configSave 彻底分离：改数值不会开启活动，开启活动也不改数值。
     */
    public function activity(): void
    {
        $adminId = $this->adminId();
        $to      = trim((string)$this->request->post('status', ''));
        $reason  = trim((string)$this->request->post('reason', ''));
        $confirm = trim((string)$this->request->post('confirmText', ''));
        if ($to === '') {
            $this->error('缺少目标状态');
        }
        if ($reason === '') {
            $this->error('变更活动状态必须填写原因，便于审计追溯');
        }
        try {
            $r = InviteActivity::change($to, $adminId, $reason, ['confirmText' => $confirm]);
        } catch (PeiyinException $e) {
            // 412 交给前端弹确认框，其余按普通错误提示。
            // ⚠️ PeiyinException 的 HTTP 状态在 ->status 属性，getCode() 恒为 0
            // （构造器里 parent::__construct($message, 0)），不能拿 getCode() 判 412。
            $this->error($e->getMessage(), ['needConfirm' => $e->status === 412], (int)$e->status);
        }
        $label = ['open' => '已开启', 'closed' => '已关闭', 'paused' => '已暂停'][$to] ?? '已更新';
        $this->success($label, $r);
    }

    /**
     * 规则模板预览：渲染当前（或提交中的）模板 + 变量取值 + 校验错误。
     *
     * 用途：后台编辑规则时的实时预览，让运营看到用户最终会看到什么。
     * 也用于「把历史纯文本规则一键转为模板」的比对。
     */
    public function rulesPreview(): void
    {
        $this->adminId();
        $p = (array)$this->request->post();
        $template = array_key_exists('rules', $p) ? (string)$p['rules'] : null;

        // 没传模板就用当前生效配置的原文
        $cur = Invites::config();
        if ($template === null) {
            $template = $cur ? (string)$cur['rules'] : InviteRules::DEFAULT_TEMPLATE;
        }

        // 表单里可能同时改了数值，预览要用「改后的值」而不是库里的旧值，
        // 否则运营看到的预览和保存后的结果不一致，预览就失去意义。
        $merged = $cur ?: [
            'reward_days' => 3, 'reward_characters' => 1000, 'char_expires_days' => 30,
            'daily_limit' => 3, 'monthly_limit' => 10, 'attr_ttl_days' => 7,
        ];
        $fieldMap = [
            'rewardDays'       => 'reward_days',
            'rewardCharacters' => 'reward_characters',
            'charExpiresDays'  => 'char_expires_days',
            'dailyLimit'       => 'daily_limit',
            'monthlyLimit'     => 'monthly_limit',
            'attrTtlDays'      => 'attr_ttl_days',
        ];
        foreach ($fieldMap as $inKey => $field) {
            if (array_key_exists($inKey, $p)) {
                $merged[$field] = (int)$p[$inKey];
            }
        }

        $data = InviteRules::preview($template, $merged);
        // 顺带给出「自动转换」建议：把历史写死数字换成变量
        [$converted, $notes] = InviteRules::toTemplate($template, $merged);
        $data['converted'] = $converted;
        $data['convertNotes'] = $notes;
        $data['defaultTemplate'] = InviteRules::DEFAULT_TEMPLATE;

        $this->success('', $data);
    }

    /** 保存配置：新增一个版本，不改历史行 */
    public function configSave(): void
    {
        $adminId = $this->adminId();
        $p = (array)$this->request->post();

        // 显式校验：这些值错了会直接影响发出去的权益，不能靠默认值兜底。
        // 上限按「运营可能配出的最大值」定，并刻意低于服务层 Invites 的钳制上限，
        // 让运营在界面上就拿到明确报错，而不是被静默压低。
        $days = (int)($p['rewardDays'] ?? 3);
        if ($days < 0 || $days > 365) {
            $this->error('会员奖励天数需在 0~365 之间');
        }
        $chars = (int)($p['rewardCharacters'] ?? 1000);
        if ($chars < 0 || $chars > 100000) {
            $this->error('奖励字符需在 0~100000 之间');
        }
        $charExp = (int)($p['charExpiresDays'] ?? 30);
        if ($charExp < 1 || $charExp > 365) {
            $this->error('字符有效期需在 1~365 天之间');
        }
        $attrTtl = (int)($p['attrTtlDays'] ?? 7);
        if ($attrTtl < 1 || $attrTtl > 90) {
            $this->error('归属有效期需在 1~90 天之间');
        }
        $startsAt = trim((string)($p['startsAt'] ?? ''));
        $endsAt   = trim((string)($p['endsAt'] ?? ''));
        if ($startsAt !== '' && $endsAt !== '' && strtotime($endsAt) <= strtotime($startsAt)) {
            $this->error('活动结束时间必须晚于开始时间');
        }
        // 渠道全关时不允许保存为「可用」配置，否则将来开启后用户拿不到任何入口
        $chPc = !empty($p['channelPc']);
        $chH5 = !empty($p['channelH5']);
        $chMp = !empty($p['channelMp']);
        if (!$chPc && !$chH5 && !$chMp) {
            $this->error('至少需要开启一个渠道，否则活动无法触达用户');
        }

        /*
         * 发布确认（第二批 A 收口第二节第 4 条，第三批 P0-2 调整）
         *
         * ⚠️ 这里**不再处理「开启活动」**：保存配置与开启活动已经彻底分离，
         * 开启必须走 activity() 这个独立授权操作。
         * 保留的只有「显著提高奖励额度」这一类需要二次确认的改动 ——
         * 它本身就会影响后续每一单的发奖金额，手误多打一个 0 代价很大。
         *
         * 确认方式：请求里带 confirm=1 且 confirmText 与预期文案完全一致。
         * 用「文案精确匹配」而不是布尔开关，是为了逼运营真的读一眼数字。
         */
        $cur = Invites::config();
        $curDays  = $cur ? (int)$cur['reward_days'] : 0;
        $curChars = $cur ? (int)$cur['reward_characters'] : 0;
        $raiseBig = ($days > max($curDays * 2, $curDays + 7)) || ($chars > max($curChars * 2, $curChars + 5000));

        if ($raiseBig) {
            $expect = sprintf('将奖励提高到 %d 天 / %d 字符', $days, $chars);
            $got = trim((string)($p['confirmText'] ?? ''));
            if ((int)($p['confirm'] ?? 0) !== 1 || $got !== $expect) {
                $this->error(
                    '该操作会立即影响真实权益发放，请确认：' . $expect,
                    ['needConfirm' => true, 'confirmText' => $expect],
                    412
                );
            }
        }

        try {
            // 确认字段只用于本层的二次校验，不能进 saveConfig 的落库映射
            unset($p['confirm'], $p['confirmText']);
            // ⚠️ enabled 一律剥离：保存配置不参与活动启停（第三批 P0-2）。
            // 即使前端误传也在这里被吃掉，不依赖服务层抛错来兜。
            unset($p['enabled']);
            $r = Invites::saveConfig($p, $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已保存为 v' . $r['version'] . '（活动开关未变，如需上线请单独执行「开启活动」）', $r);
    }

    /** 邀请记录 */
    public function attrs(): void
    {
        $this->adminId();
        $this->success('', InviteAdmin::attrList([
            'keyword' => $this->request->get('keyword', ''),
            'status'  => $this->request->get('status', ''),
            'start'   => $this->request->get('start', ''),
            'end'     => $this->request->get('end', ''),
            'page'    => $this->request->get('page', 1),
            'size'    => $this->request->get('size', 20),
        ]));
    }

    /** 奖励流水 */
    public function rewards(): void
    {
        $this->adminId();
        $this->success('', InviteAdmin::rewardList([
            'keyword'    => $this->request->get('keyword', ''),
            'status'     => $this->request->get('status', ''),
            'risk_level' => $this->request->get('risk_level', ''),
            'start'      => $this->request->get('start', ''),
            'end'        => $this->request->get('end', ''),
            'page'       => $this->request->get('page', 1),
            'size'       => $this->request->get('size', 20),
        ]));
    }

    /** 运营统计 */
    public function stats(): void
    {
        $this->adminId();
        $from = trim((string)$this->request->get('from', '')) ?: null;
        $to   = trim((string)$this->request->get('to', '')) ?: null;
        $this->success('', InviteAdmin::stats($from, $to));
    }

    /** 风控审核 */
    public function review(): void
    {
        $adminId = $this->adminId();
        $id      = (int)$this->request->post('id', 0);
        $approve = (int)$this->request->post('approve', 0) === 1;
        $reason  = trim((string)$this->request->post('reason', ''));
        if ($id <= 0) {
            $this->error('缺少奖励记录 id');
        }
        if ($reason === '') {
            $this->error('审核必须填写说明，便于后续追溯');
        }
        try {
            $r = Invites::review($id, $approve, $adminId, $reason);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success($approve ? '已通过并发放' : '已驳回', $r);
    }

    /** 冲正 */
    public function revoke(): void
    {
        $adminId = $this->adminId();
        $id     = (int)$this->request->post('id', 0);
        $reason = trim((string)$this->request->post('reason', ''));
        if ($id <= 0) {
            $this->error('缺少奖励记录 id');
        }
        if ($reason === '') {
            $this->error('冲正必须填写原因，便于审计');
        }
        try {
            $r = Invites::revoke($id, $adminId, $reason);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已冲正', $r);
    }

    /**
     * 把某个历史版本恢复为当前配置（生成新版本，不改历史行）。
     *
     * ⚠️ 历史测试版本（is_test=1）一律拒绝。
     * 这是「禁止测试版本被普通运营流程恢复」的入口闸 ——
     * 校验在 Invites::restoreConfig 里，控制器只做参数与转发，
     * 保证以后新增的任何调用路径都拿到同一份判定。
     */
    public function restore(): void
    {
        $adminId = $this->adminId();
        $id      = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少配置版本 id');
        }
        $r = Invites::restoreConfig($id, $adminId);
        if (empty($r['ok'])) {
            $this->error((string)($r['msg'] ?? '恢复失败'));
        }
        $this->success('已恢复为新版本 v' . $r['version'], $r);
    }

    private function adminId(): int
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        return $adminId;
    }
}
