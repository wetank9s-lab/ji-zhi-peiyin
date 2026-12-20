<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;
use think\facade\Db;

/**
 * 生成任务：提交（幂等 + 预占）、worker 抢占、对外输出。
 * 对外 id 用任务 id，作品与任务一一对应（peiyin_work.task_id）。
 */
class Tasks
{
    public static function create(int $userId, array $input, string $idemKey): array
    {
        $idemKey = trim($idemKey);
        if ($idemKey === '' || strlen($idemKey) > 80) {
            throw new PeiyinException('IDEMPOTENCY_KEY_REQUIRED', '缺少有效的 Idempotency-Key', 400);
        }

        $text = trim((string)($input['text'] ?? ''));
        $text = str_replace("\r\n", "\n", $text);
        if ($text === '') {
            throw new PeiyinException('TEXT_EMPTY', '请先输入需要配音的文案');
        }
        // 字符上限由后台「合成设置」决定，改完下一单即生效
        $settings = SynthSettings::get();
        $maxChars = (int)$settings['maxChars'];
        $characters = mb_strlen($text, 'UTF-8');
        if ($characters > $maxChars) {
            throw new PeiyinException('TEXT_TOO_LONG', '文案超出字数上限（' . $maxChars . ' 字符）', 400);
        }

        $voice = Voices::find((string)($input['voiceId'] ?? ''));
        if (!$voice) {
            throw new PeiyinException('VOICE_UNAVAILABLE', '该音色暂不可用', 400);
        }

        $params = self::normalizeParams($input, $voice);
        // 背景音乐：校验 → 冻结快照。任何一项不可用都明确报错，
        // 绝不「悄悄降级成不带音乐」——用户选了音乐却拿到纯人声，比直接报错更糟。
        $music = self::normalizeMusic($input, $userId);

        // V1.1 消耗来源：member（默认，普通会员额度）/ package（邀请礼包）。
        // 只在明确传了 quotaSource 且合法时才采信；其它一律回落到 member，
        // 不信任前端任意值（也不信任前端直接传 grant_id）。
        $quotaSource = Quota::SOURCE_MEMBER;
        $rawSource = (string)($input['quotaSource'] ?? '');
        if ($rawSource === Quota::SOURCE_PACKAGE) {
            $quotaSource = Quota::SOURCE_PACKAGE;
        }

        // V1.1 换包：用户主动「结束当前礼包、改用下一份」。仅 source=package 时生效，
        // 由前端在「当前礼包不足但存在下一份」时二次确认后显式传 true。
        $switchPackage = $quotaSource === Quota::SOURCE_PACKAGE
            && !empty($input['switchPackage']);

        // request_hash 纳入 quotaSource（及 switchPackage）：同一幂等键下若更换消耗来源
        // 或切换换包意图，会被判定为「不同内容」而拒绝（IDEMPOTENCY_CONFLICT），
        // 而不是静默复用旧任务、让用户误以为换来源/换包成功、实际却仍按旧语义消费。
        //
        // ⚠️ V1.0 → V1.1 发布兼容（非常重要，改之前先读）：
        // V1.0 的 hash 只含 [text, voiceId, params, musicHash]，没有 quotaSource/switchPackage。
        // 发布后若只用新 hash 比对，**所有发布前已存在的任务**在同一幂等键重试时都会
        // 算出不同的 hash → 被判定 IDEMPOTENCY_CONFLICT 409 —— 用户的幂等重试全部失效，
        // 这是不可接受的回归。
        //
        // 因此：对「来源=member 且非换包」这一类**唯一可能是 V1.0 遗留**的请求，
        // 额外计算一个 legacy hash（与 V1.0 完全一致的参数顺序），在比对时一并接受。
        //   - member 请求语义在 V1.0/V1.1 完全相同（都是普通会员额度），接受 legacy hash
        //     不会让「不同内容」被误复用：text/音色/参数/音乐任一项变了，新老 hash 都会变。
        //   - package 来源、或 switchPackage=true 的请求，V1.0 根本不存在，不存在遗留任务，
        //     因此**不带 legacy 兼容**，仍用严格新 hash —— 保证来源互斥不被绕过。
        $hash   = hash('sha256', json_encode([$text, $voice['id'], $params, $music['hash_part'], $quotaSource, $switchPackage], JSON_UNESCAPED_UNICODE));
        $legacyHash = ($quotaSource === Quota::SOURCE_MEMBER && !$switchPackage)
            ? hash('sha256', json_encode([$text, $voice['id'], $params, $music['hash_part']], JSON_UNESCAPED_UNICODE))
            : null;

        $existing = Db::name('peiyin_task')->where('user_id', $userId)->where('idem_key', $idemKey)->find();
        if ($existing) {
            return self::reuseExisting($existing, $hash, $legacyHash);
        }

        // 每用户同时进行中的任务上限（后台可调）；超限直接拒绝，不排队堆积
        $running = (int)Db::name('peiyin_task')->where('user_id', $userId)
            ->whereIn('status', ['queued', 'running'])->count();
        if ($running >= (int)$settings['maxRunning']) {
            throw new PeiyinException('TOO_MANY_RUNNING', '还有任务在进行中，完成后再提交', 429);
        }

        // 提交时的配置快照：只记 id/版本/参数与上限，不记任何密钥
        $accountId      = (int)($voice['account_id'] ?? 0);
        $accountVersion = 0;
        if ($accountId > 0) {
            $acc = Db::name('peiyin_synth_account')->where('id', $accountId)->find();
            $accountVersion = $acc ? (int)$acc['key_version'] : 0;
        }
        $voiceSnapshot = json_encode([
            'code'          => (string)$voice['code'],
            'name'          => (string)$voice['name'],
            'provider'      => (string)$voice['provider'],
            'speaker'       => (string)$voice['speaker'],
            'resource_id'   => (string)$voice['resource_id'],
            'model'         => (string)($voice['model'] ?? ''),
            'capabilities'  => (array)$voice['capabilities'],
            'account_id'    => $accountId,
        ], JSON_UNESCAPED_UNICODE);
        $configSnapshot = json_encode([
            'account_id'      => $accountId,
            'account_version' => $accountVersion,
            'params'          => $params,
            'limits'          => SynthSettings::capabilitiesFor($voice),
            'max_chars'       => $maxChars,
        ], JSON_UNESCAPED_UNICODE);

        try {
            $taskId = Db::transaction(function () use ($userId, $idemKey, $hash, $text, $characters, $voice, $params, $accountId, $accountVersion, $voiceSnapshot, $configSnapshot, $music, $quotaSource, $switchPackage) {
                $now = date('Y-m-d H:i:s');
                $id  = Db::name('peiyin_task')->insertGetId([
                    'user_id'      => $userId,
                    'idem_key'     => $idemKey,
                    'request_hash' => $hash,
                    'text'         => $text,
                    'characters'   => $characters,
                    'voice_id'     => (string)($voice['code'] ?? $voice['id']),
                    'voice_name'   => (string)$voice['name'],
                    'params_json'  => json_encode($params, JSON_UNESCAPED_UNICODE),
                    'status'       => 'queued',
                    'provider'     => (string)$voice['provider'],
                    'account_id'   => $accountId,
                    'account_version' => $accountVersion,
                    'voice_snapshot'  => $voiceSnapshot,
                    'config_snapshot' => $configSnapshot,
                    // 背景音乐：只记快照，不记文件路径以外的任何可变引用
                    'music_source'            => $music['source'],
                    'music_snapshot'          => $music['snapshot'] === null
                        ? null
                        : json_encode($music['snapshot'], JSON_UNESCAPED_UNICODE),
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);
                Quota::reserve($userId, $characters, (int)$id, $quotaSource, $switchPackage);
                return (int)$id;
            });
        } catch (\think\db\exception\PDOException $e) {
            // 并发同 key：唯一索引兜底，回读已存在任务
            $existing = Db::name('peiyin_task')->where('user_id', $userId)->where('idem_key', $idemKey)->find();
            if ($existing) {
                return self::reuseExisting($existing, $hash, $legacyHash);
            }
            throw $e;
        }

        return Db::name('peiyin_task')->where('id', $taskId)->find();
    }

    /**
     * 从任务快照还原音色：worker 必须用它，而不是重新读当前音色。
     * 老任务没有快照时返回 null，由调用方回落到当前音色（仅迁移前数据）。
     */
    public static function voiceFromSnapshot(array $task): ?array
    {
        $snap = json_decode((string)($task['voice_snapshot'] ?? ''), true);
        if (!is_array($snap) || (string)($snap['code'] ?? '') === '') {
            return null;
        }
        return [
            'id'           => 0,
            'id_code'      => (string)$snap['code'],
            'code'         => (string)$snap['code'],
            'name'         => (string)($snap['name'] ?? ''),
            'description'  => '',
            'status'       => 1,
            'is_default'   => 0,
            'account_id'   => (int)($snap['account_id'] ?? 0),
            'provider'     => (string)($snap['provider'] ?? ''),
            'speaker'      => (string)($snap['speaker'] ?? ''),
            'resource_id'  => (string)($snap['resource_id'] ?? ''),
            'model'        => (string)($snap['model'] ?? ''),
            'capabilities' => (array)($snap['capabilities'] ?? []),
        ];
    }

    /**
     * 幂等复用判定。
     *
     * @param string      $hash       本次按 V1.1 算法算出的 hash
     * @param string|null $legacyHash 仅「member 且非换包」请求才有：V1.0 算法 hash
     *                                （用于兼容发布前遗留任务的重试，详见 create() 内注释）
     */
    protected static function reuseExisting(array $task, string $hash, ?string $legacyHash = null): array
    {
        $stored = (string)$task['request_hash'];
        if ($stored !== $hash && ($legacyHash === null || $stored !== $legacyHash)) {
            throw new PeiyinException('IDEMPOTENCY_CONFLICT', '相同请求编号不能用于不同内容，请重新提交', 409);
        }
        return $task;
    }

    /**
     * 参数按音色真实能力收敛，服务端为准。
     *
     * 口径：
     * - 未传 → 取中性默认值（1.0 / 1.0 / 0），这是合法的「不调节」；
     * - 传了但越界或非数字 → 明确报 PARAM_INVALID，**不静默改回默认值**；
     * - 传了但该音色不支持 → 明确报 PARAM_UNSUPPORTED，不假装生效。
     *
     * 取值范围与火山官方一致：语速/音量 0.5–2.0 倍，音调 -12–12。
     */
    public static function normalizeParams(array $input, array $voice): array
    {
        $caps = (array)($voice['capabilities'] ?? []);

        // 契约里 speed/volume/pitch 与 text、voiceId 同级。
        // 若客户端把它们塞进 params 对象，直接报错，避免「传了却被忽略、静默走默认值」。
        if (isset($input['params'])) {
            throw new PeiyinException(
                'PARAM_INVALID',
                '语速/音量/音调需与 text、voiceId 同级传递，不要嵌套在 params 里',
                400,
                'params=' . json_encode($input['params'], JSON_UNESCAPED_UNICODE)
            );
        }

        $settings = SynthSettings::get();
        $speed  = self::readNumber($input, 'speed', (float)$settings['defaults']['speed'], '语速');
        $volume = self::readNumber($input, 'volume', (float)$settings['defaults']['volume'], '音量');
        $pitch  = self::readNumber($input, 'pitch', (float)$settings['defaults']['pitch'], '音调');

        if ($speed < 0.5 || $speed > 2.0) {
            throw new PeiyinException('PARAM_INVALID', '语速需在 0.5 到 2.0 之间', 400, 'speed=' . $speed);
        }
        if ($volume < 0.5 || $volume > 2.0) {
            throw new PeiyinException('PARAM_INVALID', '音量需在 0.5 到 2.0 之间', 400, 'volume=' . $volume);
        }
        if ($pitch < -12 || $pitch > 12 || $pitch != (int)$pitch) {
            throw new PeiyinException('PARAM_INVALID', '音调需为 -12 到 12 之间的整数', 400, 'pitch=' . $pitch);
        }
        // 语速/音量按 0.1 一档，避免 0.55 这类值被静默四舍五入成 0.6
        if (abs($speed * 10 - round($speed * 10)) > 1e-6) {
            throw new PeiyinException('PARAM_INVALID', '语速需按 0.1 递增', 400, 'speed=' . $speed);
        }
        if (abs($volume * 10 - round($volume * 10)) > 1e-6) {
            throw new PeiyinException('PARAM_INVALID', '音量需按 0.1 递增', 400, 'volume=' . $volume);
        }

        if (empty($caps['speed']) && $speed !== 1.0) {
            throw new PeiyinException('PARAM_UNSUPPORTED', '该音色不支持调节语速', 400);
        }
        if (empty($caps['volume']) && $volume !== 1.0) {
            throw new PeiyinException('PARAM_UNSUPPORTED', '该音色不支持调节音量', 400);
        }
        if (empty($caps['pitch']) && (int)$pitch !== 0) {
            throw new PeiyinException('PARAM_UNSUPPORTED', '该音色不支持调节音调', 400);
        }

        // 后台配置的允许范围与步长：与前台展示同一份有效配置
        $eff = SynthSettings::capabilitiesFor($voice);
        foreach (['speed' => $speed, 'volume' => $volume, 'pitch' => $pitch] as $key => $value) {
            $lim = $eff[$key];
            if (!$lim['enabled']) {
                continue;
            }
            if ($value < $lim['min'] || $value > $lim['max']) {
                throw new PeiyinException(
                    'PARAM_INVALID',
                    '该项允许范围是 ' . $lim['min'] . ' 到 ' . $lim['max'],
                    400,
                    $key . '=' . $value
                );
            }
            if ($lim['step'] > 0 && abs(fmod($value - $lim['min'], $lim['step'])) > 1e-6 && abs(abs(fmod($value - $lim['min'], $lim['step'])) - $lim['step']) > 1e-6) {
                throw new PeiyinException('PARAM_INVALID', '该项需按 ' . $lim['step'] . ' 递增', 400, $key . '=' . $value);
            }
        }

        return [
            'speed'  => round($speed, 1),
            'volume' => round($volume, 1),
            'pitch'  => (int)$pitch,
        ];
    }

    /** 读取一个数值参数；传了但不是数字时明确报错，而不是当成默认值 */
    protected static function readNumber(array $input, string $key, float $default, string $label): float
    {
        if (!array_key_exists($key, $input) || $input[$key] === null || $input[$key] === '') {
            return $default;
        }
        $raw = $input[$key];
        if (!is_numeric($raw)) {
            throw new PeiyinException('PARAM_INVALID', $label . '必须是数字', 400, $key . '=' . json_encode($raw, JSON_UNESCAPED_UNICODE));
        }
        return (float)$raw;
    }

    /**
     * 背景音乐参数归整。
     *
     * 契约（与 text/voiceId 同级，不嵌套进 params）：
     *   musicSource   ''|'library'|'upload'   —— 不传/空 = 不使用背景音乐（独立关闭状态，不是第 0 级）
     *   musicId       曲库音乐 id（musicSource=library 时必填）
     *   uploadId      用户上传素材 id（musicSource=upload 时必填）
     *   musicVolume   1-5；不传取后台默认档位
     *
     * 返回 ['source' => …, 'snapshot' => array|null, 'hash_part' => mixed]
     * 快照一旦写入任务，后续改名/替换/改默认音量都不影响它。
     */
    public static function normalizeMusic(array $input, int $userId): array
    {
        $source = strtolower(trim((string)($input['musicSource'] ?? '')));
        if ($source === '' || $source === 'none') {
            // 显式带了 musicId / uploadId 却没说来源，属于自相矛盾：报错而不是忽略
            if ((int)($input['musicId'] ?? 0) > 0 || (int)($input['uploadId'] ?? 0) > 0) {
                throw new PeiyinException('PARAM_INVALID', '选择了音乐但没有指明来源，请重新选择', 400);
            }
            return ['source' => 'none', 'snapshot' => null, 'hash_part' => ['music' => 'none']];
        }

        $cfg = BgMusic::config();
        if (!$cfg['ready']) {
            throw new PeiyinException('MUSIC_DISABLED', '背景音乐功能暂未开放', 403);
        }

        $level = $input['musicVolume'] ?? null;
        if ($level === null || $level === '') {
            $level = $cfg['defaultLevel'];
        } elseif (!is_numeric($level)) {
            throw new PeiyinException('PARAM_INVALID', '背景音乐音量必须是数字', 400);
        }
        $level = (int)$level;
        if ($level < 1 || $level > 5) {
            throw new PeiyinException('PARAM_INVALID', '背景音乐音量需在 1 到 5 之间', 400, 'musicVolume=' . $level);
        }

        if ($source === 'library') {
            $musicId = (int)($input['musicId'] ?? 0);
            if ($musicId <= 0) {
                throw new PeiyinException('MUSIC_REQUIRED', '请选择要使用的背景音乐', 400);
            }
            $row  = BgMusic::resolveLibrary($musicId);
            $snap = Mixer::snapshot($row, $level, 'library', $musicId, (int)$row['version']);

            return ['source' => 'library', 'snapshot' => $snap, 'hash_part' => ['music' => 'library', 'id' => $musicId, 'v' => (int)$row['version'], 'level' => $level]];
        }

        if ($source === 'upload') {
            $uploadId = (int)($input['uploadId'] ?? 0);
            if ($uploadId <= 0) {
                throw new PeiyinException('MUSIC_REQUIRED', '请选择要使用的背景音乐', 400);
            }
            $row = BgMusic::resolveUpload($uploadId, $userId);
            $music = ['name' => (string)$row['name']];
            $snap  = Mixer::snapshot($music, $level, 'upload', 0, 1);
            $snap['upload_id'] = $uploadId;   // 上传素材没有版本线，用 id 精确锁定
            BgMusic::touchUpload($uploadId);

            return ['source' => 'upload', 'snapshot' => $snap, 'hash_part' => ['music' => 'upload', 'id' => $uploadId, 'level' => $level]];
        }

        throw new PeiyinException('PARAM_INVALID', '背景音乐来源不正确', 400, 'musicSource=' . $source);
    }

    /** 从任务读背景音乐快照；无音乐返回 null */
    public static function musicFromSnapshot(array $task): ?array
    {
        if ((string)($task['music_source'] ?? 'none') === 'none') {
            return null;
        }
        $snap = json_decode((string)($task['music_snapshot'] ?? ''), true);

        return is_array($snap) ? $snap : null;
    }

    /** 预览用：找到下一个排队任务但不认领（不改状态、不计尝试次数） */
    public static function claimNextForPreview(): ?array
    {
        return Db::name('peiyin_task')->where('status', 'queued')->order('id', 'asc')->find() ?: null;
    }

    /** worker 抢占一个排队任务（CAS，避免重复调用收费接口） */
    public static function claimNext(): ?array
    {
        $now  = date('Y-m-d H:i:s');
        $task = Db::name('peiyin_task')->where('status', 'queued')->order('id', 'asc')->find();
        if (!$task) {
            return null;
        }
        $affected = Db::name('peiyin_task')
            ->where('id', $task['id'])
            ->where('status', 'queued')
            ->update([
                'status'     => 'running',
                'started_at' => $now,
                'updated_at' => $now,
                'attempts'   => Db::raw('attempts + 1'),
            ]);
        if (!$affected) {
            return null;
        }
        return Db::name('peiyin_task')->where('id', $task['id'])->find();
    }

    /**
     * worker 完成收尾：只有仍处于 running 的任务才能转成 succeeded。
     *
     * 「超时回收」与「worker 完成」在这里互斥：两边都以
     * `UPDATE ... WHERE id=? AND status='running'` 的条件更新作为唯一入口，
     * InnoDB 会对该行加锁，先到的一方生效，另一方受影响行数为 0 直接放弃。
     * 因此同一任务最多结算一次或返还一次，不会既结算又返还。
     *
     * 返回 false 表示任务已被回收/已被处理：调用方必须删除刚写入的音频文件，
     * 不得落作品、不得结算。
     */
    public static function finalizeWithWork(array $task, array $result, string $storageKey): bool
    {
        $taskId = (int)$task['id'];
        $now    = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $won = Db::name('peiyin_task')
                ->where('id', $taskId)
                ->where('status', 'running')
                ->update([
                    'status'              => 'succeeded',
                    'provider_request_id' => (string)$result['request_id'],
                    'usage_characters'    => (int)$result['usage_characters'],
                    'finished_at'         => $now,
                    'updated_at'          => $now,
                ]);

            if ($won !== 1) {
                Db::rollback();
                return false;
            }

            $work = Works::recordForTask($task, $result, $storageKey);
            Quota::settle($taskId);
            Db::name('peiyin_task')->where('id', $taskId)->update(['work_id' => (int)$work['id']]);

            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 任务终结为失败/待核查：同样以 running 为唯一前置状态。
     * 返回 false 表示已被其它路径处理，不得重复返还。
     */
    /**
     * 回收「从未被认领」的排队任务（worker 长期不可用时的兜底）。
     *
     * 与 worker 认领互斥：两边都以 `WHERE id=? AND status='queued'` 的条件更新为准，
     * 先到的一方生效；额外要求 started_at IS NULL，确保「已经调用过上游」的任务
     * 绝不会被当成未执行任务拿来回炉重跑。
     */
    public static function reclaimQueued(int $taskId, string $errorCode, string $userMessage): bool
    {
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $won = Db::name('peiyin_task')
                ->where('id', $taskId)
                ->where('status', 'queued')
                ->whereNull('started_at')
                ->update([
                    'status'        => 'failed',
                    'error_code'    => $errorCode,
                    'error_message' => mb_substr($userMessage, 0, 240, 'UTF-8'),
                    'finished_at'   => $now,
                    'updated_at'    => $now,
                ]);

            if ($won !== 1) {
                Db::rollback();
                return false;
            }

            Quota::refund($taskId);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /** 失败/待核查收尾：只有抢到状态转换的一方才返还额度 */
    public static function finalizeAsFailed(int $taskId, string $status, string $errorCode, string $userMessage): bool
    {
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $won = Db::name('peiyin_task')
                ->where('id', $taskId)
                ->where('status', 'running')
                ->update([
                    'status'        => $status,
                    'error_code'    => $errorCode,
                    'error_message' => mb_substr($userMessage, 0, 240, 'UTF-8'),
                    'finished_at'   => $now,
                    'updated_at'    => $now,
                ]);

            if ($won !== 1) {
                Db::rollback();
                return false;
            }

            Quota::refund($taskId);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    public static function listByUser(int $userId, int $limit = 50): array
    {
        $tasks = Db::name('peiyin_task')->where('user_id', $userId)
            ->whereIn('status', ['queued', 'running', 'succeeded', 'failed', 'uncertain'])
            ->order('id', 'desc')->limit($limit)->select()->toArray();
        return $tasks;
    }

    public static function findOwned(int $taskId, int $userId): ?array
    {
        return Db::name('peiyin_task')->where('id', $taskId)->where('user_id', $userId)->find();
    }

    /** 任务 + 作品 → 用户端 Work 结构 */
    public static function toWork(array $task, ?array $work): array
    {
        $status = match ((string)$task['status']) {
            'succeeded' => 'succeeded',
            'failed', 'uncertain' => 'failed',
            'running'   => 'running',
            default     => 'queued',
        };

        $expiresAt = $work['expires_at'] ?? null;
        $audioUrl  = null;
        if ($status === 'succeeded' && $work && $work['status'] === 'ready' && $expiresAt) {
            $remaining = Works::remainingSeconds($work);
            if ($remaining > 0) {
                // 签名有效期不得超过作品剩余保存期
                $ttl      = min((int)Config::get('peiyin.storage.url_ttl', 600), $remaining);
                $audioUrl = Storage::signedUrl($work, $ttl, false);
            }
        }

        $error = '';
        if ($status === 'failed') {
            $error = self::failureMessage((int)$task['id'], (string)($task['error_message'] ?? ''));
        }

        return [
            'id'         => (string)$task['id'],
            'title'      => (string)($work['title'] ?? mb_substr((string)$task['text'], 0, 20, 'UTF-8')),
            'text'       => (string)$task['text'],
            'voiceId'    => (string)$task['voice_id'],
            'voiceName'  => (string)$task['voice_name'],
            'status'     => $status,
            'createdAt'  => self::iso($work['created_at'] ?? $task['created_at']),
            // 没有成功作品就没有保存期可言，不拿任务提交时间伪造一个到期日
            'expiresAt'  => $expiresAt ? self::iso($expiresAt) : '',
            'characters' => (int)$task['characters'],
            'audioUrl'   => $audioUrl,
            'error'      => $error,
            // 背景音乐：空字符串/0 表示这条作品没有音乐，不用 false 混淆「未加载」
            'musicName'  => (string)($work['music_name'] ?? ''),
            'musicVolume' => (int)($work['music_volume'] ?? 0),
            'demo'       => false,
        ];
    }

    /**
     * 失败提示按真实返还状态生成，不写「将自动返还」这类没落账的承诺。
     */
    protected static function failureMessage(int $taskId, string $stored): string
    {
        $state = Quota::state($taskId);
        if ($state['reserved'] <= 0) {
            return $stored !== '' ? $stored : '生成失败，未产生扣量';
        }
        if ($state['refunded'] >= $state['reserved']) {
            return '生成失败，' . $state['refunded'] . ' 字符已全部返还，可直接重试';
        }
        if ($state['pending'] > 0) {
            return '生成失败，' . $state['pending'] . ' 字符返还处理中，请稍后在额度明细中确认';
        }
        return $stored !== '' ? $stored : '生成失败';
    }

    public static function iso(?string $datetime): string
    {
        if (!$datetime) {
            return '';
        }
        $ts = strtotime($datetime);
        return $ts ? date('c', $ts) : '';
    }
}
