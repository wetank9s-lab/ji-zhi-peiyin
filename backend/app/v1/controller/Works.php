<?php
declare (strict_types=1);

namespace app\v1\controller;

use app\common\service\peiyin\PeiyinException;
use app\common\service\peiyin\Tasks;
use app\common\service\peiyin\Works as WorkService;
use think\Response;

/**
 * GET /v1/works            当前用户作品（含未完成任务）
 * GET /v1/works/{id}        单个作品/任务状态
 * POST /v1/works/{id}/download  短时签名下载地址（校验归属与保存期）
 */
class Works extends Base
{
    public function index(): Response
    {
        return $this->run(function () {
            $user  = $this->user();
            $tasks = Tasks::listByUser((int)$user['id']);
            $works = [];
            foreach (WorkService::listByUser((int)$user['id']) as $work) {
                $works[(int)$work['task_id']] = $work;
            }
            $out = [];
            foreach ($tasks as $task) {
                $out[] = Tasks::toWork($task, $works[(int)$task['id']] ?? null);
            }
            return $out;
        });
    }

    public function read(string $id = ''): Response
    {
        return $this->run(function () use ($id) {
            $user = $this->user();
            $task = Tasks::findOwned((int)$id, (int)$user['id']);
            if (!$task) {
                throw new PeiyinException('WORK_NOT_FOUND', '作品不存在或无权访问', 404);
            }
            return Tasks::toWork($task, WorkService::findByTask((int)$task['id']));
        });
    }

    public function download(string $id = ''): Response
    {
        return $this->run(function () use ($id) {
            $user = $this->user();
            $task = Tasks::findOwned((int)$id, (int)$user['id']);
            if (!$task) {
                throw new PeiyinException('WORK_NOT_FOUND', '作品不存在或无权访问', 404);
            }
            return WorkService::downloadPayload($task, (int)$user['id']);
        });
    }
}
