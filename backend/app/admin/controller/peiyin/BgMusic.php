<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\AudioProbe;
use app\common\service\peiyin\BgMusic as BgMusicService;
use app\common\service\peiyin\Mixer;
use app\common\service\peiyin\PeiyinException;
use think\facade\Log;

/**
 * 背景音乐管理（配音管理 → 背景音乐）
 *
 * GET  peiyin/bgMusic/index            列表（分类 + 音乐 + 配置 + 能力检查）
 * POST peiyin/bgMusic/saveCategory     新增/编辑分类
 * POST peiyin/bgMusic/deleteCategory   删除分类（有音乐在用则拒绝）
 * POST peiyin/bgMusic/upload           上传新音乐 / 替换某首的文件（生成新版本）
 * POST peiyin/bgMusic/save             保存音乐元信息（名称/分类/排序/状态/授权来源/备注）
 * POST peiyin/bgMusic/status           启用 / 停用
 * POST peiyin/bgMusic/delete           删除版本（有任务引用则拒绝）
 * POST peiyin/bgMusic/saveConfig       保存功能开关、上传开关、大小/时长上限、默认档位
 * GET  peiyin/bgMusic/preview          后台试听（短时签名地址）
 * GET  peiyin/bgMusic/capability       单独跑一次处理能力检查
 * GET  peiyin/bgMusic/uploads          用户上传素材概览
 *
 * 一律使用正常后台权限与登录会话，不签发临时管理员 token、不改认证状态。
 */
class BgMusic extends Backend
{
    public function index(): void
    {
        $filter = [
            'categoryId' => (int)$this->request->get('categoryId', 0),
            'status'     => $this->request->get('status', ''),
            'keyword'    => trim((string)$this->request->get('keyword', '')),
        ];

        $this->success('', [
            'categories' => BgMusicService::categories(false),
            'music'      => BgMusicService::adminList($filter),
            'config'     => BgMusicService::config(),
            'levels'     => array_map(
                static fn(int $i) => [
                    'level' => $i,
                    'label' => Mixer::LEVEL_LABELS[$i],
                    'gain'  => Mixer::GAINS[$i],
                ],
                array_keys(Mixer::GAINS)
            ),
            'paramsVersion' => Mixer::PARAMS_VERSION,
            'uploadStats'   => BgMusicService::uploadStatusCounts(),
            'retentionDays' => BgMusicService::UPLOAD_RETENTION_DAYS,
        ]);
    }

    public function saveCategory(): void
    {
        $adminId = $this->adminId();
        try {
            $r = BgMusicService::saveCategory((array)$this->request->post(), $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已保存', $r);
    }

    public function deleteCategory(): void
    {
        $adminId = $this->adminId();
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少分类 id');
        }
        try {
            $r = BgMusicService::deleteCategory($id, $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已删除', $r);
    }

    /**
     * 上传 / 替换文件。
     * 新增必须带文件；替换时旧版本保留（停用），新版本插入，不覆盖在途任务引用的文件。
     */
    public function upload(): void
    {
        $adminId = $this->adminId();
        $musicId = (int)$this->request->post('id', 0);

        $file = $this->request->file('file');
        if (!$file) {
            $this->error('请选择要上传的 MP3 文件');
        }
        // 统一成数组形态交给服务层（它只看 tmp_name/name/size/error）
        $f = [
            'tmp_name' => $file->getPathname(),
            'name'     => $file->getOriginalName(),
            'size'     => $file->getSize(),
            'error'    => UPLOAD_ERR_OK,
        ];
        // 上传失败时 PHP 不会给出文件对象，这里补一条明确提示
        $meta = [
            'name'          => (string)$this->request->post('name', ''),
            'categoryId'    => (int)$this->request->post('categoryId', 0),
            'sort'          => (int)$this->request->post('sort', 0),
            'licenseSource' => (string)$this->request->post('licenseSource', ''),
            'licenseNote'   => (string)$this->request->post('licenseNote', ''),
        ];
        // 替换时未传分类就不要覆盖旧值
        if ($musicId > 0 && !array_key_exists('categoryId', (array)$this->request->post())) {
            unset($meta['categoryId']);
        }
        try {
            $r = BgMusicService::uploadFile($f, $musicId, $meta, $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        } catch (\Throwable $e) {
            // 兜底：预期内的错误都应该走 PeiyinException（带业务提示）；
            // 走到这里说明是没预料到的异常。详情只进日志，不回给前端。
            Log::error('[peiyin] 背景音乐上传异常：' . get_class($e) . ' ' . $e->getMessage()
                . ' @' . $e->getFile() . ':' . $e->getLine());
            $this->error('上传失败，请稍后重试');
        }

        // 待确认：文件已落盘，但正式探测要等 CLI 侧完成（FPM 禁用 proc_open）。
        // 如实告知，不谎称已可用。
        if (!empty($r['pending'])) {
            $this->success('文件已上传，正在校验音频信息，稍后自动生效', $r);
        }

        $this->success('上传成功', $r);
    }

    public function save(): void
    {
        $adminId = $this->adminId();
        try {
            $r = BgMusicService::save((array)$this->request->post(), $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已保存', $r);
    }

    public function status(): void
    {
        $adminId = $this->adminId();
        $id     = (int)$this->request->post('id', 0);
        $status = (int)$this->request->post('status', 0);
        if ($id <= 0) {
            $this->error('缺少音乐 id');
        }
        try {
            $r = BgMusicService::setStatus($id, $status, $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已更新', $r);
    }

    public function delete(): void
    {
        $adminId = $this->adminId();
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少音乐 id');
        }
        try {
            $r = BgMusicService::delete($id, $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已删除', $r);
    }

    public function saveConfig(): void
    {
        $adminId = $this->adminId();
        try {
            $r = BgMusicService::saveConfig((array)$this->request->post(), $adminId);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        $this->success('已保存', $r);
    }

    /** 后台试听：返回短时签名地址，不把存储键交给前端 */
    public function preview(): void
    {
        $id  = (int)$this->request->get('id', 0);
        $row = $id > 0 ? \think\facade\Db::name('peiyin_music')->where('id', $id)->find() : null;
        if (!$row) {
            $this->error('音乐不存在');
        }
        $url = BgMusicService::previewUrl((string)$row['storage_key'], 600);
        if ($url === '') {
            $this->error('试听地址生成失败');
        }
        $this->success('', [
            'url'        => $url,
            'name'       => (string)$row['name'],
            'durationMs' => (int)$row['duration_ms'],
        ]);
    }

    /** 能力检查：现场跑一遍 ffmpeg/ffprobe，结果只读不写 */
    public function capability(): void
    {
        $cap = AudioProbe::capability();
        $this->success('', $cap);
    }

    /** 用户上传素材概览（只读，不含文件内容与用户隐私以外的信息） */
    public function uploads(): void
    {
        $rows = \think\facade\Db::name('peiyin_music_upload')
            ->order('id', 'desc')->limit(100)->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'           => (int)$r['id'],
                'userId'       => (int)$r['user_id'],
                'name'         => (string)$r['name'],
                'sizeText'     => BgMusicService::sizeText((int)$r['size']),
                'durationText' => BgMusicService::durationText((int)$r['duration_ms']),
                'status'       => (string)$r['status'],
                'lastUsedAt'   => (string)($r['last_used_at'] ?? ''),
                'createdAt'    => (string)$r['created_at'],
            ];
        }
        $this->success('', ['list' => $out, 'retentionDays' => BgMusicService::UPLOAD_RETENTION_DAYS]);
    }

    private function adminId(): int
    {
        // 前台应用与后台应用的 Auth 不是同一个类；这里必须用后台的
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        return $adminId;
    }
}
