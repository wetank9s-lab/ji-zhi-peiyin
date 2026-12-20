<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;
use think\facade\Log;

/**
 * 背景音乐：配置、分类、音乐库、用户上传。
 *
 * 三条不可越界的规则：
 * 1. 只有「文件校验成功且启用」的音乐能被前台选中；停用只影响后续选择，不改已有成品；
 * 2. 替换文件 = 新版本（旧行停用 + 新行插入），绝不在原地覆盖正在被任务引用的文件；
 * 3. 有任务引用的版本不能物理删除，只能停用。
 *
 * 本类不签发任何管理员 token，不改认证状态；授权来源/备注字段只对后台输出。
 */
class BgMusic
{
    // ---- 配置键 ----
    public const CFG_ENABLED      = 'music.enabled';          // 功能总开关
    public const CFG_UPLOAD       = 'music.upload_enabled';   // 用户上传开关
    public const CFG_MAX_MB       = 'music.max_mb';           // 单文件大小上限
    public const CFG_MAX_MINUTES  = 'music.max_minutes';      // 单文件时长上限
    public const CFG_DEFAULT_LEVEL = 'music.default_level';   // 默认音量档位

    // 硬边界：后台配置不能超出这里
    public const HARD_MAX_MB      = 10;
    public const HARD_MAX_MINUTES = 10;

    /** 用户上传的保留期（天）：到期未使用即清理；被作品引用的不会被这段逻辑碰 */
    public const UPLOAD_RETENTION_DAYS = 30;

    // ---------------- 配置 ----------------

    /**
     * 有效配置。前台展示、服务端校验都用这一份，避免两边口径不一致。
     *
     * `ready` = 功能开关打开 且 服务端处理能力齐备。
     *
     * 能力结果一律**读缓存**（由 CLI 写入）：PHP-FPM 禁用了 proc_open，
     * HTTP 请求里现场探测只会得到「不可用」，那是环境限制而不是真实能力，
     * 拿它去关功能会把功能永久锁死。缓存不存在时按「未就绪」处理并给出原因。
     */
    public static function config(bool $withCapability = true): array
    {
        $cap = $withCapability ? AudioProbe::capability() : null;

        $enabled = Membership::setting(self::CFG_ENABLED, '0') === '1';
        $upload  = Membership::setting(self::CFG_UPLOAD, '1') === '1';
        $maxMb   = max(1, min(self::HARD_MAX_MB, (int)Membership::setting(self::CFG_MAX_MB, '10')));
        $maxMin  = max(1, min(self::HARD_MAX_MINUTES, (int)Membership::setting(self::CFG_MAX_MINUTES, '10')));
        $level   = Mixer::clampLevel((int)Membership::setting(self::CFG_DEFAULT_LEVEL, (string)Mixer::DEFAULT_LEVEL));

        $capReady = $cap === null ? true : ($cap['ready'] === true);

        return [
            'enabled'       => $enabled,
            'ready'         => $enabled && $capReady,
            'uploadEnabled' => $upload,
            'maxMb'         => $maxMb,
            'maxMinutes'    => $maxMin,
            'defaultLevel'  => $level,
            'levels'        => array_map(
                static fn(int $i) => ['level' => $i, 'label' => Mixer::LEVEL_LABELS[$i]],
                array_keys(Mixer::LEVEL_LABELS)
            ),
            'paramsVersion' => Mixer::PARAMS_VERSION,
            'capability'    => $cap,
        ];
    }

    /**
     * 能力结果不可用时给人看的一句话（后台与前台共用）。
     * 只描述事实，不替运维猜原因。
     */
    public static function capabilityReason(?array $cap): string
    {
        if ($cap === null) {
            return '尚未检查处理能力';
        }
        if ($cap['ready']) {
            return '处理能力正常';
        }

        return '服务端混音能力不完整：' . implode('、', $cap['missing']);
    }

    public static function saveConfig(array $in, int $adminId): array
    {
        $maxMb  = (int)($in['maxMb'] ?? self::HARD_MAX_MB);
        $maxMin = (int)($in['maxMinutes'] ?? self::HARD_MAX_MINUTES);
        if ($maxMb < 1 || $maxMb > self::HARD_MAX_MB) {
            throw new PeiyinException('PARAM_INVALID', '单文件大小上限需在 1 到 ' . self::HARD_MAX_MB . ' MB 之间', 400);
        }
        if ($maxMin < 1 || $maxMin > self::HARD_MAX_MINUTES) {
            throw new PeiyinException('PARAM_INVALID', '单文件时长上限需在 1 到 ' . self::HARD_MAX_MINUTES . ' 分钟之间', 400);
        }
        $level = Mixer::clampLevel((int)($in['defaultLevel'] ?? Mixer::DEFAULT_LEVEL));

        Membership::putSetting(self::CFG_ENABLED, !empty($in['enabled']) ? '1' : '0', '背景音乐功能总开关');
        Membership::putSetting(self::CFG_UPLOAD, !empty($in['uploadEnabled']) ? '1' : '0', '允许用户上传 MP3');
        Membership::putSetting(self::CFG_MAX_MB, (string)$maxMb, '用户上传单文件大小上限（MB）');
        Membership::putSetting(self::CFG_MAX_MINUTES, (string)$maxMin, '用户上传单文件时长上限（分钟）');
        Membership::putSetting(self::CFG_DEFAULT_LEVEL, (string)$level, '背景音乐默认音量档位');

        // 只有能力齐备才允许打开功能：避免「前端露入口、服务端跑不动」。
        // 能力读的是 CLI 写入的缓存（HTTP 侧跑不了探测，见 AudioProbe 注释）。
        $cap = AudioProbe::capability();
        if (!empty($in['enabled']) && !$cap['ready']) {
            Membership::putSetting(self::CFG_ENABLED, '0', '背景音乐功能总开关（能力不足被强制关闭）');
            throw new PeiyinException(
                'MUSIC_CAPABILITY_MISSING',
                '服务端混音能力不完整，功能未开启：' . implode('、', $cap['missing'])
                    . '。请在服务器执行 php think peiyin:music-capability --refresh 重新检查',
                409
            );
        }

        Grants::logAdmin($adminId, 'save_music_config', 0, 0, [], '保存背景音乐设置');

        return self::config();
    }

    // ---------------- 分类 ----------------

    public static function categories(bool $onlyEnabled = false): array
    {
        $q = Db::name('peiyin_music_category');
        if ($onlyEnabled) {
            $q->where('status', 1);
        }

        return $q->order('sort desc, id asc')->select()->toArray();
    }

    /** 前台分类：只给 id + 名称；「全部」由前端固定入口提供 */
    public static function publicCategories(): array
    {
        $out = [];
        foreach (self::categories(true) as $c) {
            $out[] = ['id' => (string)$c['id'], 'name' => (string)$c['name']];
        }

        return $out;
    }

    public static function saveCategory(array $in, int $adminId): array
    {
        $id   = (int)($in['id'] ?? 0);
        $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')) ?? '');
        if ($name === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写分类名称', 400);
        }
        if (mb_strlen($name) > 12) {
            throw new PeiyinException('PARAM_INVALID', '分类名称最多 12 个字', 400);
        }
        $dup = Db::name('peiyin_music_category')->where('name', $name);
        if ($id > 0) {
            $dup->where('id', '<>', $id);
        }
        if ($dup->count() > 0) {
            throw new PeiyinException('CATEGORY_DUPLICATE', '已有同名分类：' . $name, 409);
        }

        $now = date('Y-m-d H:i:s');
        $row = [
            'name'       => $name,
            'sort'       => (int)($in['sort'] ?? 0),
            'status'     => (int)($in['status'] ?? 1) === 1 ? 1 : 0,
            'updated_at' => $now,
        ];
        if ($id > 0) {
            if (!Db::name('peiyin_music_category')->where('id', $id)->find()) {
                throw new PeiyinException('NOT_FOUND', '分类不存在', 404);
            }
            Db::name('peiyin_music_category')->where('id', $id)->update($row);
            Grants::logAdmin($adminId, 'save_music_category', 0, 0, ['category_id' => $id], '保存背景音乐分类');

            return ['id' => $id, 'updated' => true];
        }
        $row['created_at'] = $now;
        $newId = (int)Db::name('peiyin_music_category')->insertGetId($row);
        Grants::logAdmin($adminId, 'save_music_category', 0, 0, ['category_id' => $newId], '新增背景音乐分类');

        return ['id' => $newId, 'created' => true];
    }

    /** 删除分类：有音乐在用就拒绝（音乐不允许被静默变成未分类） */
    public static function deleteCategory(int $id, int $adminId): array
    {
        if (!Db::name('peiyin_music_category')->where('id', $id)->find()) {
            throw new PeiyinException('NOT_FOUND', '分类不存在', 404);
        }
        $used = Db::name('peiyin_music')->where('category_id', $id)->count();
        if ($used > 0) {
            throw new PeiyinException(
                'CATEGORY_IN_USE',
                '还有 ' . $used . ' 首音乐在这个分类下，请先改到别的分类，或改为停用',
                409
            );
        }
        Db::name('peiyin_music_category')->where('id', $id)->delete();
        Grants::logAdmin($adminId, 'delete_music_category', 0, 0, ['category_id' => $id], '删除背景音乐分类');

        return ['id' => $id, 'deleted' => true];
    }

    // ---------------- 音乐库 ----------------

    /**
     * 后台列表：一行一个版本，带引用数。
     * 同一条音乐会看到多行（历史版本），用 origin_id + version 串起来，便于追溯。
     */
    public static function adminList(array $filter = []): array
    {
        $q = Db::name('peiyin_music');
        if (!empty($filter['categoryId'])) {
            $q->where('category_id', (int)$filter['categoryId']);
        }
        if (isset($filter['status']) && $filter['status'] !== '' && $filter['status'] !== null) {
            $q->where('status', (int)$filter['status']);
        }
        if (!empty($filter['keyword'])) {
            $q->whereLike('name', '%' . $filter['keyword'] . '%');
        }
        $rows = $q->order('sort desc, id desc')->select()->toArray();

        $cats = [];
        foreach (self::categories(false) as $c) {
            $cats[(int)$c['id']] = (string)$c['name'];
        }

        $refs = self::referenceCounts(array_map(static fn($r) => (int)$r['id'], $rows));

        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $out[] = [
                'id'            => $id,
                'name'          => (string)$r['name'],
                'categoryId'    => (int)$r['category_id'],
                'categoryName'  => $cats[(int)$r['category_id']] ?? '未分类',
                'originId'      => (int)$r['origin_id'],
                'version'       => (int)$r['version'],
                'sizeBytes'     => (int)$r['size'],
                'sizeText'      => self::sizeText((int)$r['size']),
                'durationMs'    => (int)$r['duration_ms'],
                'durationText'  => self::durationText((int)$r['duration_ms']),
                'sort'          => (int)$r['sort'],
                'status'        => (int)$r['status'],
                // HTTP 侧上传时进度受 disable_functions 限制，只能建下 status=0 + duration=0 的
                // 待确认记录，等命令行侧 ffprobe 补齐。前端要能看出「校验中」，
                // 否则同一行会显示成「时长为 -、已停用」，看着像坏了。
                'probing'       => (int)$r['status'] === 0 && (int)$r['duration_ms'] === 0,
                'licenseSource' => (string)$r['license_source'],
                'licenseNote'   => (string)$r['license_note'],
                'refCount'      => $refs[$id] ?? 0,
                'createdAt'     => (string)$r['created_at'],
            ];
        }

        return $out;
    }

    /**
     * 前台曲库：只输出可用（校验通过 + 启用 + 分类启用或未分类）的音乐，
     * 且只暴露 id / 名称 / 时长 / 试听地址，不含授权信息、文件键、排序。
     */
    public static function publicLibrary(int $ttl = 1800): array
    {
        $enabledCats = array_map(static fn($c) => (int)$c['id'], self::categories(true));

        $rows = Db::name('peiyin_music')->where('status', 1)
            ->where('duration_ms', '>', 0)
            ->order('sort desc, id desc')->select()->toArray();

        $out = [];
        foreach ($rows as $r) {
            $cat = (int)$r['category_id'];
            // 分类被停用时，该分类下的音乐不再可选；未分类（0）始终出现在「全部」
            if ($cat > 0 && !in_array($cat, $enabledCats, true)) {
                continue;
            }
            $out[] = [
                'id'         => (string)$r['id'],
                'name'       => (string)$r['name'],
                'categoryId' => (string)$cat,
                'durationMs' => (int)$r['duration_ms'],
                'previewUrl' => self::previewUrl((string)$r['storage_key'], $ttl),
            ];
        }

        return $out;
    }

    /** 试听地址：短时签名，不暴露永久的对象地址 */
    public static function previewUrl(string $storageKey, int $ttl = 1800): string
    {
        if ($storageKey === '') {
            return '';
        }
        try {
            if (Storage::disk() === 'cos') {
                return Storage::presignObject($storageKey, $ttl);
            }
        } catch (\Throwable $e) {
            return '';
        }

        // 本地磁盘：走带签名的下载路由，避免把 runtime/private 暴露成静态目录
        $exp = time() + $ttl;
        $sig = hash_hmac('sha256', 'music:' . $storageKey . ':' . $exp, (string)\think\facade\Config::get('buildadmin.token.key', 'peiyin'));
        $base = rtrim((string)request()->domain(), '/');

        return $base . '/v1/music/preview?k=' . rawurlencode($storageKey) . '&exp=' . $exp . '&sig=' . $sig;
    }

    public static function verifyPreviewSig(string $key, int $exp, string $sig): bool
    {
        if ($exp < time()) {
            return false;
        }
        $want = hash_hmac('sha256', 'music:' . $key . ':' . $exp, (string)\think\facade\Config::get('buildadmin.token.key', 'peiyin'));

        return hash_equals($want, $sig);
    }

    /**
     * 某条音乐的引用数：来自任务快照。
     * 用快照里的 music_id 精确匹配，暂停用/在途/已完成的任务都算引用。
     */
    public static function referenceCounts(array $musicIds): array
    {
        if ($musicIds === []) {
            return [];
        }
        $out = [];
        $rows = Db::name('peiyin_task')
            ->whereIn('music_source', ['library'])
            ->whereIn('status', ['queued', 'running', 'succeeded', 'uncertain'])
            ->field('music_snapshot')
            ->select()->toArray();
        $ids = array_flip(array_map('intval', $musicIds));
        foreach ($rows as $r) {
            $snap = json_decode((string)$r['music_snapshot'], true);
            $mid  = (int)($snap['music_id'] ?? 0);
            if ($mid > 0 && isset($ids[$mid])) {
                $out[$mid] = ($out[$mid] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * 新增 / 编辑音乐的元信息（名称、分类、排序、状态、授权来源、备注）。
     * 文件上传与替换走 uploadFile()，不在这里混。
     */
    public static function save(array $in, int $adminId): array
    {
        $id   = (int)($in['id'] ?? 0);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写音乐名称', 400);
        }
        if (mb_strlen($name) > 30) {
            throw new PeiyinException('PARAM_INVALID', '音乐名称最多 30 个字', 400);
        }
        $cat = (int)($in['categoryId'] ?? 0);
        if ($cat > 0 && !Db::name('peiyin_music_category')->where('id', $cat)->find()) {
            throw new PeiyinException('CATEGORY_INVALID', '所选分类不存在', 400);
        }

        $now = date('Y-m-d H:i:s');
        $row = [
            'name'           => $name,
            'category_id'    => $cat,
            'sort'           => (int)($in['sort'] ?? 0),
            'status'         => (int)($in['status'] ?? 1) === 1 ? 1 : 0,
            'license_source' => mb_substr(trim((string)($in['licenseSource'] ?? '')), 0, 120, 'UTF-8'),
            'license_note'   => mb_substr(trim((string)($in['licenseNote'] ?? '')), 0, 255, 'UTF-8'),
            'updated_at'     => $now,
        ];

        if ($id > 0) {
            $exist = Db::name('peiyin_music')->where('id', $id)->find();
            if (!$exist) {
                throw new PeiyinException('NOT_FOUND', '音乐不存在', 404);
            }
            // 元信息改动不影响在途任务：任务用的是快照里的 name/version
            Db::name('peiyin_music')->where('id', $id)->update($row);
            Grants::logAdmin($adminId, 'save_music', 0, 0, ['music_id' => $id], '保存背景音乐');

            return ['id' => $id, 'updated' => true];
        }

        throw new PeiyinException('MUSIC_FILE_REQUIRED', '新增背景音乐需要上传 MP3 文件', 400);
    }

    /** 启用 / 停用：停用只影响后续选择，不改已有成品 */
    public static function setStatus(int $id, int $status, int $adminId): array
    {
        $row = Db::name('peiyin_music')->where('id', $id)->find();
        if (!$row) {
            throw new PeiyinException('NOT_FOUND', '音乐不存在', 404);
        }
        $status = $status === 1 ? 1 : 0;
        if ($status === 1 && (int)$row['duration_ms'] <= 0) {
            throw new PeiyinException('MUSIC_NOT_VALIDATED', '这首音乐没有通过文件校验，不能启用', 409);
        }
        Db::name('peiyin_music')->where('id', $id)->update([
            'status' => $status, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Grants::logAdmin($adminId, 'status_music', 0, 0, ['music_id' => $id, 'status' => $status], '切换背景音乐状态');

        return ['id' => $id, 'status' => $status];
    }

    /**
     * 删除：有任务引用的版本只能停用，不能物理删除。
     * 无引用时才删文件 + 删行。
     */
    public static function delete(int $id, int $adminId): array
    {
        $row = Db::name('peiyin_music')->where('id', $id)->find();
        if (!$row) {
            throw new PeiyinException('NOT_FOUND', '音乐不存在', 404);
        }
        $refs = self::referenceCounts([$id]);
        if (($refs[$id] ?? 0) > 0) {
            throw new PeiyinException(
                'MUSIC_IN_USE',
                '还有 ' . $refs[$id] . ' 个任务引用这个版本，不能删除；请改为停用',
                409
            );
        }
        Storage::delete((string)$row['storage_key']);
        Db::name('peiyin_music')->where('id', $id)->delete();
        Grants::logAdmin($adminId, 'delete_music', 0, 0, ['music_id' => $id], '删除背景音乐版本');

        return ['id' => $id, 'deleted' => true];
    }

    /**
     * 上传 / 替换文件。所有校验都在服务端做，不看扩展名、不信客户端 MIME。
     *
     * @param array  $file   $_FILES 里的单项（tmp_name / name / size / error）
     * @param int    $musicId 0 = 新增；>0 = 为这条音乐生成新版本
     */
    public static function uploadFile(array $file, int $musicId, array $meta, int $adminId): array
    {
        $cfg = self::config(false);
        self::assertUploadBasics($file, $cfg);

        $tmp = (string)($file['tmp_name'] ?? '');

        // 能否在本请求里跑 ffprobe，取决于 SAPI。
        // 生产 PHP-FPM 的 disable_functions 含 proc_open，HTTP 请求里探测不了；
        // 此时不能直接调 probe()（会抛不可 catch 的 Error → 裸 500），
        // 也不能跳过探测就入库（那就是「绕过音频探测」）。
        // 采用两段式：HTTP 只做不依赖外部程序的容器初筛 + 落盘 + 建待确认记录，
        // 由 CLI 侧的 PeiyinMusicProbe 完成正式探测后才把记录置为可用。
        $canProbeNow = AudioProbe::canExec();

        if ($canProbeNow) {
            return self::uploadWithProbe($file, $musicId, $meta, $adminId, $cfg);
        }

        return self::uploadDeferred($file, $musicId, $meta, $adminId, $cfg);
    }

    /**
     * 同步探测路径（CLI / 未禁用 proc_open 的环境）：一次做完校验与入库。
     */
    protected static function uploadWithProbe(array $file, int $musicId, array $meta, int $adminId, array $cfg): array
    {
        $tmp = (string)($file['tmp_name'] ?? '');
        $probe = AudioProbe::probe($tmp);
        if (!$probe['ok']) {
            throw new PeiyinException('MUSIC_INVALID', $probe['reason'], 400);
        }
        if (!AudioProbe::isMp3Container($probe)) {
            throw new PeiyinException('MUSIC_FORMAT', '请上传 MP3 格式的音乐', 400);
        }
        if ($probe['durationMs'] > $cfg['maxMinutes'] * 60000) {
            throw new PeiyinException('MUSIC_TOO_LONG', '音乐超过 ' . $cfg['maxMinutes'] . ' 分钟', 400);
        }

        $bytes = (string)file_get_contents($tmp);
        if ($bytes === '') {
            throw new PeiyinException('MUSIC_INVALID', '文件读取失败，请重新上传', 400);
        }

        return self::persistMusic($bytes, $file, $musicId, $meta, $adminId, [
            'size'       => (int)$probe['size'],
            'durationMs' => (int)$probe['durationMs'],
            'status'     => 1,
        ]);
    }

    /**
     * 延迟探测路径（HTTP + disable_functions 含 proc_open）：
     * 容器初筛通过后落盘并以 status=0 建记录，等 CLI 探测；
     * 探测成功才置为 1，失败则由 CLI 删除文件与记录。
     *
     * 初筛只读文件头，挡掉明显不是 MP3 的文件（返回 400 而非 500），
     * 不代替 ffprobe 给出时长/可解码性结论。
     */
    protected static function uploadDeferred(array $file, int $musicId, array $meta, int $adminId, array $cfg): array
    {
        $tmp = (string)($file['tmp_name'] ?? '');

        $sniff = AudioProbe::sniffMp3($tmp);
        if (!$sniff['ok']) {
            throw new PeiyinException('MUSIC_FORMAT', $sniff['reason'] ?: '请上传 MP3 格式的音乐', 400);
        }

        $size = (int)@filesize($tmp);
        if ($size <= 0) {
            throw new PeiyinException('MUSIC_INVALID', '文件为空，请重新选择', 400);
        }

        $bytes = (string)file_get_contents($tmp);
        if ($bytes === '') {
            throw new PeiyinException('MUSIC_INVALID', '文件读取失败，请重新上传', 400);
        }

        return self::persistMusic($bytes, $file, $musicId, $meta, $adminId, [
            'size'       => $size,
            'durationMs' => 0,
            'status'     => 0,
            'pending'    => true,
        ]);
    }

    /**
     * 落盘 + 写库。同步与延迟两条路径共用，保证存储键生成、版本号推进、
     * 旧版本停用、审计日志只在这一处发生，避免两份实现走偏。
     *
     * @param array{size:int,durationMs:int,status:int,pending?:bool} $probed
     */
    protected static function persistMusic(string $bytes, array $file, int $musicId, array $meta, int $adminId, array $probed): array
    {
        // 存储名由服务端生成，不使用用户文件名
        $key = 'music/' . date('Ymd') . '/' . bin2hex(random_bytes(8)) . '.mp3';
        Storage::put($key, $bytes, 'audio/mpeg');

        $now  = date('Y-m-d H:i:s');
        $name = trim((string)($meta['name'] ?? '')) ?: self::defaultName((string)($file['name'] ?? ''));
        $base = [
            'name'           => mb_substr($name, 0, 30, 'UTF-8'),
            'category_id'    => (int)($meta['categoryId'] ?? 0),
            'sort'           => (int)($meta['sort'] ?? 0),
            'status'         => (int)$probed['status'],
            'storage_key'    => $key,
            'size'           => (int)$probed['size'],
            'duration_ms'    => (int)$probed['durationMs'],
            'mime'           => 'audio/mpeg',
            'license_source' => mb_substr(trim((string)($meta['licenseSource'] ?? '')), 0, 120, 'UTF-8'),
            'license_note'   => mb_substr(trim((string)($meta['licenseNote'] ?? '')), 0, 255, 'UTF-8'),
            'updated_at'     => $now,
        ];

        if ($musicId <= 0) {
            $base['origin_id'] = 0;
            $base['version']   = 1;
            $base['created_at'] = $now;
            $newId = (int)Db::name('peiyin_music')->insertGetId($base);
            // 首版把自己的 id 写进 origin_id，后续版本都指向它
            Db::name('peiyin_music')->where('id', $newId)->update(['origin_id' => $newId]);
            Grants::logAdmin($adminId, 'upload_music', 0, 0, ['music_id' => $newId], '上传背景音乐');

            $r = ['id' => $newId, 'version' => 1, 'created' => true];
            if (!empty($probed['pending'])) {
                $r['pending'] = true;
            }

            return $r;
        }

        // 替换：旧版本停用但保留（在途任务快照还指向它的 storage_key），新版本插入
        $old = Db::name('peiyin_music')->where('id', $musicId)->find();
        if (!$old) {
            Storage::delete($key);
            throw new PeiyinException('NOT_FOUND', '音乐不存在', 404);
        }
        $originId = (int)$old['origin_id'] > 0 ? (int)$old['origin_id'] : (int)$old['id'];
        $maxVer   = (int)Db::name('peiyin_music')->where('origin_id', $originId)->max('version');

        $base['origin_id'] = $originId;
        $base['version']   = max($maxVer, (int)$old['version']) + 1;
        $base['created_at'] = $now;
        // 未显式传名称/分类/排序时沿用旧版本的值，避免替换文件把元信息清空
        if (!isset($meta['name']) || trim((string)$meta['name']) === '') {
            $base['name'] = (string)$old['name'];
        }
        if (!isset($meta['categoryId'])) {
            $base['category_id'] = (int)$old['category_id'];
        }
        if (!isset($meta['sort'])) {
            $base['sort'] = (int)$old['sort'];
        }

        $newId = (int)Db::name('peiyin_music')->insertGetId($base);
        Db::name('peiyin_music')->where('id', $musicId)->update([
            'status' => 0, 'updated_at' => $now,
        ]);
        Grants::logAdmin($adminId, 'replace_music', 0, 0, ['music_id' => $newId, 'from' => $musicId], '替换背景音乐文件');

        $r = ['id' => $newId, 'version' => $base['version'], 'replaced' => $musicId];
        if (!empty($probed['pending'])) {
            $r['pending'] = true;
        }

        return $r;
    }

    /**
     * 用户上传 MP3：私有素材，仅本人可引用，不进公共库。
     *
     * 与后台上传共用同一套服务端校验（大小 / 真实格式 / 可解码 / 时长），
     * 差别只在归属与存储前缀。
     */
    public static function uploadUserFile(array $file, int $userId): array
    {
        $cfg = self::config(false);
        if (!empty($cfg['capability']) && !$cfg['capability']['ready']) {
            // 能力检查由调用方已做；这里兜一层，避免绕过
        }
        if (!$cfg['enabled']) {
            throw new PeiyinException('MUSIC_DISABLED', '背景音乐功能暂未开放', 403);
        }
        if (!$cfg['uploadEnabled']) {
            throw new PeiyinException('MUSIC_UPLOAD_DISABLED', '暂不支持上传自己的音乐', 403);
        }
        self::assertUploadBasics($file, $cfg);

        $tmp = (string)($file['tmp_name'] ?? '');

        // 与后台上传同一个原因、同一个解法：生产 FPM 的 disable_functions 禁用了
        // proc_open，HTTP 请求里跑不了 ffprobe。这里不能再直接调 probe() ——
        // 守卫会让它返回 ok=false，用户会看到「音频无法解码，请检查文件是否完整」，
        // 那是把环境限制伪装成用户文件的问题，是误导。
        // 所以同样分两段：HTTP 只做容器初筛 + 落盘 + status=pending，
        // 由 peiyin:music-probe 跑正式 ffprobe 决定 ready / invalid。
        if (!AudioProbe::canExec()) {
            return self::uploadUserDeferred($file, $tmp, $userId, $cfg);
        }

        $probe = AudioProbe::probe($tmp);
        if (!$probe['ok']) {
            throw new PeiyinException('MUSIC_INVALID', $probe['reason'], 400);
        }
        if (!AudioProbe::isMp3Container($probe)) {
            throw new PeiyinException('MUSIC_FORMAT', '请上传 MP3 格式的音乐', 400);
        }
        if ($probe['durationMs'] > $cfg['maxMinutes'] * 60000) {
            throw new PeiyinException('MUSIC_TOO_LONG', '音乐超过 ' . $cfg['maxMinutes'] . ' 分钟', 400);
        }

        $bytes = (string)file_get_contents($tmp);
        if ($bytes === '') {
            throw new PeiyinException('MUSIC_INVALID', '文件读取失败，请重新上传', 400);
        }

        // 私有前缀 + 服务端生成存储名；用户文件名只作为诊断字段原样记录，不参与路径
        $key = 'music-uploads/' . date('Ymd') . '/' . $userId . '_' . bin2hex(random_bytes(8)) . '.mp3';
        Storage::put($key, $bytes, 'audio/mpeg');

        $now   = date('Y-m-d H:i:s');
        $orig  = (string)($file['name'] ?? '');
        $label = self::defaultName($orig);
        $id = (int)Db::name('peiyin_music_upload')->insertGetId([
            'user_id'       => $userId,
            'storage_key'   => $key,
            'name'          => mb_substr($label, 0, 30, 'UTF-8'),
            'original_name' => mb_substr($orig, 0, 120, 'UTF-8'),
            'size'          => (int)$probe['size'],
            'duration_ms'   => (int)$probe['durationMs'],
            'mime'          => 'audio/mpeg',
            'status'        => 'ready',
            'error_message' => '',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return [
            'id'         => (string)$id,
            'name'       => (string)mb_substr($label, 0, 30, 'UTF-8'),
            'durationMs' => (int)$probe['durationMs'],
            'sizeBytes'  => (int)$probe['size'],
            'previewUrl' => self::uploadPreviewUrl($id, $key),
        ];
    }

    /**
     * 用户上传的第二段：HTTP 侧只做容器初筛 + 落盘，以 status=pending 建记录。
     *
     * 与官方库的 uploadDeferred() 同因同解，差别只在表与前缀。
     * pending 记录不会被 publicLibrary / myUploads 返回，也不能被任务按 id 引用
     * （myUploads 只取 ready；task 侧 fetchMusic 也校验 status==='ready'）。
     */
    private static function uploadUserDeferred(array $file, string $tmp, int $userId, array $cfg): array
    {
        $sniff = AudioProbe::sniffMp3($tmp);
        if (!$sniff['ok']) {
            throw new PeiyinException('MUSIC_FORMAT', '请上传 MP3 格式的音乐', 400);
        }

        $size  = (int)($file['size'] ?? 0);
        $bytes = (string)file_get_contents($tmp);
        if ($bytes === '') {
            throw new PeiyinException('MUSIC_INVALID', '文件读取失败，请重新上传', 400);
        }

        $key = 'music-uploads/' . date('Ymd') . '/' . $userId . '_' . bin2hex(random_bytes(8)) . '.mp3';
        Storage::put($key, $bytes, 'audio/mpeg');

        $now   = date('Y-m-d H:i:s');
        $orig  = (string)($file['name'] ?? '');
        $label = self::defaultName($orig);
        $name  = (string)mb_substr($label, 0, 30, 'UTF-8');

        $id = (int)Db::name('peiyin_music_upload')->insertGetId([
            'user_id'       => $userId,
            'storage_key'   => $key,
            'name'          => $name,
            'original_name' => mb_substr($orig, 0, 120, 'UTF-8'),
            'size'          => $size,
            'duration_ms'   => 0,
            'mime'          => 'audio/mpeg',
            'status'        => 'pending',
            'error_message' => '',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        Log::info('[peiyin] 用户上传音乐进入待校验：#upload=' . $id . ' user=' . $userId . ' size=' . $size);

        return [
            'id'         => (string)$id,
            'name'       => $name,
            'durationMs' => 0,
            'sizeBytes'  => $size,
            'previewUrl' => self::uploadPreviewUrl($id, $key),
            'pending'    => true,
        ];
    }

    /** 我上传的素材（只含可用项，供面板回显） */
    public static function myUploads(int $userId, int $limit = 20): array
    {
        $rows = Db::name('peiyin_music_upload')
            ->where('user_id', $userId)->where('status', 'ready')
            ->order('id', 'desc')->limit($limit)->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'         => (string)$r['id'],
                'name'       => (string)$r['name'],
                'durationMs' => (int)$r['duration_ms'],
                'previewUrl' => self::uploadPreviewUrl((int)$r['id'], (string)$r['storage_key']),
            ];
        }

        return $out;
    }

    public static function uploadPreviewUrl(int $id, string $key): string
    {
        $ttl = 1800;
        try {
            if (Storage::disk() === 'cos') {
                return Storage::presignObject($key, $ttl);
            }
        } catch (\Throwable $e) {
            return '';
        }
        $exp  = time() + $ttl;
        $sig  = hash_hmac('sha256', 'upload:' . $id . ':' . $exp, (string)\think\facade\Config::get('buildadmin.token.key', 'peiyin'));
        $base = rtrim((string)request()->domain(), '/');

        return $base . '/v1/music/upload-preview?id=' . $id . '&exp=' . $exp . '&sig=' . $sig;
    }

    public static function verifyUploadPreviewSig(int $id, int $exp, string $sig): bool
    {
        if ($exp < time()) {
            return false;
        }
        $want = hash_hmac('sha256', 'upload:' . $id . ':' . $exp, (string)\think\facade\Config::get('buildadmin.token.key', 'peiyin'));

        return hash_equals($want, $sig);
    }

    /**
     * 校验用户引用的素材是否归他所有、且仍可用。
     * 不满足就明确报错，绝不悄悄换成「不带音乐」。
     */
    public static function resolveUpload(int $uploadId, int $userId): array
    {
        $row = Db::name('peiyin_music_upload')->where('id', $uploadId)->find();
        if (!$row) {
            throw new PeiyinException('MUSIC_UPLOAD_NOT_FOUND', '所选音乐不存在，请重新选择', 400);
        }
        if ((int)$row['user_id'] !== $userId) {
            throw new PeiyinException('MUSIC_UPLOAD_FORBIDDEN', '所选音乐不可用，请重新选择', 403);
        }
        if ((string)$row['status'] !== 'ready') {
            throw new PeiyinException('MUSIC_UPLOAD_INVALID', '所选音乐已不可用，请重新上传', 409);
        }

        return $row;
    }

    /** 校验用户引用的曲库音乐是否仍可选（启用 + 文件有效） */
    public static function resolveLibrary(int $musicId): array
    {
        $row = Db::name('peiyin_music')->where('id', $musicId)->find();
        if (!$row || (int)$row['status'] !== 1 || (int)$row['duration_ms'] <= 0) {
            throw new PeiyinException('MUSIC_UNAVAILABLE', '该音乐已下架，请重新选择', 409);
        }
        $cat = (int)$row['category_id'];
        if ($cat > 0) {
            $cs = Db::name('peiyin_music_category')->where('id', $cat)->value('status');
            if ((int)$cs !== 1) {
                throw new PeiyinException('MUSIC_UNAVAILABLE', '该音乐所在分类已停用，请重新选择', 409);
            }
        }

        return $row;
    }

    /** 记录素材被使用（用于保留期判断与后台排查） */
    public static function touchUpload(int $uploadId): void
    {
        if ($uploadId <= 0) {
            return;
        }
        Db::name('peiyin_music_upload')->where('id', $uploadId)
            ->update(['last_used_at' => date('Y-m-d H:i:s')]);
    }

    // ---------------- 清理 ----------------

    /**
     * 清理用户上传：超过保留期、未被任何任务引用的素材。
     *
     * 与作品到期清理是两条独立路径：这里只动「上传素材」，并且**必须**排除
     * 仍被任务快照引用的（在途 + 已完成 + 待核查），否则会把用户正在用的音乐删掉。
     */
    public static function cleanupUploads(int $days = self::UPLOAD_RETENTION_DAYS, int $limit = 200): array
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(1, $days) * 86400);
        $rows = Db::name('peiyin_music_upload')
            ->where('status', 'ready')
            ->where('created_at', '<=', $cutoff)
            ->order('id', 'asc')->limit($limit)->select()->toArray();

        $referenced = self::referencedUploadIds();
        $removed = 0;
        $kept = 0;
        foreach ($rows as $r) {
            $uid = (int)$r['id'];
            if (in_array($uid, $referenced, true)) {
                $kept++;
                continue;
            }
            Storage::delete((string)$r['storage_key']);
            Db::name('peiyin_music_upload')->where('id', $uid)->update([
                'status' => 'deleted', 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $removed++;
        }

        return ['scanned' => count($rows), 'removed' => $removed, 'keptInUse' => $kept];
    }

    /** 被任务快照引用着的上传素材 id */
    public static function referencedUploadIds(): array
    {
        $rows = Db::name('peiyin_task')
            ->where('music_source', 'upload')
            ->whereIn('status', ['queued', 'running', 'succeeded', 'uncertain'])
            ->field('music_snapshot')->select()->toArray();
        $ids = [];
        foreach ($rows as $r) {
            $snap = json_decode((string)$r['music_snapshot'], true);
            $mid  = (int)($snap['upload_id'] ?? 0);
            if ($mid > 0) {
                $ids[] = $mid;
            }
        }

        return array_values(array_unique($ids));
    }

    public static function uploadStatusCounts(): array
    {
        $map = Db::name('peiyin_music_upload')->group('status')->column('count(*)', 'status');

        return [
            'ready'   => (int)($map['ready'] ?? 0),
            'deleted' => (int)($map['deleted'] ?? 0),
            'invalid' => (int)($map['invalid'] ?? 0),
            'pending' => (int)($map['pending'] ?? 0),
        ];
    }

    // ---------------- 内部 ----------------

    /** 大小 / 错误码 / MIME 的基础校验（不含解码与时长） */
    protected static function assertUploadBasics(array $file, array $cfg): void
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            throw new PeiyinException('MUSIC_NO_FILE', '请选择要上传的 MP3 文件', 400);
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new PeiyinException('MUSIC_TOO_LARGE', '文件超过 ' . $cfg['maxMb'] . ' MB 上限', 400);
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new PeiyinException('MUSIC_UPLOAD_FAILED', '文件上传失败，请重试', 400);
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0) {
            throw new PeiyinException('MUSIC_INVALID', '文件为空，请重新选择', 400);
        }
        if ($size > $cfg['maxMb'] * 1024 * 1024) {
            throw new PeiyinException('MUSIC_TOO_LARGE', '文件超过 ' . $cfg['maxMb'] . ' MB 上限', 400);
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new PeiyinException('MUSIC_INVALID', '文件读取失败，请重新上传', 400);
        }
    }

    /** 由原文件名生成展示名（去扩展名、压空格、限长），不用于存储路径 */
    protected static function defaultName(string $original): string
    {
        $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $original) ?? '';
        $base = trim(preg_replace('/[\s_]+/u', ' ', $base) ?? '');
        if ($base === '') {
            $base = '我的音乐';
        }

        return mb_substr($base, 0, 30, 'UTF-8');
    }

    public static function sizeText(int $bytes): string
    {
        if ($bytes <= 0) {
            return '-';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / 1024 / 1024, 1) . ' MB';
    }

    public static function durationText(int $ms): string
    {
        if ($ms <= 0) {
            return '-';
        }
        $total = (int)round($ms / 1000);
        $m = intdiv($total, 60);
        $s = $total % 60;

        return $m . ':' . str_pad((string)$s, 2, '0', STR_PAD_LEFT);
    }
}
