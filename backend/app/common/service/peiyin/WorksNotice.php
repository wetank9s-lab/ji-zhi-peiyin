<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;

/**
 * 作品页保存提示（后台可配置的文案条）。
 *
 * ⚠️ 这个类只负责「说一句话」，绝不参与「真的保存几天」。
 *
 * 为什么要把这条界线划死：
 * 真实保存期限来自 `peiyin.public.retentionDays`（配置文件），它被
 * - 作品过期判定（Work.expiresAt）
 * - COS 对象有效期
 * - 清理任务（PeiyinCleanup）
 * 三处共同使用。如果让运营在后台改一句「保存 90 天」就把 retentionDays 一起改了，
 * 那用户会看到「保存 90 天」，但对象在第 30 天就被清理——这是最坏的一类错误：
 * 界面承诺了系统做不到的事，而且事后无法追溯是谁改的。
 *
 * 所以这里的规则是：
 * 1) 文案里允许出现 `{retention_days}` 占位符，渲染时替换成**真实**的 retentionDays；
 * 2) 后台文案编辑器里也明确提示「这里改的是说法，不是期限」，并把真实期限显示出来；
 * 3) 文案里如果写死了与真实期限冲突的天数，服务端不拦截（拦不住自然语言），
 *    但后台表单会把真实值摆在同一屏，让运营自己看见矛盾。
 */
class WorksNotice
{
    public const KEY_ENABLED = 'works.notice_enabled';
    public const KEY_TEXT    = 'works.notice_text';
    public const KEY_ICON    = 'works.notice_icon';

    /** 占位符：渲染时替换成真实保存天数 */
    public const PLACEHOLDER = '{retention_days}';

    /**
     * 默认文案。
     *
     * 与旧写死文案的区别：
     * - 旧：「作品保存30天，请及时下载。播放和下载不再扣字数。」
     *   「30」是硬编码，一旦 retentionDays 调整，页面就开始撒谎；
     * - 新：用占位符，句子结构不变（用户已经熟悉），只说真话。
     * 分号代替句号，让「保存」与「不扣字数」两个不同性质的信息在同一行里可读。
     */
    public const DEFAULT_TEXT = '作品保存 {retention_days} 天，请及时下载；播放、下载不消耗字符。';

    /** 允许的图标 Key（与前端 BoxIcon 资源一致，详见 Samples::ICON_KEYS 的说明） */
    public const ICON_KEYS = [
        'clock-3'    => '时钟',
        'circle-alert' => '提醒',
        'shield-check' => '盾牌',
        'download'   => '下载',
        'file-text'  => '文档',
    ];

    public const MAX_LENGTH = 120;

    /** 真实保存天数：唯一来源，只读 */
    public static function retentionDays(): int
    {
        return max(1, (int)Config::get('peiyin.public.retentionDays', 30));
    }

    /** 后台表单视图 */
    public static function adminView(): array
    {
        $icons = [];
        foreach (self::ICON_KEYS as $k => $label) {
            $icons[] = ['value' => $k, 'label' => $label];
        }

        return [
            'enabled'       => Membership::setting(self::KEY_ENABLED, '1') === '1',
            'text'          => (string)Membership::setting(self::KEY_TEXT, self::DEFAULT_TEXT),
            'icon'          => self::icon((string)Membership::setting(self::KEY_ICON, 'clock-3')),
            'retentionDays' => self::retentionDays(),
            'placeholder'   => self::PLACEHOLDER,
            'defaultText'   => self::DEFAULT_TEXT,
            'maxLength'     => self::MAX_LENGTH,
            'icons'         => $icons,
            // 后台直接给出渲染后的样子，避免运营在「配置」与「效果」之间来回猜
            'preview'       => self::render(
                (string)Membership::setting(self::KEY_TEXT, self::DEFAULT_TEXT),
                self::retentionDays()
            ),
        ];
    }

    /** 保存（只接受白名单字段） */
    public static function save(array $in): array
    {
        if (array_key_exists('enabled', $in)) {
            Membership::putSetting(self::KEY_ENABLED, $in['enabled'] ? '1' : '0');
        }
        if (array_key_exists('text', $in)) {
            $text = str_replace(["\r\n", "\r"], "\n", (string)$in['text']);
            $text = trim($text);
            if (mb_strlen($text) > self::MAX_LENGTH) {
                throw new PeiyinException('PARAM_INVALID', '提示文案最多 ' . self::MAX_LENGTH . ' 个字', 400);
            }
            Membership::putSetting(self::KEY_TEXT, $text);
        }
        if (array_key_exists('icon', $in)) {
            Membership::putSetting(self::KEY_ICON, self::icon((string)$in['icon']));
        }

        return self::adminView();
    }

    /**
     * 前台视图。关闭时不返回内容（前端据此整块不渲染），返回 null 而不是空字符串——
     * 空字符串会让前端渲染一条只有图标的白条，看起来像加载失败。
     */
    public static function publicView(): ?array
    {
        if (Membership::setting(self::KEY_ENABLED, '1') !== '1') {
            return null;
        }
        $text = self::render(
            (string)Membership::setting(self::KEY_TEXT, self::DEFAULT_TEXT),
            self::retentionDays()
        );
        if ($text === '') {
            return null;
        }

        return [
            'text'          => $text,
            'icon'          => self::icon((string)Membership::setting(self::KEY_ICON, 'clock-3')),
            'retentionDays' => self::retentionDays(),
        ];
    }

    /**
     * 占位符替换。
     *
     * 纯函数：给定文案与天数，算出最终字符串，方便把三种情况单独验证
     * （有占位符 / 无占位符 / 占位符出现多次）。
     * 不做任何 HTML 处理——前台按纯文本渲染，这里也不需要转义。
     */
    public static function render(string $text, int $days): string
    {
        $t = trim($text);
        if ($t === '') {
            return '';
        }

        return str_replace(self::PLACEHOLDER, (string)max(1, $days), $t);
    }

    /** 图标 Key 归一：未知值回落时钟（这条提示天生与「时间」有关） */
    public static function icon(string $key): string
    {
        $key = trim($key);

        return isset(self::ICON_KEYS[$key]) ? $key : 'clock-3';
    }
}
