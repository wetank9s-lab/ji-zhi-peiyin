<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 配音示例：后台维护的示例文案库。
 *
 * 三条必须守住的边界：
 * 1) 前台只读**已发布**（status=1）的条目，草稿永不下发；
 * 2) 图标只接受白名单 Key，服务端再做一次过滤——后台下拉框限制了选择，
 *    但接口是公开入口，不能只依赖前端不给脏值；
 * 3) 这里不参与任何计费/字符统计。示例只是把一段文字填进输入框，
 *    是否扣字符由「生成」动作决定，不由「选示例」决定。
 *
 * 与 `home.sample_text`（输入框旁的一键示例）互不影响：那条是单个快捷文案，
 * 本表是列表。两者读不同的存储，改一个不会动另一个。
 */
class Samples
{
    /**
     * 允许的图标 Key。
     *
     * 与前端 BoxIcon 的资源一致：`/static/icons/<key>.png`。
     *
     * ⚠️ 这份清单必须与 `peiyin-box/src/static/icons/` 里的真实文件名对得上。
     * 上一轮踩过一模一样的坑：背景音乐用了 `music` 这个 Key，但 `music.png` 根本不存在，
     * BoxIcon 又是静默 404（`<image>` 加载失败就是空白，不报错），
     * 结果界面上出现一个看不见的图标，排查时只能去数资源目录。
     * 所以这里只列**确有文件**的 Key：file / mic / wave / sparkles / bolt 这些
     * 语义上很合适但资源里没有的名字一律不写进来，宁可选项少几个。
     * 新增 Key 的正确顺序是：先放 PNG 进 src/static/icons/，再改这里。
     */
    public const ICON_KEYS = [
        'file-text'   => '文档',
        'mic'         => '麦克风',
        'audio-lines' => '声波',
        'music'       => '音乐',
        'headphones'  => '耳机',
        'clock-3'     => '时钟',
        'gift'        => '礼物',
        'ticket-percent' => '优惠票券',
        'receipt-text'   => '票据',
        'radio'          => '播报',
        'layers'         => '分层',
    ];

    /** 终端代码与展示名。前台按自己的运行端匹配。 */
    public const TERMINALS = [
        'pc' => '电脑网页',
        'h5' => '手机网页',
        'mp' => '微信小程序',
    ];

    public const MAX_TITLE   = 40;
    public const MAX_SUMMARY = 80;
    public const MAX_CONTENT = 600;

    /** 前台列表上限：一次最多下发这么多条，避免配置失控把首页拖慢 */
    private const PUBLIC_LIMIT = 60;

    /**
     * 前台列表（只读已发布）。
     *
     * @param string $terminal pc / h5 / mp；传空表示不在终端上过滤
     */
    public static function publicList(string $terminal = ''): array
    {
        $rows = Db::name('peiyin_sample')
            ->where('status', 1)
            ->where('content', '<>', '')
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->limit(self::PUBLIC_LIMIT)
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $r) {
            if (!self::matchTerminal((string)$r['terminals'], $terminal)) {
                continue;
            }
            $content = (string)$r['content'];
            $out[] = [
                'id'       => (int)$r['id'],
                'title'    => (string)$r['title'],
                'summary'  => (string)$r['summary'],
                'content'  => $content,
                'category' => (string)$r['category'],
                'iconKey'  => self::iconKey((string)$r['icon_key']),
                // 字数由服务端给出，与编辑框的计数口径一致（按字符数，不按字节）
                'chars'    => mb_strlen($content),
            ];
        }

        return $out;
    }

    /**
     * 分类聚合：按出现顺序去重，供前端渲染筛选条。
     * 空分类不生成条目——没有分类的示例归到前端的「全部」里。
     */
    public static function publicCategories(array $list): array
    {
        $seen = [];
        $out  = [];
        foreach ($list as $item) {
            $c = trim((string)$item['category']);
            if ($c === '' || isset($seen[$c])) {
                continue;
            }
            $seen[$c] = true;
            $out[] = $c;
        }

        return $out;
    }

    /** 后台列表：含草稿，带分类与终端显示文案 */
    public static function adminList(array $filter = []): array
    {
        $q = Db::name('peiyin_sample');
        $status   = $filter['status'] ?? '';
        $category = trim((string)($filter['category'] ?? ''));
        $keyword  = trim((string)($filter['keyword'] ?? ''));

        if ($status !== '' && $status !== null) {
            $q = $q->where('status', (int)$status);
        }
        if ($category !== '') {
            $q = $q->where('category', $category);
        }
        if ($keyword !== '') {
            // 标题与内容都搜：运营常常只记得其中一句
            $q = $q->where(function ($qq) use ($keyword) {
                $qq->whereLike('title', '%' . $keyword . '%')
                    ->whereOr('content', 'like', '%' . $keyword . '%');
            });
        }

        $rows = $q->order('sort', 'desc')->order('id', 'desc')->select()->toArray();

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'        => (int)$r['id'],
                'title'     => (string)$r['title'],
                'summary'   => (string)$r['summary'],
                'content'   => (string)$r['content'],
                'category'  => (string)$r['category'],
                'iconKey'   => (string)$r['icon_key'],
                'sort'      => (int)$r['sort'],
                'status'    => (int)$r['status'],
                'terminals' => (string)$r['terminals'],
                'terminalText' => self::terminalText((string)$r['terminals']),
                'chars'     => mb_strlen((string)$r['content']),
                'createdAt' => (string)($r['created_at'] ?? ''),
                'updatedAt' => (string)($r['updated_at'] ?? ''),
            ];
        }

        return $out;
    }

    /** 后台已用分类（去重，含草稿），用于筛选下拉 */
    public static function adminCategories(): array
    {
        $rows = Db::name('peiyin_sample')
            ->where('category', '<>', '')
            ->distinct(true)
            ->column('category');

        return array_values(array_filter(array_map('strval', $rows), static fn ($s) => trim($s) !== ''));
    }

    /** 新增 / 编辑 */
    public static function save(array $in): array
    {
        $id      = (int)($in['id'] ?? 0);
        $title   = trim((string)($in['title'] ?? ''));
        $summary = trim((string)($in['summary'] ?? ''));
        $content = (string)($in['content'] ?? '');
        $category = trim((string)($in['category'] ?? ''));
        $iconKey = self::iconKey((string)($in['iconKey'] ?? $in['icon_key'] ?? 'file-text'));
        $sort    = (int)($in['sort'] ?? 0);
        $status  = (int)($in['status'] ?? 1) === 1 ? 1 : 0;
        $terminals = self::normalizeTerminals($in['terminals'] ?? '');

        if ($title === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写示例标题', 400);
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            throw new PeiyinException('PARAM_INVALID', '标题最多 ' . self::MAX_TITLE . ' 个字', 400);
        }
        if (mb_strlen($summary) > self::MAX_SUMMARY) {
            throw new PeiyinException('PARAM_INVALID', '说明最多 ' . self::MAX_SUMMARY . ' 个字', 400);
        }
        if (mb_strlen($category) > 20) {
            throw new PeiyinException('PARAM_INVALID', '分类最多 20 个字', 400);
        }
        // 正文允许换行，但把 Windows 换行统一成 \n，避免同一段文字在不同位置显示成两行
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $content = trim($content);
        if ($content === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写示例文案正文', 400);
        }
        if (mb_strlen($content) > self::MAX_CONTENT) {
            throw new PeiyinException('PARAM_INVALID', '文案最多 ' . self::MAX_CONTENT . ' 个字', 400);
        }

        $data = [
            'title'     => $title,
            'summary'   => $summary,
            'content'   => $content,
            'category'  => $category,
            'icon_key'  => $iconKey,
            'sort'      => $sort,
            'status'    => $status,
            'terminals' => $terminals,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($id > 0) {
            if (!Db::name('peiyin_sample')->where('id', $id)->find()) {
                throw new PeiyinException('NOT_FOUND', '示例不存在，可能已被删除', 404);
            }
            Db::name('peiyin_sample')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            $id = (int)Db::name('peiyin_sample')->insertGetId($data);
        }

        return ['id' => $id];
    }

    /** 发布 / 下架 */
    public static function setStatus(int $id, int $status): array
    {
        $row = Db::name('peiyin_sample')->where('id', $id)->find();
        if (!$row) {
            throw new PeiyinException('NOT_FOUND', '示例不存在，可能已被删除', 404);
        }
        $status = $status === 1 ? 1 : 0;
        if ($status === 1 && trim((string)$row['content']) === '') {
            // 空正文发布出去，用户点了没有任何反应，属于必须拦住的无效状态
            throw new PeiyinException('PARAM_INVALID', '文案正文为空，不能发布', 400);
        }
        Db::name('peiyin_sample')->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return ['id' => $id, 'status' => $status];
    }

    public static function delete(int $id): void
    {
        if (!Db::name('peiyin_sample')->where('id', $id)->find()) {
            throw new PeiyinException('NOT_FOUND', '示例不存在，可能已被删除', 404);
        }
        // 硬删除：示例不被任何业务记录引用，没有需要保留的历史快照
        Db::name('peiyin_sample')->where('id', $id)->delete();
    }

    /**
     * 图标 Key 归一。
     *
     * 未知值一律回落 'file-text'：接口是公开入口，不能用「不认识的就不渲染」，
     * 那样列表里会出现一排没有图标的空位，视觉上像坏了。
     */
    public static function iconKey(string $key): string
    {
        $key = trim($key);
        return isset(self::ICON_KEYS[$key]) ? $key : 'file-text';
    }

    /**
     * 终端归一：接受数组或逗号分隔串，只保留白名单项。
     * 结果为空串表示「全终端」，这是新增时不勾选时的稳妥默认。
     */
    public static function normalizeTerminals($raw): string
    {
        if (is_array($raw)) {
            $items = $raw;
        } else {
            $items = explode(',', (string)$raw);
        }
        $out = [];
        foreach ($items as $t) {
            $t = strtolower(trim((string)$t));
            if (isset(self::TERMINALS[$t]) && !in_array($t, $out, true)) {
                $out[] = $t;
            }
        }

        return implode(',', $out);
    }

    /** 某条文案是否适用于指定终端 */
    private static function matchTerminal(string $configured, string $terminal): bool
    {
        $conf = self::normalizeTerminals($configured);
        if ($conf === '') {
            return true;
        }
        $terminal = strtolower(trim($terminal));
        if ($terminal === '') {
            return true;
        }
        // 小程序按 mp 匹配；其余按 pc/h5 精确匹配
        return in_array($terminal, explode(',', $conf), true);
    }

    private static function terminalText(string $configured): string
    {
        $conf = self::normalizeTerminals($configured);
        if ($conf === '') {
            return '全部终端';
        }
        $labels = [];
        foreach (explode(',', $conf) as $t) {
            $labels[] = self::TERMINALS[$t] ?? $t;
        }

        return implode(' / ', $labels);
    }
}
