<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;

/**
 * 构建版本号。
 *
 * 目标：线上任何一个实例都能自报「我现在跑的是哪个版本」，便于排查
 * 「改了没生效」「回滚到哪一版」这类问题。线上没有 git，所以不能靠仓库元数据，
 * 必须在部署时写入一个 `build.json`，运行时读它。
 *
 * 取值优先级：
 *   1. runtime/build.json —— 部署脚本写入，最权威（每次部署自动更新）
 *   2. .env 的 PEIYIN_BUILD_* —— 手工/CI 注入，用于不方便写文件的场景
 *   3. 兜底：unknown（宁可显示未知，也不编造版本）
 *
 * build.json 结构（全部字段可选，缺失按兜底处理）：
 *   {
 *     "version":   "0.3.0",
 *     "commit":    "585a7f4",
 *     "branch":    "main",
 *     "builtAt":   "2026-10-31T21:55:00+08:00",
 *     "buildId":   "20261031-215500-585a7f4",
 *     "deployedAt":"2026-10-31T22:00:00+08:00"
 *   }
 */
class BuildInfo
{
    /** 进程内缓存，避免同一请求重复读文件 */
    private static ?array $cache = null;

    /**
     * 构建信息文件路径。
     *
     * 放在 backend/ 根目录，**必须避开 runtime/**：
     * `php think clear` 会清空整个 runtime 目录（连非缓存文件一起删），
     * 版本号被当成缓存清掉就永远读不到，这个坑已经踩过一次。
     *
     * 注意：多应用模式下 runtime_path() 会带应用名，所以这里用 root_path()。
     */
    public static function file(): string
    {
        return root_path() . 'build.json';
    }

    /**
     * 完整构建信息（含调试字段，仅后台或 doctor 使用）。
     *
     * @return array{version:string,commit:string,branch:string,builtAt:string,buildId:string,deployedAt:string,source:string}
     */
    public static function info(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $file = self::file();
        $data = [];
        $source = 'unknown';

        if (is_file($file)) {
            $raw = @file_get_contents($file);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data   = $decoded;
                    $source = 'build.json';
                }
            }
        }

        // .env 优先于兜底，但不覆盖 build.json（文件更贴近实际部署）
        if ($source === 'unknown') {
            $envVersion = (string)Config::get('peiyin.build.version', '');
            if ($envVersion !== '') {
                $data = [
                    'version' => $envVersion,
                    'commit'  => (string)Config::get('peiyin.build.commit', ''),
                    'branch'  => (string)Config::get('peiyin.build.branch', ''),
                    'builtAt' => (string)Config::get('peiyin.build.built_at', ''),
                    'buildId' => (string)Config::get('peiyin.build.build_id', ''),
                ];
                $source = 'env';
            }
        }

        $info = [
            'version'    => self::pick($data, 'version', 'unknown'),
            'commit'     => self::pick($data, 'commit', ''),
            'branch'     => self::pick($data, 'branch', ''),
            'builtAt'    => self::pick($data, 'builtAt', ''),
            'buildId'    => self::pick($data, 'buildId', ''),
            'deployedAt' => self::pick($data, 'deployedAt', ''),
            'source'     => $source,
        ];

        self::$cache = $info;
        return $info;
    }

    /**
     * 对外的精简版本信息，挂在 /v1/config 上给前端和排障用。
     * 只暴露非敏感字段：不返回服务器路径、主机名、内网地址。
     *
     * @return array{version:string,commit:string,builtAt:string,buildId:string}
     */
    public static function publicView(): array
    {
        $i = self::info();
        return [
            'version' => $i['version'],
            'commit'  => $i['commit'],
            'builtAt' => $i['builtAt'],
            'buildId' => $i['buildId'] !== '' ? $i['buildId'] : $i['version'],
        ];
    }

    /** 供部署脚本/命令直接落盘 */
    public static function write(array $data): bool
    {
        $file = self::file();
        $dir  = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::$lastError = 'runtime 目录不存在且无法创建：' . $dir;
            return false;
        }
        if (!is_writable($dir)) {
            self::$lastError = 'runtime 目录不可写（检查属主应为 www）：' . $dir;
            return false;
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            self::$lastError = 'JSON 编码失败：' . json_last_error_msg();
            return false;
        }

        // 用临时文件 + rename 原子替换，避免并发部署时读到半截文件
        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $json) === false) {
            self::$lastError = '写临时文件失败：' . $tmp;
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            self::$lastError = '重命名失败：' . $file;
            return false;
        }

        self::$cache   = null;
        self::$lastError = null;
        return true;
    }

    /** 最近一次写入失败的原因（成功时为 null） */
    public static $lastError = null;

    /** 清缓存（测试或部署后同一进程内需要重新读取时用） */
    public static function forget(): void
    {
        self::$cache = null;
    }

    private static function pick(array $data, string $key, string $default): string
    {
        $v = $data[$key] ?? null;
        if (is_scalar($v) && (string)$v !== '') {
            return (string)$v;
        }
        return $default;
    }
}
