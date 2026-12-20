<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 协议正文：草稿编辑、发布、版本历史、用户同意记录。
 *
 * 规则：
 *   - 每个类型只有一条草稿（version=0），保存草稿不影响已发布版本；
 *   - 发布时生成新版本号，旧的已发布版本转 archived 保留历史；
 *   - 登录能力只认「已发布」的两份协议，草稿不会开放登录；
 *   - 用户同意记录精确到版本，协议更新后不会把没看过的新版本记成已同意。
 */
class Legal
{
    public const TYPES = ['terms' => '用户服务协议', 'privacy' => '隐私政策'];

    public static function assertType(string $type): void
    {
        if (!isset(self::TYPES[$type])) {
            throw new PeiyinException('PARAM_INVALID', '协议类型不合法', 400);
        }
    }

    /** 草稿：没有草稿时，用当前已发布正文作为初始内容 */
    public static function draft(string $type): array
    {
        self::assertType($type);

        $draft = Db::name('peiyin_legal_doc')->where('doc_type', $type)->where('status', 'draft')->find();
        if ($draft) {
            return $draft;
        }

        $published = self::published($type);

        return [
            'doc_type' => $type,
            'version'  => 0,
            'title'    => self::TYPES[$type],
            'content'  => $published['content'] ?? '',
            'status'   => 'draft',
        ];
    }

    public static function published(string $type): ?array
    {
        self::assertType($type);
        return Db::name('peiyin_legal_doc')
            ->where('doc_type', $type)->where('status', 'published')
            ->order('version', 'desc')->find() ?: null;
    }

    /**
     * 正文校验：只做必要检查，不判断内容写得好不好。
     *
     * 发布不再检查占位符、括号或关键词 —— 正文里出现【】是正常写法，
     * 机械拦截会挡住合法文本。内容是否完整由运营自己负责，系统不做审查。
     */
    private static function assertContent(string $content): string
    {
        if (trim($content) === '') {
            throw new PeiyinException('PARAM_INVALID', '协议正文不能为空', 400);
        }
        if (mb_strlen($content) > 200000) {
            throw new PeiyinException('PARAM_INVALID', '协议正文过长', 400);
        }

        return $content;
    }

    /** 写入草稿（存在则更新），返回草稿 id */
    private static function upsertDraft(string $type, string $content, string $title): int
    {
        $now   = date('Y-m-d H:i:s');
        $title = $title !== '' ? $title : self::TYPES[$type];
        $draft = Db::name('peiyin_legal_doc')->where('doc_type', $type)->where('status', 'draft')->find();

        if ($draft) {
            Db::name('peiyin_legal_doc')->where('id', $draft['id'])->update([
                'title'      => $title,
                'content'    => $content,
                'updated_at' => $now,
            ]);
            return (int)$draft['id'];
        }

        return (int)Db::name('peiyin_legal_doc')->insertGetId([
            'doc_type'   => $type,
            'version'    => 0,
            'title'      => $title,
            'content'    => $content,
            'status'     => 'draft',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function saveDraft(string $type, string $content, string $title = ''): array
    {
        self::assertType($type);
        $content = self::assertContent((string)$content);

        return ['id' => self::upsertDraft($type, $content, $title), 'saved' => true];
    }

    /**
     * 发布：用「本次提交的正文」生成新版本，先落草稿再发布，两者内容一致。
     *
     * 不接受「直接发布上一次保存的草稿」——管理员看到的编辑器内容才是他要发布的内容，
     * 因此这里要求传入正文，并在同一事务里保存 + 归档旧版本 + 生成新版本。
     * 发布日期与版本号由系统记录；正文里已写明的生效日期原样保留，不做改写。
     */
    public static function publish(string $type, int $adminId, string $content, string $title = ''): array
    {
        self::assertType($type);
        $content = self::assertContent((string)$content);

        $admin = $adminId > 0 ? Db::name('admin')->where('id', $adminId)->find() : null;
        $now   = date('Y-m-d H:i:s');

        $maxVersion  = (int)Db::name('peiyin_legal_doc')->where('doc_type', $type)->max('version');
        $nextVersion = $maxVersion + 1;

        Db::startTrans();
        try {
            // 先落草稿：保证草稿与线上版本是同一次提交的内容
            self::upsertDraft($type, $content, $title);

            // 旧的已发布版本归档，保留历史
            Db::name('peiyin_legal_doc')->where('doc_type', $type)->where('status', 'published')
                ->update(['status' => 'archived']);

            $newId = Db::name('peiyin_legal_doc')->insertGetId([
                'doc_type'      => $type,
                'version'       => $nextVersion,
                'title'         => $title !== '' ? $title : self::TYPES[$type],
                'content'       => $content,
                'status'        => 'published',
                'published_at'  => $now,
                'published_by'  => $adminId,
                'operator_name' => $admin ? (string)($admin['username'] ?? '') : '',
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        Grants::logAdmin($adminId, 'publish_legal', 0, 0, ['type' => $type, 'version' => $nextVersion], '发布' . self::TYPES[$type] . ' v' . $nextVersion);

        return ['version' => $nextVersion, 'id' => (int)$newId];
    }

    /**
     * 撤回线上版本：只改状态并留审计，不覆盖正文、不删除同意记录。
     *
     * 用途：发现线上正文有问题（例如写进了不该公开的信息）时，先把入口撤下，
     * 修订稿走「保存草稿 → 人工确认 → 发布新版本」，撤回的版本仍可在历史里查。
     */
    public static function withdraw(string $type, int $adminId, string $reason = ''): array
    {
        self::assertType($type);

        $doc = self::published($type);
        if (!$doc) {
            throw new PeiyinException('NOT_PUBLISHED', '当前没有已发布版本可撤回', 409);
        }
        if (trim($reason) === '') {
            throw new PeiyinException('REASON_REQUIRED', '撤回必须填写原因', 400);
        }

        Db::name('peiyin_legal_doc')->where('id', $doc['id'])->where('status', 'published')->update([
            'status'         => 'withdrawn',
            'withdrawn_at'   => date('Y-m-d H:i:s'),
            'withdrawn_by'   => $adminId,
            'withdraw_reason' => mb_substr($reason, 0, 200),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        Grants::logAdmin($adminId, 'withdraw_legal', 0, 0, ['type' => $type, 'version' => (int)$doc['version'], 'reason' => $reason], '撤回' . self::TYPES[$type] . ' v' . $doc['version']);

        return ['version' => (int)$doc['version'], 'id' => (int)$doc['id']];
    }

    public static function history(string $type, int $limit = 20): array
    {
        self::assertType($type);
        return Db::name('peiyin_legal_doc')
            ->where('doc_type', $type)->where('version', '>', 0)
            ->order('version', 'desc')->limit($limit)->select()->toArray();
    }

    /**
     * 已发布的完整协议包；两份都发布才算就绪。
     * @return array{terms:array,privacy:array}|array{}
     */
    public static function publishedBundle(): array
    {
        $terms   = self::published('terms');
        $privacy = self::published('privacy');

        if (!$terms || !$privacy) {
            return [];
        }

        return [
            'terms'   => self::toPublic($terms),
            'privacy' => self::toPublic($privacy),
        ];
    }

    public static function toPublic(array $doc): array
    {
        return [
            'version'     => (int)$doc['version'],
            'title'       => (string)$doc['title'],
            'content'     => (string)$doc['content'],
            'publishedAt' => $doc['published_at'] ? date('c', strtotime((string)$doc['published_at'])) : null,
        ];
    }

    /** 当前线上版本号；未发布返回 0 */
    public static function currentVersions(): array
    {
        $out = [];
        foreach (array_keys(self::TYPES) as $type) {
            $doc       = self::published($type);
            $out[$type] = $doc ? (int)$doc['version'] : 0;
        }
        return $out;
    }

    /**
     * 校验客户端回报的版本号是否为当前线上版本。
     *
     * 放在消耗短信验证码之前做，避免版本过期时白白烧掉一次验证码；
     * 版本不一致时明确让前端刷新协议后重新同意，不静默放行。
     */
    public static function assertAcceptedVersions(int $termsVersion, int $privacyVersion): void
    {
        $current = self::currentVersions();

        if ($current['terms'] <= 0 || $current['privacy'] <= 0) {
            throw new PeiyinException('LOGIN_UNAVAILABLE', '协议正在修订，暂时无法登录', 409);
        }

        if ($termsVersion <= 0 || $privacyVersion <= 0) {
            throw new PeiyinException('LEGAL_NOT_ACCEPTED', '请先阅读并同意用户协议与隐私政策', 400);
        }

        if ($termsVersion !== $current['terms'] || $privacyVersion !== $current['privacy']) {
            throw new PeiyinException(
                'LEGAL_VERSION_MISMATCH',
                '协议已更新，请重新阅读并同意最新版本',
                409
            );
        }
    }

    /**
     * 记录同意。只记录客户端实际展示过的版本，不写未看过的新版本。
     * 版本号必须与某一版已发布记录一致，否则视为无效。
     */
    public static function recordConsent(int $userId, string $type, int $version, string $ip = ''): bool
    {
        self::assertType($type);
        if ($version <= 0) {
            return false;
        }

        $exists = Db::name('peiyin_legal_doc')
            ->where('doc_type', $type)->where('version', $version)
            ->whereIn('status', ['published', 'archived'])->find();
        if (!$exists) {
            return false;
        }

        $has = Db::name('peiyin_consent')->where('user_id', $userId)
            ->where('doc_type', $type)->where('version', $version)->find();
        if ($has) {
            return true;
        }

        Db::name('peiyin_consent')->insert([
            'user_id'  => $userId,
            'doc_type' => $type,
            'version'  => $version,
            'agreed_at' => date('Y-m-d H:i:s'),
            'ip'        => $ip,
        ]);

        return true;
    }
}
