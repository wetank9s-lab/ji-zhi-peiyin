<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 音色「测试合成」：管理员主动点击才会真正调用供应商，会消耗供应商额度。
 *
 * - 不扣普通用户额度：这里不触碰 Quota / 账本，userId 传 0；
 * - 默认禁止外呼：$allowOutbound 必须由后台控制器显式传 true，脚本一律被拒；
 * - 资源版本待确认的音色直接拒绝，不拿未核实的版本去打接口；
 * - 每次结果都落库（音色/参数/账号版本/时间/音频），管理员试听后自行决定是否用作试听；
 * - 成功才标记「已验证」，失败只记录，不重试、不换 Key。
 */
class SynthProbe
{
    public const TEXT = '音色测试';

    /**
     * @param bool $allowOutbound 必须由调用方显式开启。脚本/批处理默认 false，
     *                            杜绝「顺手跑一下脚本就打到供应商」的非必要外呼。
     */
    public static function test(int $voiceId, int $adminId, bool $allowOutbound = false): array
    {
        if (!$allowOutbound) {
            throw new PeiyinException('OUTBOUND_DISABLED', '测试合成会真实调用供应商，需由管理员在后台手动触发', 403);
        }

        $row = Db::name('peiyin_voice')->where('id', $voiceId)->find();
        if (!$row) {
            throw new PeiyinException('NOT_FOUND', '音色不存在', 404);
        }
        if ((int)($row['resource_pending'] ?? 0) === 1) {
            throw new PeiyinException('RESOURCE_UNCONFIRMED', '资源版本待确认，先核实后再测试', 409);
        }

        $voice = Voices::rawByCode((string)$row['code']);
        if (!$voice) {
            throw new PeiyinException('NOT_FOUND', '音色不存在', 404);
        }
        if (trim((string)$voice['speaker']) === '' || trim((string)$voice['resource_id']) === '') {
            throw new PeiyinException('VOICE_NOT_READY', '请先填写上游音色 ID 与资源版本', 409);
        }

        $accountId = (int)$voice['account_id'];
        if ($accountId <= 0) {
            throw new PeiyinException('VOICE_NOT_READY', '请先关联合成账号', 409);
        }

        $params  = ['speed' => 1.0, 'volume' => 1.0, 'pitch' => 0];
        $started = microtime(true);

        try {
            $account = SynthAccounts::resolveForCall($accountId, 0);
            $result  = Tts::synthesize($voice, self::TEXT, $params, 0, $account);
        } catch (PeiyinException $e) {
            self::writeRecord([
                'voice_id' => $voiceId, 'voice_code' => (string)$voice['code'],
                'account_id' => $accountId, 'params' => $params,
                'result' => 'failed', 'error_code' => $e->bizCode, 'admin_id' => $adminId,
            ]);
            // ⚠️ 2026-11 修复：原来只写 getMessage()，把 bizCode（真实上游错误码）丢了。
            // 后果是「验证说明」里只有「语音合成暂时不可用，请稍后重试」这类话术，
            // 管理员看不出到底是资源不匹配、未授权还是并发超限，只能反复重试。
            // 现在把错误码一并写进验证说明，让后台一眼能定位到是哪类问题。
            $note = $e->getMessage();
            if ($e->bizCode !== '') {
                $note .= '（错误码 ' . $e->bizCode . '）';
            }
            Voices::noteProbeFailure($voiceId, '测试失败：' . $note);
            Grants::logAdmin($adminId, 'synth_probe_failed', 0, 0, [
                'voice_id' => $voiceId, 'voice_code' => (string)$voice['code'],
                'account_id' => $accountId, 'code' => $e->bizCode,
            ], '音色测试失败');
            throw $e;
        }

        $ms  = (int)round((microtime(true) - $started) * 1000);
        $url = self::storeAudio($voiceId, (string)$result['bytes']);

        $probeId = self::writeRecord([
            'voice_id' => $voiceId, 'voice_code' => (string)$voice['code'],
            'account_id' => $accountId, 'params' => $params, 'url' => $url,
            'bytes' => strlen((string)$result['bytes']), 'duration_ms' => $ms,
            'provider_request_id' => (string)($result['request_id'] ?? ''),
            'result' => 'ok', 'admin_id' => $adminId,
        ]);

        Voices::markVerified($voiceId, '测试成功 ' . $ms . 'ms / ' . strlen((string)$result['bytes']) . ' 字节');
        Grants::logAdmin($adminId, 'synth_probe_ok', 0, 0, [
            'voice_id' => $voiceId, 'voice_code' => (string)$voice['code'],
            'account_id' => $accountId, 'probe_id' => $probeId,
            'ms' => $ms, 'bytes' => strlen((string)$result['bytes']),
        ], '音色测试通过');

        return [
            'probe_id'    => $probeId,
            'url'         => $url,
            'duration_ms' => $ms,
            'bytes'       => strlen((string)$result['bytes']),
            'frames'      => (int)($result['frames'] ?? 0),
        ];
    }

    /** 管理员试听后主动选择，才把这次结果替换成正式试听素材 */
    public static function useAsSample(int $probeId, int $adminId): array
    {
        $probe = Db::name('peiyin_voice_probe')->where('id', $probeId)->find();
        if (!$probe) {
            throw new PeiyinException('NOT_FOUND', '测试记录不存在', 404);
        }
        if ((string)$probe['result'] !== 'ok' || (string)$probe['url'] === '') {
            throw new PeiyinException('PROBE_NOT_USABLE', '这次测试没有可用音频', 409);
        }

        Db::name('peiyin_voice')->where('id', (int)$probe['voice_id'])->update([
            'sample_url' => (string)$probe['url'],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Db::name('peiyin_voice_probe')->where('voice_id', (int)$probe['voice_id'])->update(['used_as_sample' => 0]);
        Db::name('peiyin_voice_probe')->where('id', $probeId)->update(['used_as_sample' => 1]);

        Grants::logAdmin($adminId, 'voice_sample_from_probe', 0, 0, [
            'voice_id' => (int)$probe['voice_id'], 'probe_id' => $probeId,
        ], '用测试结果替换音色试听');

        return ['voice_id' => (int)$probe['voice_id'], 'url' => (string)$probe['url']];
    }

    /** 最近一次成功的测试（供详情展示试听与「用作试听」入口） */
    public static function latestOk(int $voiceId): ?array
    {
        $row = Db::name('peiyin_voice_probe')->where('voice_id', $voiceId)->where('result', 'ok')
            ->order('id', 'desc')->find();
        return $row ?: null;
    }

    /** 测试音频放公开目录（试听素材本来就该公开，不动用户作品桶） */
    private static function storeAudio(int $voiceId, string $bytes): string
    {
        $dir = rtrim((string)app()->getRootPath(), '/\\') . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'voice-probe';
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            throw new PeiyinException('STORAGE_FAILED', '试听音频保存失败', 500);
        }
        $name = 'v' . $voiceId . '-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.mp3';
        if (file_put_contents($dir . DIRECTORY_SEPARATOR . $name, $bytes) === false) {
            throw new PeiyinException('STORAGE_FAILED', '试听音频保存失败', 500);
        }
        return '/storage/voice-probe/' . $name;
    }

    private static function writeRecord(array $in): int
    {
        $accountId  = (int)($in['account_id'] ?? 0);
        $accVersion = 0;
        if ($accountId > 0) {
            $accVersion = (int)Db::name('peiyin_synth_account')->where('id', $accountId)->value('key_version');
        }

        return (int)Db::name('peiyin_voice_probe')->insertGetId([
            'voice_id'            => (int)$in['voice_id'],
            'voice_code'          => (string)$in['voice_code'],
            'account_id'          => $accountId,
            'account_version'     => $accVersion,
            'params_json'         => json_encode($in['params'] ?? [], JSON_UNESCAPED_UNICODE),
            'url'                 => (string)($in['url'] ?? ''),
            'bytes'               => (int)($in['bytes'] ?? 0),
            'duration_ms'         => (int)($in['duration_ms'] ?? 0),
            'provider_request_id' => (string)($in['provider_request_id'] ?? ''),
            'result'              => (string)($in['result'] ?? 'ok'),
            'error_code'          => (string)($in['error_code'] ?? ''),
            'used_as_sample'      => 0,
            'admin_id'            => (int)($in['admin_id'] ?? 0),
            'created_at'          => date('Y-m-d H:i:s'),
        ]);
    }
}
