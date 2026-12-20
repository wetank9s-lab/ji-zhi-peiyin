<?php
declare (strict_types=1);

namespace app\v1\controller;

use app\common\service\peiyin\Tasks;
use app\common\service\peiyin\Works;
use think\Response;

/**
 * POST /v1/generations
 * 需要 Idempotency-Key；同用户同 key 只建一个任务，不重复扣量、不重复调上游。
 */
class Generations extends Base
{
    public function create(): Response
    {
        return $this->run(function () {
            $user  = $this->user();
            $idem  = (string)$this->request->header('idempotency-key', '');
            // 传原始请求体，而不是在这里先填默认值：
            // 否则「没传参数」和「传了但被忽略」会变成同一件事，
            // 参数校验就没法区分，非法参数会被静默当成默认值。
            $input = (array)$this->request->post();

            $task = Tasks::create((int)$user['id'], $input, $idem);
            return Tasks::toWork($task, Works::findByTask((int)$task['id']));
        });
    }
}
