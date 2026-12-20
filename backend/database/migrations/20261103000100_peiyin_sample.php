<?php

use think\migration\Migrator;

/**
 * 配音示例：后台可维护的示例文案库。
 *
 * 为什么要独立成表而不是塞进 peiyin_setting：
 * - setting 是 key/value，一个 key 存一整段 JSON 无法分条排序、分条上下架、
 *   也无法按终端分别展示，更没法单条记录创建/更新时间；
 * - 示例条数会随运营增长（十几到几十条），必须能按 sort 排列、按 status 上下架。
 *
 * 字段刻意保持精简：没有「被引用次数」「点击数」这类统计字段——
 * 本期不做数据分析，多一列就是多一份没人维护的脏数据。
 *
 * 与 `home.sample_text` 的关系：
 * - `home.sample_text` 是「一键填入的示例」那一个默认文案（已有功能，一行输入框旁的「试试示例」）；
 * - 本表是「配音示例」列表，是多条可选内容。
 *   两者互不覆盖：前者是快捷填充，后者是列表选择。旧字段照常工作，不改语义。
 */
class PeiyinSample extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_sample')) {
            $this->table('peiyin_sample', ['comment' => '配音示例（后台可维护）'])
                ->addColumn('title', 'string', ['limit' => 40, 'null' => false, 'default' => '', 'comment' => '标题（列表里显示的名字）'])
                ->addColumn('summary', 'string', ['limit' => 80, 'null' => false, 'default' => '', 'comment' => '一句话说明（可空）'])
                ->addColumn('content', 'text', ['null' => true, 'default' => null, 'comment' => '完整文案（点击后填入编辑框）'])
                // 分类是自由文本，不做外键：示例分类跟音乐分类不是一回事，
                // 且运营临时加个分类不该被迫先建目录；前端按文本聚合出筛选条。
                ->addColumn('category', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => '所属分类（可空）'])
                // 只存图标 Key，不存 SVG 代码：前端有白名单，后台选错也只是回落默认图标，
                // 不会出现「后台能往页面注入任意 HTML」的口子。
                ->addColumn('icon_key', 'string', ['limit' => 32, 'null' => false, 'default' => 'file', 'comment' => '图标 Key（白名单）'])
                ->addColumn('sort', 'integer', ['limit' => 11, 'null' => false, 'default' => 0, 'comment' => '排序（大的靠前）'])
                ->addColumn('status', 'integer', ['limit' => 1, 'null' => false, 'default' => 1, 'comment' => '1 已发布 / 0 草稿（下架）'])
                // 适用终端：逗号分隔 pc,h5,mp。空串按「全终端」处理，
                // 避免运营新增时忘了勾选导致前台一条都看不到。
                ->addColumn('terminals', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '适用终端 pc,h5,mp（空=全部）'])
                ->addColumn('created_at', 'datetime', ['null' => true])
                ->addColumn('updated_at', 'datetime', ['null' => true])
                ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
                ->addIndex(['category', 'status'], ['name' => 'idx_cat_status'])
                ->create();
        }
    }
}
