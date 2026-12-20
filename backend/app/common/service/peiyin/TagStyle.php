<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

/**
 * 标签样式：图标白名单 + HEX 颜色校验 + WCAG 对比度。
 *
 * 为什么这些校验必须放在服务端，而不是只在后台前端做：
 *   后台前端只是「操作入口」，不是「安全边界」。任何绕过界面的直接请求
 *   （改包、重放、脚本）都必须被同一套规则拦住。颜色最终会进 CSS，
 *   一旦允许「任意样式字符串」，就等于把样式注入的口子打开了。
 *
 * 本类只做纯计算与校验，不碰数据库、不抛业务异常给前端以外的地方，
 * 便于单测与被后台预览接口复用。
 */
class TagStyle
{
    /**
     * 预置图标白名单：key => 中文名（用于后台图标选择器展示）。
     *
     * ⚠️ 这里是**唯一的**图标键集合：前端渲染、后台选择器、构建期资源校验
     * 都必须以它为准。新增图标要三处同步：本表、src/static/icons/svg/<key>.svg、
     * src/static/icons/<key>.png（小程序用）。
     */
    public const ICONS = [
        'star'           => '推荐',
        'mic'            => '声音',
        'user-round'     => '人声属性',
        'audio-lines'    => '声音表现',
        'volume-2'       => '音量响亮',
        'book-open'      => '故事旁白',
        'megaphone'      => '宣传推广',
        'graduation-cap' => '知识解说',
        'radio'          => '广播',
        'sparkles'       => '特色声音',
        'headphones'     => '试听',
        'badge-check'    => '精选',
    ];

    /**
     * 推荐配色：语义分组，供后台「一键套用」。
     * 这些是**可选预设**，不是绑定关系 —— 运营可以自由改任意 HEX。
     */
    public const PRESETS = [
        'recommend' => ['label' => '推荐',     'bg' => '#FFF3CC', 'text' => '#805800'],
        'voice'     => ['label' => '声音属性', 'bg' => '#EAF2FF', 'text' => '#355A91'],
        'style'     => ['label' => '风格特征', 'bg' => '#E7F5EC', 'text' => '#286847'],
        'story'     => ['label' => '故事旁白', 'bg' => '#F3EDFF', 'text' => '#654B91'],
        'promo'     => ['label' => '宣传推广', 'bg' => '#FCECF1', 'text' => '#8B4162'],
        'default'   => ['label' => '默认',     'bg' => '#F5F6F5', 'text' => '#555B55'],
    ];

    /** 内置默认：当标签没有配置颜色（老数据）时用它，保证显示效果不突变 */
    public const DEFAULT_BG   = '#F5F6F5';
    public const DEFAULT_TEXT = '#555B55';

    /** 音色简介的默认文字色：与 H5 卡片既有次级文字色一致，避免升级后视觉跳变 */
    public const DEFAULT_INTRO = '#8A8578';

    /** 标签文字是小字号，按 WCAG AA 正文标准要求 4.5:1 */
    public const MIN_CONTRAST = 4.5;

    /**
     * 校验并规整图标 key。
     * 空串合法（= 不显示图标，纯文字标签）；未知 key 一律拒绝，不静默降级成别的图标。
     */
    public static function normalizeIcon(mixed $raw): string
    {
        $key = strtolower(trim((string)$raw));
        if ($key === '') {
            return '';
        }
        if (!isset(self::ICONS[$key])) {
            throw new PeiyinException(
                'TAG_ICON_INVALID',
                '不支持的图标：' . mb_substr($key, 0, 20) . '（只能从预置图标库里选）',
                400
            );
        }
        return $key;
    }

    /**
     * 校验并规整 HEX 颜色。
     *
     * 只接受 #RRGGBB 与 #RGB 两种写法（后者展开为前者），统一大写存储。
     * 空串合法（= 用默认色）。
     *
     * 为什么不用「正则匹配一下就算了」：颜色会直接拼进 CSS，
     * 必须确保输出字符集只有 [0-9A-F#]，任何其它字符都进不来，
     * 这样即使将来有人把值拼接到 style 字符串里也不存在注入面。
     */
    public static function normalizeColor(mixed $raw, string $fieldLabel = '颜色'): string
    {
        $v = trim((string)$raw);
        if ($v === '') {
            return '';
        }
        // 兼容漏写 # 的输入（运营常见手误），但**存储一律带 #**
        if ($v[0] !== '#') {
            $v = '#' . $v;
        }
        if (preg_match('/^#([0-9A-Fa-f]{3})$/', $v, $m)) {
            // #abc -> #AABBCC
            $c = strtoupper($m[1]);
            return '#' . $c[0] . $c[0] . $c[1] . $c[1] . $c[2] . $c[2];
        }
        if (preg_match('/^#([0-9A-Fa-f]{6})$/', $v, $m)) {
            return '#' . strtoupper($m[1]);
        }
        throw new PeiyinException(
            'TAG_COLOR_INVALID',
            $fieldLabel . '格式不正确，请填写 #RRGGBB 形式的色值（如 #FFF3CC）',
            400
        );
    }

    /**
     * #RRGGBB -> [r, g, b]（0-255）
     * 调用前已由 normalizeColor 保证格式，这里只做换算。
     */
    public static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [
            (int)hexdec(substr($hex, 0, 2)),
            (int)hexdec(substr($hex, 2, 2)),
            (int)hexdec(substr($hex, 4, 2)),
        ];
    }

    /**
     * 相对亮度（WCAG 2.x 定义）。
     * 先对每个通道做 sRGB 线性化，再加权求和。不能直接用 (r+g+b)/3，
     * 那样算出的对比度与真实视觉差异很大（尤其是蓝紫色）。
     */
    public static function luminance(string $hex): float
    {
        $ch = [];
        foreach (self::rgb($hex) as $c) {
            $s = $c / 255;
            $ch[] = $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        }
        return 0.2126 * $ch[0] + 0.7152 * $ch[1] + 0.0722 * $ch[2];
    }

    /** 对比度（1~21），WCAG 标准算法：(L1+0.05)/(L2+0.05) */
    public static function contrast(string $bg, string $text): float
    {
        $l1 = self::luminance($bg);
        $l2 = self::luminance($text);
        $hi = max($l1, $l2);
        $lo = min($l1, $l2);
        return round(($hi + 0.05) / ($lo + 0.05), 2);
    }

    /**
     * 校验一组配色是否可读。
     *
     * @param bool $strict true=不合格直接抛异常（保存时用，阻止发布）
     *                    false=只返回结果（预览时用，给提示但不阻塞）
     * @return array{ok:bool,contrast:float,min:float,suggestion:?array}
     */
    public static function checkPair(string $bg, string $text, bool $strict = true): array
    {
        $bg   = $bg === '' ? self::DEFAULT_BG : $bg;
        $text = $text === '' ? self::DEFAULT_TEXT : $text;

        $ratio = self::contrast($bg, $text);
        $ok    = $ratio >= self::MIN_CONTRAST;

        if ($ok) {
            return ['ok' => true, 'contrast' => $ratio, 'min' => self::MIN_CONTRAST, 'suggestion' => null];
        }

        // 不合格时给一个可用的建议色，而不是只说「不行」。
        // 策略：保持背景不变，把文字色往黑或白推，取第一个达标的。
        $suggestion = ['text' => self::readableTextOn($bg)];

        if ($strict) {
            throw new PeiyinException(
                'TAG_CONTRAST_LOW',
                sprintf(
                    '文字与背景对比度只有 %.2f:1，小字号标签至少需要 %.1f:1。建议文字色改为 %s',
                    $ratio,
                    self::MIN_CONTRAST,
                    $suggestion['text']
                ),
                400,
                '',
                ['contrast' => $ratio, 'suggestion' => $suggestion]
            );
        }

        return ['ok' => false, 'contrast' => $ratio, 'min' => self::MIN_CONTRAST, 'suggestion' => $suggestion];
    }

    /**
     * 在给定背景上挑一个可读的文字色。
     * 优先复用「预设配色里同色系」的深色，实在不行退回纯黑/纯白。
     */
    public static function readableTextOn(string $bg): string
    {
        // 先看预设里有没有现成的同背景组合（视觉上更协调）
        foreach (self::PRESETS as $p) {
            if (strcasecmp($p['bg'], $bg) === 0 && self::contrast($bg, $p['text']) >= self::MIN_CONTRAST) {
                return $p['text'];
            }
        }
        // 背景偏亮 -> 深色字；偏暗 -> 白字。用亮度 0.5 附近的经验阈值。
        return self::luminance($bg) > 0.18 ? '#24251D' : '#FFFFFF';
    }

    /**
     * 后台图标选择器数据：key + 中文名 + 所属分组。
     * 前端据此渲染缩略图（缩略图由前端按 key 查本地白名单，不依赖本接口返回 SVG）。
     */
    public static function iconOptions(): array
    {
        $out = [];
        foreach (self::ICONS as $key => $label) {
            $out[] = ['key' => $key, 'label' => $label];
        }
        return $out;
    }

    /** 后台配色预设列表（带对比度，方便前端直接标注是否合格） */
    public static function presetOptions(): array
    {
        $out = [];
        foreach (self::PRESETS as $key => $p) {
            $out[] = [
                'key'      => $key,
                'label'    => $p['label'],
                'bg'       => $p['bg'],
                'text'     => $p['text'],
                'contrast' => self::contrast($p['bg'], $p['text']),
            ];
        }
        return $out;
    }

    /**
     * 把一行标签数据整理成前端可直接用的样式结构。
     *
     * 容错是本方法的重点：颜色非法或图标未知时**不抛异常**，
     * 因为这是读取既有数据（可能来自更早版本或人工改库），
     * 不能因为一行脏数据就让整个音色列表 500。
     */
    public static function toPublic(array $tag): array
    {
        $bg   = self::safeColor((string)($tag['bg_color'] ?? ''), self::DEFAULT_BG);
        $text = self::safeColor((string)($tag['text_color'] ?? ''), self::DEFAULT_TEXT);
        $icon = strtolower(trim((string)($tag['icon_key'] ?? '')));
        if (!isset(self::ICONS[$icon])) {
            $icon = '';   // 未知 key -> 纯文字标签，不显示破图
        }

        return [
            'id'       => (string)($tag['id'] ?? ''),
            'name'     => (string)($tag['name'] ?? ''),
            'iconKey'  => $icon,
            'bgColor'  => $bg,
            'textColor'=> $text,
        ];
    }

    /** 读取出错时不抛异常，回落到默认值 */
    private static function safeColor(string $raw, string $fallback): string
    {
        try {
            $c = self::normalizeColor($raw);
            return $c === '' ? $fallback : $c;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }
}
