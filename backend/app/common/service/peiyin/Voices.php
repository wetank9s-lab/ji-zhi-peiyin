<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;
use think\facade\Db;

/**
 * 音色目录：后台表 peiyin_voice 驱动，用户端只看到公开字段。
 *
 * - 对外 ID（code）保持不变（如 clear_female），作品与任务里的 voice_id 继续用它；
 * - 表还没建/还没迁数据时回落到 config/peiyin.php，避免迁移窗口期内服务不可用；
 * - speaker / resource_id / 账号任一缺失都视为不可用，不伪造 speaker。
 */
class Voices
{
    private static function tableReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                Db::name('peiyin_voice')->limit(1)->select();
                $ready = true;
            } catch (\Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** 全部音色（内部结构），$onlyAvailable 时只返回上架且配置完整的 */
    public static function all(bool $onlyAvailable = true): array
    {
        $rows = self::rows();
        $out  = [];
        foreach ($rows as $row) {
            $voice = self::normalize($row);
            if ($onlyAvailable && !self::isAvailable($voice)) {
                continue;
            }
            $out[] = $voice;
        }
        usort($out, fn($a, $b) => ($b['sort'] <=> $a['sort']) ?: ($a['id'] <=> $b['id']));
        return $out;
    }

    private static function rows(): array
    {
        if (self::tableReady()) {
            $rows = Db::name('peiyin_voice')->select()->toArray();
            if ($rows !== []) {
                return $rows;
            }
        }
        // 回落：迁移前仍按配置文件跑，避免中途不可用
        $out = [];
        foreach ((array)Config::get('peiyin.voices', []) as $i => $v) {
            $out[] = [
                'id'            => $i + 1,
                'code'          => (string)($v['id'] ?? ''),
                'name'          => (string)($v['name'] ?? ''),
                'cover'         => '',
                'intro'         => (string)($v['description'] ?? ''),
                'tags'          => '',
                'sample_url'    => '',
                'sort'          => 0,
                'status'        => 1,
                'is_default'    => $i === 0 ? 1 : 0,
                'account_id'    => 0,
                'provider'      => (string)($v['provider'] ?? 'doubao_v3'),
                'speaker'       => (string)($v['speaker'] ?? ''),
                'resource_id'   => (string)($v['resource_id'] ?? ''),
                'model'         => (string)($v['model'] ?? ''),
                'capabilities'  => json_encode($v['capabilities'] ?? [], JSON_UNESCAPED_UNICODE),
                'license_note'  => '',
                'verify_state'  => 'validated',
            ];
        }
        return $out;
    }

    private static function normalize(array $row): array
    {
        return [
            'id'           => (int)$row['id'],
            'id_code'      => (string)$row['code'],
            'code'         => (string)$row['code'],
            'name'         => (string)$row['name'],
            'description'  => (string)($row['intro'] ?? ''),
            'intro'        => (string)($row['intro'] ?? ''),
            // 简介文字色：只影响本音色卡片上的简介，不改变分类、语音属性或卡片底色。
            // 空串 = 用主题默认次级文字色（老数据天然为空）。
            'intro_color'  => (string)($row['intro_color'] ?? ''),
            'cover'        => (string)($row['cover'] ?? ''),
            'tags'         => (string)($row['tags'] ?? ''),
            'category_id'  => (int)($row['category_id'] ?? 0),
            'sample_url'   => (string)($row['sample_url'] ?? ''),
            'icon'         => 'mic',
            'tone'         => 'warm',
            'sort'         => (int)$row['sort'],
            'status'       => (int)$row['status'],
            'is_default'   => (int)$row['is_default'],
            'account_id'   => (int)($row['account_id'] ?? 0),
            'provider'     => (string)$row['provider'],
            'speaker'      => (string)$row['speaker'],
            'resource_id'  => (string)$row['resource_id'],
            'resource_pending' => (int)($row['resource_pending'] ?? 0),
            'model'        => (string)($row['model'] ?? ''),
            'capabilities' => json_decode((string)($row['capabilities'] ?? ''), true) ?: [],
            'license_note' => (string)($row['license_note'] ?? ''),
            'verify_state' => (string)($row['verify_state'] ?? 'pending'),
            'verify_note'  => (string)($row['verify_note'] ?? ''),
            'verified_at'  => (string)($row['verified_at'] ?? ''),
        ];
    }

    public static function isAvailable(array $voice): bool
    {
        if ((int)($voice['status'] ?? 1) !== 1) {
            return false;
        }
        $speaker    = trim((string)($voice['speaker'] ?? ''));
        $resourceId = trim((string)($voice['resource_id'] ?? ''));
        if ($speaker === '' || $resourceId === '') {
            return false;
        }

        $provider = (string)($voice['provider'] ?? 'doubao_v3');
        if ($provider === 'sse_mock') {
            return self::devToolsEnabled();
        }
        if ($provider !== 'doubao_v3' && $provider !== 'volcano') {
            return false;
        }

        // 账号必须存在、启用、且已配凭据
        $accountId = (int)($voice['account_id'] ?? 0);
        if ($accountId > 0 && self::tableReady()) {
            $acc = Db::name('peiyin_synth_account')->where('id', $accountId)->find();
            return $acc && (int)$acc['status'] === 1 && (string)$acc['credential_enc'] !== '';
        }

        // 未关联账号（迁移前的老配置）仍看 .env 里的 key
        if ($provider === 'doubao_v3') {
            return trim((string)Config::get('peiyin.doubao.api_key', '')) !== '';
        }
        return trim((string)Config::get('peiyin.tts.api_key', '')) !== '';
    }

    /** 按对外 ID 取原始行（不看上下架），供后台测试与编辑使用 */
    public static function rawByCode(string $code): ?array
    {
        if (!self::tableReady()) {
            return null;
        }
        $row = Db::name('peiyin_voice')->where('code', $code)->find();
        return $row ? self::normalize($row) : null;
    }

    public static function find(string $code): ?array
    {
        foreach (self::all() as $voice) {
            if ((string)$voice['code'] === $code) {
                return $voice;
            }
        }
        return null;
    }

    /** 默认音色（只会在可用音色里选），没有则返回第一个可用的 */
    public static function defaultCode(): string
    {
        $available = self::all();
        foreach ($available as $v) {
            if ((int)$v['is_default'] === 1) {
                return (string)$v['code'];
            }
        }
        return $available ? (string)$available[0]['code'] : '';
    }

    /**
     * 配置指纹：provider + speaker + resource + 账号 + 账号凭据版本。
     * 任何一项变化都会让此前的「已验证」失效，避免沿用旧结论。
     */
    public static function fingerprintFor(array $v): string
    {
        $accountId      = (int)($v['account_id'] ?? 0);
        $accountVersion = 0;
        if ($accountId > 0 && self::tableReady()) {
            $acc = Db::name('peiyin_synth_account')->where('id', $accountId)->find();
            $accountVersion = $acc ? (int)$acc['key_version'] : 0;
        }
        return hash('sha256', implode('|', [
            (string)($v['provider'] ?? ''),
            (string)($v['speaker'] ?? ''),
            (string)($v['resource_id'] ?? ''),
            $accountId,
            $accountVersion,
        ]));
    }

    /** 只有「测试合成」成功才允许标记验证通过；调用方是 SynthProbe */
    public static function markVerified(int $id, string $note): void
    {
        $row = Db::name('peiyin_voice')->where('id', $id)->find();
        if (!$row) {
            throw new PeiyinException('NOT_FOUND', '音色不存在', 404);
        }
        $fp = self::fingerprintFor($row);
        Db::name('peiyin_voice')->where('id', $id)->update([
            'verify_state'         => 'validated',
            'verified_fingerprint' => $fp,
            'verified_at'          => date('Y-m-d H:i:s'),
            'verify_note'          => mb_substr($note, 0, 200),
            'updated_at'           => date('Y-m-d H:i:s'),
        ]);
    }

    /** 测试失败只记录结果，不改变验证状态 */
    public static function noteProbeFailure(int $id, string $note): void
    {
        Db::name('peiyin_voice')->where('id', $id)->update([
            'verify_note' => mb_substr($note, 0, 200),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 用户端公开结构，不含 speaker / resource / 账号 / 授权备注。
     *
     * @param array $tagRows 该音色的标签关联（VoiceTags::forVoices 的结果），只输出启用的
     */
    public static function toPublic(array $voice, array $tagRows = []): array
    {
        $caps = SynthSettings::capabilitiesFor($voice);
        return [
            'id'           => (string)$voice['code'],
            'name'         => (string)$voice['name'],
            'description'  => (string)$voice['description'],
            // 简介色：非法/空值统一回落到默认色，前端直接拿去绑定 style 即可。
            // 注意这里只输出「颜色」，绝不输出任何可拼接的样式字符串。
            'introColor'   => self::publicIntroColor((string)($voice['intro_color'] ?? '')),
            'cover'        => (string)($voice['cover'] ?? ''),
            'tags'         => VoiceTags::publicForVoice($tagRows),
            'icon'         => (string)$voice['icon'],
            'tone'         => (string)$voice['tone'],
            'sampleUrl'    => (string)($voice['sample_url'] ?? ''),
            'isDefault'    => (int)($voice['is_default'] ?? 0) === 1,
            'capabilities' => [
                'speed'  => (bool)$caps['speed']['enabled'],
                'volume' => (bool)$caps['volume']['enabled'],
                'pitch'  => (bool)$caps['pitch']['enabled'],
            ],
            'limits'       => $caps,
        ];
    }

    /**
     * 简介颜色容错：非法值/空值一律回落默认色。
     * 读既有数据（可能被人工改过库）时不能抛异常，否则整页音色列表会挂。
     */
    private static function publicIntroColor(string $raw): string
    {
        try {
            $c = TagStyle::normalizeColor($raw);
        } catch (\Throwable $e) {
            return TagStyle::DEFAULT_INTRO;
        }
        return $c === '' ? TagStyle::DEFAULT_INTRO : $c;
    }

    /** 用户端列表：音色 + 结构化标签（只含启用标签） */
    public static function publicAll(): array
    {
        $list = self::all();
        $tagMap = VoiceTags::forVoices(array_map(static fn($v) => (int)$v['id'], $list));
        $out = [];
        foreach ($list as $v) {
            $out[] = self::toPublic($v, $tagMap[(int)$v['id']] ?? []);
        }
        return $out;
    }

    public static function adminList(): array
    {
        $rows   = self::tableReady() ? Db::name('peiyin_voice')->order('sort desc, id asc')->select()->toArray() : [];
        $accs   = self::tableReady() ? Db::name('peiyin_synth_account')->column('name', 'id') : [];
        $out    = [];
        $tagMap = VoiceTags::forVoices(array_map(static fn($r) => (int)$r['id'], $rows));
        foreach ($rows as $row) {
            $v = self::normalize($row);
            $v['account_name'] = $accs[$v['account_id']] ?? '';
            // 后台标签：含停用项，编辑时能正确回显并标「已停用」
            $v['tags']    = $tagMap[$v['id']] ?? [];
            $v['tag_ids'] = array_map(static fn($t) => (int)$t['id'], $v['tags']);
            $v['available']    = self::isAvailable($v);
            $v['capabilities'] = [
                'speed'  => (bool)($v['capabilities']['speed'] ?? false),
                'volume' => (bool)($v['capabilities']['volume'] ?? false),
                'pitch'  => (bool)($v['capabilities']['pitch'] ?? false),
            ];
            // 最近一次成功的测试结果，详情里可直接试听/用作试听
            $probe = Db::name('peiyin_voice_probe')->where('voice_id', $v['id'])->where('result', 'ok')
                ->order('id', 'desc')->field('id,url,created_at,used_as_sample')->find();
            $v['latest_probe'] = $probe ?: null;
            $out[] = $v;
        }
        return $out;
    }

    public static function save(array $in, int $adminId): array
    {
        if (!self::tableReady()) {
            throw new PeiyinException('NOT_MIGRATED', '音色表尚未初始化，请先执行迁移', 500);
        }

        $id   = (int)($in['id'] ?? 0);
        $code = trim((string)($in['code'] ?? ''));
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写音色名称', 400);
        }
        if ($code === '' || !preg_match('/^[a-z0-9_\-]{2,40}$/', $code)) {
            throw new PeiyinException('PARAM_INVALID', '对外 ID 只能用小写字母、数字、下划线和短横线', 400);
        }

        $accountId = (int)($in['account_id'] ?? 0);
        if ($accountId > 0) {
            $acc = Db::name('peiyin_synth_account')->where('id', $accountId)->find();
            if (!$acc) {
                throw new PeiyinException('PARAM_INVALID', '所属合成账号不存在', 400);
            }
            if ((int)$acc['status'] !== 1) {
                throw new PeiyinException('PARAM_INVALID', '所属合成账号已停用，不能挂新音色', 400);
            }
        }

        // 没传 capabilities 时保留原值：避免脚本/部分更新把已有的能力项冲成 false
        $capsIn = $in['capabilities'] ?? null;
        if (!is_array($capsIn) && $id > 0) {
            $existRow = Db::name('peiyin_voice')->where('id', $id)->find();
            $capsIn   = json_decode((string)($existRow['capabilities'] ?? ''), true) ?: [];
        }
        $capsIn = is_array($capsIn) ? $capsIn : [];
        $caps = [
            'speed'  => (bool)($capsIn['speed'] ?? false),
            'volume' => (bool)($capsIn['volume'] ?? false),
            'pitch'  => (bool)($capsIn['pitch'] ?? false),
        ];

        $data = [
            'code'         => $code,
            'name'         => mb_substr($name, 0, 60),
            'cover'        => mb_substr(trim((string)($in['cover'] ?? '')), 0, 255),
            'intro'        => mb_substr(trim((string)($in['intro'] ?? '')), 0, 255),
            // 旧的自由文本标签与主分类已成历史字段：本轮起只读不写，
            // 不在这里清空或改写，避免把运营以前录的内容抹掉（标签改用 tag_ids 关联表）
            'sample_url'   => mb_substr(trim((string)($in['sample_url'] ?? '')), 0, 255),
            'sort'         => (int)($in['sort'] ?? 0),
            'status'       => (int)($in['status'] ?? 0) === 1 ? 1 : 0,
            'account_id'   => $accountId,
            'provider'     => (string)($in['provider'] ?? 'doubao_v3'),
            'speaker'      => mb_substr(trim((string)($in['speaker'] ?? '')), 0, 60),
            'resource_id'  => mb_substr(trim((string)($in['resource_id'] ?? '')), 0, 60),
            'model'        => mb_substr(trim((string)($in['model'] ?? '')), 0, 60),
            'capabilities' => json_encode($caps, JSON_UNESCAPED_UNICODE),
            'license_note' => mb_substr(trim((string)($in['license_note'] ?? '')), 0, 255),
            'updated_at'   => date('Y-m-d H:i:s'),
        ];

        // ---- 简介文字色：只在请求显式带了该键时才写 ----
        // 与标签配色同理：不传 = 不改，传空串 = 恢复默认色。
        // 简介色只影响本音色卡片上的简介文字，不参与任何分类/语音/计费语义。
        if (array_key_exists('introColor', $in) || array_key_exists('intro_color', $in)) {
            $data['intro_color'] = TagStyle::normalizeColor(
                $in['introColor'] ?? $in['intro_color'] ?? '',
                '简介文字颜色'
            );
        }

        // 验证状态只由「配置指纹是否与验证记录一致」决定，前端传来的值一律不作数：
        // 改 speaker / 资源版本 / 关联账号（或该账号换过 Key）都会自动回到未验证。
        // 资源版本没核实过：不允许上架、不允许标记验证成功，测试合成也会被拦下
        $resourcePending = (int)($in['resource_pending'] ?? 0) === 1 ? 1 : 0;
        $data['resource_pending'] = $resourcePending;
        if ($resourcePending) {
            $data['status'] = 0;
        }

        $fingerprint = self::fingerprintFor($data);
        $data['verified_fingerprint'] = '';
        $data['verify_state']         = 'pending';

        $wantDefault = (int)($in['is_default'] ?? 0) === 1;

        // 只有显式传了 tag_ids 才动关联；不传表示这次保存不涉及标签
        $tagIds = null;
        if (array_key_exists('tag_ids', $in)) {
            $tagIds = VoiceTags::normalizeForVoice($in['tag_ids'], $id);
        }

        // 音色本体与标签关联写在同一个事务里：要么都成，要么都不成
        return Db::transaction(function () use ($data, $id, $code, $in, $wantDefault, $fingerprint, $adminId, $tagIds) {
            if ($id > 0) {
                $row = Db::name('peiyin_voice')->where('id', $id)->find();
                if (!$row) {
                    throw new PeiyinException('NOT_FOUND', '音色不存在', 404);
                }
                if ($code !== (string)$row['code']) {
                    throw new PeiyinException('PARAM_INVALID', '对外 ID 创建后不可修改', 400);
                }
                // 下架默认音色：必须指定替代项
                if ((int)$row['is_default'] === 1 && $data['status'] === 0) {
                    $replacement = (int)($in['replacement_id'] ?? 0);
                    if ($replacement <= 0 || $replacement === $id) {
                        throw new PeiyinException('DEFAULT_NEEDS_REPLACEMENT', '这是默认音色，下架前请先指定替代音色', 409);
                    }
                    self::assertCanBeDefault($replacement);
                    Db::name('peiyin_voice')->where('id', $replacement)->update(['is_default' => 1, 'updated_at' => date('Y-m-d H:i:s')]);
                    $data['is_default'] = 0;
                }
                $keepVerified = ((string)($row['verified_fingerprint'] ?? '') !== ''
                    && (string)$row['verified_fingerprint'] === $fingerprint
                    && (string)$row['verify_state'] === 'validated');
                if ($keepVerified) {
                    $data['verify_state']         = 'validated';
                    $data['verified_fingerprint'] = $fingerprint;
                } elseif ((string)$row['verify_state'] === 'validated') {
                    $data['verify_note'] = '配置已变更，需重新测试验证';
                }
                Db::name('peiyin_voice')->where('id', $id)->update($data);
                if ($wantDefault) {
                    self::assertCanBeDefault($id, $data);
                    self::clearOtherDefaults($id);
                    Db::name('peiyin_voice')->where('id', $id)->update(['is_default' => 1]);
                }
                if ($tagIds !== null) {
                    VoiceTags::syncVoice($id, $tagIds);
                }
                Grants::logAdmin($adminId, 'save_voice', 0, 0, ['voice_id' => $id], '保存音色 ' . $data['name']);
                return ['id' => $id, 'updated' => true];
            }

            $exists = Db::name('peiyin_voice')->where('code', $code)->find();
            if ($exists) {
                throw new PeiyinException('PARAM_INVALID', '对外 ID 已存在', 400);
            }
            $data['created_at'] = date('Y-m-d H:i:s');
            $newId = (int)Db::name('peiyin_voice')->insertGetId($data);
            if ($wantDefault) {
                self::assertCanBeDefault($newId, $data);
                self::clearOtherDefaults($newId);
                Db::name('peiyin_voice')->where('id', $newId)->update(['is_default' => 1]);
            }
            if ($tagIds !== null) {
                VoiceTags::syncVoice($newId, $tagIds);
            }
            Grants::logAdmin($adminId, 'create_voice', 0, 0, ['voice_id' => $newId], '新增音色 ' . $data['name']);
            return ['id' => $newId, 'created' => true];
        });
    }

    /** 默认音色必须上架、配置完整、账号可用 */
    private static function assertCanBeDefault(int $id, array $override = []): void
    {
        $row = Db::name('peiyin_voice')->where('id', $id)->find();
        if (!$row) {
            throw new PeiyinException('NOT_FOUND', '音色不存在', 404);
        }
        $merged = array_merge(self::normalize($row), $override);
        if ((int)$merged['status'] !== 1) {
            throw new PeiyinException('DEFAULT_INVALID', '默认音色必须是已上架状态', 409);
        }
        if (!self::isAvailable($merged)) {
            throw new PeiyinException('DEFAULT_INVALID', '默认音色的 speaker、resource_id 或合成账号不完整', 409);
        }
    }

    private static function clearOtherDefaults(int $exceptId): void
    {
        Db::name('peiyin_voice')->where('id', '<>', $exceptId)->where('is_default', 1)
            ->update(['is_default' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    public static function devToolsEnabled(): bool
    {
        return (bool)Config::get('peiyin.dev_tools.enabled', false)
            && strtolower((string)env('APP_ENV', 'local')) !== 'production';
    }
}
