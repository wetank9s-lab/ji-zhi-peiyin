<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use app\common\service\peiyin\Voices;
use think\facade\Db;

/**
 * 内容管理（只读）
 *
 * GET peiyin/content/index  作品与任务概况、音色清单
 *
 * 本阶段只做只读视图：不做删除、不做下架，避免在没有明确规则前动用户内容。
 */
class Content extends Backend
{
    public function index(): void
    {
        $works = (int)Db::name('peiyin_work')->count();
        $tasks = (int)Db::name('peiyin_task')->count();

        $byStatus = [];
        foreach (Db::name('peiyin_task')->field('status, count(*) as n')->group('status')->select() as $row) {
            $byStatus[(string)$row['status']] = (int)$row['n'];
        }

        $recent = Db::name('peiyin_work')
            ->field('id, user_id, title, status, characters, created_at, expires_at')
            ->order('id', 'desc')->limit(20)->select()->toArray();

        foreach ($recent as &$r) {
            $r['title'] = mb_substr((string)$r['title'], 0, 24);
        }

        $this->success('', [
            'works'    => $works,
            'tasks'    => $tasks,
            'byStatus' => $byStatus,
            'voices'   => array_map(fn($v) => [
                'id' => $v['id'] ?? '', 'name' => $v['name'] ?? '', 'description' => $v['description'] ?? '',
            ], Voices::all()),
            'recent'   => $recent,
        ]);
    }
}
