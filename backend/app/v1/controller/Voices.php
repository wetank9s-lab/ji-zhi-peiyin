<?php
declare (strict_types=1);

namespace app\v1\controller;

use app\common\service\peiyin\VoiceTags;
use app\common\service\peiyin\Voices as VoiceCatalog;
use think\Response;
use think\facade\Db;

/**
 * GET /v1/voices
 * 只返回已配置且可用的公开音色；没有授权音色时返回空数组，不伪造。
 */
class Voices extends Base
{
    public function index(): Response
    {
        // 音色自带结构化标签（只含启用标签，id + 名称），前端筛选与卡片展示用同一份关联
        return $this->ok(VoiceCatalog::publicAll());
    }

    /**
     * 音色标签：只给前端需要的 id 与名称，按后台排序（大的靠前）。
     * 「全部」是前端固定入口，不在这里出现。
     */
    public function tags(): Response
    {
        return $this->ok(VoiceTags::publicList());
    }

    /**
     * @deprecated 旧「分类」接口。
     *
     * 旧包（小程序已发出的版本）仍在调用它，所以保留，但**继续返回旧分类语义的数据**：
     * 只读老的 peiyin_voice_category 表与音色上的 category_id，形状仍是 [{id,name,count}]。
     *
     * 为什么不直接返回新标签：两套 id 含义不同，把标签 id 塞进旧接口，旧包点胶囊会按
     * category_id 去匹配音色，结果必然为空；这也等于把旧分类 id 与标签 id 混用。
     * 老表当前是空的 → 旧包只会看到「全部」，属于可接受降级。
     * 下线时机：先看访问日志确认没有旧包调用，再决定删除方式。
     */
    public function categories(): Response
    {
        return $this->ok($this->legacyCategories());
    }

    /** 旧分类列表（只读老表，不掺标签数据） */
    private function legacyCategories(): array
    {
        try {
            $cats = Db::name('peiyin_voice_category')->where('status', 1)
                ->order('sort desc, id asc')->select()->toArray();
            if ($cats === []) {
                return [];
            }
            $count = Db::name('peiyin_voice')->where('category_id', '>', 0)
                ->group('category_id')->column('count(*)', 'category_id');
        } catch (\Throwable $e) {
            return [];   // 老表不在也不影响新接口
        }
        $out = [];
        foreach ($cats as $c) {
            $id = (int)$c['id'];
            $n = (int)($count[$id] ?? 0);
            if ($n < 1) {
                continue;   // 与旧实现一致：空分类不展示
            }
            $out[] = ['id' => (string)$id, 'name' => (string)$c['name'], 'count' => $n];
        }
        return $out;
    }
}
