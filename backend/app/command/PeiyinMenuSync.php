<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 后台菜单同步（可重复执行，不会重复生成节点）。
 *
 * 最终结构（最多两级）：
 *   工作台
 *   用户与会员 ─ 用户管理 / 会员套餐 / 体验设置 / 兑换码
 *   短信管理   ─ 通道设置 / 短信模板 / 发送记录
 *   系统设置   ─ 首页设置 / 品牌与客服 / 协议管理 / 管理员与权限 / 操作日志 / 开发维护
 *
 * 旧「用户权益」「发放与补偿」入口移出侧栏但保留路由（前端按名单过滤），
 * 空分类（内容管理、基础设置）与旧短信配置直接停用。
 *
 * 用法：php think peiyin:menu-sync [--dry-run]
 */
class PeiyinMenuSync extends Command
{
    /** 一级分组：name, title, weigh, icon */
    private const GROUPS = [
        ['peiyin/group-member', '用户与会员', 90, 'el-icon-User'],
        ['sms', '短信管理', 80, 'el-icon-ChatLineRound'],
        ['peiyin/group-synth', '配音管理', 85, 'el-icon-Microphone'],
        ['peiyin/group-system', '系统设置', 70, 'el-icon-Setting'],
    ];

    /** 一级直接页面：name, title, path, component, weigh, icon */
    private const TOPS = [
        ['peiyin/dashboard', '工作台', 'peiyin/dashboard', '/src/views/backend/peiyin/console/index.vue', 100, 'el-icon-Odometer'],
    ];

    /** 二级菜单：name, title, path, component, group, weigh, icon */
    private const CHILDREN = [
        ['user/user', '用户管理', 'user/user', '/src/views/backend/user/user/index.vue', 'peiyin/group-member', 90, 'el-icon-User'],
        ['peiyin/plan', '会员套餐', 'peiyin/plan', '/src/views/backend/peiyin/console/index.vue', 'peiyin/group-member', 80, 'el-icon-Tickets'],
        ['peiyin/trial', '体验设置', 'peiyin/trial', '/src/views/backend/peiyin/console/index.vue', 'peiyin/group-member', 70, 'el-icon-MagicStick'],
        ['peiyin/campaign', '会员活动', 'peiyin/campaign', '/src/views/backend/peiyin/campaign/index.vue', 'peiyin/group-member', 85, 'el-icon-PriceTag'],
        ['peiyin/redeem', '兑换码', 'peiyin/redeem', '/src/views/backend/peiyin/console/index.vue', 'peiyin/group-member', 60, 'el-icon-Ticket'],
        ['peiyin/orders', '订单管理', 'peiyin/orders', '/src/views/backend/peiyin/orders/index.vue', 'peiyin/group-member', 50, 'el-icon-List'],
        ['peiyin/paySetting', '支付设置', 'peiyin/paySetting', '/src/views/backend/peiyin/paySetting/index.vue', 'peiyin/group-member', 45, 'el-icon-CreditCard'],

        ['sms/channel', '通道设置', 'sms/channel', '/src/views/backend/peiyin/sms/channel.vue', 'sms', 30, 'el-icon-Promotion'],
        ['sms/template', '短信模板', 'sms/template', '/src/views/backend/sms/template/index.vue', 'sms', 20, 'el-icon-Document'],
        ['sms/records', '发送记录', 'sms/records', '/src/views/backend/peiyin/sms/records.vue', 'sms', 10, 'el-icon-List'],

        ['peiyin/voice', '音色管理', 'peiyin/voice', '/src/views/backend/peiyin/voice/index.vue', 'peiyin/group-synth', 40, 'el-icon-Microphone'],
        ['peiyin/voiceTag', '音色标签', 'peiyin/voiceTag', '/src/views/backend/peiyin/voiceTag/index.vue', 'peiyin/group-synth', 35, 'el-icon-PriceTag'],
        ['peiyin/bgMusic', '背景音乐', 'peiyin/bgMusic', '/src/views/backend/peiyin/bgMusic/index.vue', 'peiyin/group-synth', 32, 'el-icon-Headset'],
        ['peiyin/sample', '配音示例', 'peiyin/sample', '/src/views/backend/peiyin/sample/index.vue', 'peiyin/group-synth', 31, 'el-icon-Document'],
        ['peiyin/synthAccount', '合成账号', 'peiyin/synthAccount', '/src/views/backend/peiyin/synthAccount/index.vue', 'peiyin/group-synth', 30, 'el-icon-Key'],
        ['peiyin/synthSetting', '合成设置', 'peiyin/synthSetting', '/src/views/backend/peiyin/synthSetting/index.vue', 'peiyin/group-synth', 20, 'el-icon-Setting'],
        ['peiyin/generationRecord', '生成记录', 'peiyin/generationRecord', '/src/views/backend/peiyin/generationRecord/index.vue', 'peiyin/group-synth', 10, 'el-icon-List'],

        ['peiyin/brand', '品牌与客服', 'peiyin/brand', '/src/views/backend/peiyin/brand/index.vue', 'peiyin/group-system', 50, 'el-icon-ChatDotRound'],
        ['peiyin/homeSet', '首页设置', 'peiyin/homeSet', '/src/views/backend/peiyin/homeSet/index.vue', 'peiyin/group-system', 45, 'el-icon-PictureRounded'],
        ['peiyin/worksNotice', '作品保存提示', 'peiyin/worksNotice', '/src/views/backend/peiyin/worksNotice/index.vue', 'peiyin/group-system', 44, 'el-icon-Timer'],
        ['peiyin/legal', '协议管理', 'peiyin/legal', '/src/views/backend/peiyin/console/index.vue', 'peiyin/group-system', 40, 'el-icon-Document'],
        ['auth/admin', '管理员与权限', 'auth/admin', '/src/views/backend/auth/admin/index.vue', 'peiyin/group-system', 30, 'el-icon-UserFilled'],
        ['auth/adminLog', '操作日志', 'auth/adminLog', '/src/views/backend/auth/adminLog/index.vue', 'peiyin/group-system', 20, 'el-icon-List'],
        ['peiyin/devtools', '开发维护', 'peiyin/devtools', '/src/views/backend/peiyin/devtools/index.vue', 'peiyin/group-system', 10, 'el-icon-Tools'],
    ];

    /** 保留路由、移出一级菜单（由前端侧栏过滤） */
    private const HIDDEN_FROM_MENU = ['peiyin/grants', 'peiyin/grant'];

    /** 停用：空分类与被合并的入口 */
    private const DISABLE = ['peiyin', 'peiyin/content', 'peiyin/settings', 'sms/config'];

    /** 按钮归属：前缀 => 菜单 name */
    private const BUTTON_MAP = [
        'peiyin/workbench/'  => 'peiyin/dashboard',
        'peiyin/trial/'      => 'peiyin/trial',
        'peiyin/plan/'       => 'peiyin/plan',
        'peiyin/grant/query' => 'peiyin/grants',
        'peiyin/grant/'      => 'peiyin/grant',
        'peiyin/redeem/'     => 'peiyin/redeem',
        'peiyin/homeSet/'    => 'peiyin/homeSet',
        'peiyin/voice/'      => 'peiyin/voice',
        'peiyin/voiceTag/'   => 'peiyin/voiceTag',
        'peiyin/bgMusic/'    => 'peiyin/bgMusic',
        'peiyin/sample/'     => 'peiyin/sample',
        'peiyin/worksNotice/' => 'peiyin/worksNotice',
        'peiyin/synthAccount/' => 'peiyin/synthAccount',
        'peiyin/synthSetting/' => 'peiyin/synthSetting',
        'peiyin/generationRecord/' => 'peiyin/generationRecord',
        'peiyin/legal/'      => 'peiyin/legal',
        'peiyin/smsChannel/' => 'sms/channel',
        'peiyin/smsRecords/' => 'sms/records',
        'peiyin/brand/'      => 'peiyin/brand',
        'peiyin/paySetting/' => 'peiyin/paySetting',
        'user/user/'         => 'user/user',
    ];

    /** 需要补的按钮：name => title */
    private const BUTTONS = [
        'peiyin/workbench/index'          => '查看工作台',
        // 财务数据单独一个权限点：没有它服务端不返回支付金额等字段，不是前端隐藏
        'peiyin/workbench/finance'        => '查看财务数据',
        'peiyin/devtools/index' => '查看开发维护',
        'peiyin/paySetting/index'         => '查看支付设置',
        'peiyin/paySetting/save'          => '保存支付配置',
        'peiyin/paySetting/purchase'      => '开关购买',
        'peiyin/paySetting/rotateSecret'  => '重置支付密钥',
        'peiyin/paySetting/check'         => '运行接入检查',
        'peiyin/voiceTag/index'     => '查看音色标签',
        'peiyin/voiceTag/save'      => '保存音色标签',
        'peiyin/voiceTag/status'    => '启用停用音色标签',
        'peiyin/voiceTag/delete'    => '删除音色标签',
        // 背景音乐：权限点与服务端动作一一对应，不做「一个 index 管全部」
        'peiyin/bgMusic/index'          => '查看背景音乐',
        'peiyin/bgMusic/saveCategory'   => '保存音乐分类',
        'peiyin/bgMusic/deleteCategory' => '删除音乐分类',
        'peiyin/bgMusic/upload'         => '上传背景音乐',
        'peiyin/bgMusic/save'           => '保存背景音乐',
        'peiyin/bgMusic/status'         => '启用停用背景音乐',
        'peiyin/bgMusic/delete'         => '删除背景音乐版本',
        'peiyin/bgMusic/saveConfig'     => '保存背景音乐设置',
        'peiyin/bgMusic/preview'        => '试听背景音乐',
        'peiyin/bgMusic/capability'     => '运行处理能力检查',
        'peiyin/bgMusic/uploads'        => '查看用户上传素材',
        // 配音示例：四个动作四个权限点，编辑与发布分开，避免「能改文案就能上线」
        'peiyin/sample/index'           => '查看配音示例',
        'peiyin/sample/save'            => '保存配音示例',
        'peiyin/sample/status'          => '发布下架配音示例',
        'peiyin/sample/delete'          => '删除配音示例',
        'peiyin/worksNotice/index'      => '查看作品保存提示',
        'peiyin/worksNotice/save'       => '保存作品保存提示',
    ];

    protected function configure(): void
    {
        $this->setName('peiyin:menu-sync')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只打印将要做的变更')
            ->setDescription('同步后台菜单结构（可重复执行）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $dry = (bool)$input->getOption('dry-run');
        $ids = [];

        $upsert = function (array $data, string $name, int $pid, string $type) use ($dry, &$ids, $output): string {
            $rule = Db::name('admin_rule')->where('name', $name)->find();
            $row  = array_merge($data, ['pid' => $pid, 'type' => $type, 'status' => 1, 'update_time' => time()]);

            if ($rule) {
                $ids[$name] = (int)$rule['id'];
                if (!$dry) {
                    Db::name('admin_rule')->where('id', $rule['id'])->update($row);
                }

                return 'updated';
            }
            if ($dry) {
                $ids[$name] = -1;
                $output->writeln('  + 将创建 ' . $name);

                return 'created';
            }
            $ids[$name] = (int)Db::name('admin_rule')->insertGetId(array_merge($row, [
                'name' => $name, 'menu_type' => 'tab', 'url' => '', 'extend' => 'none', 'remark' => '',
                'keepalive' => 1, 'create_time' => time(),
            ]));

            return 'created';
        };

        foreach (self::GROUPS as [$name, $title, $weigh, $icon]) {
            $upsert([
                'title' => $title, 'path' => $name, 'component' => '', 'icon' => $icon,
                'weigh' => $weigh, 'menu_type' => 'tab', 'keepalive' => 0,
            ], $name, 0, 'menu_dir');
        }

        foreach (self::TOPS as [$name, $title, $path, $component, $weigh, $icon]) {
            $upsert([
                'title' => $title, 'path' => $path, 'component' => $component, 'icon' => $icon, 'weigh' => $weigh,
            ], $name, 0, 'menu');
        }

        foreach (self::CHILDREN as [$name, $title, $path, $component, $group, $weigh, $icon]) {
            $pid = (int)($ids[$group] ?? 0);
            if ($pid === 0) {
                $pid = (int)Db::name('admin_rule')->where('name', $group)->value('id');
            }
            if ($pid <= 0) {
                // dry-run 下分组还没落库，先跳过但继续检查其余节点
                if ($dry) {
                    continue;
                }
                $output->writeln('<error>缺少分组 ' . $group . '</error>');

                return 1;
            }
            $upsert([
                'title' => $title, 'path' => $path, 'component' => $component, 'icon' => $icon, 'weigh' => $weigh,
            ], $name, $pid, 'menu');
        }

        foreach (self::HIDDEN_FROM_MENU as $name) {
            $rule = Db::name('admin_rule')->where('name', $name)->find();
            if ($rule && (int)$rule['pid'] !== 0) {
                if (!$dry) {
                    Db::name('admin_rule')->where('id', $rule['id'])->update(['pid' => 0, 'update_time' => time()]);
                }
                $output->writeln('  ~ 旧入口移出一级菜单：' . $name);
            }
        }

        foreach (self::DISABLE as $name) {
            $rule = Db::name('admin_rule')->where('name', $name)->find();
            if (!$rule) {
                continue;
            }
            if (!$dry) {
                Db::name('admin_rule')->where('id', $rule['id'])->update(['status' => 0, 'update_time' => time()]);
                Db::name('admin_rule')->where('pid', $rule['id'])->update(['status' => 0, 'update_time' => time()]);
            }
            $output->writeln('  - 停用 ' . $name);
        }

        $moved = 0;
        foreach (Db::name('admin_rule')->where('type', 'button')->select()->toArray() as $btn) {
            $target = null;
            foreach (self::BUTTON_MAP as $prefix => $menu) {
                if (str_starts_with((string)$btn['name'], $prefix)) {
                    $target = $menu;
                    break;
                }
            }
            if ($target && !empty($ids[$target]) && $ids[$target] > 0 && (int)$btn['pid'] !== $ids[$target]) {
                if (!$dry) {
                    Db::name('admin_rule')->where('id', $btn['id'])->update(['pid' => $ids[$target], 'update_time' => time()]);
                }
                $moved++;
            }
        }

        $added = 0;
        foreach (self::BUTTONS as $name => $title) {
            if (Db::name('admin_rule')->where('name', $name)->find()) {
                continue;
            }
            $menu = null;
            foreach (self::BUTTON_MAP as $prefix => $m) {
                if (str_starts_with($name, $prefix)) {
                    $menu = $m;
                    break;
                }
            }
            $pid = $menu && !empty($ids[$menu]) ? $ids[$menu] : 0;
            if ($pid <= 0) {
                continue;
            }
            if (!$dry) {
                Db::name('admin_rule')->insert([
                    'pid' => $pid, 'type' => 'button', 'title' => $title, 'name' => $name,
                    'path' => '', 'icon' => '', 'menu_type' => null, 'url' => '', 'component' => '',
                    'keepalive' => 0, 'extend' => 'none', 'remark' => '', 'weigh' => 0, 'status' => 1,
                    'create_time' => time(), 'update_time' => time(),
                ]);
            }
            $added++;
        }

        $output->writeln('');
        $output->writeln("按钮：改挂 {$moved}，新增 {$added}" . ($dry ? '（dry-run，未写库）' : ''));

        return 0;
    }
}
