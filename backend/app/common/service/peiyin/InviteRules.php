<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

/**
 * 邀请规则文案模板渲染（第三批 P0-1）
 *
 * 为什么要有这个类
 * ─────────────────────────────────────────────────────────────
 * 第二批 B 的 `rules` 是运营手填的纯文本，`saveConfig` 原样入库、
 * `publicConfig` 原样下发。于是「规则里写的天数」和「配置里实际生效的天数」
 * 是两套独立来源：运营改了 `char_expires_days` 却忘了改文案，
 * 前台就会自己跟自己打架。当时的处理是前端加正则修正并挂一条差异提示 ——
 * 那是过渡方案，既要前端猜、又把内部差异暴露给用户。
 *
 * 本类把这件事挪回服务端：模板里只允许写**命名变量**，
 * 最终文案由当前活动版本的配置快照渲染。运营改数值 → 文案自动跟着变，
 * 不存在漂移；用户看到的永远是服务端算出来的那一份。
 *
 * 设计边界（务必先读）
 * ─────────────────────────────────────────────────────────────
 * 1. **只替换白名单变量，不做全局数字替换**。
 *    任务书明确要求「不能简单替换所有出现的数字，因为可能误改日期、
 *    活动编号及其他正常文案」。所以这里只认 `{var}` 形式的占位符，
 *    花括号外的任何数字、日期、编号都原样保留。
 *
 * 2. **不追溯**。渲染发生在「读取时」而不是「写入时」——
 *    但已结算的奖励早已把数值快照写进 `peiyin_invite_reward`
 *    （days / characters / char_expires_days），那些是权益承诺，
 *    不受本类任何改动影响。历史 `rules` 原文也保持原样存档。
 *
 * 3. **未解析的占位符绝不外流**。若模板里有未知变量，
 *    渲染时替换成安全兜底文案而不是把 `{foo}` 原样吐给用户
 *    （任务书：「不允许普通运营人员通过手填规则绕过服务端奖励配置」
 *    以及「不得展示明显错误的奖励承诺」）。
 *
 * 4. **校验与渲染分离**。`validate()` 供发布前调用（返回错误清单，
 *    由后台拦住保存）；`render()` 供读取时调用（永不让坏模板打穿到前台）。
 */
class InviteRules
{
    /**
     * 允许的变量 → 配置字段映射。
     *
     * 变量名按现有字段规范（下划线），与 `peiyin_invite_config` 的列名一致，
     * 运营在后台看到的变量名与数据库字段同名，减少二次记忆成本。
     */
    public const VARS = [
        'reward_days'       => 'reward_days',
        'reward_chars'      => 'reward_characters',
        'package_keep_days' => 'package_keep_days',
        'daily_limit'       => 'daily_limit',
        'monthly_limit'     => 'monthly_limit',
        'attr_ttl_days'     => 'attr_ttl_days',
    ];

    /** 变量的中文说明，后台预览处展示，避免运营猜 */
    public const VAR_LABELS = [
        'reward_days'       => '每邀请 1 人获得体验礼包的使用期限（天）',
        'reward_chars'      => '每邀请 1 人获得体验礼包的配音字符数',
        'package_keep_days' => '礼包待启用保留期限（天，未使用多久后失效）',
        'daily_limit'       => '每日最多计入的邀请人数',
        'monthly_limit'     => '每月最多计入的邀请人数',
        'attr_ttl_days'     => '邀请归属的有效期（天）',
    ];

    /**
     * 默认规则模板。
     *
     * ⚠️ 保留旧文案的结构与语气，只把硬编码数字换成变量 ——
     * 这样历史用户看到的规则不会因为升级模板而变成另一套说法
     *（任务书：「历史规则版本保持原样存档」）。
     *
     * 收口任务二：第一条改为统一口径「好友通过你的专属链接首次注册并完成验证，
     * 符合活动规则即可获得邀请奖励。部分邀请可能需要审核」，并显式提示审核可能。
     */
    public const DEFAULT_TEMPLATE = "1. 好友通过你的专属链接首次注册并完成验证，符合活动规则即可获得邀请奖励。部分邀请可能需要审核。\n"
        . "2. 仅首次注册的新用户有效，已有账号不重复计算。\n"
        . "3. 每位好友只能归属一位邀请人，成功后不可更改。\n"
        . "4. 每成功邀请 1 位有效新用户，获得一份 {reward_days} 天体验礼包，含 {reward_chars} 字符。礼包天数或字符任一用尽即结束。\n"
        . "5. 礼包领取后 {package_keep_days} 天内不使用将自动失效；首次使用后开始计算 {reward_days} 天使用期限。\n"
        . "6. 每日最多计 {daily_limit} 人，每月最多计 {monthly_limit} 人。\n"
        . "7. 系统会识别异常注册，异常邀请不予发放。\n"
        . "8. 奖励不可兑换现金，不可转让。";

    /** 占位符形态：{小写字母/数字/下划线}，前后允许有空格（运营常写成 { reward_days }） */
    private const PLACEHOLDER_RE = '/\{\s*([a-z][a-z0-9_]*)\s*\}/i';

    /**
     * 渲染最终文案。
     *
     * 无法识别的占位符替换为「-」而不是原样输出：
     * 用户看到 `{foo}` 会以为是系统坏了；看到 `-` 至少知道那处没填。
     * 同时这种模板根本不该被保存（见 validate），所以正常不会走到这里。
     */
    public static function render(string $template, array $cfg): string
    {
        $template = trim($template);
        if ($template === '') {
            // 运营清空了规则：用默认模板兜底，不留空白弹层
            $template = self::DEFAULT_TEMPLATE;
        }

        $out = preg_replace_callback(self::PLACEHOLDER_RE, static function (array $m) use ($cfg) {
            $key = strtolower($m[1]);
            if (!isset(self::VARS[$key])) {
                return '-';
            }
            $field = self::VARS[$key];
            return (string)(int)($cfg[$field] ?? 0);
        }, $template);

        return $out === null ? $template : $out;
    }

    /**
     * 发布前校验。返回空数组表示通过。
     *
     * 检查三类问题（对应任务书第二节第 5 条）：
     *   1. 未知变量 —— 运营写错变量名，发布后那段会变成 `-`
     *   2. 残留占位符 —— 花括号不成对等畸形写法
     *   3. 矛盾的奖励数字 —— 文案里**写死**的数字与配置字段对不上
     *      （这正是第二批 B 前端正则修正要兜的那种情况，现在从源头拦）
     *
     * @return array<int,string> 错误说明，可直接展示给运营
     */
    public static function validate(string $template, array $cfg): array
    {
        $errs = [];
        $template = trim($template);

        if ($template === '') {
            // 允许留空（会用默认模板），不算错误
            return [];
        }

        // 1. 未知变量
        if (preg_match_all(self::PLACEHOLDER_RE, $template, $mm)) {
            foreach (array_unique(array_map('strtolower', $mm[1])) as $key) {
                if (!isset(self::VARS[$key])) {
                    // ⚠️ 不能用 "{$key}" 或 "${key}" 这种写法：双引号里
                    // `{${key}}` 会被 PHP 当成「变量变量」解析，抛
                    // Undefined constant（实测踩过）。一律用拼接。
                    $errs[] = '规则里出现了未知变量 {' . $key . '}，可用变量：'
                        . implode('、', array_keys(self::VARS));
                }
            }
        }

        // 2. 畸形占位符（花括号不配对）
        $open  = substr_count($template, '{');
        $close = substr_count($template, '}');
        if ($open !== $close) {
            $errs[] = '规则里的花括号不配对，请检查是否有未闭合的变量';
        }
        // 把合法占位符先抹掉，再看还有没有残留花括号
        $stripped = preg_replace(self::PLACEHOLDER_RE, '', $template) ?? $template;
        if (str_contains($stripped, '{') || str_contains($stripped, '}')) {
            $errs[] = '规则里存在无法识别的花括号内容，变量写法应为 {reward_days} 这种形式';
        }

        // 3. 写死的数字与配置矛盾
        //    ⚠️ 必须先把占位符抹掉再扫描，否则 `{reward_days}` 会被当成数字？不会，
        //    但抹掉能避免把变量名里的下划线数字误读，也更清晰。
        $plain = preg_replace(self::PLACEHOLDER_RE, '§', $template) ?? $template;

        /*
         * ⚠️ 顺序很关键：必须先匹配「保留期限 N 天」再匹配「N 天」「N 字符」。
         *
         * V1.1 礼包模型后，规则里的天数有两类：
         *   - 礼包使用期限（{reward_days} 天体验礼包）
         *   - 待启用保留期限（{package_keep_days} 天不使用失效）
         * 两者都是「N 天」，但分属不同配置字段，不能用一个「N 天会员」正则去套。
         * 先摘掉「保留期限」整句，再匹配「使用期限」与「字符数」。
         */
        $noKeep = preg_replace('/保留期限\s*\d+\s*天/u', '§保留§', $plain) ?? $plain;

        $rules = [
            'package_keep_days' => [$plain, '/保留期限\s*(\d+)\s*天/u', '礼包待启用保留期限'],
            'reward_days'       => [$plain, '/(\d+)\s*天\s*(?:体验)?礼包/u', '礼包使用期限'],
            // 在「摘掉保留期限」的文本上匹配字符数，避免把保留天数误当字符数
            'reward_chars'      => [$noKeep, '/(\d[\d,]*)\s*(?:个)?\s*字符/u', '礼包字符数'],
            'daily_limit'       => [$plain, '/每日最多[^0-9]{0,4}(\d+)\s*人/u', '每日上限'],
            'monthly_limit'     => [$plain, '/每月最多[^0-9]{0,4}(\d+)\s*人/u', '每月上限'],
        ];
        foreach ($rules as $varName => [$hay, $re, $label]) {
            if (preg_match_all($re, $hay, $hits)) {
                /*
                 * ⚠️ 必须经 VARS 映射后再取配置值，不能直接 $cfg[$varName]。
                 * 变量名和列名并不总相同：变量是 `reward_chars`，
                 * 列是 `reward_characters`。直接用变量名查 $cfg 恒得 0，
                 * 于是「配置 1000、文案 1000」也会被判成「0 不一致」——
                 * 这个 bug 在测试里表现为「一致时仍报错」，很容易被当成测试写错。
                 */
                $col  = self::VARS[$varName] ?? $varName;
                $want = (int)($cfg[$col] ?? 0);
                foreach ($hits[1] as $got) {
                    $gotNum = (int)str_replace(',', '', (string)$got);
                    if ($gotNum !== $want) {
                        $errs[] = sprintf(
                            '规则里写死的「%s」是 %d，与当前配置的 %d 不一致；请改用变量 {%s}',
                            $label, $gotNum, $want, $varName
                        );
                    }
                }
            }
        }

        return array_values(array_unique($errs));
    }

    /**
     * 预览：渲染 + 附带每个变量的实际取值，供后台「可视化规则预览」展示。
     */
    public static function preview(string $template, array $cfg): array
    {
        $tpl = trim($template) === '' ? self::DEFAULT_TEMPLATE : trim($template);
        $vars = [];
        foreach (self::VARS as $name => $field) {
            $vars[] = [
                'key'   => '{' . $name . '}',
                'label' => self::VAR_LABELS[$name],
                'value' => (string)(int)($cfg[$field] ?? 0),
            ];
        }
        return [
            'template' => $tpl,
            'rendered' => self::render($tpl, $cfg),
            'vars'     => $vars,
            'errors'   => self::validate($tpl, $cfg),
        ];
    }

    /**
     * 把一条「历史纯文本规则」升级为模板。
     *
     * 用途：迁移存量版本与后台「一键把当前文案转为模板」。
     * 只替换**能明确对应到配置字段且数值恰好相等**的数字，
     * 不做模糊替换 —— 宁可少换（运营可手工补），也不误改日期/编号。
     *
     * 返回 [新模板, 替换说明数组]
     */
    public static function toTemplate(string $rules, array $cfg): array
    {
        $notes = [];
        $out   = $rules;

        $map = [
            'package_keep_days' => ['/保留期限\s*' . preg_quote((string)(int)($cfg['package_keep_days'] ?? 30), '/') . '\s*天/u',
                                    '保留期限 {package_keep_days} 天', '礼包待启用保留期限'],
            'reward_days'       => ['/' . preg_quote((string)(int)($cfg['reward_days'] ?? 0), '/') . '\s*天\s*(?:体验)?礼包/u',
                                    '{reward_days} 天体验礼包', '礼包使用期限'],
            'reward_chars'      => ['/' . preg_quote((string)(int)($cfg['reward_characters'] ?? 0), '/') . '\s*字符/u',
                                    '{reward_chars} 字符', '礼包字符数'],
            'daily_limit'       => ['/每日最多[^0-9]{0,4}' . preg_quote((string)(int)($cfg['daily_limit'] ?? 0), '/') . '\s*人/u',
                                    '每日最多 {daily_limit} 人', '每日上限'],
            'monthly_limit'     => ['/每月最多[^0-9]{0,4}' . preg_quote((string)(int)($cfg['monthly_limit'] ?? 0), '/') . '\s*人/u',
                                    '每月最多 {monthly_limit} 人', '每月上限'],
        ];

        foreach ($map as $field => [$re, $repl, $label]) {
            $new = preg_replace($re, $repl, $out, -1, $cnt);
            if ($new !== null && $cnt > 0) {
                $out = $new;
                $notes[] = $label . ' 已转为 {' . $field . '}';
            }
        }

        return [$out, $notes];
    }
}
