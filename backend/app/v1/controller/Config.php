<?php
declare (strict_types=1);

namespace app\v1\controller;

use think\facade\Config as ConfigFacade;
use think\Response;
use app\common\service\peiyin\Membership;

/**
 * GET /v1/config
 * 返回 PublicConfig：品牌、额度、保存期、套餐与能力开关。
 * 套餐来自数据库（后台可改），能力开关按真实条件计算，不做假开通。
 */
class Config extends Base
{
    public function index(): Response
    {
        $res = $this->run(function () {
            $public = (array)ConfigFacade::get('peiyin.public', []);
            if (!$public) {
                throw new \app\common\service\peiyin\PeiyinException('CONFIG_UNAVAILABLE', '配置暂不可用', 503);
            }

            // 套餐价同样只有一个来源：会员活动。未登录按「活动价（条件价）」展示，
            // 登录后由 /v1/checkout/quote 给出本人适用价格。
            $viewer = \app\common\service\peiyin\Context::user();
            $viewerId = $viewer ? (int)$viewer['id'] : 0;
            $plans = [];
            foreach (Membership::plans(true) as $plan) {
                $pricing = \app\common\service\peiyin\Campaign::price($viewerId, $plan);
                $plans[] = [
                    'id'                => (string)$plan['id'],
                    'name'              => (string)$plan['name'],
                    'months'            => (int)$plan['months'],
                    'priceFen'          => $pricing['amountFen'],
                    'originalPriceFen'  => $pricing['listFen'],
                    'promotionLabel'    => $pricing['promotionLabel'],
                    'promotionEligible' => $pricing['discounted'],
                    'promotionConditional' => $viewerId === 0 && $pricing['discounted'],
                    'monthlyCharacters' => (int)$plan['characters_per_period'],
                    'description'       => (string)($plan['description'] ?? ''),
                ];
            }
            $public['plans'] = $plans;

            // 首页可配置区读取当前登录用户，用于活动条资格判断；未登录时为 null。
            $current = \app\common\service\peiyin\Context::user();

            // 体验参数以数据库配置为准，后台改完立即生效（不再读配置文件里的静态值）
            $trial = Membership::trialConfig();
            // 单次字符上限以「合成设置」为准，前台展示与服务端校验同源
            $public['maxTextLength'] = (int)\app\common\service\peiyin\SynthSettings::get()['maxChars'];

            $public['trialDays']       = $trial['days'];
            $public['trialCharacters'] = $trial['characters'];

            // 邀请奖励：前端 `pages/invite` 一直在读这三个字段，
            // 但此前后端从未返回，只能落到 demoConfig 的默认值（inviteEnabled=false），
            // 导致邀请页永久显示「活动暂未开放」。现在按真实配置下发。
            $inviteCfg = \app\common\service\peiyin\Invites::config();
            $inviteWin = \app\common\service\peiyin\Invites::windowOpen($inviteCfg);
            $public['inviteEnabled']    = $inviteWin['open'];
            $public['inviteDays']       = $inviteCfg ? (int)$inviteCfg['reward_days'] : 0;
            $public['inviteCharacters'] = $inviteCfg ? (int)$inviteCfg['reward_characters'] : 0;
            // 活动不可用时给出明确原因，前端据此展示「未开始 / 已结束 / 未开放」，
            // 而不是笼统的一句「活动暂未开放」——不能让用户以为是自己账号的问题。
            $public['inviteState'] = $inviteWin['reason'];

            // 能力开关按真实条件计算：短信未配置或协议未发布时，登录不可用
            // 支付能力只有在真实渠道配置齐全时才开放，缺配置保持关闭
            $public['capabilities'] = [
                'checkout'  => \app\common\service\peiyin\Payment::ready(),
                'smsLogin'  => Membership::loginAvailable(),
                'redeem'    => true,
            ];

            // 按终端的购买能力：不再用一个全局 checkout=true 代表「哪个端都能买」。
            // 前端据此决定是否显示购买入口；服务端建单时还会再判一次（前端判断只是体验）。
            // 小程序本轮固定不放开——没有能落地的收银链路就不该出现「买了付不了」的入口。
            $requested = strtolower(trim((string)$this->request->get('terminal', '')));
            // 广告位设备：先按显式的 terminal 判，判不出来再看 UA。
            // 'h5' 单独认一次——它不在 checkout 的枚举里（购买通道只有那四个真实终端），
            // 但广告图只需要区分「PC 宽图 / 手机竖图」，用 'h5' 直说比逼调用方
            // 去猜 mobileOutsideWechat 更不容易错，也不会影响 checkout 的返回。
            $adRequested = in_array($requested, ['pc', 'h5'], true) ? $requested : '';
            $terminalMap = [
                'pc'                  => 'pc',
                'mobileoutsidewechat' => 'mobileOutsideWechat',
                'mobileinsidewechat'  => 'mobileInsideWechat',
                'mpweixin'            => 'mpWeixin',
            ];
            $terminal = $terminalMap[$requested]
                ?? Checkout::guessTerminal((string)$this->request->header('user-agent', ''));

            // 首页可配置区（主视觉 / 形象图 / 活动条 / 输入区 / 广告位），后台改完刷新即生效。
            // 已登录用户：活动条按他的首购资格展示；未登录时按「新用户首购」展示。
            // $current 来自上方 Context::user()，此处复用，避免二次解析会话。
            // 设备：显式 terminal=pc/h5 优先；否则按已解析的 $terminal 映射（小程序按 h5）；
            // 对应位置未启用时不会下发，前端整块不渲染。
            $adDevice = $adRequested !== ''
                ? $adRequested
                : (($terminal === 'pc') ? 'pc' : 'h5');
            $public['home'] = \app\common\service\peiyin\HomePage::publicView($current ? (int)$current['id'] : 0, $adDevice);

            $public['checkout'] = \app\common\service\peiyin\Payment::terminalView($terminal) + [
                'terminal' => $terminal,
            ];

            // 配音示例：后台维护的示例文案列表，只下发已发布的。
            // 按终端过滤放在服务端：同一份配置要同时服务 PC/H5/小程序，
            // 若各端自己筛，规则迟早会分叉。
            $sampleMap  = [
                'pc'                  => 'pc',
                'mobileOutsideWechat' => 'h5',
                'mobileInsideWechat'  => 'h5',
                'mpWeixin'            => 'mp',
            ];
            $sampleList = \app\common\service\peiyin\Samples::publicList($sampleMap[$terminal] ?? '');
            // 关掉输入区示例总开关时整块不下发（前端据此不渲染入口），
            // 而不是给空数组让前端自己判断该不该显示一个点开没内容的按钮。
            $public['samples'] = ($public['home']['input']['sampleEnabled'] ?? true)
                ? [
                    'list'       => $sampleList,
                    'categories' => \app\common\service\peiyin\Samples::publicCategories($sampleList),
                ]
                : null;

            // 作品页保存提示：后台可配文案 + 开关 + 图标。
            // 纯展示层，不参与过期判定；真实期限仍由 peiyin.public.retentionDays 决定，
            // 这里只把那个数字替换进文案（见 WorksNotice 的说明）。
            $public['worksNotice'] = \app\common\service\peiyin\WorksNotice::publicView();

            // 协议正文只在后台确实发布后才下发；未发布则不下发 legal 字段
            $legal = Membership::legalDocs();
            if ($legal) {
                $public['legal'] = $legal;
            } else {
                unset($public['legal']);
            }

            // 客服联系方式：后台独立配置，不从测试账号或管理员账号取值
            $support = Membership::support();
            $public['support'] = [
                'email'   => $support['email'],
                'channel' => $support['channel'],
            ];

            // 构建版本号：线上没有 git，靠部署时写入的 build.json 自报版本，
            // 便于判断「改动是否真的生效」以及回滚定位。只含非敏感字段。
            $public['build'] = \app\common\service\peiyin\BuildInfo::publicView();

            return $public;
        });

        // 首页配置含「按当前用户算出的活动价与资格」，不能给别的用户复用；
        // 同时明确禁止浏览器/代理缓存，否则运营改完文案回前台还是旧值。
        return $res->header([
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma'        => 'no-cache',
        ]);
    }
}
