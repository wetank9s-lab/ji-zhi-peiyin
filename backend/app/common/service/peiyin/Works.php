<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;
use think\facade\Db;

/**
 * 作品：成功音频落私有存储后的记录；对外只给短时签名地址。
 *
 * 保存期口径：created_at / expires_at 以「音频写入私有存储成功」的那一刻起算，
 * 不是以任务提交时间或合成开始时间起算。
 */
class Works
{
    /**
     * 把音频写进私有存储，成功后才返回 key。
     * 与 recordForTask 分开，是为了让调用方在「状态已被回收」时能把这份文件删掉，
     * 不留下对外可读的孤立文件。
     */
    public static function storeAudio(array $task, array $result): string
    {
        $now = time();
        $key = 'works/' . date('Ymd', $now) . '/' . (int)$task['user_id'] . '/' . (int)$task['id'] . '_'
            . substr(bin2hex(random_bytes(4)), 0, 8) . '.mp3';

        Storage::put($key, $result['bytes'], 'audio/mpeg');

        return $key;
    }

    /**
     * 落作品记录。必须在「任务状态已确认为 succeeded」的事务里调用。
     * created_at 取存储成功后的当前时间，保证 30 天保存期从存储成功起算。
     */
    public static function recordForTask(array $task, array $result, string $storageKey): array
    {
        $now   = time();
        $days  = (int)Config::get('peiyin.public.retentionDays', 30);
        $text  = (string)$task['text'];
        // 成品是否含背景音乐：只记名称与档位，不改标题、正文、字符数与扣量
        $music = Tasks::musicFromSnapshot($task);

        $id = Db::name('peiyin_work')->insertGetId([
            'user_id'     => (int)$task['user_id'],
            'task_id'     => (int)$task['id'],
            'title'       => mb_substr(trim(str_replace("\n", ' ', $text)), 0, 20, 'UTF-8') ?: '配音作品',
            'text'        => $text,
            'voice_id'    => (string)$task['voice_id'],
            'voice_name'  => (string)$task['voice_name'],
            'characters'  => (int)$task['characters'],
            'provider'    => (string)$task['provider'],
            'disk'        => Storage::disk(),
            'storage_key' => $storageKey,
            'size'        => strlen($result['bytes']),
            'mime'        => 'audio/mpeg',
            'music_name'  => (string)($music['name'] ?? ''),
            'music_volume' => (int)($music['level'] ?? 0),
            'duration_ms' => (int)($result['duration_ms'] ?? 0),
            'status'      => 'ready',
            'created_at'  => date('Y-m-d H:i:s', $now),
            'expires_at'  => date('Y-m-d H:i:s', $now + $days * 86400),
        ]);

        return Db::name('peiyin_work')->where('id', $id)->find();
    }

    public static function findByTask(int $taskId): ?array
    {
        return Db::name('peiyin_work')->where('task_id', $taskId)->find();
    }

    public static function listByUser(int $userId, int $limit = 50): array
    {
        return Db::name('peiyin_work')->where('user_id', $userId)->order('id', 'desc')->limit($limit)->select()->toArray();
    }

    /** 作品剩余保存期（秒）；已过期返回 0 */
    public static function remainingSeconds(array $work): int
    {
        $expires = strtotime((string)($work['expires_at'] ?? ''));
        return $expires ? max(0, $expires - time()) : 0;
    }

    /**
     * 下载：校验归属 + 任务确已成功 + 作品状态 + 保存期，返回短时地址。
     * 会员是否到期不作为拒绝条件——保存期内的作品必须可下载。
     */
    public static function downloadPayload(array $task, int $userId): array
    {
        if ((int)$task['user_id'] !== $userId) {
            throw new PeiyinException('WORK_FORBIDDEN', '作品不存在或无权访问', 404);
        }
        // 任务没有真正成功（含被回收为 uncertain）时，任何作品记录都不可下载
        if ((string)$task['status'] !== 'succeeded') {
            throw new PeiyinException('WORK_NOT_READY', '作品尚未生成完成', 409);
        }
        $work = self::findByTask((int)$task['id']);
        if (!$work || $work['status'] !== 'ready') {
            throw new PeiyinException('WORK_NOT_READY', '作品尚未生成完成', 409);
        }

        $remaining = self::remainingSeconds($work);
        if ($remaining <= 0) {
            throw new PeiyinException('WORK_EXPIRED', '作品已超过保存期，无法下载', 410);
        }

        // 签名有效期不得超过剩余保存期
        $ttl = min((int)Config::get('peiyin.storage.url_ttl', 600), $remaining);

        return [
            'url'      => Storage::signedUrl($work, $ttl, true),
            'filename' => Storage::filename($work),
        ];
    }
}
