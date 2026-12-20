<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 合成账号：供应商账号 → 应用/密钥配置。
 *
 * - 一个账号一行，可并存多条；同一账号轮换凭据时 key_version +1，便于追溯；
 * - 凭据只用 AES-256-GCM 存密文，主密钥在 .env 的 PEIYIN_CRED_KEY，不落库；
 * - 对外只返回掩码；解密只发生在调用上游前一刻，且不写日志。
 * - endpoint 不由用户自由填写：按 provider 从白名单常量取，避免变成任意 URL 请求器。
 */
class SynthAccounts
{
    /** 已支持/保留的 provider 与其端点（白名单） */
    public const PROVIDERS = [
        'doubao_v3' => [
            'label'    => '火山引擎·豆包语音',
            'endpoint' => 'https://openspeech.bytedance.com/api/v3/tts/unidirectional/sse',
            'open'     => true,
        ],
        'volcano'   => [
            'label'    => '火山引擎·LAS 算子',
            'endpoint' => '',
            'open'     => false, // 保留枚举，端点未开放，不能通过后台启用
        ],
    ];

    public static function providers(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $code => $meta) {
            $out[] = ['code' => $code, 'label' => $meta['label'], 'open' => $meta['open']];
        }
        return $out;
    }

    public static function endpointOf(string $provider): string
    {
        if (!isset(self::PROVIDERS[$provider]) || !self::PROVIDERS[$provider]['open']) {
            throw new PeiyinException('PROVIDER_UNSUPPORTED', '该供应商暂不支持', 400);
        }
        return (string)self::PROVIDERS[$provider]['endpoint'];
    }

    // ---- 凭据加解密 ----

    private static function key(): string
    {
        $raw = self::masterKey();
        if ($raw === null) {
            throw new PeiyinException('CRED_KEY_MISSING', '凭据主密钥未配置，无法保存或读取凭据', 500);
        }
        return $raw;
    }

    /**
     * 读取并校验主密钥（32 字节，支持 base64: 前缀）。
     * 缺失或格式不合法返回 null，由调用方决定怎么处理；**不会**生成新密钥或改写 .env，
     * 否则已有合成凭据将无法解密。
     */
    public static function masterKey(): ?string
    {
        $raw = (string)env('PEIYIN_CRED_KEY', '');
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, 'base64:')) {
            $raw = (string)base64_decode(substr($raw, 7), true);
        }
        return strlen($raw) === 32 ? $raw : null;
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            throw new PeiyinException('CRED_EMPTY', '凭据不能为空', 400);
        }
        $iv     = random_bytes(12);
        $tag    = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new PeiyinException('CRED_ENCRYPT_FAILED', '凭据加密失败', 500);
        }
        return base64_encode($iv . $tag . $cipher);
    }

    /** 仅在调用上游前使用；调用方不得把它写日志或返回给前端 */
    public static function decrypt(string $enc): string
    {
        $raw = (string)base64_decode($enc, true);
        if (strlen($raw) < 29) {
            throw new PeiyinException('CRED_BROKEN', '凭据密文损坏，请重新保存凭据', 500);
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new PeiyinException('CRED_BROKEN', '凭据解密失败，请重新保存凭据', 500);
        }
        return $plain;
    }

    private static function mask(?string $enc): string
    {
        if (!$enc) {
            return '';
        }
        try {
            $plain = self::decrypt($enc);
        } catch (\Throwable $e) {
            return '****';
        }
        $len = strlen($plain);
        if ($len <= 8) {
            return str_repeat('*', max(4, $len));
        }
        return substr($plain, 0, 4) . str_repeat('*', 6) . substr($plain, -2);
    }

    // ---- 列表 / 读取 ----

    /** 后台列表用：凭据一律掩码，密文不出服务层 */
    public static function adminList(): array
    {
        $rows = Db::name('peiyin_synth_account')->order('id', 'asc')->select()->toArray();
        $voices = Db::name('peiyin_voice')->field('account_id, count(*) as c')->group('account_id')->select()->toArray();
        $verRows = Db::name('peiyin_credential_version')->field('account_id, count(*) as c')->group('account_id')->select()->toArray();
        $verCount = [];
        foreach ($verRows as $v) {
            $verCount[(int)$v['account_id']] = (int)$v['c'];
        }
        $count  = [];
        foreach ($voices as $v) {
            $count[(int)$v['account_id']] = (int)$v['c'];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'             => (int)$r['id'],
                'name'           => (string)$r['name'],
                'owner'          => (string)$r['owner'],
                'app_note'       => (string)$r['app_note'],
                'provider'       => (string)$r['provider'],
                'provider_label' => self::PROVIDERS[$r['provider']]['label'] ?? $r['provider'],
                'endpoint'       => (string)$r['endpoint'],
                'credential'     => $r['credential_enc'] ? '已配置' : '未配置',
                'credential_mask' => self::mask($r['credential_enc']),
                'key_version'    => (int)$r['key_version'],
                'version_count'  => $verCount[(int)$r['id']] ?? 0,
                'resource_hint'  => (string)$r['resource_hint'],
                'status'         => (int)$r['status'],
                'voice_count'    => $count[(int)$r['id']] ?? 0,
                'created_at'     => (string)$r['created_at'],
                'updated_at'     => (string)$r['updated_at'],
            ];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        return Db::name('peiyin_synth_account')->where('id', $id)->find() ?: null;
    }

    /** 内部使用：带明文凭据，只允许 Tts 调用，不返回给控制器 */
    public static function resolveForCall(int $id, int $version = 0): array
    {
        $row = self::find($id);
        if (!$row) {
            throw new PeiyinException('ACCOUNT_MISSING', '合成账号不存在', 500);
        }
        if ((int)$row['status'] !== 1) {
            throw new PeiyinException('ACCOUNT_DISABLED', '合成账号已停用', 500);
        }

        // 任务带了版本号就按那一版读取：后台换 Key 不会把已提交任务的凭据改掉
        $enc = '';
        if ($version > 0) {
            $ver = Db::name('peiyin_credential_version')->where('account_id', $id)->where('version', $version)->find();
            if (!$ver) {
                throw new PeiyinException('CRED_VERSION_MISSING', '该任务引用的凭据版本已不存在', 500);
            }
            $enc = (string)$ver['credential_enc'];
        } else {
            $enc = (string)$row['credential_enc'];
        }

        if ($enc === '') {
            throw new PeiyinException('ACCOUNT_NO_CRED', '合成账号未配置凭据', 500);
        }

        return [
            'id'          => (int)$row['id'],
            'name'        => (string)$row['name'],
            'provider'    => (string)$row['provider'],
            'endpoint'    => (string)$row['endpoint'] ?: self::endpointOf((string)$row['provider']),
            'credential'  => self::decrypt($enc),
            'key_version' => $version > 0 ? $version : (int)$row['key_version'],
        ];
    }

    // ---- 写入 ----

    /** 留空 credential 表示保持原值；不传端点，端点由 provider 决定 */
    public static function save(array $in, int $adminId): array
    {
        $id       = (int)($in['id'] ?? 0);
        $name     = trim((string)($in['name'] ?? ''));
        $provider = (string)($in['provider'] ?? 'doubao_v3');
        $status   = (int)($in['status'] ?? 1) === 1 ? 1 : 0;

        if ($name === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写内部名称', 400);
        }
        $endpoint = self::endpointOf($provider);

        $now  = date('Y-m-d H:i:s');
        $data = [
            'name'          => mb_substr($name, 0, 60),
            'owner'         => mb_substr(trim((string)($in['owner'] ?? '')), 0, 60),
            'app_note'      => mb_substr(trim((string)($in['app_note'] ?? '')), 0, 120),
            'provider'      => $provider,
            'endpoint'      => $endpoint,
            'resource_hint' => mb_substr(trim((string)($in['resource_hint'] ?? '')), 0, 200),
            'status'        => $status,
            'updated_at'    => $now,
        ];

        $credential = trim((string)($in['credential'] ?? ''));
        if ($credential !== '') {
            $data['credential_enc'] = self::encrypt($credential);
        }

        if ($id > 0) {
            $row = self::find($id);
            if (!$row) {
                throw new PeiyinException('NOT_FOUND', '合成账号不存在', 404);
            }
            // 停用检查：还有音色挂着这个账号时不允许停用，历史记录一律保留
            if ($status === 0 && (int)$row['status'] === 1) {
                $used = (int)Db::name('peiyin_voice')->where('account_id', $id)->count();
                if ($used > 0) {
                    throw new PeiyinException('ACCOUNT_IN_USE', '还有 ' . $used . ' 个音色关联该账号，先改关联再停用', 409);
                }
            }
            if ($credential !== '') {
                $data['key_version'] = (int)$row['key_version'] + 1; // 轮换只加版本，不覆盖旧版本
            }
            Db::startTrans();
            try {
                Db::name('peiyin_synth_account')->where('id', $id)->update($data);
                if ($credential !== '') {
                    self::addVersion($id, (int)$data['key_version'], (string)$data['credential_enc'], '凭据轮换');
                }
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                throw $e;
            }
            return ['id' => $id, 'updated' => true, 'key_version' => $data['key_version'] ?? (int)$row['key_version']];
        }

        if ($credential === '') {
            throw new PeiyinException('PARAM_INVALID', '新增账号必须填写凭据', 400);
        }
        $data['created_at'] = $now;
        Db::startTrans();
        try {
            $newId = (int)Db::name('peiyin_synth_account')->insertGetId($data);
            self::addVersion($newId, 1, (string)$data['credential_enc'], '初始凭据');
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return ['id' => $newId, 'created' => true];
    }

    /** 凭据版本：旧版本一律保留，任务按 account_id + version 回读 */
    private static function addVersion(int $accountId, int $version, string $enc, string $note): void
    {
        $exists = Db::name('peiyin_credential_version')->where('account_id', $accountId)->where('version', $version)->find();
        if ($exists) {
            return;
        }
        Db::name('peiyin_credential_version')->insert([
            'account_id'     => $accountId,
            'version'        => $version,
            'credential_enc' => $enc,
            'note'           => $note,
            'created_at'     => date('Y-m-d H:i:s'),
        ]);
    }

    /** 账号的凭据版本数量，仅用于后台展示 */
    public static function versionCount(int $accountId): int
    {
        return (int)Db::name('peiyin_credential_version')->where('account_id', $accountId)->count();
    }
}
