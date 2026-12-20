<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 首页设置：主视觉、形象图、活动条、输入区。
 *
 * 全部存在 peiyin_setting（key_name/value），后台改完下次请求即生效，不需要重新部署。
 * 活动条的价格不在这里写死：只存「关联哪个套餐」，价格由套餐与它的首购折扣实时算出来。
 */
class HomePage
{
    /** 允许跳转的站内目标（与前端页面白名单一致，不接受任意 URL/脚本） */
    public const TARGETS = [
        'member' => '会员方案页',
        'login'  => '登录页',
        'help'   => '帮助页',
        'redeem' => '兑换页',
        'invite' => '邀请页',
        'orders' => '订单页',
    ];

    /** 既没配置文案、也没有适用活动时的中性文案（不暗示任何折扣） */
    public const NEUTRAL_LABEL = '查看会员套餐';

    /**
     * 广告位置键（V5.1）。
     *
     * 为什么单独建一套 positions，而不是继续往 home.* 平铺：
     * 每个位置都需要 enabled / image / click_target / effective_from / effective_to 五个维度，
     * 平铺会变成 home.pc_guest_newcomer_image_url / home.pc_guest_newcomer_click_target ……
     * 四个位置就是二十多个散装 key，后台表单和审计都难以收敛。
     * 这里按「位置」整体存成一条 JSON（key_name = home.positions），读写都以位置为单位。
     *
     * 与旧字段的关系：`home.image_url` 是 v1 的单张形象图，语义**不改动**，
     * publicView 里仍按原样下发 'image' 字段；positions 是新增的并行结构，
     * 旧前端不读 positions 也不会受影响。
     */
    public const POSITIONS = [
        'pc_guest_newcomer' => [
            'label'  => 'PC 游客顶部新人整图',
            'device' => 'pc',
            'scene'  => 'guest',
            'slot'   => 'top',
        ],
        'h5_guest_newcomer' => [
            'label'  => 'H5 游客新人整图',
            'device' => 'h5',
            'scene'  => 'guest',
            'slot'   => 'top',
        ],
        'pc_logged_title_banner' => [
            'label'  => 'PC 登录后顶部常规广告',
            'device' => 'pc',
            'scene'  => 'logged',
            'slot'   => 'top',
        ],
        'pc_first_purchase_discount' => [
            // 不要在这里写「预留/默认关闭」这类状态描述：这块能不能用取决于线上有没有
            // 真实首购活动，后台由 firstPurchaseFacts() 的实时结果在旁边标注。
            // 写死在 label 里会与真实状态矛盾，运营会以为它永远不生效。
            'label'  => 'PC 左栏首购优惠位',
            'device' => 'pc',
            'scene'  => 'guest',
            'slot'   => 'rail_bottom',
        ],
    ];

    /**
     * 位置存储键前缀。
     *
     * 为什么不是一条 JSON：ba_peiyin_setting 的两个列都很窄——
     *   key_name varchar(50)、value varchar(255)。
     * 四个位置拼成一条 JSON 约 700+ 字节，写入会被 MySQL 静默截断（或报 Data too long），
     * json_decode 随即失败、配置整体丢失且前台不报错。
     *
     * 因此改成「一个位置一小组行、每个字段一个键」，并把键名压到最短：
     *   home.pos.<短码>.<f>   e.g. home.pos.pcg.e   （enabled）
     * 最长的一行是图片路径（home.pos.pcf.i），44 字符 + 值 <200 字节，两列都安全。
     */
    private const POSITIONS_KEY = 'home.pos';

    /** 位置键 → 短码（键名必须塞进 varchar(50)，短码只能 3 字符） */
    private const POSITION_CODES = [
        'pc_guest_newcomer'          => 'pcg',
        'h5_guest_newcomer'          => 'h5g',
        'pc_logged_title_banner'     => 'pcl',
        'pc_first_purchase_discount' => 'pcf',
    ];

    /** 字段 → 单字母别名 */
    private const FIELD_CODES = [
        'enabled'       => 'e',
        'image'         => 'i',
        'clickTarget'   => 't',
        'effectiveFrom' => 'f',
        'effectiveTo'   => 'o',
    ];

    /** 每个位置用到的可持久化字段（顺序即写入顺序） */
    private const POSITION_FIELDS = ['enabled', 'image', 'clickTarget', 'effectiveFrom', 'effectiveTo'];

    /** 单个字段的存储键：home.pos.<短码>.<别名> */
    private static function storageKey(string $posKey, string $field): string
    {
        $c = self::POSITION_CODES[$posKey] ?? substr($posKey, 0, 3);
        $f = self::FIELD_CODES[$field] ?? substr($field, 0, 1);
        return self::POSITIONS_KEY . '.' . $c . '.' . $f;
    }

    /** 单个位置未配置时的空结构（enabled 一律 false，不给默认图片，避免意外露出） */
    private static function emptyPosition(string $key): array
    {
        $meta = self::POSITIONS[$key];
        return [
            'key'            => $key,
            'label'          => $meta['label'],
            'device'         => $meta['device'],
            'scene'          => $meta['scene'],
            'slot'           => $meta['slot'],
            'enabled'        => false,
            'image'          => '',
            'clickTarget'    => 'member',
            'effectiveFrom'  => '',
            'effectiveTo'    => '',
            'updatedAt'      => '',
            'updatedBy'      => 0,
        ];
    }

    /**
     * 读取全部位置（含未配置的默认结构），永远返回 POSITIONS 里的全部键。
     *
     * 兼容早期写进 home.positions 的那条 JSON（若有则先读它当底），
     * 再按逐字段键覆盖——这样即使某个环境已写过 JSON 也不会丢配置。
     */
    public static function positions(): array
    {
        // 1) 旧 JSON 底座（兼容早期版本；键名换过，这里只在完全没写过新键时兜底）
        $stored = [];
        $raw = (string)Membership::setting('home.positions', '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $stored = $decoded;
            }
        }

        $out = [];
        foreach (array_keys(self::POSITIONS) as $key) {
            $pos = self::emptyPosition($key);
            // 2) 逐字段键覆盖（新方案，优先级更高）
            $hasField = false;
            foreach (self::POSITION_FIELDS as $f) {
                $v = (string)Membership::setting(self::storageKey($key, $f), '');
                if ($v === '') {
                    continue;
                }
                $hasField = true;
                if ($f === 'enabled') {
                    $pos['enabled'] = ($v === '1');
                } else {
                    $pos[$f] = $v;
                }
            }
            // 3) 没有逐字段键时退回旧 JSON 里的同名键
            if (!$hasField && isset($stored[$key]) && is_array($stored[$key])) {
                $s = $stored[$key];
                $pos['enabled']       = !empty($s['enabled']);
                $pos['image']         = (string)($s['image'] ?? '');
                $pos['clickTarget']   = (string)($s['clickTarget'] ?? 'member');
                $pos['effectiveFrom'] = (string)($s['effectiveFrom'] ?? '');
                $pos['effectiveTo']   = (string)($s['effectiveTo'] ?? '');
                $pos['updatedAt']     = (string)($s['updatedAt'] ?? '');
                $pos['updatedBy']     = (int)($s['updatedBy'] ?? 0);
            }
            $out[$key] = $pos;
        }
        return $out;
    }

    /**
     * 位置当前是否真的可投放。
     *
     * 除了 enabled，还要过时间窗与图片非空：
     * 只开开关却没图，前端会渲染出一个空白块，比不展示更糟，所以这里一并判掉。
     * 时间按服务器本地时间比较，格式非法视为「不限」（不因一条配置写错就整块消失）。
     */
    public static function positionActive(array $pos, ?int $now = null): bool
    {
        if (empty($pos['enabled'])) {
            return false;
        }
        // 首购优惠位卖的是「折扣」，素材可选：
        // 它的主体是服务端算出的折扣标签与到手价，不是一张图，
        // 所以不能套用「必须有图」这条通用规则，否则运营开了开关也永远不生效。
        if (($pos['key'] ?? '') !== 'pc_first_purchase_discount') {
            if (trim((string)($pos['image'] ?? '')) === '') {
                return false;
            }
        } else {
            // 反过来，首购位还必须真的有一份在跑的活动。
            // 后台的「前台展示中 / 前台不展示」就是靠这个函数算的，
            // 如果这里不判活动，运营关掉活动后后台仍显示「前台展示中」，
            // 而前台 publicPositions() 已经整条不下发了 —— 两边不一致，
            // 运营会以为页面上还挂着折扣、去别处找原因。
            $facts = self::firstPurchaseFacts();
            if (empty($facts['available'])) {
                return false;
            }
        }
        $now = $now ?? time();
        $from = self::parseTime((string)($pos['effectiveFrom'] ?? ''));
        $to   = self::parseTime((string)($pos['effectiveTo'] ?? ''));
        if ($from !== null && $now < $from) {
            return false;
        }
        if ($to !== null && $now > $to) {
            return false;
        }
        return true;
    }

    /** 'Y-m-d H:i:s' / 'Y-m-d' → 时间戳；空或非法返回 null（= 不限） */
    private static function parseTime(string $s): ?int
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
            $d = \DateTime::createFromFormat($fmt, $s);
            if ($d instanceof \DateTime) {
                return $d->getTimestamp();
            }
        }
        return null;
    }

    /**
     * 主视觉标题拆成「普通文本 + 高亮文本」两段：
     * - hero_title_plain：高亮之前的普通文字
     * - hero_highlight：加黄色底纹的高亮文字（允许为空，为空则只渲染普通文字，不留空白装饰）
     *
     * 旧的 hero_title（整段、可含换行）保留为兼容字段：
     * 只有在两个新字段都从未保存过时，才把旧值拆成普通段与高亮段，保证升级后前台视觉不变。
     */
    private const DEFAULTS = [
        'hero_enabled'      => '1',
        'hero_kicker_enabled' => '1',
        // 小标题不设默认文案：关掉或清空后，前端不能自动补回
        'hero_kicker'       => '',
        'hero_title'        => "让文字\n好好说话。",
        'hero_title_plain'  => '把文字，变成',
        'hero_highlight'    => '好声音。',
        'hero_subtitle'     => '输入文案，选择音色，一键生成配音。',
        // 副标题的**类型**：决定「这句话是不是新客专属」。
        // plain    = 普通品牌说明，任何身份都展示（默认值，保持既有行为）
        // newcomer = 新客专属活动文案，只对仍享受首购的人展示
        //
        // 为什么在服务端带类型、而不是让前端按关键词猜：
        // 曾经前端用 /新用户|新客|首购|免费体验/ 这类正则去推断，
        // 运营每换一次说辞（「限时新人礼」「首单立减」「0元尝鲜」…）就得同步改前端，
        // 漏一次就会让已付费会员看到新客专属优惠。类型应由配置显式声明，不由文案字面推断。
        'hero_subtitle_kind' => 'plain',
        // 辅助说明（intro-aside）：开关关闭或文案为空时，前端整块不渲染，不留空白
        'hero_aside_enabled' => '1',
        'hero_aside'        => '文字安心保留，表达从容开始',
        'image_enabled'     => '1',
        'image_url'         => '/static/home/bear-half.png',
        'promo_enabled'     => '1',
        // 不设默认折扣文案：没配置时用当前适用活动名称，没有适用活动用中性文案
        'promo_label'       => '',
        'promo_cta'         => '月会员 ¥{price} ›',
        'promo_plan_id'     => '1',
        'promo_target'      => 'member',
        'input_placeholder' => '把想说的话放进来，让好声音替你表达。',
        'sample_enabled'    => '1',
        'sample_text'       => '欢迎使用极致配音，把文字变成声音。',
        // H5 登录态编辑器顶部黑卡（V5.2 最小恢复）。
        // 默认关闭：老环境升级上来不会突然多出一块黑卡，由运营确认文案后再开。
        // 配色默认 #1e1f23 与旧版 Demo .m-editor-top 完全一致，可后台改。
        'editor_banner_enabled' => '0',
        'editor_banner_title'   => '开始创作配音',
        'editor_banner_desc'    => '输入文案，选择音色，一键生成。',
        'editor_banner_bg'      => '#1e1f23',
    ];

    /**
     * 活动条左侧文案的取值优先级：
     * 1) 后台「首页设置 → 活动条 → 左侧文案」的非空值（人工文案永远优先）
     * 2) 未配置时，用当前「适用」活动的名称（只有真的能享受折扣时才算适用）
     * 3) 都没有，用中性文案
     *
     * 纯函数：不读库、不参与资格与金额计算，方便把四种情况单独验证。
     */
    public static function promoLabel(string $configured, bool $discounted, string $campaignName): string
    {
        $text = trim($configured);
        if ($text !== '') {
            return $text;
        }
        $name = trim($campaignName);
        if ($discounted && $name !== '') {
            return $name;
        }
        return self::NEUTRAL_LABEL;
    }

    /** 后台表单读取（含套餐候选） */
    public static function adminView(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $k => $def) {
            $out[self::camel($k)] = (string)Membership::setting('home.' . $k, $def);
        }
        // 旧数据升级：两个新字段都没存过时，用旧 heroTitle 拆分结果回填，避免后台显示与前台不一致
        if (!self::hasOwnTitleSplit()) {
            $split = self::splitLegacyTitle($out['heroTitle'] ?? '');
            $out['heroTitlePlain'] = $split['plain'];
            $out['heroHighlight']  = $split['highlight'];
        }
        $out['heroEnabled']        = $out['heroEnabled'] === '1';
        $out['heroKickerEnabled']  = $out['heroKickerEnabled'] === '1';
        $out['heroAsideEnabled']   = $out['heroAsideEnabled'] === '1';
        $out['imageEnabled']  = $out['imageEnabled'] === '1';
        $out['promoEnabled']  = $out['promoEnabled'] === '1';
        $out['sampleEnabled'] = $out['sampleEnabled'] === '1';
        $out['editorBannerEnabled'] = $out['editorBannerEnabled'] === '1';
        $out['promoPlanId']   = (int)$out['promoPlanId'];

        $plans = [];
        foreach (Membership::plans(false) as $p) {
            $plans[] = [
                'id'            => (int)$p['id'],
                'name'          => (string)$p['name'],
                'priceFen'      => (int)$p['price_fen'],
                'status'        => (int)$p['status'],
            ];
        }
        $out['plans']   = $plans;
        $out['targets'] = [];
        foreach (self::TARGETS as $k => $label) {
            $out['targets'][] = ['value' => $k, 'label' => $label];
        }
        // V5.1 广告位：后台要看到全部（含未启用、含预留位），才能配和开。
        // 用位置键做数组键（不是数字下标）：后台按 key 定位某一条来保存，
        // 若压成 0..n，前端就只能靠顺序猜位置，改一个位置会串到另一个上。
        // 每个位置自己也带 key 字段，两种读法都能用。
        $positions = [];
        foreach (self::positions() as $key => $pos) {
            $pos['active'] = self::positionActive($pos);
            $positions[$key] = $pos;
        }
        $out['positions'] = $positions;

        // 首购优惠位需要展示「真实业务资格」，而不是一句写死的文案。
        // 这里把当前活动快照一并给后台，让运营在勾选启用前就能看到
        // 现在是哪个活动、几折、覆盖哪些套餐、什么时候结束。
        $out['firstPurchase'] = self::firstPurchaseFacts();
        return $out;
    }

    /**
     * 首购优惠的真实业务事实（只读，不参与定价）。
     *
     * 定价唯一来源仍是 Campaign::price()，这里只回答四个问题：
     * - 现在有没有真正在跑的首购活动
     * - 几折、覆盖哪些套餐、什么时候结束
     * - 折算出来的最低到手价（仅用于后台展示，不写入任何订单）
     */
    public static function firstPurchaseFacts(): array
    {
        // 同一次请求内复用：publicPositions() 与 positionActive() 都要它，
        // 而它内部会查活动 + 遍历上架套餐，不缓存就会对每个位置重复查一遍。
        // 按请求缓存是安全的——活动与套餐在单次请求里不会变。
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        // 把「算一次」的实体包成闭包：函数里有 5 个提前 return（无活动 / 不是首购活动 /
        // 折扣非法 / 不在进行中 / 没有覆盖套餐），逐个赋值太容易漏。
        // 这里统一收口，任何一条路径出去都会写进静态缓存。
        $compute = static function (): array {
        $empty = [
            'available' => false,
            'campaignId' => 0,
            'name' => '',
            'discount' => 0.0,
            'discountLabel' => '',
            'planNames' => [],
            'endsAt' => '',
            'phase' => '',
            'phaseLabel' => Campaign::phaseLabel('disabled'),
            'samplePlan' => '',
            'sampleOriginal' => '',
            'samplePrice' => '',
        ];
        $c = Campaign::current();
        if (!$c) {
            return $empty;
        }
        if ((string)($c['audience'] ?? '') !== Campaign::AUDIENCE_FIRST_PAID) {
            return $empty;
        }
        $discount = (float)$c['discount'];
        if ($discount <= 0 || $discount >= 10) {
            return $empty;
        }
        $phase = Campaign::phase($c);
        if ($phase !== 'running') {
            $empty['phase'] = $phase;
            $empty['phaseLabel'] = Campaign::phaseLabel($phase);
            return $empty;
        }

        $planNames = [];
        $sample = null;
        foreach (Membership::plans(true) as $plan) {
            if (!Campaign::covers($c, $plan)) {
                continue;
            }
            $planNames[] = (string)$plan['name'];
            if ($sample === null) {
                $sample = $plan;
            }
        }
        if (!$planNames || $sample === null) {
            return $empty;
        }

        $out = $empty;
        $out['available']    = true;
        $out['campaignId']   = (int)$c['id'];
        $out['name']         = (string)$c['name'];
        $out['discount']     = $discount;
        $out['discountLabel'] = rtrim(rtrim(number_format($discount, 1, '.', ''), '0'), '.') . ' 折';
        $out['planNames']    = $planNames;
        $out['endsAt']       = (string)($c['ends_at'] ?? '');
        $out['phase']        = $phase;
        $out['phaseLabel']   = Campaign::phaseLabel($phase);

        // 到手价用未登录身份算：游客位展示的正是「登录后可能享受」的价
        $p = Campaign::price(0, $sample);
        $out['samplePlan']     = (string)$sample['name'];
        $out['sampleOriginal'] = number_format(((int)($p['listFen'] ?? 0)) / 100, 2, '.', '');
        $out['samplePrice']    = number_format(((int)($p['amountFen'] ?? 0)) / 100, 2, '.', '');
        return $out;
        };
        return $cache = $compute();
    }

    /** 保存（只接受白名单字段与站内目标） */
    public static function save(array $in, int $adminId): array
    {
        $map = [
            'heroEnabled'      => 'home.hero_enabled',
            'heroKickerEnabled' => 'home.hero_kicker_enabled',
            'heroKicker'       => 'home.hero_kicker',
            'heroTitlePlain'   => 'home.hero_title_plain',
            'heroHighlight'    => 'home.hero_highlight',
            'heroTitle'        => 'home.hero_title',
            'heroSubtitle'     => 'home.hero_subtitle',
            'heroSubtitleKind' => 'home.hero_subtitle_kind',
            'heroAsideEnabled' => 'home.hero_aside_enabled',
            'heroAside'        => 'home.hero_aside',
            'imageEnabled'     => 'home.image_enabled',
            'imageUrl'         => 'home.image_url',
            'promoEnabled'     => 'home.promo_enabled',
            'promoLabel'       => 'home.promo_label',
            'promoCta'         => 'home.promo_cta',
            'promoPlanId'      => 'home.promo_plan_id',
            'promoTarget'      => 'home.promo_target',
            'inputPlaceholder' => 'home.input_placeholder',
            'sampleEnabled'    => 'home.sample_enabled',
            'sampleText'       => 'home.sample_text',
            'editorBannerEnabled' => 'home.editor_banner_enabled',
            'editorBannerTitle'   => 'home.editor_banner_title',
            'editorBannerDesc'    => 'home.editor_banner_desc',
            'editorBannerBg'      => 'home.editor_banner_bg',
        ];

        $target = (string)($in['promoTarget'] ?? 'member');
        if (!isset(self::TARGETS[$target])) {
            throw new PeiyinException('PARAM_INVALID', '跳转目标不在允许范围内', 400);
        }
        $planId = (int)($in['promoPlanId'] ?? 0);
        if ($planId > 0 && !Membership::plan($planId)) {
            throw new PeiyinException('PARAM_INVALID', '关联的会员套餐不存在', 400);
        }
        $imageUrl = trim((string)($in['imageUrl'] ?? ''));
        // 只接受本站路径：上传产物在 /storage/，内置默认形象在 /static/
        if ($imageUrl !== '' && !preg_match('#^/(storage|static)/[A-Za-z0-9_./-]+$#', $imageUrl)) {
            throw new PeiyinException('PARAM_INVALID', '形象图只接受本站地址', 400);
        }
        $title = (string)($in['heroTitle'] ?? '');
        if (mb_strlen($title) > 120) {
            throw new PeiyinException('PARAM_INVALID', '主标题过长', 400);
        }
        $plain     = (string)($in['heroTitlePlain'] ?? '');
        $highlight = (string)($in['heroHighlight'] ?? '');
        if (mb_strlen($plain) > 60) {
            throw new PeiyinException('PARAM_INVALID', '主视觉普通文本过长', 400);
        }
        if (mb_strlen($highlight) > 30) {
            throw new PeiyinException('PARAM_INVALID', '主视觉高亮文本过长', 400);
        }
        $aside = (string)($in['heroAside'] ?? '');
        if (mb_strlen($aside) > 60) {
            throw new PeiyinException('PARAM_INVALID', '辅助说明文案过长', 400);
        }

        $boolFields = [
            'heroEnabled', 'heroKickerEnabled', 'heroAsideEnabled',
            'imageEnabled', 'promoEnabled', 'sampleEnabled',
        ];
        foreach ($map as $field => $key) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            $raw = $in[$field];
            if (in_array($field, $boolFields, true)) {
                $value = $raw ? '1' : '0';
            } elseif ($field === 'promoPlanId') {
                $value = (string)(int)$raw;
            } else {
                $value = trim((string)$raw);
            }
            if (mb_strlen($value) > 250) {
                $value = mb_substr($value, 0, 250);
            }
            Membership::putSetting($key, $value);
        }

        // 保存了拆分字段后，同步把旧 hero_title 写成整段文本：
        // 旧版前端/旧接口读取 hero_title 时仍能拿到完整标题，不会看到空白。
        if (array_key_exists('heroTitlePlain', $in) || array_key_exists('heroHighlight', $in)) {
            $plainNow     = trim((string)Membership::setting('home.hero_title_plain', self::DEFAULTS['hero_title_plain']));
            $highlightNow = trim((string)Membership::setting('home.hero_highlight', self::DEFAULTS['hero_highlight']));
            Membership::putSetting('home.hero_title', $plainNow . $highlightNow);
        }

        // V5.1 广告位保存：只接受 POSITIONS 白名单里的键，逐条校验后整体写回一条 JSON
        if (array_key_exists('positions', $in)) {
            self::savePositions($in['positions'], $adminId);
        }

        Grants::logAdmin($adminId, 'save_home_page', 0, 0, ['target' => $target], '更新首页设置');
        return self::adminView();
    }

    /**
     * 保存广告位。
     *
     * 只写传进来的位置（未传的位置保持原状），这样后台可以按位置单独保存，
     * 不会因为某次只改了一个位置而把其它位置的图片清空。
     * 图片地址与 promo 一样只接受本站 /storage/ 或 /static/，杜绝外链注入。
     */
    private static function savePositions($input, int $adminId): void
    {
        if (!is_array($input)) {
            throw new PeiyinException('PARAM_INVALID', '广告位数据格式不正确', 400);
        }
        $current = self::positions();
        $changed = [];
        foreach ($input as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = (string)($item['key'] ?? '');
            if (!isset(self::POSITIONS[$key])) {
                throw new PeiyinException('PARAM_INVALID', '广告位不存在：' . $key, 400);
            }
            $image = trim((string)($item['image'] ?? ''));
            if ($image !== '' && !preg_match('#^/(storage|static)/[A-Za-z0-9_./-]+$#', $image)) {
                throw new PeiyinException('PARAM_INVALID', '广告图只接受本站地址', 400);
            }
            $target = (string)($item['clickTarget'] ?? 'member');
            if (!isset(self::TARGETS[$target])) {
                throw new PeiyinException('PARAM_INVALID', '广告位跳转目标不在允许范围内', 400);
            }
            $from = trim((string)($item['effectiveFrom'] ?? ''));
            $to   = trim((string)($item['effectiveTo'] ?? ''));
            foreach (['effectiveFrom' => $from, 'effectiveTo' => $to] as $label => $val) {
                if ($val !== '' && self::parseTime($val) === null) {
                    throw new PeiyinException('PARAM_INVALID', '投放时间格式应为 YYYY-MM-DD 或 YYYY-MM-DD HH:MM:SS', 400);
                }
            }
            if ($from !== '' && $to !== '') {
                $f = self::parseTime($from);
                $t = self::parseTime($to);
                if ($f !== null && $t !== null && $f > $t) {
                    throw new PeiyinException('PARAM_INVALID', '投放开始时间不能晚于结束时间', 400);
                }
            }
            $current[$key]['enabled']       = !empty($item['enabled']);
            $current[$key]['image']         = $image;
            $current[$key]['clickTarget']   = $target;
            $current[$key]['effectiveFrom'] = $from;
            $current[$key]['effectiveTo']   = $to;
            $current[$key]['updatedAt']     = date('Y-m-d H:i:s');
            $current[$key]['updatedBy']     = $adminId;
            $changed[] = $key;
        }
        if (!$changed) {
            return;
        }
        // 逐字段写入（value 是 varchar(255)，不能塞整块 JSON）
        foreach ($changed as $k) {
            foreach (self::POSITION_FIELDS as $f) {
                $v = $current[$k][$f];
                Membership::putSetting(
                    self::storageKey($k, $f),
                    is_bool($v) ? ($v ? '1' : '0') : (string)$v
                );
            }
        }
        // 审计：记下改了哪些位置、变成什么状态，便于回溯「谁在什么时候把哪张图打开了」
        $brief = [];
        foreach ($changed as $k) {
            $brief[$k] = [
                'enabled' => $current[$k]['enabled'],
                'image'   => $current[$k]['image'],
                'target'  => $current[$k]['clickTarget'],
                'from'    => $current[$k]['effectiveFrom'],
                'to'      => $current[$k]['effectiveTo'],
            ];
        }
        Grants::logAdmin($adminId, 'save_home_positions', 0, 0, $brief, '更新首页广告位');
    }

    /**
     * 两个拆分子字段是否已经独立保存过。
     * 只要存过一次（哪怕存的是空串），就说明已进入新版数据模型，不再回落到旧 hero_title。
     */
    private static function hasOwnTitleSplit(): bool
    {
        $rows = Db::name('peiyin_setting')
            ->whereIn('key_name', ['home.hero_title_plain', 'home.hero_highlight'])
            ->count();
        return $rows > 0;
    }

    /**
     * 把旧的整段标题（可能含换行）拆成普通段与高亮段。
     *
     * 兼容策略：旧的 hero_title 是「整段文字」，没有高亮标记。
     * 取最后一行作为高亮段，其余行合并为普通段——这样升级后原有文案一个字都不丢，
     * 且高亮落在语义上最需要强调的收尾句；若只有一行，则整行作普通段、高亮留空。
     */
    private static function splitLegacyTitle(string $legacy): array
    {
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", str_replace("\r", '', $legacy))),
            static fn ($s) => $s !== ''
        ));
        if (count($lines) === 0) {
            return ['plain' => self::DEFAULTS['hero_title_plain'], 'highlight' => self::DEFAULTS['hero_highlight']];
        }
        if (count($lines) === 1) {
            return ['plain' => $lines[0], 'highlight' => ''];
        }
        $highlight = (string)array_pop($lines);
        return ['plain' => implode('', $lines), 'highlight' => $highlight];
    }

    /**
     * 公开给 H5 的首页配置。
     * 活动条价格来自会员活动（Campaign::price），与会员页、报价接口同一来源；
     * 套餐上的旧折扣字段不再参与计算。
     *
     * @param int $userId 可选：登录用户传进来后，活动条按「这个人是否还享受首购」展示，
     *                    避免已付费用户仍被当成必然享受首购价。
     * @param string $device 可选：pc / h5，决定下发哪些广告位；默认 pc（旧调用方行为不变）
     */
    public static function publicView(int $userId = 0, string $device = 'pc'): array
    {
        $title = (string)Membership::setting('home.hero_title', self::DEFAULTS['hero_title']);
        $planId = (int)Membership::setting('home.promo_plan_id', self::DEFAULTS['promo_plan_id']);
        $plan = $planId > 0 ? Membership::plan($planId) : null;

        // 标题两段：新版按独立字段读；旧数据（两字段都没存过）按 hero_title 拆分回退
        if (self::hasOwnTitleSplit()) {
            $plainText = (string)Membership::setting('home.hero_title_plain', '');
            $highlight = (string)Membership::setting('home.hero_highlight', '');
        } else {
            $split     = self::splitLegacyTitle($title);
            $plainText = $split['plain'];
            $highlight = $split['highlight'];
        }
        $plainText = trim($plainText);
        $highlight = trim($highlight);
        // 全空时给默认值，避免前台标题区只剩一片空白
        if ($plainText === '' && $highlight === '') {
            $plainText = self::DEFAULTS['hero_title_plain'];
            $highlight = self::DEFAULTS['hero_highlight'];
        }

        $asideText = self::asideText();

        // 当前用户的会员状态：用来决定侧栏那块该说「新客优惠」还是「会员有效期 / 续费」。
        // 读不到（未登录 / 摘要异常）时按游客处理，不阻断首页渲染。
        $memberLevel = 'none';
        $memberPlan = '';
        $memberEnds = '';
        if ($userId > 0) {
            try {
                $sum = Membership::summary($userId);
                $memberLevel = (string)($sum['level'] ?? 'none');
                $memberPlan  = (string)($sum['planName'] ?? '');
                $memberEnds  = (string)($sum['endsAt'] ?? '');
            } catch (\Throwable $e) {
                $memberLevel = 'none';
            }
        }

        $promo = null;
        if ($plan && (int)$plan['status'] === 1) {
            // 活动条与套餐页同一个价格来源
            $pricing = \app\common\service\peiyin\Campaign::price($userId, $plan);
            // 左侧文案只认三个来源，顺序固定；活动只负责价格与资格，不改写人工文案
            $label = self::promoLabel(
                (string)Membership::setting('home.promo_label', ''),
                (bool)$pricing['discounted'],
                (string)$pricing['promotionLabel']
            );
            $ctaTpl = (string)Membership::setting('home.promo_cta', self::DEFAULTS['promo_cta']);
            $priceText = self::money($pricing['amountFen']);

            // —— 正式会员：这块不再是「新客优惠」，而是「你的会员到哪天 + 去哪续费」——
            // 为什么在服务端改写而不是前端判：`home.promo` 是后台配的活动条，
            // 后台配的是「月会员 ¥{price}」这种带价格的模板，让前端在拿到之后
            // 按会员身份去改写别人的配置文案，等于在表现层复制一份业务规则。
            // 这里只在「确实是有效正式会员」时换成不含价格的会员状态文案，
            // 价格字段照旧下发真实值（不伪造、不清零），运营在后台看到的预览仍是游客视角。
            if ($memberLevel === 'paid') {
                $promo = [
                    'label'         => $memberPlan !== '' ? $memberPlan . '生效中' : '会员生效中',
                    'cta'           => $memberEnds !== '' ? ('有效期至 ' . substr($memberEnds, 0, 10)) : '查看会员详情',
                    'planId'        => (int)$plan['id'],
                    'planName'      => (string)$plan['name'],
                    'priceFen'      => $pricing['amountFen'],
                    'originalFen'   => $pricing['listFen'],
                    'discounted'    => $pricing['discounted'],
                    'firstPurchase' => false,
                    'memberState'   => 'paid',
                    'button'        => '查看会员权益',
                    'target'        => (string)Membership::setting('home.promo_target', self::DEFAULTS['promo_target']),
                ];
            } elseif ($pricing['discounted']) {
                $promo = [
                    'label'      => $label,
                    'cta'        => str_replace('{price}', $priceText, $ctaTpl),
                    'planId'     => (int)$plan['id'],
                    'planName'   => (string)$plan['name'],
                    'priceFen'   => $pricing['amountFen'],
                    'originalFen' => $pricing['listFen'],
                    'discounted' => true,
                    'firstPurchase' => true,
                    'memberState' => $memberLevel,   // trial / none / expired：仍是可转化人群
                    'target'     => (string)Membership::setting('home.promo_target', self::DEFAULTS['promo_target']),
                ];
            } else {
                // 没有可享受的优惠：只给中性文案与原价，不出现「新用户」「专属价」这类
                // 用户拿不到的字眼，也不把原价包装成折扣。
                $promo = [
                    'label'      => self::NEUTRAL_LABEL,
                    'cta'        => str_replace('{price}', $priceText, $ctaTpl),
                    'planId'     => (int)$plan['id'],
                    'planName'   => (string)$plan['name'],
                    'priceFen'   => $pricing['amountFen'],
                    'originalFen' => $pricing['listFen'],
                    'discounted' => false,
                    'firstPurchase' => false,
                    'memberState' => $memberLevel,
                    'target'     => (string)Membership::setting('home.promo_target', self::DEFAULTS['promo_target']),
                ];
            }
        }

        return [
            'hero' => [
                'enabled'  => Membership::setting('home.hero_enabled', '1') === '1',
                'kicker'   => self::kickerText(),
                'title'    => $title,
                'titleLines' => array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $title))), static fn ($s) => $s !== '')),
                // 新版：拆成普通段与高亮段；highlight 为空表示不加高亮装饰
                'titlePlain' => $plainText,
                'highlight'  => $highlight,
                'subtitle' => self::subtitleText($memberLevel, $promo),
                // 副标题的类型同时下发，前端可据此做展示控制（如统计/埋点），
                // 但**是否展示已由 subtitle 本身决定**：不适用时 subtitle 就是空串。
                // 这样前端不需要再写任何正则，也不会出现「拿到文案却忘了判断」的漏网。
                'subtitleKind' => self::subtitleKind(),
                'aside'    => $asideText,
            ],
            'image' => [
                'enabled' => Membership::setting('home.image_enabled', '1') === '1',
                'url'     => (string)Membership::setting('home.image_url', self::DEFAULTS['image_url']),
            ],
            'promo' => Membership::setting('home.promo_enabled', '1') === '1' ? $promo : null,
            // V5.1 广告位：只下发「当前可投放」的位置，前端不需要再判时间窗。
            // scene 由 userId 决定（0 = 游客），device 由调用方传入；
            // 不下发未启用/无图/超期的位置，前端拿不到就等于不存在，无法误渲染。
            // 强转 (object)：PHP 空数组经 json_encode 会变成 []（JSON 数组），
            // 而有一条位置时又是对象 {}，同一个字段出现两种 JSON 类型。
            // 前端的类型声明是 Record<string, ...>，拿 [] 只是靠可选链侥幸不炸，
            // 类型契约已经破了。统一成对象，空就是 {}，全量有就是 {key: item}。
            'positions' => (object)self::publicPositions($userId > 0 ? 'logged' : 'guest', (string)($device ?? 'pc')),
            'input' => [
                'placeholder'   => (string)Membership::setting('home.input_placeholder', self::DEFAULTS['input_placeholder']),
                'sampleEnabled' => Membership::setting('home.sample_enabled', '1') === '1',
                'sampleText'    => (string)Membership::setting('home.sample_text', self::DEFAULTS['sample_text']),
            ],
            // H5 登录态编辑器顶部黑卡（V5.2 最小恢复）。
            // 只在登录态下发：游客走营销页，没有编辑器，不该拿到这块内容。
            // 关闭时 enabled=false 且标题/说明一并清空，前端拿不到任何可渲染文字。
            'editorBanner' => self::editorBanner($userId > 0),
        ];
    }

    /**
     * 编辑器顶部黑卡。
     *
     * 只对登录用户下发；颜色做白名单校验（#rgb / #rrggbb），
     * 非法值回落默认 #1e1f23 —— 避免有人把配置写成 red 或注入 style。
     */
    private static function editorBanner(bool $logged): array
    {
        $enabled = $logged && Membership::setting('home.editor_banner_enabled', self::DEFAULTS['editor_banner_enabled']) === '1';
        if (!$enabled) {
            return ['enabled' => false, 'title' => '', 'desc' => '', 'bg' => ''];
        }
        $bg = trim((string)Membership::setting('home.editor_banner_bg', self::DEFAULTS['editor_banner_bg']));
        if (!preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $bg)) {
            $bg = self::DEFAULTS['editor_banner_bg'];
        }
        return [
            'enabled' => true,
            'title'   => (string)Membership::setting('home.editor_banner_title', self::DEFAULTS['editor_banner_title']),
            'desc'    => (string)Membership::setting('home.editor_banner_desc', self::DEFAULTS['editor_banner_desc']),
            'bg'      => $bg,
        ];
    }

    /**
     * 前台可见的位置：按 scene（guest/logged）+ device 过滤，再逐条判可投放。
     * 返回结构里只保留前端需要的字段，不带 updatedBy 这类后台信息。
     *
     * 首购优惠位特殊处理：它卖的是「折扣」而不是「图」，所以额外带上
     * 服务端算出来的折扣标签与最低到手价。前端不自行拼接价格，
     * 避免前后端算法漂移出现「页面写 5 折、结算却是原价」。
     */
    private static function publicPositions(string $scene, string $device): array
    {
        $facts = null;
        $out = [];
        foreach (self::positions() as $key => $pos) {
            if ($pos['scene'] !== $scene) {
                continue;
            }
            if ($pos['device'] !== $device) {
                continue;
            }
            if (!self::positionActive($pos)) {
                continue;
            }
            $item = [
                'image'       => $pos['image'],
                'clickTarget' => $pos['clickTarget'],
                'slot'        => $pos['slot'],
            ];
            if ($key === 'pc_first_purchase_discount') {
                $facts = $facts ?? self::firstPurchaseFacts();
                // 没有真实在跑的首购活动时，整条位置不下发：
                // 宁可位置消失，也不能让页面上留一句「首购 5 折」而实际不给折。
                if (empty($facts['available'])) {
                    continue;
                }
                $item['discountLabel'] = $facts['discountLabel'];
                $item['campaignName']  = $facts['name'];
                $item['planName']      = $facts['samplePlan'];
                $item['priceText']     = '¥' . $facts['samplePrice'];
                $item['originalText']  = '¥' . $facts['sampleOriginal'];
                $item['endsAt']        = $facts['endsAt'];
            }
            $out[$key] = $item;
        }
        return $out;
    }

    /**
     * 小标题：开关关闭或内容为空时返回空串。
     * 故意不回落默认文案——运营关掉/清空后，前端不该再被塞回一句写死的话。
     */
    private static function kickerText(): string
    {
        if (Membership::setting('home.hero_kicker_enabled', '1') !== '1') {
            return '';
        }
        return trim((string)Membership::setting('home.hero_kicker', ''));
    }

    /**
     * 副标题的类型（plain / newcomer）。
     * 只认这两个值，其余一律按 plain 处理——配置写错时要让它「照常显示」，
     * 而不是因为一个拼写错误把整句品牌说明吞掉。
     */
    private static function subtitleKind(): string
    {
        $kind = strtolower(trim((string)Membership::setting('home.hero_subtitle_kind', 'plain')));
        return $kind === 'newcomer' ? 'newcomer' : 'plain';
    }

    /**
     * 副标题：按类型与当前用户资格决定是否下发。
     *
     * 规则只有两条：
     * - plain    ：任何身份都展示（普通品牌说明不受营销资格限制）
     * - newcomer ：只在「仍可能享受首购」时展示
     *
     * 资格来源是 $promo —— 它已经由 Campaign 按 userId 算过（首购/折扣/正式会员三种分支），
     * 这里直接复用，不再自己查一遍活动表，避免两处判断标准不一致。
     * 不适用时返回空串，前端整块不渲染、不留空白占位，也不需要任何前端推断。
     *
     * @param string     $memberLevel 服务端已解析出的会员等级（paid / trial / none）
     * @param array|null $promo       已按资格生成的活动条结构，未配置/未启用时为 null
     */
    private static function subtitleText(string $memberLevel, ?array $promo): string
    {
        $text = trim((string)Membership::setting('home.hero_subtitle', ''));
        if ($text === '') {
            return '';
        }
        if (self::subtitleKind() !== 'newcomer') {
            return $text;
        }
        // 新客专属：正式会员一定不展示（这是本次要修的原始缺陷）
        if ($memberLevel === 'paid') {
            return '';
        }
        if (!is_array($promo)) {
            // 活动没配置/没启用：新客文案失去依据，不展示
            return '';
        }
        $state = (string)($promo['memberState'] ?? '');
        if ($state === 'paid') {
            return '';
        }
        // firstPurchase / discounted 均为活动服务给出的真实资格
        return (!empty($promo['firstPurchase']) || !empty($promo['discounted'])) ? $text : '';
    }

    /**
     * 主视觉右侧辅助说明（intro-aside）。
     * 开关关闭或文案为空时返回空串，前端整块不渲染，不留多余空白。
     */
    private static function asideText(): string
    {
        if (Membership::setting('home.hero_aside_enabled', '1') !== '1') {
            return '';
        }
        return trim((string)Membership::setting('home.hero_aside', self::DEFAULTS['hero_aside']));
    }

    /** 19.5 / 39 这类展示金额：整数不带小数，其余保留一位 */
    private static function money(int $fen): string
    {
        $yuan = $fen / 100;
        return fmod($yuan, 1.0) === 0.0 ? (string)(int)$yuan : number_format($yuan, 1, '.', '');
    }

    private static function camel(string $key): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $key))));
    }
}
