<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;

/**
 * 私有存储：local（仅本机开发）/ cos（腾讯云 COS，生产）。
 * 对外只给出短时签名地址，不暴露永久的对象地址。
 */
class Storage
{
    public static function disk(): string
    {
        return (string)Config::get('peiyin.storage.disk', 'local');
    }

    public static function put(string $key, string $bytes, string $mime = 'audio/mpeg'): void
    {
        if (self::disk() === 'cos') {
            self::cosPut($key, $bytes, $mime);
            return;
        }
        $path = self::localPath($key);
        $dir  = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new PeiyinException('STORAGE_FAILED', '无法创建存储目录', 500);
        }
        if (file_put_contents($path, $bytes, LOCK_EX) === false) {
            throw new PeiyinException('STORAGE_FAILED', '音频写入失败', 500);
        }
    }

    public static function delete(string $key): bool
    {
        if ($key === '') {
            return true;
        }
        if (self::disk() === 'cos') {
            return self::cosDelete($key);
        }
        $path = self::localPath($key);
        return !is_file($path) || @unlink($path);
    }

    /**
     * 读回原始字节（混音取音乐、复用人声中间结果都走这里）。
     *
     * 必须与 put() 对称：生产是 cos 磁盘，put 写进 COS，read 却只找本地文件，
     * 会让「已在存储里的对象」一律读不到。早期作品只读签名地址，没暴露过这个问题；
     * 背景音乐需要在服务端拿到字节做混音，才把它暴露出来。
     */
    public static function read(string $key): string
    {
        if (self::disk() === 'cos') {
            return self::cosGet($key);
        }
        $path = self::localPath($key);
        if (!is_file($path)) {
            throw new PeiyinException('FILE_MISSING', '音频文件不存在', 404);
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new PeiyinException('FILE_MISSING', '音频文件读取失败', 500);
        }
        return $bytes;
    }

    /**
     * 读取对象字节；对象不存在时返回空串而不是抛异常。
     *
     * 用于「探测/清理」这类允许缺失的路径：缺失本身就是要处理的一种结果，
     * 用异常表达会让调用方拿 try/catch 当 if 用。
     */
    public static function tryRead(string $key): string
    {
        try {
            return self::read($key);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 作品短时下载地址。
     * ttl 由调用方裁剪到「不超过作品剩余保存期」；这里只做下限保护，
     * 不能反过来抬高 ttl（否则签名链接会活得比保存期还久）。
     */
    public static function signedUrl(array $work, int $ttl, bool $attachment = true): string
    {
        $ttl = max(1, $ttl);
        if (self::disk() === 'cos') {
            return self::cosSignedUrl((string)$work['storage_key'], $ttl, $attachment ? self::filename($work) : '');
        }

        $exp  = time() + $ttl;
        $sig  = self::localSignature((int)$work['id'], $exp);
        $base = rtrim((string)request()->domain(), '/');
        return $base . '/v1/files/' . $work['id'] . '?exp=' . $exp . '&sig=' . $sig . ($attachment ? '&dl=1' : '');
    }

    public static function localSignature(int $workId, int $exp): string
    {
        $secret = (string)Config::get('buildadmin.token.key', 'peiyin');
        return hash_hmac('sha256', 'work:' . $workId . ':' . $exp, $secret);
    }

    /**
     * 任意对象的预签名下载地址（不限作品）。仅 COS 分支支持。
     * 用于「存储连通性自检」这类不经过作品表的场景。
     */
    public static function presignObject(string $key, int $ttl, string $filename = ''): string
    {
        if (self::disk() !== 'cos') {
            throw new PeiyinException('STORAGE_NOT_COS', '当前存储不是 COS，无法生成对象预签名地址', 400);
        }
        return self::cosSignedUrl($key, max(1, $ttl), $filename);
    }

    /** 对象的无签名地址，用于验证「匿名不可访问」；不含任何密钥 */
    public static function objectUrl(string $key): string
    {
        $conf = self::cos();
        return 'https://' . self::cosHost($conf) . '/' . ltrim($key, '/');
    }

    /** COS 配置是否齐全（不自检就没有意义跑下去） */
    public static function cosConfigured(): bool
    {
        foreach (['bucket', 'region', 'secret_id', 'secret_key'] as $need) {
            if (trim((string)Config::get('peiyin.storage.cos.' . $need, '')) === '') {
                return false;
            }
        }
        return true;
    }

    public static function filename(array $work): string
    {
        $title = (string)($work['title'] ?? '配音');
        $title = preg_replace('/[\\\\\\/\\:*?"<>|\\s]+/u', '-', $title) ?: '配音';
        $title = mb_substr($title, 0, 40, 'UTF-8');
        return $title . '-' . $work['id'] . '.mp3';
    }

    /**
     * 本地私有存储根目录。
     * 注意：不能用 runtime_path()——多应用模式下它会带上当前应用名（如 runtime\v1\），
     * 导致 CLI（worker）写入与 HTTP（下载）读取落在不同目录。这里固定用 root_path()。
     */
    public static function localRoot(): string
    {
        return rtrim(root_path(), '/\\') . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'private';
    }

    protected static function localPath(string $key): string
    {
        return self::localRoot() . DIRECTORY_SEPARATOR . str_replace(['..', '\\'], ['', '/'], $key);
    }

    // ---------------- COS ----------------

    protected static function cos(): array
    {
        $conf = (array)Config::get('peiyin.storage.cos', []);
        foreach (['bucket', 'region', 'secret_id', 'secret_key'] as $need) {
            if (empty($conf[$need])) {
                throw new PeiyinException('STORAGE_NOT_CONFIGURED', '对象存储尚未配置', 503);
            }
        }
        return $conf;
    }

    protected static function cosHost(array $conf): string
    {
        return $conf['bucket'] . '.cos.' . $conf['region'] . '.myqcloud.com';
    }

    protected static function cosPut(string $key, string $bytes, string $mime): void
    {
        $conf = self::cos();
        $host = self::cosHost($conf);
        $path = '/' . ltrim($key, '/');
        $now  = time();
        $signTime    = $now . ';' . ($now + 600);
        $httpString  = "put\n{$path}\n\nhost={$host}\n";
        $stringToSign = "sha1\n{$signTime}\n" . sha1($httpString) . "\n";
        $signKey     = hash_hmac('sha1', $signTime, $conf['secret_key']);
        $signature   = hash_hmac('sha1', $stringToSign, $signKey);
        $auth = 'q-sign-algorithm=sha1&q-ak=' . $conf['secret_id'] . '&q-sign-time=' . $signTime
            . '&q-key-time=' . $signTime . '&q-header-list=host&q-url-param-list=&q-signature=' . $signature;

        $ch = curl_init('https://' . $host . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'PUT',
            CURLOPT_POSTFIELDS     => $bytes,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $auth,
                'Content-Type: ' . $mime,
                'Host: ' . $host,
            ],
        ]);
        $res  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($res === false || $code < 200 || $code >= 300) {
            throw new PeiyinException('STORAGE_FAILED', '对象存储上传失败（HTTP ' . $code . '）', 500);
        }
    }

    /**
     * COS 读取原始字节。
     * 只要拿到 2xx 与成功响应头就认定对象存在；4xx 一律当作「不可用」，交给上层按业务语义处理。
     */
    protected static function cosGet(string $key): string
    {
        if (trim($key) === '') {
            throw new PeiyinException('FILE_MISSING', '音频文件不存在', 404);
        }
        $conf = self::cos();
        $host = self::cosHost($conf);
        $path = '/' . ltrim($key, '/');
        $now  = time();
        $signTime     = $now . ';' . ($now + 600);
        $httpString   = "get\n{$path}\n\nhost={$host}\n";
        $stringToSign = "sha1\n{$signTime}\n" . sha1($httpString) . "\n";
        $signKey      = hash_hmac('sha1', $signTime, $conf['secret_key']);
        $signature    = hash_hmac('sha1', $stringToSign, $signKey);
        $auth = 'q-sign-algorithm=sha1&q-ak=' . $conf['secret_id'] . '&q-sign-time=' . $signTime
            . '&q-key-time=' . $signTime . '&q-header-list=host&q-url-param-list=&q-signature=' . $signature;

        $ch = curl_init('https://' . $host . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'GET',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $auth,
                'Host: ' . $host,
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new PeiyinException('STORAGE_FAILED', '对象存储读取失败：' . $err, 500);
        }
        if ($code === 404) {
            throw new PeiyinException('FILE_MISSING', '音频文件不存在', 404);
        }
        if ($code < 200 || $code >= 300) {
            throw new PeiyinException('STORAGE_FAILED', '对象存储读取失败（HTTP ' . $code . '）', 500);
        }
        if ($body === '') {
            throw new PeiyinException('FILE_MISSING', '音频文件为空', 404);
        }

        return (string)$body;
    }

    protected static function cosDelete(string $key): bool
    {
        $conf = self::cos();
        $host = self::cosHost($conf);
        $path = '/' . ltrim($key, '/');
        $now  = time();
        $signTime     = $now . ';' . ($now + 600);
        $httpString   = "delete\n{$path}\n\nhost={$host}\n";
        $stringToSign = "sha1\n{$signTime}\n" . sha1($httpString) . "\n";
        $signKey      = hash_hmac('sha1', $signTime, $conf['secret_key']);
        $signature    = hash_hmac('sha1', $stringToSign, $signKey);
        $auth = 'q-sign-algorithm=sha1&q-ak=' . $conf['secret_id'] . '&q-sign-time=' . $signTime
            . '&q-key-time=' . $signTime . '&q-header-list=host&q-url-param-list=&q-signature=' . $signature;

        $ch = curl_init('https://' . $host . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $auth, 'Host: ' . $host],
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code >= 200 && $code < 300;
    }

    /**
     * COS 预签名 URL（GET）。
     *
     * 采用官方「请求签名」规则（q-sign-algorithm=sha1）：
     *   SignKey      = HMAC-SHA1(SecretKey, KeyTime)
     *   HttpString   = method\npath\nHttpParameters\nHttpHeaders\n
     *   StringToSign = "sha1"\n KeyTime\n SHA1(HttpString)\n
     *   Signature    = HMAC-SHA1(SignKey, StringToSign)
     * 其中 HttpParameters / HttpHeaders 的 key 需小写并按字典序，value 需 UrlEncode。
     *
     * 关键点：凡是出现在最终 URL 里的查询参数（这里是 response-content-disposition）
     * 都必须参与 HttpString 并列入 q-url-param-list，否则服务端校验不通过。
     */
    protected static function cosSignedUrl(string $key, int $ttl, string $filename = ''): string
    {
        $conf = self::cos();
        $host = self::cosHost($conf);
        $path = '/' . ltrim($key, '/');
        $now  = time();
        $signTime = $now . ';' . ($now + $ttl);

        $params = [];
        if ($filename !== '') {
            $params['response-content-disposition'] = 'attachment; filename="' . $filename . '"';
        }
        ksort($params);

        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = strtolower((string)$k) . '=' . rawurlencode((string)$v);
        }
        $httpParameters = implode('&', $pairs);
        $urlParamList   = implode(';', array_keys($params));

        $httpString   = "get\n{$path}\n{$httpParameters}\nhost={$host}\n";
        $stringToSign = "sha1\n{$signTime}\n" . sha1($httpString) . "\n";
        $signKey      = hash_hmac('sha1', $signTime, $conf['secret_key']);
        $signature    = hash_hmac('sha1', $stringToSign, $signKey);

        $query = $httpParameters === '' ? '' : $httpParameters . '&';

        return 'https://' . $host . $path . '?' . $query
            . 'q-sign-algorithm=sha1'
            . '&q-ak=' . $conf['secret_id']
            . '&q-sign-time=' . $signTime
            . '&q-key-time=' . $signTime
            . '&q-header-list=host'
            . '&q-url-param-list=' . $urlParamList
            . '&q-signature=' . $signature;
    }
}
