<?php
declare (strict_types=1);

namespace app\v1\controller;

use app\common\service\peiyin\BgMusic as BgMusicService;
use app\common\service\peiyin\Storage;
use think\Response;

/**
 * 背景音乐相关接口。
 *
 * GET  /v1/music/library   曲库（分类 + 可用音乐 + 配置）
 * GET  /v1/music/mine      我上传的素材
 * POST /v1/music/upload    上传 MP3（登录）
 * GET  /v1/music/preview       本地存储下的曲库试听（签名）
 * GET  /v1/music/upload-preview 本地存储下的上传试听（签名）
 *
 * 功能未就绪（开关关 / 能力缺）时 library 返回 enabled=false 并说明原因，
 * 前端据此不显示入口；提交时服务端还会再判一次。
 */
class Music extends Base
{
    /**
     * 曲库。**不需要登录**也能看（前端在选择面板打开时拉取），
     * 但「我的上传」必须登录。
     */
    public function library(): Response
    {
        return $this->run(function () {
            $cfg = BgMusicService::config();
            if (!$cfg['ready']) {
                return [
                    'enabled'      => false,
                    'reason'       => $cfg['enabled'] ? '背景音乐暂不可用' : '背景音乐暂未开放',
                    'uploadEnabled' => false,
                    'categories'   => [],
                    'music'        => [],
                    'levels'       => [],
                    'defaultLevel' => $cfg['defaultLevel'],
                    'maxMb'        => $cfg['maxMb'],
                    'maxMinutes'   => $cfg['maxMinutes'],
                ];
            }

            $user = \app\common\service\peiyin\Context::user();

            return [
                'enabled'       => true,
                'reason'        => '',
                'uploadEnabled' => $cfg['uploadEnabled'],
                'categories'    => BgMusicService::publicCategories(),
                'music'         => BgMusicService::publicLibrary(),
                'levels'        => $cfg['levels'],
                'defaultLevel'  => $cfg['defaultLevel'],
                'maxMb'         => $cfg['maxMb'],
                'maxMinutes'    => $cfg['maxMinutes'],
                // 已登录才回传自己的素材；未登录返回空，不泄露任何归属信息
                'mine'          => $user ? BgMusicService::myUploads((int)$user['id']) : [],
            ];
        });
    }

    public function mine(): Response
    {
        return $this->run(function () {
            $user = $this->user();

            return ['list' => BgMusicService::myUploads((int)$user['id'])];
        });
    }

    /**
     * 上传 MP3。服务端校验大小 / 真实格式 / 可解码 / 时长，存储名由服务端生成。
     * 返回的 id 就是提交任务时用的 uploadId（前端只提交素材 id，不提交任何远程地址）。
     */
    public function upload(): Response
    {
        return $this->run(function () {
            $user = $this->user();
            $file = $this->request->file('file');
            if (!$file) {
                throw new \app\common\service\peiyin\PeiyinException(
                    'MUSIC_NO_FILE',
                    '请选择要上传的 MP3 文件',
                    400
                );
            }
            $f = [
                'tmp_name' => $file->getPathname(),
                'name'     => $file->getOriginalName(),
                'size'     => $file->getSize(),
                'error'    => UPLOAD_ERR_OK,
            ];

            return BgMusicService::uploadUserFile($f, (int)$user['id']);
        });
    }

    /** 曲库试听：本地存储下走签名路由，COS 下前端直接用签名地址（不经此处） */
    public function preview(): Response
    {
        try {
            $key = (string)$this->request->get('k', '');
            $exp = (int)$this->request->get('exp', 0);
            $sig = (string)$this->request->get('sig', '');
            if ($key === '' || !BgMusicService::verifyPreviewSig($key, $exp, $sig)) {
                return json(['code' => 'FORBIDDEN', 'message' => '链接已失效'], 403);
            }
            if (!str_starts_with($key, 'music/')) {
                return json(['code' => 'FORBIDDEN', 'message' => '链接无效'], 403);
            }
            $bytes = Storage::read($key);

            return response($bytes, 200, [
                'Content-Type'   => 'audio/mpeg',
                'Content-Length' => (string)strlen($bytes),
                'Cache-Control'  => 'private, max-age=600',
            ]);
        } catch (\Throwable $e) {
            return json(['code' => 'NOT_FOUND', 'message' => '音频不存在'], 404);
        }
    }

    /** 上传素材试听：签名里带素材 id，读取时再核对归属前缀（music-uploads/） */
    public function uploadPreview(): Response
    {
        try {
            $id  = (int)$this->request->get('id', 0);
            $exp = (int)$this->request->get('exp', 0);
            $sig = (string)$this->request->get('sig', '');
            if ($id <= 0 || !BgMusicService::verifyUploadPreviewSig($id, $exp, $sig)) {
                return json(['code' => 'FORBIDDEN', 'message' => '链接已失效'], 403);
            }
            $row = \think\facade\Db::name('peiyin_music_upload')->where('id', $id)->find();
            if (!$row || (string)$row['status'] !== 'ready') {
                return json(['code' => 'NOT_FOUND', 'message' => '音频不存在'], 404);
            }
            $bytes = Storage::read((string)$row['storage_key']);

            return response($bytes, 200, [
                'Content-Type'   => 'audio/mpeg',
                'Content-Length' => (string)strlen($bytes),
                'Cache-Control'  => 'private, max-age=600',
            ]);
        } catch (\Throwable $e) {
            return json(['code' => 'NOT_FOUND', 'message' => '音频不存在'], 404);
        }
    }
}
