<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use think\facade\Db;

/**
 * 生成记录（复用现有任务数据，不新建链路）
 *
 * GET peiyin/generationRecord/index    列表：任务、字符数、状态、扣量/返还、耗时
 * GET peiyin/generationRecord/detail   详情：请求标识、供应商错误、配置快照
 *
 * 口径：
 * - 供应商没回用量时 usage_characters 为 0 且 error 为空，列表显示「未返回」，不记成 0；
 * - 请求标识与错误只放详情，不堆在列表。
 */
class GenerationRecord extends Backend
{
    public function index(): void
    {
        $page  = max(1, (int)$this->request->get('page', 1));
        $limit = min(100, max(10, (int)$this->request->get('limit', 20)));

        $q = Db::name('peiyin_task');
        $mobile = trim((string)$this->request->get('mobile', ''));
        $userId = (int)$this->request->get('user_id', 0);
        if ($userId > 0) {
            $q->where('user_id', $userId);
        }
        if ($mobile !== '') {
            $uid = Db::name('user')->where('mobile', $mobile)->value('id');
            $q->where('user_id', (int)$uid);
        }
        $status = (string)$this->request->get('status', '');
        if ($status !== '') {
            $q->where('status', $status);
        }
        $voiceId = (string)$this->request->get('voice_id', '');
        if ($voiceId !== '') {
            $q->where('voice_id', $voiceId);
        }
        $accountId = (int)$this->request->get('account_id', 0);
        if ($accountId > 0) {
            $q->where('account_id', $accountId);
        }
        $from = (string)$this->request->get('from', '');
        if ($from !== '') {
            $q->where('created_at', '>=', $from . ' 00:00:00');
        }
        $to = (string)$this->request->get('to', '');
        if ($to !== '') {
            $q->where('created_at', '<=', $to . ' 23:59:59');
        }

        $total = (int)(clone $q)->count();
        $rows  = $q->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $ids = array_column($rows, 'id');
        $ledger = [];
        if ($ids !== []) {
            foreach (Db::name('peiyin_ledger')->whereIn('task_id', $ids)->field('task_id, type, sum(characters) as c')->group('task_id, type')->select()->toArray() as $l) {
                $ledger[(int)$l['task_id']][(string)$l['type']] = (int)$l['c'];
            }
        }
        $accNames = Db::name('peiyin_synth_account')->column('name', 'id');

        $out = [];
        foreach ($rows as $r) {
            $id    = (int)$r['id'];
            // 流水口径：reserve 预占、settle 结算（真正扣量）、refund 失败返还
            $used  = $ledger[$id]['settle'] ?? 0;
            $back  = $ledger[$id]['refund'] ?? 0;
            $start = $r['started_at'] ? strtotime((string)$r['started_at']) : 0;
            $end   = $r['finished_at'] ? strtotime((string)$r['finished_at']) : 0;
            $out[] = [
                'id'           => $id,
                'user_id'      => (int)$r['user_id'],
                'voice_name'   => (string)$r['voice_name'],
                'voice_id'     => (string)$r['voice_id'],
                'account_name' => $accNames[(int)$r['account_id']] ?? '',
                'characters'   => (int)$r['characters'],
                'status'       => (string)$r['status'],
                'used'         => $used,
                'refunded'     => $back,
                'usage'        => $r['usage_characters'] === null || (int)$r['usage_characters'] === 0 ? '未返回' : (string)(int)$r['usage_characters'],
                'duration_ms'  => $start > 0 && $end > 0 ? ($end - $start) * 1000 : null,
                'created_at'   => (string)$r['created_at'],
            ];
        }

        $this->success('', ['list' => $out, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    public function detail(): void
    {
        $id = (int)$this->request->get('id', 0);
        if ($id <= 0) {
            $this->error('缺少任务 id');
        }
        $t = Db::name('peiyin_task')->where('id', $id)->find();
        if (!$t) {
            $this->error('任务不存在');
        }

        $this->success('', [
            'id'                  => $id,
            'status'              => (string)$t['status'],
            'characters'          => (int)$t['characters'],
            'provider'            => (string)$t['provider'],
            'provider_request_id' => (string)$t['provider_request_id'],
            'error_code'          => (string)$t['error_code'],
            'error_message'       => (string)$t['error_message'],
            'usage_characters'    => $t['usage_characters'] === null ? null : (int)$t['usage_characters'],
            'attempts'            => (int)$t['attempts'],
            'voice_snapshot'      => json_decode((string)$t['voice_snapshot'], true) ?: null,
            'config_snapshot'     => json_decode((string)$t['config_snapshot'], true) ?: null,
            'created_at'          => (string)$t['created_at'],
            'started_at'          => (string)$t['started_at'],
            'finished_at'         => (string)$t['finished_at'],
        ]);
    }
}
