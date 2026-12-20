<?php
declare (strict_types=1);

namespace app\v1\controller;

use app\common\service\peiyin\Storage;
use think\Response;
use think\facade\Db;

/**
 * GET /v1/files/{workId}?exp=...&sig=...&dl=1
 * 本地存储（开发）用的短时签名下载；COS 模式直接返回 COS 签名地址，不走这里。
 * 签名绑定作品 ID 与到期时间，作品过期或签名过期都拒绝。
 */
class Files extends Base
{
    public function index(string $id = ''): Response
    {
        $workId = (int)$id;
        $exp    = (int)$this->request->get('exp', 0);
        $sig    = (string)$this->request->get('sig', '');
        $dl     = (string)$this->request->get('dl', '') === '1';

        if ($workId <= 0 || $exp <= 0 || $sig === '') {
            return $this->plainFail('LINK_INVALID', '下载链接无效', 403);
        }
        if (!hash_equals(Storage::localSignature($workId, $exp), $sig)) {
            return $this->plainFail('LINK_INVALID', '下载链接无效', 403);
        }
        if ($exp < time()) {
            return $this->plainFail('LINK_EXPIRED', '下载链接已过期，请重新获取', 410);
        }

        $work = Db::name('peiyin_work')->where('id', $workId)->find();
        if (!$work) {
            return $this->plainFail('WORK_NOT_FOUND', '作品不存在', 404);
        }
        if ($work['status'] !== 'ready' || strtotime((string)$work['expires_at']) <= time()) {
            return $this->plainFail('WORK_EXPIRED', '作品已超过保存期', 410);
        }
        // 任务没有真正成功（例如已被超时回收为 uncertain）时，即便存在作品记录也不放行
        $taskStatus = (string)Db::name('peiyin_task')->where('id', (int)$work['task_id'])->value('status');
        if ($taskStatus !== 'succeeded') {
            return $this->plainFail('WORK_NOT_READY', '作品尚未生成完成', 409);
        }

        try {
            $bytes = Storage::read((string)$work['storage_key']);
        } catch (\Throwable $e) {
            return $this->plainFail('FILE_MISSING', '音频文件不存在', 404);
        }

        $filename    = Storage::filename($work);
        $ascii       = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        // 标题不含任何 ASCII 字母/数字时，兜底名会退化成一串下划线，换成可读的英文名
        if (!preg_match('/[A-Za-z0-9]/', (string)($work['title'] ?? ''))) {
            $ascii = 'peiyin-' . $work['id'] . '.mp3';
        }
        $disposition = ($dl ? 'attachment' : 'inline')
            . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename);

        return response($bytes, 200, [
            'Content-Type'        => 'audio/mpeg',
            'Content-Length'      => (string)strlen($bytes),
            'Content-Disposition' => $disposition,
            'Cache-Control'       => 'private, max-age=0, no-store',
        ]);
    }

    protected function plainFail(string $code, string $message, int $status): Response
    {
        return json(['code' => $code, 'message' => $message], $status);
    }
}
