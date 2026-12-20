<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

/**
 * 合成设置：单次字符上限、参数默认值、每项是否可调与范围、并发任务上限。
 *
 * 存在 peiyin_setting（key_name/value），worker 与接口每次读 DB，改完下一单即生效。
 * 口径：前台展示、服务端校验都用这里的同一份配置；范围还要与具体音色的能力取交集。
 */
class SynthSettings
{
    public const MAX_CHARS   = 'synth.max_chars';
    public const DEFAULTS    = 'synth.defaults';
    public const LIMITS      = 'synth.limits';
    public const MAX_RUNNING = 'synth.max_running';

    /** 供应商与官方参数允许的硬边界（设置不能超出这里） */
    public const HARD = [
        'speed'  => ['min' => 0.5, 'max' => 2.0, 'step' => 0.1],
        'volume' => ['min' => 0.5, 'max' => 2.0, 'step' => 0.1],
        'pitch'  => ['min' => -12, 'max' => 12, 'step' => 1],
    ];

    public static function get(): array
    {
        $defaults = self::json(Membership::setting(self::DEFAULTS, ''), ['speed' => 1.0, 'volume' => 1.0, 'pitch' => 0]);
        $limits   = self::json(Membership::setting(self::LIMITS, ''), []);

        $out = [
            'maxChars'    => max(50, min(20000, (int)Membership::setting(self::MAX_CHARS, '2000'))),
            'maxRunning'  => max(1, min(10, (int)Membership::setting(self::MAX_RUNNING, '1'))),
            'defaults'    => $defaults,
            'limits'      => [],
        ];
        foreach (self::HARD as $k => $hard) {
            $row = (array)($limits[$k] ?? []);
            $out['limits'][$k] = [
                'enabled' => (bool)($row['enabled'] ?? true),
                'min'     => (float)($row['min'] ?? $hard['min']),
                'max'     => (float)($row['max'] ?? $hard['max']),
                'step'    => (float)($row['step'] ?? $hard['step']),
            ];
        }
        return $out;
    }

    public static function save(array $in, int $adminId): array
    {
        $maxChars   = (int)($in['maxChars'] ?? 2000);
        $maxRunning = (int)($in['maxRunning'] ?? 1);
        if ($maxChars < 50 || $maxChars > 20000) {
            throw new PeiyinException('PARAM_INVALID', '单次字符上限需在 50 到 20000 之间', 400);
        }
        if ($maxRunning < 1 || $maxRunning > 10) {
            throw new PeiyinException('PARAM_INVALID', '同时进行任务上限需在 1 到 10 之间', 400);
        }

        $limits = [];
        foreach (self::HARD as $k => $hard) {
            $row     = (array)($in['limits'][$k] ?? []);
            $enabled = (bool)($row['enabled'] ?? false);
            $min     = (float)($row['min'] ?? $hard['min']);
            $max     = (float)($row['max'] ?? $hard['max']);
            $step    = (float)($row['step'] ?? $hard['step']);

            if ($min < $hard['min'] || $max > $hard['max'] || $min >= $max) {
                throw new PeiyinException('PARAM_INVALID', '参数范围需落在 ' . $hard['min'] . ' 到 ' . $hard['max'] . ' 之间，且下限小于上限', 400);
            }
            if ($step <= 0 || $step > ($max - $min)) {
                throw new PeiyinException('PARAM_INVALID', '步长需大于 0 且不超过范围', 400);
            }
            $limits[$k] = ['enabled' => $enabled, 'min' => $min, 'max' => $max, 'step' => $step];
        }

        $defaults = [];
        foreach (self::HARD as $k => $hard) {
            $val = (float)($in['defaults'][$k] ?? 0);
            $lim = $limits[$k];
            if ($val < $lim['min'] || $val > $lim['max']) {
                throw new PeiyinException('PARAM_INVALID', '默认值需落在允许范围内', 400);
            }
            $defaults[$k] = $val;
        }

        Membership::putSetting(self::MAX_CHARS, (string)$maxChars, '单次最大字符数');
        Membership::putSetting(self::MAX_RUNNING, (string)$maxRunning, '每用户同时进行中的任务上限');
        Membership::putSetting(self::DEFAULTS, json_encode($defaults, JSON_UNESCAPED_UNICODE), '语速/音量/音调默认值');
        Membership::putSetting(self::LIMITS, json_encode($limits, JSON_UNESCAPED_UNICODE), '每项是否可调与允许范围');

        Grants::logAdmin($adminId, 'save_synth_settings', 0, 0, [], '保存合成设置');
        return self::get();
    }

    /**
     * 某个音色最终生效的参数能力：全局开关 ∩ 音色能力。
     * 前台展示与 Tasks 校验都用它，避免两边口径不一致。
     */
    public static function capabilitiesFor(array $voice): array
    {
        $cfg  = self::get();
        $caps = (array)($voice['capabilities'] ?? []);
        $out  = [];
        foreach (self::HARD as $k => $hard) {
            $voiceOk = (bool)($caps[$k] ?? false);
            $lim     = $cfg['limits'][$k];
            $out[$k] = [
                'enabled' => $voiceOk && $lim['enabled'],
                'min'     => $lim['min'],
                'max'     => $lim['max'],
                'step'    => $lim['step'],
            ];
        }
        return $out;
    }

    private static function json(string $raw, array $fallback): array
    {
        if ($raw === '') {
            return $fallback;
        }
        $v = json_decode($raw, true);
        return is_array($v) ? $v : $fallback;
    }
}
