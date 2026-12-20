<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Config;
use think\facade\Db;

/**
 * 兑换码：一人一码。
 * 数据库只存摘要（HMAC），明文仅在批量生成时返回一次；匹配用摘要。
 */
class Redeem
{
    /** 去掉易混字符（0/O/1/I/l） */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CODE_LEN = 16;

    public const PURPOSES = ['internal' => '内测', 'compensation' => '客服补偿', 'promo' => '合作推广'];

    public static function hash(string $plain): string
    {
        $pepper = (string)Config::get('buildadmin.token.key', 'peiyin');
        return hash_hmac('sha256', strtoupper(trim($plain)), $pepper);
    }

    /** 生成一批兑换码；返回明文（仅此一次） */
    public static function createBatch(array $data, int $adminId): array
    {
        $name       = trim((string)($data['name'] ?? ''));
        $purpose    = (string)($data['purpose'] ?? 'internal');
        $memberType = (string)($data['member_type'] ?? 'trial');
        $quantity   = (int)($data['quantity'] ?? 0);

        if ($name === '') {
            throw new PeiyinException('PARAM_INVALID', '请填写批次名称', 400);
        }
        if (!isset(self::PURPOSES[$purpose])) {
            throw new PeiyinException('PARAM_INVALID', '用途标签不合法', 400);
        }
        if (!in_array($memberType, ['trial', 'plan'], true)) {
            throw new PeiyinException('PARAM_INVALID', '会员类型不合法', 400);
        }
        if ($quantity < 1 || $quantity > 5000) {
            throw new PeiyinException('PARAM_INVALID', '数量需在 1 到 5000 之间', 400);
        }

        $planId = (int)($data['plan_id'] ?? 0);
        if ($memberType === 'plan') {
            $plan = Membership::plan($planId);
            if (!$plan || (int)$plan['status'] !== 1) {
                throw new PeiyinException('PLAN_UNAVAILABLE', '请选择一个已上架的套餐', 409);
            }
        }

        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $batchId = Db::name('peiyin_redeem_batch')->insertGetId([
                'name'           => $name,
                'purpose'        => $purpose,
                'member_type'    => $memberType,
                'plan_id'        => $planId,
                'days'           => max(0, (int)($data['days'] ?? 0)),
                'months'         => max(0, (int)($data['months'] ?? 0)),
                'characters'     => max(0, (int)($data['characters'] ?? 0)),
                'valid_from'     => $data['valid_from'] ?? null,
                'valid_until'    => $data['valid_until'] ?? null,
                'quantity'       => $quantity,
                'per_user_limit' => max(1, (int)($data['per_user_limit'] ?? 1)),
                'status'         => 1,
                'remark'         => (string)($data['remark'] ?? ''),
                'created_by'     => $adminId,
                'created_at'     => $now,
            ]);

            $plainCodes = [];
            $rows       = [];
            for ($i = 0; $i < $quantity; $i++) {
                $plain = self::randomCode();
                $plainCodes[] = $plain;
                $rows[] = [
                    'batch_id'   => $batchId,
                    'code_hash'  => self::hash($plain),
                    'code_mask'  => substr($plain, 0, 4) . '****',
                    'status'     => 'unused',
                    'used_by'    => 0,
                    'created_at' => $now,
                ];
            }
            Db::name('peiyin_redeem_code')->insertAll($rows);

            Grants::logAdmin($adminId, 'redeem_batch', 0, 0, ['batch_id' => $batchId, 'quantity' => $quantity], '创建兑换码批次：' . $name);

            Db::commit();

            return ['batch_id' => (int)$batchId, 'codes' => $plainCodes];
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    private static function randomCode(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $out = '';
        for ($i = 0; $i < self::CODE_LEN; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }
        return $out;
    }

    /**
     * 兑换：整段在一个事务里完成「核销码 + 发权益 + 写记录」。
     * 同一码并发兑换时，靠 `WHERE status='unused'` 条件更新，只有一方成功。
     */
    public static function redeem(int $userId, string $plain, ?int $nowTs = null): array
    {
        $plain = strtoupper(trim($plain));
        if ($plain === '') {
            throw new PeiyinException('CODE_EMPTY', '请输入兑换码', 400);
        }

        $hash = self::hash($plain);
        $now  = $nowTs ?? time();
        $nowStr = date('Y-m-d H:i:s', $now);

        Db::startTrans();
        try {
            $code = Db::name('peiyin_redeem_code')->where('code_hash', $hash)->lock(true)->find();
            if (!$code) {
                throw new PeiyinException('CODE_NOT_FOUND', '兑换码不存在或已失效', 404);
            }
            if ((string)$code['status'] !== 'unused') {
                throw new PeiyinException('CODE_USED', '该兑换码已被使用', 409);
            }

            $batch = Db::name('peiyin_redeem_batch')->where('id', $code['batch_id'])->find();
            if (!$batch) {
                throw new PeiyinException('BATCH_NOT_FOUND', '兑换批次不存在', 404);
            }
            if ((int)$batch['status'] !== 1) {
                throw new PeiyinException('BATCH_DISABLED', '该批次已停用', 409);
            }
            if ($batch['valid_from'] && strtotime((string)$batch['valid_from']) > $now) {
                throw new PeiyinException('CODE_NOT_STARTED', '兑换活动尚未开始', 409);
            }
            if ($batch['valid_until'] && strtotime((string)$batch['valid_until']) < $now) {
                throw new PeiyinException('CODE_EXPIRED', '兑换活动已结束', 410);
            }

            $used = (int)Db::name('peiyin_redeem_record')
                ->where('user_id', $userId)->where('batch_id', $batch['id'])->count();
            if ($used >= max(1, (int)$batch['per_user_limit'])) {
                throw new PeiyinException('CODE_LIMIT', '该批次你已达到兑换上限', 409);
            }

            $won = Db::name('peiyin_redeem_code')
                ->where('id', $code['id'])->where('status', 'unused')
                ->update(['status' => 'used', 'used_by' => $userId, 'used_at' => $nowStr]);
            if ($won !== 1) {
                throw new PeiyinException('CODE_USED', '该兑换码已被使用', 409);
            }

            $grant = self::issueForBatch($userId, $batch, (int)$code['id'], $now);

            Db::name('peiyin_redeem_record')->insert([
                'code_id'    => (int)$code['id'],
                'batch_id'   => (int)$batch['id'],
                'user_id'    => $userId,
                'grant_id'   => (int)$grant['grant_id'],
                'characters' => (int)$batch['characters'],
                'created_at' => $nowStr,
            ]);

            Db::commit();

            return [
                'grant_id'   => (int)$grant['grant_id'],
                'characters' => (int)$batch['characters'],
                'batch'      => (string)$batch['name'],
                'reason'     => (string)$batch['purpose'],
                // 正式会员兑换时带上生效方式（体验替换 / 续期 / 到期重开），便于前端说明
                'mode'       => (string)($grant['mode'] ?? ''),
            ];
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /** 兑换后统一走权益发放服务（不直接改用户到期时间） */
    private static function issueForBatch(int $userId, array $batch, int $codeId, int $now): array
    {
        $snapshot = [
            'kind'      => 'redeem',
            'batch_id'  => (int)$batch['id'],
            'batch'     => (string)$batch['name'],
            'purpose'   => (string)$batch['purpose'],
        ];

        if ((string)$batch['member_type'] === 'trial') {
            $days = max(1, (int)$batch['days']);
            return Grants::issue([
                'user_id'    => $userId,
                'source'     => 'redeem',
                'characters' => max(0, (int)$batch['characters']),
                'starts_at'  => $now,
                'expires_at' => Periods::addDays($now, $days),
                'issue_key'  => 'redeem:code:' . $codeId,
                'source_id'  => (int)$batch['id'],
                'snapshot'   => $snapshot + ['days' => $days],
                'remark'     => '兑换：' . $batch['name'],
            ]);
        }

        // 正式会员兑换：复用后台发放同一套会员服务（体验替换 / 未到期续期 / 到期重开），
        // 但条款以**批次约定**为准（兑换码发行时定下的时长与额度，不随套餐后续修改而变）。
        $plan = Membership::plan((int)$batch['plan_id']);
        if (!$plan) {
            throw new PeiyinException('PLAN_NOT_FOUND', '套餐不存在', 404);
        }

        $months = max(1, (int)($batch['months'] ?: $plan['months']));
        $perChar = (int)($batch['characters'] ?: $plan['characters_per_period']);

        $r = Grants::issuePlan($userId, (int)$plan['id'], 0, '兑换：' . $batch['name'], $now, null, [
            'months_total'          => $months,
            'characters_per_period' => $perChar,
            'plan_name'             => (string)$plan['name'],
            'price_fen'             => (int)$plan['price_fen'],
            'via'                   => 'redeem',
        ]);

        return ['grant_id' => (int)($r['grant_id'] ?? 0), 'mode' => (string)($r['mode'] ?? '')];
    }
}
