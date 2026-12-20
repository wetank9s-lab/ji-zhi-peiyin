<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Grants;
use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\TagStyle;
use app\common\service\peiyin\VoiceTags;

/**
 * 音色标签管理（配音管理 → 音色标签）
 *
 * GET  peiyin/voiceTag/index       列表（含关联音色数、图标、配色）
 * GET  peiyin/voiceTag/options     图标白名单 + 推荐配色 + 对比度阈值
 * POST peiyin/voiceTag/save        新增 / 编辑（名称、排序、启用、图标、配色）
 * POST peiyin/voiceTag/status      启用 / 停用
 * POST peiyin/voiceTag/delete      删除（有关联时拒绝）
 * POST peiyin/voiceTag/preview     预览：校验配色并返回对比度（不落库）
 *
 * 权限：全部继承 Backend（BuildAdmin 登录态 + 节点权限），
 * 未登录或子管理员无该节点权限时请求会被拦截。
 * 普通用户完全走不到这里 —— 用户端接口在 app/v1 下，不经过本控制器。
 */
class VoiceTag extends Backend
{
    public function index(): void
    {
        $this->success('', ['list' => VoiceTags::adminList()]);
    }

    /**
     * 表单所需的下拉数据：图标白名单与推荐配色。
     * 前端拿 key 去本地白名单渲染缩略图，不信任任何外部传入的 SVG。
     */
    public function options(): void
    {
        $this->success('', [
            'icons'        => TagStyle::iconOptions(),
            'presets'      => TagStyle::presetOptions(),
            'minContrast'  => TagStyle::MIN_CONTRAST,
            'defaultBg'    => TagStyle::DEFAULT_BG,
            'defaultText'  => TagStyle::DEFAULT_TEXT,
            'defaultIntro' => TagStyle::DEFAULT_INTRO,
        ]);
    }

    public function save(): void
    {
        $adminId = $this->adminId();
        try {
            $r = VoiceTags::save((array)$this->request->post());
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        Grants::logAdmin($adminId, 'save_voice_tag', 0, 0, ['tag_id' => $r['id'] ?? 0], '保存音色标签');
        $this->success('已保存', $r);
    }

    public function status(): void
    {
        $adminId = $this->adminId();
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少标签 id');
        }
        try {
            // 只传名称/排序/状态，样式字段不传 -> VoiceTags::save 里按「未传即不改」处理，
            // 所以启停操作不会冲掉已配置的图标与配色。
            $r = VoiceTags::save([
                'id'     => $id,
                'name'   => (string)$this->request->post('name', ''),
                'sort'   => (int)$this->request->post('sort', 0),
                'status' => (int)$this->request->post('status', 0),
            ]);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        Grants::logAdmin($adminId, 'status_voice_tag', 0, 0, ['tag_id' => $id], '切换音色标签状态');
        $this->success('已更新', $r);
    }

    public function delete(): void
    {
        $adminId = $this->adminId();
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            $this->error('缺少标签 id');
        }
        try {
            VoiceTags::delete($id);
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }
        Grants::logAdmin($adminId, 'delete_voice_tag', 0, 0, ['tag_id' => $id], '删除音色标签');
        $this->success('已删除');
    }

    /**
     * 配色预览：只校验 + 算对比度，不写库。
     *
     * 为什么需要它：后台要在「输入时」就告诉运营对比度够不够、建议改成什么色，
     * 而不是等点了保存才报错。这条接口与 save 共用 TagStyle 的同一套算法，
     * 保证「预览说行、保存却说不行」这种自相矛盾不会出现。
     */
    public function preview(): void
    {
        $this->adminId();
        try {
            $bg   = TagStyle::normalizeColor((string)$this->request->post('bgColor', ''), '背景颜色');
            $text = TagStyle::normalizeColor((string)$this->request->post('textColor', ''), '文字颜色');
            $icon = TagStyle::normalizeIcon((string)$this->request->post('iconKey', ''));
        } catch (PeiyinException $e) {
            $this->error($e->getMessage());
        }

        $check = TagStyle::checkPair($bg, $text, false);
        $this->success('', [
            'ok'         => $check['ok'],
            'contrast'   => $check['contrast'],
            'min'        => $check['min'],
            'suggestion' => $check['suggestion'],
            'bgColor'    => $bg === '' ? TagStyle::DEFAULT_BG : $bg,
            'textColor'  => $text === '' ? TagStyle::DEFAULT_TEXT : $text,
            'iconKey'    => $icon,
        ]);
    }

    private function adminId(): int
    {
        $adminId = (int)$this->auth->id;
        if ($adminId <= 0) {
            $this->error('登录状态异常，请重新登录');
        }
        return $adminId;
    }
}
