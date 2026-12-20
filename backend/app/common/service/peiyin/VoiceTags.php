<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 音色标签：后台维护名称 / 排序 / 启用，音色可挂多个标签（多对多）。
 *
 * 设计要点：
 * - 标签只是浏览与推荐辅助，**不参与**上架、授权、账号、资源版本、验证与合成参数；
 * - 关联用稳定 id，名称可改；前端与后台都用 id 判断，不靠名称；
 * - 「全部」是前端固定入口，不在本表里存记录；
 * - 停用只影响展示，保留已有音色关联，重新启用即恢复。
 */
class VoiceTags
{
    /** 预置标签：名称 => 排序（数字越大越靠前，与音色排序习惯一致） */
    public const PRESETS = [
        '推荐' => 100,
        '男声' => 90,
        '女声' => 80,
    ];

    /** 名称长度上限（标签是短词，不是任意文案） */
    private const NAME_MAX = 12;

    public static function tableReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                Db::name('peiyin_voice_tag')->limit(1)->select();
                $ready = true;
            } catch (\Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    private static function relReady(): bool
    {
        try {
            Db::name('peiyin_voice_tag_rel')->limit(1)->select();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 幂等初始化预置标签：只补缺失的名称，不覆盖运营改过的名称/排序/状态。
     * 重复执行不会重复创建，也不会给任何真实音色自动绑定。
     */
    public static function seedPresets(): array
    {
        if (!self::tableReady()) {
            return ['created' => []];
        }
        $created = [];
        $now     = date('Y-m-d H:i:s');
        foreach (self::PRESETS as $name => $sort) {
            if (Db::name('peiyin_voice_tag')->where('name', $name)->count() > 0) {
                continue;
            }
            Db::name('peiyin_voice_tag')->insert([
                'name' => $name, 'sort' => $sort, 'status' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $created[] = $name;
        }
        return ['created' => $created];
    }

    /**
     * 标签列表。
     *
     * @param bool $onlyEnabled 只返回启用的（用户端用）
     */
    public static function all(bool $onlyEnabled = false): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $q = Db::name('peiyin_voice_tag');
        if ($onlyEnabled) {
            $q->where('status', 1);
        }
        $rows = $q->order('sort desc, id asc')->select()->toArray();
        $out  = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'         => (int)$r['id'],
                'name'       => (string)$r['name'],
                'sort'       => (int)$r['sort'],
                'status'     => (int)$r['status'],
                // 样式三件套：老数据没有这些列时按空处理，前端会回落到默认配色/无图标
                'icon_key'   => (string)($r['icon_key'] ?? ''),
                'bg_color'   => (string)($r['bg_color'] ?? ''),
                'text_color' => (string)($r['text_color'] ?? ''),
            ];
        }
        return $out;
    }

    /** 用户端只给 id + 名称，不含排序、状态、计数等后台信息 */
    public static function publicList(): array
    {
        $out = [];
        foreach (self::all(true) as $t) {
            $out[] = ['id' => (string)$t['id'], 'name' => $t['name']];
        }
        return $out;
    }

    /** 后台列表：附带关联音色数（含已下架音色，避免误判为空标签） */
    public static function adminList(): array
    {
        $rows = self::all(false);
        $count = [];
        if (self::relReady() && $rows !== []) {
            $map = Db::name('peiyin_voice_tag_rel')
                ->group('tag_id')
                ->column('count(*)', 'tag_id');
            foreach ($map as $tid => $n) {
                $count[(int)$tid] = (int)$n;
            }
        }
        // 预览用的"同伴标签"：只读聚合，绝不参与任何写操作。
        // 目的只有一个——让后台预览里的其他标签来自真实关联关系，
        // 而不是前端硬编码的示例文字（硬编码会导致编辑「男声」时
        // 预览里出现两个「男声」，看起来像 bug，实际是假数据撞了名字）。
        //
        // 口径：某个标签所关联的音色身上，还挂了哪些**其他启用中**的标签；
        // 按出现次数从多到少取前 2 个——预览只放得下这么多，
        // 取最常见的那几个才代表"运营实际会看到的样子"。
        $peers = [];
        if (self::relReady() && $rows !== []) {
            $enabled = [];
            foreach ($rows as $r) {
                if ((int)$r['status'] === 1) {
                    $enabled[(int)$r['id']] = true;
                }
            }
            $tagIds = array_map('intval', array_column($rows, 'id'));
            $rels = Db::name('peiyin_voice_tag_rel')
                ->whereIn('tag_id', $tagIds)
                ->column('voice_id, tag_id');
            $byVoice = [];
            foreach ($rels as $rel) {
                $byVoice[(int)$rel['voice_id']][] = (int)$rel['tag_id'];
            }
            $tally = [];
            foreach ($byVoice as $voiceTagIds) {
                foreach ($voiceTagIds as $selfId) {
                    foreach ($voiceTagIds as $otherId) {
                        if ($otherId === $selfId || !isset($enabled[$otherId])) {
                            continue;
                        }
                        $tally[$selfId][$otherId] = ($tally[$selfId][$otherId] ?? 0) + 1;
                    }
                }
            }
            foreach ($tally as $selfId => $counter) {
                arsort($counter);
                $peers[$selfId] = array_slice(array_keys($counter), 0, 2);
            }
        }
        $rowById = [];
        foreach ($rows as $r) {
            $rowById[(int)$r['id']] = $r;
        }
        foreach ($rows as &$r) {
            $r['voiceCount'] = $count[$r['id']] ?? 0;
            // 后台预览必须和用户端长得一模一样：这里统一走一套默认值回落，
            // 避免后台用自己的一套默认色（两处默认值分叉，改一处忘一处）。
            // 同时用 __styleSet 记住"库里到底有没有配过"，弹窗回填时据此还原空值，
            // 否则一编辑保存就把空值写成默认色，以后调默认配色老标签不会跟着变。
            $r['__styleSet'] = [
                'bg'   => $r['bg_color'] !== '',
                'text' => $r['text_color'] !== '',
            ];
            $r['bg_color']   = $r['bg_color'] !== '' ? $r['bg_color'] : TagStyle::DEFAULT_BG;
            $r['text_color'] = $r['text_color'] !== '' ? $r['text_color'] : TagStyle::DEFAULT_TEXT;
            // 未知图标（比如图标库调整后残留的旧 key）在后台也降级为纯文字，防止选到看不见的图标
            $r['icon_key']   = isset(TagStyle::ICONS[$r['icon_key']]) ? $r['icon_key'] : '';
        }
        unset($r);

        // 同伴标签在**上面统一回落之后**再取，保证预览里的配色与用户端所见一致
        foreach ($rows as &$r) {
            $list = [];
            foreach ($peers[(int)$r['id']] ?? [] as $pid) {
                if (!isset($rowById[$pid])) {
                    continue;
                }
                $p = $rowById[$pid];
                $list[] = [
                    'id'        => (string)$p['id'],
                    'name'      => $p['name'],
                    'iconKey'   => (string)$p['icon_key'],
                    'bgColor'   => (string)$p['bg_color'],
                    'textColor' => (string)$p['text_color'],
                ];
            }
            $r['peerTags'] = $list;
            $r['previewSource'] = $list === [] ? 'demo' : 'real';
        }
        unset($r);
        return $rows;
    }

    /** 名称规整：去首尾空格、合并内部连续空格、长度校验与同名拦截 */
    private static function normalizeName(string $raw, int $ignoreId = 0): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($name === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写标签名称', 400);
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new PeiyinException('PARAM_INVALID', '标签名称最多 ' . self::NAME_MAX . ' 个字', 400);
        }
        $q = Db::name('peiyin_voice_tag')->where('name', $name);
        if ($ignoreId > 0) {
            $q->where('id', '<>', $ignoreId);
        }
        if ($q->count() > 0) {
            throw new PeiyinException('TAG_NAME_DUPLICATE', '已有同名标签：' . $name, 409);
        }
        return $name;
    }

    /** 新增 / 编辑（名称、排序、启用状态、图标、配色） */
    public static function save(array $in): array
    {
        if (!self::tableReady()) {
            throw new PeiyinException('NOT_MIGRATED', '标签表尚未初始化，请先执行迁移', 500);
        }
        $id   = (int)($in['id'] ?? 0);
        $name = self::normalizeName((string)($in['name'] ?? ''), $id);
        $now  = date('Y-m-d H:i:s');

        $row = [
            'name'       => $name,
            'sort'       => (int)($in['sort'] ?? 0),
            'status'     => (int)($in['status'] ?? 1) === 1 ? 1 : 0,
            'updated_at' => $now,
        ];

        $exist = null;
        if ($id > 0) {
            $exist = Db::name('peiyin_voice_tag')->where('id', $id)->find();
            if (!$exist) {
                throw new PeiyinException('NOT_FOUND', '标签不存在', 404);
            }
        }

        // ---- 样式字段：只在请求**显式带了**对应键时才更新 ----
        // 为什么按「键是否存在」而不是「值是否为空」判断：
        //   status() 这类只改启停的调用不应把配色清空；
        //   而管理员在表单里把颜色清空（= 恢复默认）时，请求里会有该键且值为 ''，
        //   必须真的写进去。两者语义不同，只能靠 isset 区分。
        if (array_key_exists('iconKey', $in) || array_key_exists('icon_key', $in)) {
            $row['icon_key'] = TagStyle::normalizeIcon($in['iconKey'] ?? $in['icon_key'] ?? '');
        }
        $hasBg   = array_key_exists('bgColor', $in) || array_key_exists('bg_color', $in);
        $hasText = array_key_exists('textColor', $in) || array_key_exists('text_color', $in);
        if ($hasBg) {
            $row['bg_color'] = TagStyle::normalizeColor($in['bgColor'] ?? $in['bg_color'] ?? '', '背景颜色');
        }
        if ($hasText) {
            $row['text_color'] = TagStyle::normalizeColor($in['textColor'] ?? $in['text_color'] ?? '', '文字颜色');
        }

        // ---- 对比度门禁：只有本次要写颜色时才校验，且用「写入后的最终值」校验 ----
        // 这样连续两次改色（先改背景、再改文字）不会被中间态误拦：
        // 每次都拿"数据库现值 + 本次改动"的组合来判断最终效果。
        if ($hasBg || $hasText) {
            $finalBg = array_key_exists('bg_color', $row)
                ? $row['bg_color']
                : (string)($exist['bg_color'] ?? '');
            $finalText = array_key_exists('text_color', $row)
                ? $row['text_color']
                : (string)($exist['text_color'] ?? '');
            // strict=true：不合格直接抛，阻止发布（任务书要求）
            TagStyle::checkPair($finalBg, $finalText, true);
        }

        if ($id > 0) {
            Db::name('peiyin_voice_tag')->where('id', $id)->update($row);
            return ['id' => $id, 'updated' => true];
        }

        $row['created_at'] = $now;
        $newId = (int)Db::name('peiyin_voice_tag')->insertGetId($row);
        return ['id' => $newId, 'created' => true];
    }

    /** 删除：有关联就拒绝，提示先解除关联或停用 */
    public static function delete(int $id): array
    {
        if (!self::tableReady()) {
            throw new PeiyinException('NOT_MIGRATED', '标签表尚未初始化，请先执行迁移', 500);
        }
        $exist = Db::name('peiyin_voice_tag')->where('id', $id)->find();
        if (!$exist) {
            throw new PeiyinException('NOT_FOUND', '标签不存在', 404);
        }
        $used = self::relReady()
            ? Db::name('peiyin_voice_tag_rel')->where('tag_id', $id)->count()
            : 0;
        if ($used > 0) {
            throw new PeiyinException(
                'TAG_IN_USE',
                '还有 ' . $used . ' 个音色在用这个标签，请先解除关联，或改为停用',
                409
            );
        }
        Db::name('peiyin_voice_tag')->where('id', $id)->delete();
        return ['id' => $id, 'deleted' => true];
    }

    /**
     * 校验并规整音色要保存的标签 id。
     *
     * - 去重、丢掉非法值；
     * - 每个 id 必须真实存在；
     * - 新绑定只允许启用中的标签；已经绑定的停用标签允许保留或移除（前端会标「已停用」）。
     *
     * @return int[] 规整后的标签 id（顺序按传入）
     */
    public static function normalizeForVoice(mixed $rawIds, int $voiceId = 0): array
    {
        if (!is_array($rawIds)) {
            throw new PeiyinException('PARAM_INVALID', '标签参数格式不正确', 400);
        }
        $ids = [];
        foreach ($rawIds as $raw) {
            $id = (int)$raw;
            if ($id <= 0) {
                continue;   // 空值/0 直接忽略，不算错误
            }
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $rows = Db::name('peiyin_voice_tag')->whereIn('id', $ids)->select()->toArray();
        $found = [];
        foreach ($rows as $r) {
            $found[(int)$r['id']] = (int)$r['status'];
        }
        $missing = array_values(array_diff($ids, array_keys($found)));
        if ($missing !== []) {
            throw new PeiyinException('TAG_INVALID', '标签不存在：' . implode(',', $missing), 400);
        }

        $bound = [];
        if ($voiceId > 0 && self::relReady()) {
            $bound = array_map('intval', Db::name('peiyin_voice_tag_rel')
                ->where('voice_id', $voiceId)->column('tag_id'));
        }
        foreach ($ids as $id) {
            if ($found[$id] !== 1 && !in_array($id, $bound, true)) {
                throw new PeiyinException(
                    'TAG_DISABLED',
                    '标签已停用，不能新增绑定（可先启用）',
                    409
                );
            }
        }
        return $ids;
    }

    /**
     * 覆盖式同步某音色的标签关联（调用方负责事务）。
     * 只动关联表，绝不触碰音色的上架/默认/验证等字段。
     */
    public static function syncVoice(int $voiceId, array $tagIds): void
    {
        if (!self::relReady()) {
            throw new PeiyinException('NOT_MIGRATED', '标签关联表尚未初始化，请先执行迁移', 500);
        }
        $now = date('Y-m-d H:i:s');
        $keep = array_values(array_unique(array_map('intval', $tagIds)));

        if ($keep === []) {
            Db::name('peiyin_voice_tag_rel')->where('voice_id', $voiceId)->delete();
            return;
        }
        Db::name('peiyin_voice_tag_rel')
            ->where('voice_id', $voiceId)
            ->whereNotIn('tag_id', $keep)
            ->delete();

        $exists = array_map('intval', Db::name('peiyin_voice_tag_rel')
            ->where('voice_id', $voiceId)->column('tag_id'));
        $rows = [];
        foreach ($keep as $tid) {
            if (in_array($tid, $exists, true)) {
                continue;
            }
            $rows[] = ['voice_id' => $voiceId, 'tag_id' => $tid, 'created_at' => $now];
        }
        if ($rows !== []) {
            Db::name('peiyin_voice_tag_rel')->insertAll($rows);
        }
    }

    /**
     * 批量取关联：voice_id => [ {id,name,status,icon_key,bg_color,text_color} ]（按标签排序）。
     * 一次查询，避免列表页 N+1。
     */
    public static function forVoices(array $voiceIds): array
    {
        $out = [];
        foreach ($voiceIds as $vid) {
            $out[(int)$vid] = [];
        }
        if ($voiceIds === [] || !self::relReady()) {
            return $out;
        }
        // 排序口径：后台显式 sort 优先（数字大靠前），同序时按 id 稳定兜底，
        // 绝不能让「数据库无序返回」决定标签顺序。
        $rows = Db::query(
            'SELECT r.voice_id, t.id, t.name, t.status, t.sort,'
            . ' COALESCE(t.icon_key, \'\') AS icon_key,'
            . ' COALESCE(t.bg_color, \'\') AS bg_color,'
            . ' COALESCE(t.text_color, \'\') AS text_color'
            . ' FROM `ba_peiyin_voice_tag_rel` r'
            . ' INNER JOIN `ba_peiyin_voice_tag` t ON t.id = r.tag_id'
            . ' WHERE r.voice_id IN (' . implode(',', array_map('intval', $voiceIds)) . ')'
            . ' ORDER BY t.sort DESC, t.id ASC'
        );
        foreach ($rows as $r) {
            $out[(int)$r['voice_id']][] = [
                'id'         => (int)$r['id'],
                'name'       => (string)$r['name'],
                'status'     => (int)$r['status'],
                'icon_key'   => (string)$r['icon_key'],
                'bg_color'   => (string)$r['bg_color'],
                'text_color' => (string)$r['text_color'],
            ];
        }
        return $out;
    }

    /** 单个音色的关联（含停用标签，编辑回显用） */
    public static function forVoice(int $voiceId): array
    {
        $map = self::forVoices([$voiceId]);
        return $map[$voiceId] ?? [];
    }

    /**
     * 用户端展示：只留启用标签，输出完整样式（图标 + 配色）。
     *
     * 样式一律走 TagStyle::toPublic 做容错：非法颜色回落默认、未知图标降级为纯文字，
     * 绝不因为一行脏数据让整个音色列表 500。
     *
     * 去重：按 id 和名称各去一次。
     * - 按 id：理论上关联表有唯一索引，但历史上可能被人工塞过重复行；
     * - 按名称：库里 name 本身是 UNIQUE，但停用期间改名再启用等操作
     *   在极端情况下仍可能留下两个同义标签。展示层再兜一次，避免卡片上
     *   出现两个一模一样的胶囊（任务书明确要求"同名或重复关联不得重复展示"）。
     */
    public static function publicForVoice(array $tags): array
    {
        $out = [];
        $seenId = [];
        $seenName = [];
        foreach ($tags as $t) {
            if ((int)($t['status'] ?? 1) !== 1) {
                continue;
            }
            $id = (string)($t['id'] ?? '');
            $name = (string)($t['name'] ?? '');
            if ($id !== '' && isset($seenId[$id])) {
                continue;
            }
            if ($name !== '' && isset($seenName[$name])) {
                continue;
            }
            if ($id !== '') { $seenId[$id] = true; }
            if ($name !== '') { $seenName[$name] = true; }
            $out[] = TagStyle::toPublic($t);
        }
        return $out;
    }
}
