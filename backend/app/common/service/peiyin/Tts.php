<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;

/**
 * 语音合成调用。
 *
 * 两个独立分支，各自解析各自的协议，不共用错误处理：
 *   - doubao_v3：豆包语音 V3 HTTP SSE（当前启用）
 *   - volcano(las_tts)：火山 LAS 算子 SSE（保留，可回退）
 *   - sse_mock：本机模拟上游（仅开发）
 */
class Tts
{
    /**
     * @return array{bytes:string, request_id:string, usage_characters:int, frames:int}
     */
    public static function synthesize(array $voice, string $text, array $params, int $userId, ?array $account = null): array
    {
        $provider = (string)($voice['provider'] ?? 'volcano');

        if ($provider === 'doubao_v3') {
            return self::synthesizeDoubao($voice, $text, $params, $userId, $account);
        }

        if ($provider === 'sse_mock' && !Voices::devToolsEnabled()) {
            throw new PeiyinException('PROVIDER_DISABLED', '当前环境不允许使用本地模拟上游', 500);
        }

        $endpoint = (string)Config::get('peiyin.tts.endpoint', '');
        $apiKey   = (string)Config::get('peiyin.tts.api_key', '');
        if ($endpoint === '') {
            throw new PeiyinException('CONFIG_MISSING', '语音服务尚未配置完成，请稍后重试', 503, 'tts.endpoint 为空');
        }
        if ($provider !== 'sse_mock' && ($apiKey === '' || (string)($voice['speaker'] ?? '') === '')) {
            throw new PeiyinException(
                'CONFIG_MISSING',
                '语音服务尚未配置完成，请稍后重试',
                503,
                'api_key=' . ($apiKey === '' ? '空' : '已配置') . ' speaker=' . ($voice['speaker'] ?? '')
            );
        }

        $body = self::buildBody($voice, $text, $params, $userId);

        $audio   = '';
        $frames  = 0;
        $usage   = 0;
        $reqId   = '';
        $buffer  = '';
        $done    = false;
        $ended   = false;
        $innerErr = null;
        $rawHead = '';

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT        => (int)Config::get('peiyin.tts.timeout', 120),
            CURLOPT_CONNECTTIMEOUT => (int)Config::get('peiyin.tts.connect_timeout', 10),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: text/event-stream',
                'Authorization: Bearer ' . ($apiKey !== '' ? $apiKey : 'local-dev'),
            ],
            CURLOPT_WRITEFUNCTION  => function ($curl, string $chunk) use (
                &$audio, &$frames, &$usage, &$reqId, &$buffer, &$done, &$ended, &$innerErr, &$rawHead
            ) {
                if (strlen($rawHead) < 2000) {
                    $rawHead .= $chunk;
                }
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line   = rtrim(substr($buffer, 0, $pos), "\r");
                    $buffer = substr($buffer, $pos + 1);
                    if ($line === '' || strpos($line, 'data:') !== 0) {
                        continue;
                    }
                    $payload = trim(substr($line, 5));
                    if ($payload === '[DONE]') {
                        $done = true;
                        continue;
                    }
                    $outer = json_decode($payload, true);
                    if (!is_array($outer)) {
                        continue;
                    }
                    if (!empty($outer['metadata']['request_id'])) {
                        $reqId = (string)$outer['metadata']['request_id'];
                    }
                    $inner = isset($outer['data']) && is_string($outer['data']) ? json_decode($outer['data'], true) : null;
                    if (!is_array($inner) || !array_key_exists('code', $inner)) {
                        continue;
                    }
                    $code = (int)$inner['code'];
                    if ($code === 0) {
                        if (!empty($inner['data']) && is_string($inner['data'])) {
                            $bin = base64_decode($inner['data'], true);
                            if ($bin !== false && $bin !== '') {
                                $audio .= $bin;
                                $frames++;
                            }
                        }
                    } elseif ($code === 20000000) {
                        $ended = true;
                        $usage = (int)($inner['usage']['text_words'] ?? 0);
                    } else {
                        $innerErr = ['code' => (string)$code, 'message' => (string)($inner['message'] ?? '')];
                    }
                }
                return strlen($chunk);
            },
        ]);

        $ok        = curl_exec($ch);
        $httpCode  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        $errno     = curl_errno($ch);
        curl_close($ch);

        if ($ok === false || $errno !== 0) {
            // 断流/超时：状态不明，交给调用方标记为待核查，不自动重试收费接口
            throw new PeiyinException(
                $errno === CURLE_OPERATION_TIMEDOUT ? 'UPSTREAM_TIMEOUT' : 'UPSTREAM_INTERRUPTED',
                '与语音服务的连接中断，任务已暂停',
                502,
                'errno=' . $errno . ' curl=' . $curlError
            );
        }

        if ($httpCode !== 200) {
            $code = self::errorCodeFromBody($rawHead, $httpCode);
            throw new PeiyinException(
                $code,
                $httpCode === 429 ? '当前合成请求较多，请稍后重试' : '语音合成暂时不可用，请稍后重试',
                $httpCode === 429 ? 429 : 502,
                'http=' . $httpCode . ' body=' . mb_substr($rawHead, 0, 500, 'UTF-8')
            );
        }

        if ($innerErr !== null) {
            // 与 synthesizeDoubao 保持一致：错误码同样走 doubaoErrorMessage，
            // 避免同一个上游错误在两个入口拿到两套互相矛盾的话术。
            throw new PeiyinException(
                'UPSTREAM_' . $innerErr['code'],
                self::doubaoErrorMessage((string)$innerErr['code']),
                502,
                'inner_code=' . $innerErr['code'] . ' msg=' . $innerErr['message']
            );
        }

        if (!$ended || !$done) {
            throw new PeiyinException(
                'UPSTREAM_INCOMPLETE',
                '语音合成未正常完成，任务已暂停',
                502,
                'ended=' . var_export($ended, true) . ' done=' . var_export($done, true) . ' frames=' . $frames
            );
        }
        if ($frames === 0 || $audio === '') {
            throw new PeiyinException('UPSTREAM_EMPTY', '语音服务未返回音频，请稍后重试', 502, 'frames=0');
        }

        return [
            'bytes'            => $audio,
            'request_id'       => $reqId,
            'usage_characters' => $usage,
            'frames'           => $frames,
        ];
    }

    /**
     * 豆包语音 V3 HTTP SSE 一次性合成。
     *
     * 协议要点（与 LAS 不同，故单独实现）：
     *   - 鉴权在请求头：X-Api-Key + X-Api-Resource-Id（新版控制台无需 AppID）
     *   - 请求体没有 operator_id/operator_version 那层包装，直接 user + req_params
     *   - additions 必须是 **JSON 字符串**（传对象会被上游拒绝）
     *   - 事件形如 "event:<id>" + "data:<json>"；音频在 event 352（data 为 base64）
     *   - 成功结束 = 收到 code=20000000（event 152）；没有 [DONE] 标记，不能等它
     *   - 失败事件 event 153 + code 非 0/非 20000000
     *
     * @return array{bytes:string, request_id:string, usage_characters:int, frames:int}
     */
    protected static function synthesizeDoubao(array $voice, string $text, array $params, int $userId, ?array $account = null): array
    {
        // 账号来自后台「合成账号」（已解密），未传时回落到配置文件，兼容迁移前的老任务
        $endpoint = trim((string)($account['endpoint'] ?? ''));
        $apiKey   = trim((string)($account['credential'] ?? ''));
        if ($endpoint === '' && $apiKey === '') {
            $endpoint = trim((string)Config::get('peiyin.doubao.endpoint', ''));
            $apiKey   = trim((string)Config::get('peiyin.doubao.api_key', ''));
        }
        $resource = trim((string)($voice['resource_id'] ?? ''));
        $speaker  = trim((string)($voice['speaker'] ?? ''));

        if ($endpoint === '' || $apiKey === '' || $resource === '' || $speaker === '') {
            throw new PeiyinException(
                'CONFIG_MISSING',
                '语音服务尚未配置完成，请稍后重试',
                503,
                'endpoint=' . ($endpoint === '' ? '空' : '已配置')
                . ' api_key=' . ($apiKey === '' ? '空' : '已配置')
                . ' resource=' . $resource
                . ' speaker=' . $speaker
            );
        }

        $clientReqId = sprintf(
            '%08x-%04x-%04x-%04x-%012x',
            time(),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffffffffffff)
        );

        $body = self::buildDoubaoBody($voice, $text, $params, $userId);

        $audio    = '';
        $frames   = 0;
        $usage    = 0;
        $logid    = '';
        $buffer   = '';
        $curEvent = '';
        $finished = false;
        $eventErr = null;
        $rawHead  = '';

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT        => (int)Config::get('peiyin.doubao.timeout', 120),
            CURLOPT_CONNECTTIMEOUT => (int)Config::get('peiyin.doubao.connect_timeout', 15),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: text/event-stream',
                'X-Api-Key: ' . $apiKey,
                'X-Api-Resource-Id: ' . $resource,
                'X-Api-Request-Id: ' . $clientReqId,
            ],
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$logid) {
                if (stripos($line, 'X-Tt-Logid:') === 0) {
                    $logid = trim(substr($line, 11));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => function ($curl, string $chunk) use (
                &$audio, &$frames, &$usage, &$buffer, &$curEvent, &$finished, &$eventErr, &$rawHead
            ) {
                if (strlen($rawHead) < 2000) {
                    $rawHead .= $chunk;
                }
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line   = rtrim(substr($buffer, 0, $pos), "\r");
                    $buffer = substr($buffer, $pos + 1);
                    if ($line === '') {
                        continue;
                    }
                    if (strpos($line, 'event:') === 0) {
                        $curEvent = trim(substr($line, 6));
                        continue;
                    }
                    if (strpos($line, 'data:') !== 0) {
                        continue;
                    }
                    $json = json_decode(trim(substr($line, 5)), true);
                    if (!is_array($json)) {
                        continue;
                    }
                    $code = (string)($json['code'] ?? '');

                    if ($code === '0') {
                        if (!empty($json['data']) && is_string($json['data'])) {
                            $bin = base64_decode($json['data'], true);
                            if ($bin !== false && $bin !== '') {
                                $audio .= $bin;
                                $frames++;
                            }
                        }
                        continue;
                    }
                    if ($code === '20000000') {
                        $finished = true;
                        $usage    = (int)($json['usage']['text_words'] ?? 0);
                        continue;
                    }
                    if ($eventErr === null) {
                        $eventErr = [
                            'event'   => $curEvent,
                            'code'    => $code,
                            'message' => (string)($json['message'] ?? ''),
                        ];
                    }
                }
                return strlen($chunk);
            },
        ]);

        $ok        = curl_exec($ch);
        $httpCode  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno     = curl_errno($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($ok === false || $errno !== 0) {
            throw new PeiyinException(
                $errno === CURLE_OPERATION_TIMEDOUT ? 'UPSTREAM_TIMEOUT' : 'UPSTREAM_INTERRUPTED',
                '与语音服务的连接中断，任务已暂停',
                502,
                'errno=' . $errno . ' curl=' . $curlError . ' logid=' . $logid
            );
        }

        if ($httpCode !== 200) {
            throw new PeiyinException(
                $httpCode === 401 ? 'UPSTREAM_UNAUTHORIZED' : ($httpCode === 429 ? 'UPSTREAM_BUSY' : 'UPSTREAM_SERVER_ERROR'),
                $httpCode === 429 ? '当前合成请求较多，请稍后重试' : '语音合成暂时不可用，请稍后重试',
                $httpCode === 429 ? 429 : 502,
                'http=' . $httpCode . ' logid=' . $logid . ' body=' . mb_substr($rawHead, 0, 500, 'UTF-8')
            );
        }

        if ($eventErr !== null) {
            throw new PeiyinException(
                'DOUBAO_' . $eventErr['code'],
                self::doubaoErrorMessage($eventErr['code']),
                502,
                'event=' . $eventErr['event'] . ' code=' . $eventErr['code']
                . ' message=' . $eventErr['message'] . ' logid=' . $logid . ' req=' . $clientReqId
            );
        }

        // 成功条件：收到 code=20000000 且确实有音频。不等 [DONE]（V3 没有这个标记）。
        if (!$finished) {
            throw new PeiyinException(
                'UPSTREAM_INCOMPLETE',
                '语音合成未正常完成，任务已暂停',
                502,
                'missing code=20000000, frames=' . $frames . ' logid=' . $logid . ' req=' . $clientReqId
            );
        }
        if ($frames === 0 || $audio === '') {
            throw new PeiyinException(
                'UPSTREAM_EMPTY',
                '语音服务未返回音频，请稍后重试',
                502,
                'frames=0 logid=' . $logid . ' req=' . $clientReqId
            );
        }

        return [
            'bytes'            => $audio,
            'request_id'       => $logid !== '' ? $logid : $clientReqId,
            'usage_characters' => $usage,
            'frames'           => $frames,
        ];
    }

    protected static function buildDoubaoBody(array $voice, string $text, array $params, int $userId): string
    {
        $speed  = (float)($params['speed'] ?? 1);
        $volume = (float)($params['volume'] ?? 1);
        $pitch  = (int)($params['pitch'] ?? 0);

        $reqParams = [
            'text'         => $text,
            'speaker'      => (string)$voice['speaker'],
            // 官方口径：speech_rate / loudness_rate 均为 [-50,100]，100=2.0 倍、-50=0.5 倍、默认 0
            'audio_params' => [
                'format'        => 'mp3',
                'sample_rate'   => (int)Config::get('peiyin.doubao.sample_rate', 24000),
                'bit_rate'      => (int)Config::get('peiyin.doubao.bit_rate', 64000),
                'speech_rate'   => (int)round(($speed - 1) * 100),
                'loudness_rate' => (int)round(($volume - 1) * 100),
            ],
            // 必须是 JSON 字符串；传对象会被上游拒（实测 code=55000000）
            'additions'    => json_encode(['post_process' => ['pitch' => $pitch]], JSON_UNESCAPED_UNICODE),
        ];
        if (!empty($voice['model'])) {
            $reqParams['model'] = (string)$voice['model'];
        }

        return json_encode([
            'user'       => ['uid' => 'u' . $userId],
            'req_params' => $reqParams,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 豆包 V3 的失败码 → 用户话术（原始码只进日志）
     *
     * ⚠️ 2026-11 修复：此处曾把 55000000 统一映射成「语音合成暂时不可用，请稍后重试」。
     * 实测证明 55000000 是**永久性配置错误**（音色与资源版本不匹配），重试一万次也不会成功，
     * 却因为文案写着「请稍后重试」而被当成临时故障反复排查，掩盖了真实原因。
     *
     * 因此这里按**错误性质**分三类，话术必须能指导用户做对下一步动作：
     *   - 配置类（重试无用，需管理员改配置）：不要出现「稍后重试」字样
     *   - 额度类（等一等可能恢复，或需扩容）：可以提示稍后重试，但要说明是额度问题
     *   - 输入类（用户自己能改）：直接告诉怎么改
     */
    protected static function doubaoErrorMessage(string $code): string
    {
        return match ($code) {
            // ---- 输入类：用户自己能改 ----
            '40402003' => '文案超出语音服务的长度限制',

            // ---- 配置类：重试无用，必须改后台配置 ----
            // 音色绑定的 resource_id 与 speaker 所属资源不一致（或音色不属于当前账号）
            '55000000' => '该音色与当前资源版本不匹配，需管理员在后台修正音色资源版本',
            // 请求的资源未授权给该账号
            '45000030' => '当前账号未获得该语音资源的授权，需在语音控制台开通',

            // ---- 额度类：可能稍后恢复 ----
            // 并发超限（同时合成的请求过多，或该资源并发配额为 0）
            '45000292' => '当前合成并发已达上限，请稍后重试；若持续出现请联系管理员核查并发配额',
            '45000000' => '该音色当前不可用（授权或并发受限）',

            default    => '语音合成失败，请稍后重试',
        };
    }

    protected static function buildBody(array $voice, string $text, array $params, int $userId): string
    {
        $speed   = (float)($params['speed'] ?? 1);
        $volume  = (float)($params['volume'] ?? 1);
        $pitch   = (int)($params['pitch'] ?? 0);

        $reqParams = [
            'text'         => $text,
            'speaker'      => (string)$voice['speaker'],
            'audio_params' => [
                'format'       => 'mp3',
                'sample_rate'  => (int)Config::get('peiyin.tts.sample_rate', 24000),
                'bit_rate'     => (int)Config::get('peiyin.tts.bit_rate', 64000),
                'speech_rate'  => (int)round(($speed - 1) * 100),
                'loudness_rate' => (int)round(($volume - 1) * 100),
            ],
            'additions'    => json_encode(['post_process' => ['pitch' => $pitch]], JSON_UNESCAPED_UNICODE),
        ];
        if (!empty($voice['model'])) {
            $reqParams['model'] = (string)$voice['model'];
        }

        return json_encode([
            'operator_id'      => (string)($voice['operator'] ?? 'las_tts'),
            'operator_version' => (string)($voice['operator_version'] ?? 'v1'),
            'data'             => [
                'stream'      => true,
                // resource_id 必须与已授权 speaker 的版本一致（seed-tts-* 合成 / seed-icl-* 复刻），
                // 不能沿用本地 mock 用的占位值，所以这里不给默认值。
                'resource_id' => (string)($voice['resource_id'] ?? ''),
                'user'        => ['uid' => 'u' . $userId],
                'req_params'  => $reqParams,
            ],
        ], JSON_UNESCAPED_UNICODE);
    }

    protected static function errorCodeFromBody(string $body, int $httpCode): string
    {
        $json = json_decode($body, true);
        foreach (['code', 'error_code', 'error'] as $key) {
            if (is_array($json) && !empty($json[$key]) && is_string($json[$key])) {
                return 'UPSTREAM_' . $json[$key];
            }
        }
        return match (true) {
            $httpCode === 401 => 'UPSTREAM_UNAUTHORIZED',
            $httpCode === 429 => 'UPSTREAM_BUSY',
            $httpCode >= 500  => 'UPSTREAM_SERVER_ERROR',
            default           => 'UPSTREAM_ERROR',
        };
    }
}
