<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Log;

/**
 * 音频探测与处理能力检查。
 *
 * 两条硬规矩：
 * 1. 一律以**服务端 ffprobe 的真实探测结果**为准，不看扩展名、不信客户端 MIME；
 * 2. 只处理经验证的受控本地文件：调用 ffprobe / ffmpeg 时参数以数组形式逐个传递，
 *    绝不拼进 shell 字符串，也不允许输入是 URL。
 */
class AudioProbe
{
    /** 允许的最小/最大可处理时长（秒）：过短无法混音，过长在首版明确拒绝 */
    public const MIN_SECONDS = 0.5;
    public const MAX_SECONDS = 3600;

    /**
     * 当前 SAPI 能否启动外部进程。
     *
     * 实测环境差异：宝塔装的 PHP，`php-cli.ini` 的 disable_functions 为空，
     * 但 `php.ini`（FPM 用的那份）禁用了 `proc_open / exec / shell_exec / popen / system`。
     * 被禁用的函数不是「调用返回 false」而是「不存在」，调用会抛 `Error`。
     *
     * 注意 `Error` 与 `Exception` 都实现 `Throwable`：
     * `catch (\Throwable)` 或 `catch (\Error)` 能捕获，只有 `catch (\Exception)` 捕不到。
     * 它之所以危险，是**没被捕获时**请求直接终止、框架错误处理器来不及记日志，
     * 最终表现为一个没有正文的 500。
     *
     * 任何要走外部程序的路径都必须先问这里，不能在 HTTP 里直接调 run()。
     */
    public static function canExec(): bool
    {
        return function_exists('proc_open') && is_callable('proc_open');
    }

    /**
     * 不依赖外部进程的容器初筛：只读文件头，判断是不是 MP3。
     *
     * 这是 HTTP 侧唯一能做的格式判断，用于在收到文件时立刻挡掉明显的错类型，
     * 避免把明显非法的文件写入存储。**它不能替代 ffprobe**：
     * 无法给出时长/采样率/是否真能解码，因此仍需 CLI 侧完成正式探测。
     *
     * 认两种合法开头：
     *  - `ID3` 标签开头（多数带标签的 MP3）
     *  - `0xFF 0xEx/0xFx` 帧同步（无标签裸 MP3）
     */
    public static function sniffMp3(string $path): array
    {
        $out = ['ok' => false, 'reason' => ''];
        if (!is_file($path) || (int)@filesize($path) <= 0) {
            $out['reason'] = '文件为空';

            return $out;
        }
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            $out['reason'] = '文件读取失败';

            return $out;
        }
        $head = (string)fread($fh, 3);
        // 有 ID3 时，跳到标签结束处再取帧头更准确；标签长度在 6..9 字节（synchsafe）
        $frameProbe = $head;
        if ($head === 'ID3') {
            fseek($fh, 6, SEEK_SET);
            $sz = (string)fread($fh, 4);
            if (strlen($sz) === 4) {
                $len = ((ord($sz[0]) & 0x7F) << 21) | ((ord($sz[1]) & 0x7F) << 14)
                     | ((ord($sz[2]) & 0x7F) << 7) | (ord($sz[3]) & 0x7F);
                fseek($fh, 10 + $len, SEEK_SET);
                $frameProbe = (string)fread($fh, 2);
            }
        }
        fclose($fh);

        if ($head === 'ID3') {
            $out['ok'] = true;
            $out['reason'] = '';

            return $out;
        }
        if (strlen($frameProbe) >= 2) {
            $b0 = ord($frameProbe[0]);
            $b1 = ord($frameProbe[1]);
            // 11 位帧同步全 1，且版本位不是 01（保留值）
            if ($b0 === 0xFF && ($b1 & 0xE0) === 0xE0 && (($b1 >> 3) & 0x03) !== 0x01) {
                $out['ok'] = true;

                return $out;
            }
        }
        $out['reason'] = '请上传 MP3 格式的音乐';

        return $out;
    }

    /**
     * 探测一个本地文件。
     *
     * 返回：
     *   ok          bool    是否是一份可解码的音频
     *   codec       string  音频编码（mp3 等）
     *   container   string  容器格式
     *   durationMs  int     时长毫秒
     *   channels    int
     *   sampleRate  int
     *   size        int     字节数
     *   reason      string  不可用时的原因（给人看）
     */
    public static function probe(string $path): array
    {
        $out = [
            'ok' => false, 'codec' => '', 'container' => '', 'durationMs' => 0,
            'channels' => 0, 'sampleRate' => 0, 'size' => 0, 'reason' => '',
        ];
        if (!is_file($path)) {
            $out['reason'] = '文件不存在';

            return $out;
        }
        $out['size'] = (int)filesize($path);
        if ($out['size'] <= 0) {
            $out['reason'] = '文件为空';

            return $out;
        }

        $exec = self::ffprobe();
        if ($exec === '') {
            $out['reason'] = '服务端缺少音频探测能力';

            return $out;
        }

        [$code, $stdout, $stderr] = self::run([
            $exec, '-v', 'error', '-print_format', 'json',
            '-show_format', '-show_streams', '-select_streams', 'a:0',
            '-i', $path,
        ], 30);

        if ($code !== 0) {
            Log::warning('[peiyin] ffprobe 失败：' . mb_substr($stderr, 0, 300, 'UTF-8'));
            $out['reason'] = '音频无法解码，请检查文件是否完整';

            return $out;
        }

        $json = json_decode($stdout, true);
        if (!is_array($json)) {
            $out['reason'] = '音频信息读取失败';

            return $out;
        }

        $stream = (array)($json['streams'][0] ?? []);
        if ($stream === []) {
            $out['reason'] = '文件里没有音频轨，请上传 MP3 音乐';

            return $out;
        }

        $format = (array)($json['format'] ?? []);
        $out['codec']     = strtolower((string)($stream['codec_name'] ?? ''));
        $out['container'] = strtolower((string)($format['format_name'] ?? ''));
        $out['channels']  = (int)($stream['channels'] ?? 0);
        $out['sampleRate'] = (int)($stream['sample_rate'] ?? 0);

        // 时长优先取流上的，缺失再取容器的；都没有就视为不可用（不猜）
        $seconds = (float)($stream['duration'] ?? ($format['duration'] ?? 0));
        $out['durationMs'] = $seconds > 0 ? (int)round($seconds * 1000) : 0;

        if ($out['durationMs'] <= 0) {
            $out['reason'] = '读不到音频时长，请更换文件';

            return $out;
        }
        if ($seconds < self::MIN_SECONDS) {
            $out['reason'] = '音频过短，无法作为背景音乐';

            return $out;
        }
        if ($seconds > self::MAX_SECONDS) {
            $out['reason'] = '音频过长（超过 ' . (int)(self::MAX_SECONDS / 60) . ' 分钟）';

            return $out;
        }

        $out['ok'] = true;

        return $out;
    }

    /** 探测文件头，确认容器确实是 MP3（不只信扩展名） */
    public static function isMp3Container(array $probe): bool
    {
        return $probe['ok'] && str_contains($probe['container'], 'mp3');
    }

    /**
     * 处理能力检查：ffmpeg / ffprobe 是否存在、能否真实执行、编码器与滤镜是否齐备。
     *
     * ⚠️ 环境约束（实测）：本机 PHP-FPM 的 disable_functions 禁用了
     * `proc_open / exec / shell_exec / popen / system`，而 CLI 未禁用。
     * 因此**混音与探测只能在 CLI（worker / 后台命令）里跑**，
     * HTTP 请求里调用本方法会拿到 ready=false + 明确缺失项，被如实展示，
     * 绝不会出现「前端露入口、提交后才告知跑不动」。
     *
     * 结果整体缓存（不是分字段），策略或路径变化时用 --refresh 重跑。
     */
    public static function capability(bool $refresh = false): array
    {
        $cacheFile = self::capCacheFile();
        if (!$refresh && is_file($cacheFile)) {
            $raw = (string)file_get_contents($cacheFile);
            $cached = json_decode($raw, true);
            if (is_array($cached) && isset($cached['ready'])) {
                $cached['fromCache'] = true;

                return $cached;
            }
        }

        $result = self::probeCapability();
        $result['fromCache'] = false;
        $result['runtime'] = PHP_SAPI;

        // 缓存只写 CLI 结果：HTTP 侧被禁用函数挡住，把那份结果缓存下来毫无意义
        if (PHP_SAPI === 'cli') {
            @file_put_contents($cacheFile, json_encode($result, JSON_UNESCAPED_UNICODE), LOCK_EX);
            @chmod($cacheFile, 0644);
        }

        return $result;
    }

    /**
     * 能力结果缓存路径（runtime 下，不进 web 目录）。
     *
     * 必须固定到**根 runtime**，不能用 app()->getRuntimePath()：
     * 多应用模式下该方法会返回 runtime/v1/ 之类的应用子目录，而探测命令是在
     * CLI（单应用上下文）里跑的，写的是 runtime/。两边路径不一致 →
     * HTTP 侧永远读不到缓存，只能走实时探测，又因 disable_functions 必然失败，
     * 表现为「CLI 探测一切正常，接口始终说能力未就绪」。
     */
    public static function capCacheFile(): string
    {
        return rtrim((string)app()->getRootPath(), '/\\')
            . DIRECTORY_SEPARATOR . 'runtime'
            . DIRECTORY_SEPARATOR . 'peiyin-audio-cap.json';
    }

    /** 真正执行检查（不做缓存） */
    protected static function probeCapability(): array
    {
        $ffmpeg  = self::ffmpeg();
        $ffprobe = self::ffprobe();

        $result = [
            'ready'    => false,
            'ffmpeg'   => $ffmpeg,
            'ffprobe'  => $ffprobe,
            'version'  => '',
            'encoder'  => false,
            'filters'  => [],
            'missing'  => [],
            'checkedAt' => date('Y-m-d H:i:s'),
        ];

        if (!function_exists('proc_open')) {
            $result['missing'][] = 'PHP proc_open 被禁用（该函数仅在 CLI 可用）';

            return $result;
        }
        if ($ffmpeg === '' || $ffprobe === '') {
            $result['missing'][] = $ffmpeg === '' ? 'ffmpeg' : 'ffprobe';

            return $result;
        }

        [$code, $out] = self::run([$ffmpeg, '-hide_banner', '-version'], 10);
        if ($code === 0 && preg_match('/ffmpeg version (\S+)/i', $out, $m)) {
            $result['version'] = $m[1];
        } else {
            $result['missing'][] = 'ffmpeg 无法执行';

            return $result;
        }

        [$c2, $enc] = self::run([$ffmpeg, '-hide_banner', '-encoders'], 10);
        $result['encoder'] = $c2 === 0 && str_contains($enc, 'libmp3lame');
        if (!$result['encoder']) {
            $result['missing'][] = 'libmp3lame 编码器';
        }

        [$c3, $flt] = self::run([$ffmpeg, '-hide_banner', '-filters'], 10);
        $need = ['amix', 'volume', 'loudnorm', 'afade', 'alimiter', 'atrim', 'apad', 'aresample', 'aloop'];
        foreach ($need as $f) {
            $ok = $c3 === 0 && preg_match('/\s' . preg_quote($f, '/') . '\s/', $flt) === 1;
            $result['filters'][$f] = $ok;
            if (!$ok) {
                $result['missing'][] = '滤镜 ' . $f;
            }
        }

        $result['ready'] = $result['missing'] === [];

        return $result;
    }

    /** 本机临时工作目录（混音中间文件），不在 web 可访问路径下 */
    public static function tempDir(): string
    {
        // 与 capCacheFile() 同理：必须固定到**根 runtime**。
        // 用 app()->getRuntimePath() 时，HTTP 侧（多应用）会解析成 runtime/v1/...，
        // 而 worker 在 CLI 单应用上下文解析成 runtime/...，两边各建一套目录，
        // 清理任务看不到 HTTP 侧留下的中间文件。
        $dir = rtrim((string)app()->getRootPath(), '/\\')
            . DIRECTORY_SEPARATOR . 'runtime'
            . DIRECTORY_SEPARATOR . 'peiyin-audio';

        return $dir;
    }

    /**
     * 建一个一次性临时目录，返回绝对路径。
     * 调用方负责在用完后整目录删除（Mixer 内部用 finally 保证）。
     */
    public static function makeTempDir(): string
    {
        $base = self::tempDir();
        if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
            Log::error('[peiyin] 无法创建音频临时基目录 ' . $base . '：' . (error_get_last()['message'] ?? ''));
            throw new PeiyinException('MIX_TEMP_FAILED', '无法创建音频临时目录', 500);
        }
        // 目录已存在但不可写（典型：历史上由 root 建过 0700 的同名目录，
        // 而 worker 以 www 运行），先尝试自愈，仍不可写才报错并留下可诊断的日志。
        if (!is_writable($base)) {
            @chmod($base, 0770);
        }
        if (!is_writable($base)) {
            $st = @stat($base);
            Log::error('[peiyin] 音频临时基目录不可写 ' . $base
                . ' owner=' . ($st['uid'] ?? '-') . ':' . ($st['gid'] ?? '-')
                . ' mode=' . decoct($st['mode'] ?? 0)
                . ' euid=' . (function_exists('posix_geteuid') ? posix_geteuid() : '-'));
            throw new PeiyinException('MIX_TEMP_FAILED', '无法创建音频临时目录', 500);
        }
        $dir = $base . DIRECTORY_SEPARATOR . 'job-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new PeiyinException('MIX_TEMP_FAILED', '无法创建音频临时目录', 500);
        }

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*') as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }

    /** 解析 ffmpeg 路径；配置可覆盖，默认取 PATH 里的 ffmpeg */
    public static function ffmpeg(): string
    {
        return self::resolve((string)\think\facade\Config::get('peiyin.music.ffmpeg', 'ffmpeg'));
    }

    public static function ffprobe(): string
    {
        return self::resolve((string)\think\facade\Config::get('peiyin.music.ffprobe', 'ffprobe'));
    }

    /**
     * 只接受绝对路径或纯文件名（在 PATH 里查）。
     * 拒绝带空格以外的 shell 元字符，避免配置值被当成命令注入。
     */
    protected static function resolve(string $bin): string
    {
        $bin = trim($bin);
        if ($bin === '') {
            return '';
        }
        if (preg_match('/[;&|`$<>()\\\\]/', $bin) === 1) {
            return '';
        }
        if (str_starts_with($bin, '/')) {
            return is_executable($bin) ? $bin : '';
        }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir) {
            $dir = trim($dir);
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $bin;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        // 兜底常见安装位置（yum 装的通常在这两处）
        foreach (['/usr/bin/' . $bin, '/usr/local/bin/' . $bin] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * 执行外部命令：参数以数组传入，不经过 shell（proc_open + 数组形式）。
     *
     * 这是本文件唯一允许启动外部进程的地方：所有参数都是代码构造的常量路径，
     * 没有任何用户文本参与命令拼接。
     *
     * @param string[] $argv
     * @return array{0:int,1:string,2:string} [退出码, stdout, stderr]
     */
    public static function run(array $argv, int $timeout = 120): array
    {
        // 先判可用性：被 disable_functions 禁用时 proc_open 不是「不可用」而是「不存在」，
        // 直接调用会抛 Error: Call to undefined function。
        // 这个 Error 本身 `catch (\Throwable)` 是能接住的，但没接住时请求会直接终止、
        // 连日志都留不下，所以这里提前返回，让调用方拿到可读原因而不是裸 500。
        if (!self::canExec()) {
            return [-1, '', '当前 PHP 运行环境禁用了外部程序调用（proc_open），只能在命令行侧执行'];
        }

        // 兜底：即便 canExec() 通过了，proc_open 仍可能因资源耗尽等抛 Error。
        // 这一层保证 run() 永不向上抛异常，调用方只需处理返回元组。
        try {
            return self::doRun($argv, $timeout);
        } catch (\Throwable $e) {
            return [-1, '', '外部程序调用失败：' . $e->getMessage()];
        }
    }

    /**
     * @param string[] $argv
     * @return array{0:int,1:string,2:string}
     */
    private static function doRun(array $argv, int $timeout): array
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // 数组形式的 command 会绕过 shell，参数不再需要转义
        $proc = @proc_open($argv, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return [-1, '', '无法启动进程'];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = time() + max(1, $timeout);
        $exit = -1;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($proc);
            $stdout .= (string)stream_get_contents($pipes[1]);
            $stderr .= (string)stream_get_contents($pipes[2]);
            if (!$status['running']) {
                // 进程已退出：退出码必须从 proc_get_status 取。
                // 一旦这里读到 running=false，后面的 proc_close 会返回 -1，
                // 把成功当成失败（踩过）。
                $exit = (int)($status['exitcode'] ?? -1);
                break;
            }
            if (time() > $deadline) {
                proc_terminate($proc, 9);
                $timedOut = true;
                break;
            }
            usleep(20000);
        }

        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        if ($timedOut) {
            return [124, $stdout, $stderr . "\n[超时]"];
        }

        return [$exit, $stdout, $stderr];
    }
}
