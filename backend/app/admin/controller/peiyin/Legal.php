<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Legal as LegalService;
use app\common\service\peiyin\PeiyinException;

/**
 * 协议管理（用户服务协议 / 隐私政策）
 *
 * GET  peiyin/legal/index?type=terms   草稿 + 当前已发布 + 历史
 * POST peiyin/legal/saveDraft          保存草稿（不影响已发布版本，不开放登录）
 * POST peiyin/legal/publish            发布草稿为新版本
 */
class Legal extends Backend
{
    private function type(string $from = 'get'): string
    {
        $type = $from === 'post'
            ? (string)$this->request->post('type', 'terms')
            : (string)$this->request->get('type', 'terms');

        try {
            LegalService::assertType($type);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        return $type;
    }

    public function index(): void
    {
        $type = $this->type();

        $this->success('', [
            'type'      => $type,
            'draft'     => LegalService::draft($type),
            'published' => LegalService::published($type),
            'history'   => LegalService::history($type),
            'loginReady' => LegalService::publishedBundle() !== [],
        ]);
    }

    public function saveDraft(): void
    {
        $type    = $this->type('post');
        $content = (string)$this->request->post('content', '');
        $title   = trim((string)$this->request->post('title', ''));

        try {
            $r = LegalService::saveDraft($type, $content, $title);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('草稿已保存', $r);
    }

    /**
     * 发布：正文由前端随请求提交，服务端原子保存并生成新版本。
     * 不读取「上次保存的草稿」，避免发布到旧内容。
     */
    public function publish(): void
    {
        $type    = $this->type('post');
        $content = (string)$this->request->post('content', '');
        $title   = trim((string)$this->request->post('title', ''));
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        try {
            $r = LegalService::publish($type, $adminId, $content, $title);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $loginReady = LegalService::publishedBundle() !== [];

        $this->success(
            '已发布 v' . $r['version'] . ($loginReady ? '' : '；两份协议都发布后登录才会开放'),
            $r + ['loginReady' => $loginReady]
        );
    }

    /**
     * 撤回线上版本（不覆盖正文、不删同意记录）。
     * 用于正文里出现不该公开的信息时先把公开入口撤下。
     */
    public function withdraw(): void
    {
        $type    = $this->type('post');
        $reason  = trim((string)$this->request->post('reason', ''));
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }

        try {
            $r = LegalService::withdraw($type, $adminId, $reason);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $this->success('已撤回 v' . $r['version'], $r + ['loginReady' => LegalService::publishedBundle() !== []]);
    }
}
