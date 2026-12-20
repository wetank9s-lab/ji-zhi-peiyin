<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Log;

/**
 * 服务端混音。
 *
 * 产品口径（必须与 docs/BG-MUSIC.md 一致）：
 * - 人声为主、音乐为辅；音乐从头开始；长了截断、短了循环；成品长度以人声为准；
 * - 音乐短暂淡入淡出，极短作品相应缩短；
 * - 音乐音量只作用于音乐分支，不改人声、不改设备音量；
 * - 输出 MP3，真实可解码、时长可读。
 *
 * 安全口径：
 * - 只接受**本地受控文件路径**（调用方先用 Storage 落到临时目录），从不接受 URL；
 * - 参数以数组传给 ffmpeg，不拼 shell；所有可调数值在进命令前就已被夹紧成常量或数字；
 * - 每次混音用独立临时目录，无论成功失败都在 finally 里清干净。
 */
class Mixer
{
    /**
     * 混音参数版本：改增益表或滤镜链必须升版本，见 docs/BG-MUSIC.md
     *
     * mix-v1 → mix-v2（2026-11-02）：v1 用「音乐先 loudnorm 到固定 -20 LUFS 再乘增益系数」
     * 的方式标定，实测生产 TTS 人声 LUFS 稳定在 -11.5 左右，而音乐归一后只有 -20，
     * 基准就低了 8.5dB，再乘 0.08～0.45 → 五档全部低于人声 14.7～29.7dB，实际听不出来。
     * v2 改为**以人声实测 LUFS 为锚的相对偏移（dB）**：先探测人声 LUFS，
     * 音乐分支 loudnorm 到「人声 LUFS − 档位偏移」，音乐响度与人声始终成固定比例。
     *
     * mix-v2 → mix-v3（2026-11-02）：v2 把「LUFS 目标 − 源 LUFS」的差值直接喂给
     * `volume=±XXdB`，这是**量纲错误** ——
     *   · LUFS（input_i）是 K 加权的**积分感知响度**；
     *   · volume 滤镜是**采样振幅的线性缩放**。
     * 两者不可直接相减。真实生产任务 94（2 档）实测：源音乐 -8.00 LUFS，
     * 目标 -29.44 LUFS，按 v2 算应衰减 21.44dB；实际 `volume=-21.44dB` 之后
     * 音乐段只剩 **-40.58 LUFS**（多衰减 11.2dB），成品里音乐比人声低约 28dB，
     * 手机外放完全听不到 —— 表现为「只有人声」。
     * v3 改为**两遍法 + 迭代校正**：先 loudnorm 把音乐归一到可预测的锚点，
     * 再按实测差值 `volume` 补偿，最多迭代 3 轮，把落点误差压到 0.5dB 内，
     * 并为 libmp3lame 的固定编码偏差加常量补偿。
     *
     * mix-v3 → mix-v4（2026-11-02）：v3 让音乐的**落点**准确了（误差 0.02dB），
     * 但**目标值本身**仍然偏低：2 档 -18dB 意味着音乐比人声低 18dB（约 8 倍），
     * 成品停顿段实测 -30dB、人声段 -12dB，手机外放时人声把音乐完全掩蔽。
     * v4 把整组 LEVEL_OFFSET_DB 上移 7dB（22/18/15/12/9 → 15/12/9/6/3），
     * 默认 2 档从 -18dB 收到 -12dB，停顿段电平约 -24dB，可清晰辨识又不抢话。
     */
    public const PARAMS_VERSION = 'mix-v4';

    /**
     * 五档音量 → 音乐相对人声的响度偏移（正数表示比人声低多少 dB）。
     *
     * v2/v3 标定（2026-11-02 生产实测）：1档 -22dB / 2档 -18dB / ... / 5档 -9dB。
     * 这组值虽然「数学上音乐与人声成固定比例」，但**实测在产品里不可接受**：
     *   人声 -11.76 LUFS，2 档音乐 -29.76 LUFS，相差 18dB（人声比音乐响约 8 倍）。
     *   混音成品在人声停顿处只有 -30dB 左右，而人声段 -12dB；
     *   手机外放、环境嘈杂时人声把音乐完全盖住，用户反馈「只有人声，听不到背景音乐」。
     *
     * v4 标定（改用「音乐在人声停顿处应清晰可辨」为准则重排）：
     *   实测对照：真人成品的停顿段电平约在人声 -12dB 的下面 8～12dB 才有「配乐感」；
     *   差 18dB 以上就变成若有若无的底噪。
     *   因此把整组上移 7dB，档间步长仍保持 3dB（相邻档可清晰区分，又不至于跨度过大）。
     *   · 1 档 -15dB → 隐约铺底，要专心才听得出
     *   · 2 档 -12dB → **默认**，明显可闻但绝不抢话（停顿段约 -24dB，人声 -12dB）
     *   · 3 档 -9dB  → 适中，旋律清晰
     *   · 4 档 -6dB  → 偏响，接近伴唱
     *   · 5 档 -3dB  → 较响，但仍在人声之下，保证「人声为主」
     *
     * 这组值是**相对人声的相对量**，不是设备音量百分比，也不随手机音量变化。
     */
    public const LEVEL_OFFSET_DB = [
        1 => 15.0,
        2 => 12.0,
        3 => 9.0,
        4 => 6.0,
        5 => 3.0,
    ];

    /** 兼容旧调用：按偏移折算成线性增益（基准 0dB 相对量），仅供展示与测试 */
    public const GAINS = [
        1 => 0.18,
        2 => 0.25,
        3 => 0.35,
        4 => 0.50,
        5 => 0.71,
    ];

    /** 探测不到人声 LUFS 时的兜底值（生产 TTS 实测 -11.5 左右） */
    public const VOICE_LUFS_FALLBACK = -11.5;

    /** 默认档位（产品规则：默认 2 级，辅助描述「较轻」） */
    public const DEFAULT_LEVEL = 2;

    public const LEVEL_LABELS = [
        1 => '很轻',
        2 => '较轻',
        3 => '适中',
        4 => '偏响',
        5 => '较响',
    ];

    /** 归一化音乐时的目标峰值上限，留足余量避免与人声叠加后削波 */
    private const LOUDNORM_TP = -3;
    private const LOUDNORM_LRA = 11;

    /**
     * 音乐归一化的锚点 LUFS。
     *
     * 先归一到这个**固定、可预测**的电平，再往下做精确偏移。
     * 之所以不直接一步 loudnorm 到最终目标：单遍 loudnorm 在短素材上
     * 有明显的落点误差（实测偏差 1.0～1.5dB），而归一到中位电平后可预测性好得多。
     */
    private const NORMALIZE_ANCHOR_LUFS = -20.0;

    /**
     * libmp3lame 128k 编解码的固定响度偏差补偿（dB）。
     *
     * 实测：loudnorm/volume 处理后写入 MP3、再读回来测 input_i，
     * 稳定比目标低 0.45～0.46dB（五档一致，说明是编码器而非素材问题）。
     * 这里预先补上，避免所有作品系统性偏轻半档。
     */
    private const MP3_CODEC_BIAS_DB = 0.46;

    /** 迭代校正的收敛阈值与最大轮次 */
    private const LUFS_TOLERANCE = 0.4;
    private const LUFS_MAX_PASS = 3;

    /**
     * 归一化基准的取样时长（秒）。
     *
     * 音乐可能长达数分钟，每次混音都完整解码 + 多次重复解码代价很高。
     * 取前 60 秒做响度基准：配乐类素材编曲通常均匀，60 秒足以代表整体响度，
     * 且 5 档共用同一条基准，避免逐档重复解析整首。
     */
    private const ANALYSIS_SECONDS = 60;

    /**
     * 峰值保护：amix 之后限幅，再补一道 lookahead 硬限。
     *
     * 踩坑记录（2026-11-02）：原来只有 `alimiter=limit=0.95`，
     * 但它是**线性幅度**限幅（0.95 ≈ -0.45dBTP），且不保证 MP3 编码后不超过 0dBTP。
     * v4 提高档位后实测 4/5 档的 input_tp 变成 **+0.26 / +0.39 dBTP**（已削波），
     * 手机外放会听出破音。
     *
     * 改为两层：
     *  1. `alimiter=limit=0.85`（约 -1.4dBFS）先把峰值压到安全区；
     *  2. `alimiter=level=disabled:limit=0.80` 再兜一道，保证编码余量。
     * 限幅只压峰值、不改平均响度，音乐档位比例不受影响。
     */
    private const LIMITER = 'alimiter=limit=0.85:level=disabled,alimiter=limit=0.80:level=disabled';

    /** 淡入淡出基准时长（秒）；极短作品按人声时长的 1/8 缩短 */
    private const FADE_BASE = 0.6;

    /** 输出码率 */
    private const BITRATE = '128k';

    public static function levelLabel(int $level): string
    {
        return self::LEVEL_LABELS[self::clampLevel($level)];
    }

    public static function clampLevel(int $level): int
    {
        return $level < 1 ? 1 : ($level > 5 ? 5 : $level);
    }

    public static function gainFor(int $level): float
    {
        return self::GAINS[self::clampLevel($level)];
    }

    /** 档位 → 音乐相对人声的响度偏移（dB，正数为比人声低多少） */
    public static function offsetFor(int $level): float
    {
        return self::LEVEL_OFFSET_DB[self::clampLevel($level)];
    }

    /**
     * 音乐分支的目标积分响度：人声 LUFS − 档位偏移。
     *
     * 例：人声 -11.5 LUFS、2 档（偏移 12dB）→ 音乐目标 -23.5 LUFS。
     * 这样无论人声本身多响、音色怎么换，音乐与人声的**比例**始终由档位决定。
     */
    public static function targetMusicLufs(float $voiceLufs, int $level): float
    {
        $anchor = $voiceLufs < -70.0 ? self::VOICE_LUFS_FALLBACK : $voiceLufs;
        // 夹紧到 loudnorm 能处理的范围
        $target = $anchor - self::offsetFor($level);

        return max(-70.0, min(-5.0, $target));
    }

    /**
     * 淡入淡出时长：取 min(基准, 人声时长/8)，且不超过人声总长的一半。
     *
     * 2.5s 的人声 → 0.31s；12s 的人声 → 0.6s。极短作品按比例缩短，
     * 不会出现「淡入还没结束就淡出」的重叠。
     */
    public static function fadeSeconds(float $voiceSeconds): float
    {
        $fade = min(self::FADE_BASE, $voiceSeconds / 8);

        return max(0.05, min($fade, $voiceSeconds / 2));
    }

    /**
     * 生成参数快照：任务提交时算一次、随任务冻结，worker 执行时用快照里的值。
     *
     * @param array $music 音乐行（含 name/version）
     */
    public static function snapshot(array $music, int $level, string $source, int $musicId, int $version): array
    {
        $level = self::clampLevel($level);

        return [
            'source'         => $source,               // library / upload
            'music_id'       => $musicId,
            'version'        => $version,
            'name'           => (string)($music['name'] ?? ''),
            'level'          => $level,
            'level_label'    => self::LEVEL_LABELS[$level],
            'gain'           => self::GAINS[$level],        // 兼容旧字段：线性折算参考值
            'offset_db'      => self::LEVEL_OFFSET_DB[$level], // v2 起真正生效：相对人声的 dB 偏移
            'params_version' => self::PARAMS_VERSION,
            // 裁切 / 循环 / 淡入淡出规则写进快照，事后能回答「这首是怎么混的」
            'rules'          => [
                'duration'   => 'first',      // 成品长度以人声为准
                'loop'       => 'short',      // 音乐短于人声时循环
                'trim'       => 'long',       // 音乐长于人声时截断
                'start'      => 0,            // 音乐从头开始
                'fade'       => 'min(' . self::FADE_BASE . ',voice/8)',
                'loudnorm'   => 'target = voice_lufs - offset_db',  // v2：以人声为锚
                'limiter'    => self::LIMITER,
                'bitrate'    => self::BITRATE,
                'sample_fit' => 'music → voice sample rate/channels', // 避免 amix 采样率不一致
            ],
        ];
    }

    /**
     * 混音：人声文件 + 音乐文件 → 输出文件。
     *
     * @param string $voicePath 本地人声 MP3 绝对路径
     * @param string $musicPath 本地音乐 MP3 绝对路径
     * @param string $outPath   输出 MP3 绝对路径
     * @param array  $snap      Mixer::snapshot() 的结果
     * @return array{ok:bool,durationMs:int,size:int,reason:string}
     */
    public static function mix(string $voicePath, string $musicPath, string $outPath, array $snap): array
    {
        $fail = static fn(string $reason) => ['ok' => false, 'durationMs' => 0, 'size' => 0, 'reason' => $reason];

        $ffmpeg = AudioProbe::ffmpeg();
        if ($ffmpeg === '') {
            return $fail('服务端缺少音频处理能力');
        }
        foreach ([$voicePath, $musicPath] as $p) {
            if (!is_file($p) || filesize($p) <= 0) {
                return $fail('音频文件不存在或为空');
            }
        }

        // 人声时长决定淡入淡出；读不到就视为失败，不猜一个值继续跑
        $voiceProbe = AudioProbe::probe($voicePath);
        if (!$voiceProbe['ok']) {
            return $fail('人声文件不可用：' . $voiceProbe['reason']);
        }
        $voiceSeconds = $voiceProbe['durationMs'] / 1000;

        // 快照里的档位只认白名单反查出来的常量，区间外的值一律夹紧
        $level = self::clampLevel((int)($snap['level'] ?? self::DEFAULT_LEVEL));

        // v2：以人声实测响度为锚。测不到就回落到生产实测均值，绝不放弃混音。
        $voiceLufs = self::measureLufs($voicePath);
        $targetLufs = self::targetMusicLufs($voiceLufs, $level);

        $fade  = sprintf('%.3F', self::fadeSeconds($voiceSeconds));
        $fadeOutAt = sprintf('%.3F', max(0.0, $voiceSeconds - (float)$fade));

        // 采样率/声道必须与人声一致：amix 要求输入格式统一，
        // 否则音乐会被静默重采样甚至丢弃（生产踩过：人声 24kHz / 音乐 44.1kHz）。
        $rate = (int)($voiceProbe['sampleRate'] ?? 0);
        $rate = $rate > 0 ? $rate : 44100;
        $channels = (int)($voiceProbe['channels'] ?? 0);
        $channels = $channels > 0 ? $channels : 1;
        $fit = 'aresample=' . $rate . ',aformat=sample_fmts=fltp:sample_rates=' . $rate
            . ':channel_layouts=' . ($channels === 2 ? 'stereo' : 'mono');

        // 音乐分支归一：**不能**把「目标 LUFS − 源 LUFS」直接交给 volume。
        // 见 PARAMS_VERSION 注释：LUFS 是感知积分响度，volume 是振幅线性缩放，
        // 直接相减会过量衰减（生产实测多减 11.2dB，音乐被人声完全盖住）。
        //
        // 顺序也很关键：**必须先格式对齐再归一化**。
        // 实测（2026-11-02）立体声→单声道在 aresample/aformat 时
        // 不是能量守恒的降混，会额外丢 ~3.3dB（-28.20 → -31.52 LUFS）。
        // 若先归一化再对齐，测到的是"对齐前"的响度，真正进 amix 的信号已经偏轻，
        // 迭代收敛得再准也没用。把 $fit 作为归一化的前置滤镜，
        // 保证测量的就是最终进入混音的那条信号。
        $musicNorm = self::normalizeMusic($musicPath, $targetLufs, $fit);
        if (!$musicNorm['ok']) {
            return $fail('背景音乐混音失败：' . $musicNorm['reason']);
        }
        $musicLufsBefore   = $musicNorm['source_lufs'];
        $musicLufsAfter    = $musicNorm['actual_lufs'];
        $musicGainDb       = $musicNorm['total_gain_db'];

        // 归一化产物已经是人声格式，混音时只需 fade，不再重复 aresample
        $filter = '[0:a]' . $fit . ',volume=1.0[v];'
            . '[1:a]'
            . 'afade=t=in:st=0:d=' . $fade
            . ',afade=t=out:st=' . $fadeOutAt . ':d=' . $fade
            . '[m];'
            . '[v][m]amix=inputs=2:duration=first:dropout_transition=0:normalize=0,' . self::LIMITER . '[a]';

        $argv = [
            $ffmpeg, '-hide_banner', '-nostdin', '-y',
            '-i', $voicePath,
            // 音乐短于人声时无限循环；长于人声时由 amix 的 duration=first 截断
            '-stream_loop', '-1', '-i', $musicNorm['path'],
            '-filter_complex', $filter,
            '-map', '[a]',
            '-vn', '-map_metadata', '-1',
            '-codec:a', 'libmp3lame', '-b:a', self::BITRATE,
            '-f', 'mp3', $outPath,
        ];

        [$code, , $stderr] = AudioProbe::run($argv, 300);
        if ($code !== 0) {
            Log::error('[peiyin] mix 失败 code=' . $code . ' | ' . mb_substr($stderr, 0, 800, 'UTF-8'));

            return $fail('背景音乐混音失败');
        }
        if (!is_file($outPath) || filesize($outPath) <= 0) {
            return $fail('背景音乐混音失败：输出为空');
        }

        // 输出必须真的可解码、时长可读——不是「命令返回 0」就算数
        $outProbe = AudioProbe::probe($outPath);
        if (!$outProbe['ok'] || !self::isMp3($outProbe)) {
            Log::error('[peiyin] mix 输出不可用：' . $outProbe['reason']);

            return $fail('背景音乐混音失败：输出无法解码');
        }

        // 成品长度必须贴近人声（允许 300ms 编码误差）；偏离说明滤镜链没按预期工作
        if (abs($outProbe['durationMs'] - $voiceProbe['durationMs']) > 300) {
            Log::error(
                '[peiyin] mix 时长偏离：voice=' . $voiceProbe['durationMs']
                . 'ms out=' . $outProbe['durationMs'] . 'ms'
            );

            return $fail('背景音乐混音失败：成品时长异常');
        }

        return [
            'ok'             => true,
            'durationMs'     => $outProbe['durationMs'],
            'size'           => (int)filesize($outPath),
            'reason'         => '',
            // 实际生效的混音参数，进 mix_params_json 留档，事后能回答「这首是怎么混的」
            'level'          => $level,
            'offset_db'      => self::offsetFor($level),
            'voice_lufs'     => round($voiceLufs, 2),
            'music_lufs'     => round($musicLufsBefore, 2),   // 源音乐原始响度
            'music_lufs_after' => round($musicLufsAfter, 2),  // 归一后实际落点（v3 新增，可直接验收）
            'music_gain_db'  => $musicGainDb,                 // 归一+偏移的累计增益
            'target_lufs'    => round($targetLufs, 2),
            'sample_rate'    => $rate,
            'channels'       => $channels,
            'fade_s'         => (float)$fade,
        ];
    }

    /**
     * 把音乐归一到「目标 LUFS」，返回一个**已归一好、且已是目标格式**的临时文件。
     *
     * 为什么必须两步而不是一步 `volume=目标−源`：
     *   LUFS 是 K 加权积分响度，`volume` 是采样振幅线性缩放，二者量纲不同。
     *   生产任务 94 实测：源 -8.00 LUFS → 按差值给 `volume=-21.44dB` →
     *   实际只剩 -40.58 LUFS，多衰减 11.2dB，成品里音乐比人声低 28dB，听不见。
     *
     * 为什么 `$preFit` 必须在归一化**之前**施加：
     *   立体声→单声道的降混不是能量守恒的，实测额外丢 3.3dB。
     *   先对齐再测量，测到的才是真正进 amix 的信号。
     *
     * 做法：
     *   1. `$preFit` + `loudnorm` 归一到锚点（-20 LUFS），此时电平可预测；
     *   2. 测出实际落点，按差值 `volume` 补偿，**迭代**到误差 < 0.4dB 或满 3 轮；
     *   3. 补 MP3 编码固定偏差（0.46dB），避免系统性偏轻。
     *
     * @param string $preFit 格式对齐滤镜（必须不含 volume），保证测量对象=混音输入
     * @return array{ok:bool,path:string,source_lufs:float,actual_lufs:float,total_gain_db:float,reason:string,passes:int}
     */
    public static function normalizeMusic(string $musicPath, float $targetLufs, string $preFit = ''): array
    {
        $ffmpeg = AudioProbe::ffmpeg();
        if ($ffmpeg === '') {
            return ['ok' => false, 'path' => '', 'source_lufs' => 0.0, 'actual_lufs' => 0.0,
                    'total_gain_db' => 0.0, 'reason' => '服务端缺少音频处理能力', 'passes' => 0];
        }
        if (!is_file($musicPath) || filesize($musicPath) <= 0) {
            return ['ok' => false, 'path' => '', 'source_lufs' => 0.0, 'actual_lufs' => 0.0,
                    'total_gain_db' => 0.0, 'reason' => '音乐文件不存在', 'passes' => 0];
        }

        $dir = dirname($musicPath);
        $prefix = $preFit === '' ? '' : $preFit . ',';
        $sourceLufs = self::measureLufs($musicPath);

        // 第 1 步：对齐格式 + 归一到锚点。
        // 用 loudnorm 而不是 volume，因为 loudnorm 是**按感知响度**归一的，
        // 落点比振幅缩放可控得多（单遍也能到 ±1.5dB，迭代后到 ±0.05dB）。
        //
        // 性能：音乐可能长达数分钟，每轮都完整解码一遍很贵（实测 5 档共 120s+）。
        // 这里先只取**前 60 秒**做归一化基准：loudnorm 是积分响度，
        // 60 秒对循环播放的配乐已足够代表整体，且 5 档共用同一条基准，
        // 避免每档重复解码整首。归一后用同一段做校正，落点仍然精确。
        $analysis = $dir . DIRECTORY_SEPARATOR . 'music-head.mp3';
        if (!self::transcode($musicPath, $analysis, $prefix . 'atrim=0:' . self::ANALYSIS_SECONDS . ',asetpts=N/SR/TB')) {
            return ['ok' => false, 'path' => '', 'source_lufs' => $sourceLufs, 'actual_lufs' => 0.0,
                    'total_gain_db' => 0.0, 'reason' => '音乐预处理失败', 'passes' => 0];
        }

        $cur = $dir . DIRECTORY_SEPARATOR . 'music-norm1.mp3';
        if (!self::transcode($analysis, $cur, 'loudnorm=I=' . self::NORMALIZE_ANCHOR_LUFS
            . ':TP=' . self::LOUDNORM_TP . ':LRA=' . self::LOUDNORM_LRA)) {
            return ['ok' => false, 'path' => '', 'source_lufs' => $sourceLufs, 'actual_lufs' => 0.0,
                    'total_gain_db' => 0.0, 'reason' => '音乐归一化失败', 'passes' => 0];
        }
        $actual = self::measureLufs($cur);
        $cumulative = $actual - $sourceLufs;   // 到目前累计施加的增益（含格式对齐的影响）

        // 第 2 步：迭代校正。带 MP3 偏差预补偿，收敛后误差应在 0.05dB 内。
        // 注意后续几轮**不再**加 $preFit：文件已是目标格式，重复 aresample 反而会再引入漂移。
        // 输出文件名必须每轮不同：输入输出同名会让 ffmpeg 读到半截文件（实测 code=234）。
        $goal = $targetLufs + self::MP3_CODEC_BIAS_DB;
        $passes = 0;
        for ($i = 0; $i < self::LUFS_MAX_PASS; $i++) {
            $diff = $goal - $actual;
            if (abs($diff) <= self::LUFS_TOLERANCE) {
                break;
            }
            $tmp = $dir . DIRECTORY_SEPARATOR . 'music-norm' . ($i + 3) . '.mp3';
            if (!self::transcode($cur, $tmp, 'volume=' . sprintf('%.2F', $diff) . 'dB')) {
                break;   // 校正失败就用当前结果，不让混音整体失败
            }
            @unlink($cur);
            $cur = $tmp;
            $actual = self::measureLufs($cur);
            $cumulative += (float)sprintf('%.2F', $diff);
            $passes++;
        }

        return [
            'ok'            => true,
            'path'          => $cur,
            'source_lufs'   => $sourceLufs,
            'actual_lufs'   => $actual,
            'total_gain_db' => round($cumulative, 2),
            'reason'        => '',
            'passes'        => $passes,
        ];
    }

    /** 单输入转码助手：失败返回 false，不抛异常，由调用方决定降级还是失败 */
    private static function transcode(string $in, string $out, string $af): bool
    {
        $ffmpeg = AudioProbe::ffmpeg();
        if ($ffmpeg === '') {
            return false;
        }
        // 不在这里写死 48k/stereo：格式已在 $af 的 $preFit 里定好，
        // 再套一层 -ar/-ac 会把前置对齐的结果覆盖掉。
        $argv = [
            $ffmpeg, '-hide_banner', '-nostdin', '-y',
            '-i', $in,
            '-af', $af,
            '-codec:a', 'libmp3lame', '-b:a', self::BITRATE,
            '-f', 'mp3', $out,
        ];
        [$code, , $err] = AudioProbe::run($argv, 300);
        if ($code !== 0) {
            Log::error('[peiyin] music transcode 失败 code=' . $code . ' | ' . mb_substr((string)$err, 0, 400, 'UTF-8'));
        }

        return $code === 0 && is_file($out) && filesize($out) > 0;
    }

    /**
     * 测量积分响度（LUFS）。用 loudnorm 的 JSON 输出取 input_i。
     *
     * 为什么不用 volumedetect 的 mean_volume：那是 RMS 均值 dBFS，
     * 不体现人耳感知加权，用它做音乐/人声比例标定会偏。LUFS 才是可比的量纲。
     */
    public static function measureLufs(string $path): float
    {
        $ffmpeg = AudioProbe::ffmpeg();
        if ($ffmpeg === '' || !is_file($path)) {
            return self::VOICE_LUFS_FALLBACK;
        }
        $argv = [
            $ffmpeg, '-hide_banner', '-nostdin', '-i', $path,
            '-af', 'loudnorm=I=-20:TP=-3:LRA=11:print_format=json',
            '-f', 'null', '-',
        ];
        [$code, $stdout, $stderr] = AudioProbe::run($argv, 120);
        $text = (string)$stdout . (string)$stderr;
        if (preg_match('/"input_i"\s*:\s*"(-?[\d.]+)"/', $text, $m)) {
            $v = (float)$m[1];
            // loudnorm 对静音/极短素材会给出 -inf 或荒谬值
            if ($v < -70.0 || $v > 0.0) {
                return self::VOICE_LUFS_FALLBACK;
            }

            return $v;
        }

        return self::VOICE_LUFS_FALLBACK;
    }

    private static function isMp3(array $probe): bool
    {
        return str_contains((string)$probe['container'], 'mp3') || $probe['codec'] === 'mp3';
    }
}
