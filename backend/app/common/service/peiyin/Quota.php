<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

use think\facade\Db;

/**
 * 额度：预占（reserve）→ 结算（settle）/ 返还（refund）。
 * 规则：符合条件且最早到期的批次先用；不同来源的批次独立记账；流水按 (task,type,grant) 唯一，重跑不重复。
 *
 * V1.1 消耗来源：普通会员额度（member）与邀请礼包额度（package）是**两个互斥的消费来源**。
 * 一次 reserve 只消耗一个来源，绝不混扣、绝不跨来源拼接（审批决定第三、四节）。
 */
class Quota
{
    /** 消耗来源：普通会员额度（本期周期 + 人工补偿等 extras） */
    public const SOURCE_MEMBER  = 'member';
    /** 消耗来源：邀请体验礼包（当前使用中的那一份，或下一份待启用礼包） */
    public const SOURCE_PACKAGE = 'package';

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** 该用户全部可用（未在途）字符；未到生效时间的批次不算可用 */
    public static function available(int $userId): int
    {
        // 与会员摘要同一口径：本期会员周期额度 + 人工补偿 + 使用中的邀请礼包。
        return (int)Membership::summary($userId)['available'];
    }

    /**
     * 当前允许消耗的批次 id，按「消耗来源」区分。
     *
     * - member ：本期周期额度 + 人工补偿（extras 里**排除** invite 礼包）。
     *            正式会员生效后不再消耗已被替代的体验额度。
     * - package：当前「使用中」的邀请礼包（已激活、未用尽、未过期）。
     *            待启用礼包不在这里 —— 它要由 reserve(package) 在明确选择礼包时激活。
     *
     * 两者互斥：member 集合绝不含 invite 礼包；package 集合只含礼包。
     */
    public static function spendableGrantIds(int $userId, string $source = self::SOURCE_MEMBER): array
    {
        $sum = Membership::summary($userId);

        if ($source === self::SOURCE_PACKAGE) {
            $activePkg = InvitePackage::activePackage($userId);
            return $activePkg ? [(int)$activePkg['id']] : [];
        }

        // member（默认）：period + extras（排除 invite 礼包）
        $ids = [];
        if (!empty($sum['period'])) {
            $ids[] = (int)$sum['period']['grantId'];
        }
        foreach ((array)$sum['extras'] as $e) {
            if ((string)($e['source'] ?? '') === 'invite') {
                continue;   // 邀请礼包走 package 来源，不进 member 消耗
            }
            $ids[] = (int)$e['grantId'];
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * 预占额度；不足时抛出 QUOTA_INSUFFICIENT（调用方负责事务外的失败处理）。
     *
     * @param string $source SOURCE_MEMBER（默认，普通会员额度）/ SOURCE_PACKAGE（邀请礼包）。
     *                       一次只消耗一个来源，不混扣、不跨来源拼接。
     * @param bool   $switchPackage 换包：用户主动「结束当前礼包、改用下一份」。仅 source=package
     *                              时生效；在放弃旧礼包 + 激活新礼包的同一事务内完成，
     *                              新礼包预占失败则整体回滚，旧礼包权益不受影响。
     * @return array 本次占用的 [{grant_id, characters, source}]。
     */
    public static function reserve(int $userId, int $characters, int $taskId, string $source = self::SOURCE_MEMBER, bool $switchPackage = false): array
    {
        if ($characters <= 0) {
            throw new PeiyinException('TEXT_EMPTY', '请先输入需要配音的文案');
        }
        if ($source !== self::SOURCE_MEMBER && $source !== self::SOURCE_PACKAGE) {
            throw new PeiyinException('QUOTA_SOURCE_INVALID', '额度来源不正确', 400);
        }

        return Db::transaction(function () use ($userId, $characters, $taskId, $source, $switchPackage) {
            $now    = self::now();

            $allocs = $source === self::SOURCE_PACKAGE
                ? self::reserveFromPackage($userId, $characters, $now, $switchPackage)
                : self::reserveFromMember($userId, $characters, $now);

            $reserved = 0;
            foreach ($allocs as $a) {
                $reserved += (int)$a['characters'];
            }
            if ($reserved < $characters) {
                throw new PeiyinException('QUOTA_INSUFFICIENT', self::insufficientMessage($source), 409);
            }

            foreach ($allocs as $alloc) {
                $grant = Db::name('peiyin_grant')->where('id', $alloc['grant_id'])->find();
                Db::name('peiyin_ledger')->insert([
                    'user_id'       => $userId,
                    'grant_id'      => $alloc['grant_id'],
                    'task_id'       => $taskId,
                    'type'          => 'reserve',
                    'characters'    => $alloc['characters'],
                    'balance_after' => max(0, (int)$grant['characters'] - (int)$grant['used'] - (int)$grant['reserved']),
                    'remark'        => '生成预占',
                    'created_at'    => $now,
                ]);
            }

            return $allocs;
        });
    }

    /**
     * 从普通会员额度预占：本期周期额度 + 人工补偿（绝不碰邀请礼包）。
     */
    private static function reserveFromMember(int $userId, int $need, string $now): array
    {
        $allowed = self::spendableGrantIds($userId, self::SOURCE_MEMBER);
        if (!$allowed) {
            return [];
        }

        $grants = Db::name('peiyin_grant')
            ->whereIn('id', $allowed)
            ->where('status', 'active')
            ->where('expires_at', '>', $now)
            ->where('starts_at', '<=', $now)
            ->whereRaw('characters - used - reserved > 0')
            ->order('id', 'asc')
            ->lock(true)
            ->select()
            ->toArray();

        usort($grants, static function ($a, $b) {
            $c = strcmp((string)$a['expires_at'], (string)$b['expires_at']);
            return $c !== 0 ? $c : ((int)$a['id'] <=> (int)$b['id']);
        });

        $allocs = [];
        foreach ($grants as $grant) {
            if ($need <= 0) {
                break;
            }
            $avail = (int)$grant['characters'] - (int)$grant['used'] - (int)$grant['reserved'];
            if ($avail <= 0) {
                continue;
            }
            $take = min($avail, $need);
            Db::name('peiyin_grant')->where('id', $grant['id'])->inc('reserved', $take)->update();
            $allocs[] = ['grant_id' => (int)$grant['id'], 'characters' => $take];
            $need     -= $take;
        }

        return $allocs;
    }

    /**
     * 从邀请礼包预占：只消耗「当前使用中」的那一份礼包；若没有使用中的礼包，
     * 则激活「下一份待启用」礼包并消耗它。同一任务只可能消耗**一份**礼包，
     * 绝不跨两份礼包拼接（审批决定第四节场景 B）。
     *
     * 激活发生在明确选择礼包来源（source=package）之后，属于用户主动选择，
     * 不是「普通额度不足就静默激活」。若礼包字符不足本次需求，直接判不足，
     * 不回头用普通额度补、也不激活第二份礼包。
     *
     * 换包（$switchPackage=true）：用户主动「结束当前礼包、改用下一份」。
     * 先放弃当前使用中的礼包（须无在途 reserved），再激活下一份待启用礼包并预占。
     * 整个过程与 reserve 的外层事务一致：新礼包预占失败会整体回滚，旧礼包不受损。
     */
    private static function reserveFromPackage(int $userId, int $need, string $now, bool $switchPackage = false): array
    {
        // 换包分支：放弃当前使用中礼包 → 激活下一份待启用礼包 → 从新礼包预占
        if ($switchPackage) {
            return self::reserveWithSwitch($userId, $need, $now);
        }

        // 优先：当前使用中的礼包
        $active = InvitePackage::activePackage($userId);
        if (!$active) {
            // 没有使用中礼包：取下一份「未过保留期限」的待启用礼包，激活它
            $pending = InvitePackage::nextPending($userId);
            if ($pending) {
                $act = InvitePackage::activate($pending);
                if (!empty($act['keep_expired']) || !empty($act['invalid'])) {
                    // 保留期限已到 / 礼包参数非法：不得激活，返回空 → 上层抛 QUOTA_INSUFFICIENT
                    return [];
                }
                $active = Db::name('peiyin_grant')->where('id', (int)$pending['id'])->lock(true)->find() ?: null;
            }
        } else {
            // 锁行，与 settle/refund 的加锁对象一致
            $active = Db::name('peiyin_grant')->where('id', (int)$active['id'])->lock(true)->find() ?: null;
        }

        if (!$active) {
            return [];
        }

        $avail = max(0, (int)$active['characters'] - (int)$active['used'] - (int)$active['reserved']);
        if ($avail <= 0) {
            return [];
        }

        $take = min($avail, $need);
        Db::name('peiyin_grant')->where('id', (int)$active['id'])->inc('reserved', $take)->update();

        return [['grant_id' => (int)$active['id'], 'characters' => $take]];
    }

    /**
     * 换包：主动结束当前使用中的礼包，改用下一份待启用礼包并预占。
     *
     * 约束（对应指令第七节 10 项）：
     *   1. 用户主动（switchPackage 标记），不自动放弃；
     *   2. 当前礼包无在途任务（reserved=0，abandon 内部再校验）；
     *   3. 下一份礼包存在且仍在保留期内（nextPending 已跳过 isKeepExpired）；
     *   4. 新礼包归属当前用户（nextPending 按 userId 查）；
     *   5. 同一事务（外层 reserve 的 Db::transaction）；
     *   6. 新礼包预占失败回滚，旧礼包权益不受损；
     *   7. 放弃留痕（status=abandoned + snapshot 记录 + ledger 流水）；
     *   8. 已放弃额度不可恢复（abandoned 不再进入 activePackage/nextPending）；
     *   9. 只动 invite 礼包，不影响正式会员；
     *   10. 换包后仅从新礼包预占一份，不跨礼包混扣。
     */
    private static function reserveWithSwitch(int $userId, int $need, string $now): array
    {
        // 1. 放弃当前使用中礼包（锁行后校验无在途）
        $active = InvitePackage::activePackage($userId);
        if ($active) {
            $locked = Db::name('peiyin_grant')->where('id', (int)$active['id'])->lock(true)->find();
            if ($locked && (int)$locked['reserved'] > 0) {
                // 有在途任务：禁止换包
                throw new PeiyinException('PACKAGE_IN_FLIGHT', '当前礼包还有生成中的任务，请稍后再切换', 409);
            }
            $abandoned = InvitePackage::abandon((int)$active['id'], '换包放弃');
            if ($abandoned < 0) {
                throw new PeiyinException('PACKAGE_IN_FLIGHT', '当前礼包还有生成中的任务，请稍后再切换', 409);
            }
            // 放弃留痕：写一条 type=abandon 的流水（task_id=0 表示非任务关联的系统操作）
            if ($locked) {
                Db::name('peiyin_ledger')->insert([
                    'user_id'       => $userId,
                    'grant_id'      => (int)$active['id'],
                    'task_id'       => 0,
                    'type'          => 'abandon',
                    'characters'    => max(0, $abandoned),
                    'balance_after' => 0,
                    'remark'        => '换包放弃剩余额度',
                    'created_at'    => $now,
                ]);
            }
        }

        // 2. 激活下一份待启用礼包并预占（复用 reserve 的激活语义）
        $pending = InvitePackage::nextPending($userId);
        if (!$pending) {
            // 没有可用的下一份礼包：抛错（事务回滚，旧礼包也不会被放弃）
            throw new PeiyinException('NO_NEXT_PACKAGE', '没有可用的下一份礼包', 409);
        }
        $act = InvitePackage::activate($pending);
        if (!empty($act['keep_expired']) || !empty($act['invalid'])) {
            throw new PeiyinException('PACKAGE_UNAVAILABLE', '下一份礼包已失效，无法切换', 409);
        }
        $newActive = Db::name('peiyin_grant')->where('id', (int)$pending['id'])->lock(true)->find() ?: null;
        if (!$newActive) {
            throw new PeiyinException('PACKAGE_UNAVAILABLE', '下一份礼包不可用', 409);
        }

        $avail = max(0, (int)$newActive['characters'] - (int)$newActive['used'] - (int)$newActive['reserved']);
        if ($avail <= 0) {
            throw new PeiyinException('QUOTA_INSUFFICIENT', self::insufficientMessage(self::SOURCE_PACKAGE), 409);
        }

        // 3. 从新礼包预占：不足则抛错回滚（旧礼包已放弃的操作一并回滚）
        $take = min($avail, $need);
        if ($take < $need) {
            throw new PeiyinException('QUOTA_INSUFFICIENT', self::insufficientMessage(self::SOURCE_PACKAGE), 409);
        }
        Db::name('peiyin_grant')->where('id', (int)$newActive['id'])->inc('reserved', $take)->update();

        return [['grant_id' => (int)$newActive['id'], 'characters' => $take]];
    }

    /** 额度不足时按来源给出可操作的提示文案 */
    private static function insufficientMessage(string $source): string
    {
        if ($source === self::SOURCE_PACKAGE) {
            return '邀请礼包字符不足，可切换为会员额度或等待下一份礼包';
        }
        return '可用字符不足，请补充额度后再试';
    }

    /**
     * 结算：在途转已用。重复调用安全。
     *
     * 并发保护（三要素缺一不可）：
     * 1. **对 peiyin_grant 行加 FOR UPDATE 行锁**，按 `id` 升序依次获取，
     *    与 reserve() 保持完全一致的加锁顺序。settle/refund 都锁同一组 grant 行，
     *    因此同一笔冻结额度上的两种终态被强制串行。仅靠「先查 settle/refund 再写」
     *    是不够的——两个事务会同时查到「对方还没写」，双双通过检查
     *    （实测并发下出现 settle 与 refund 共存、reserved 变成 -500）。
     * 2. 持锁之后再查对方类型流水：此刻读到的一定是已提交的最新状态。
     * 3. 唯一索引 uk_task_type_grant(task_id,type,grant_id) 作为最后兜底。
     *
     * 为什么不再锁 ledger.reserve 而行锁 grant 行：settle/refund 都要在锁住 reserve
     * 行之后再读对方的 settle/refund 行，两条路径的锁获取顺序与 reserve() 的
     * `order(expires_at)->order(id)->lock(true)` 不一致，并发时会互等并抛 1213 Deadlock。
     * grant 行是这些流水共同的父行，双方统一在它上面按 id 升序加锁，
     * 既能互斥又不会形成环。
     *
     * 另一个必须注意的点：REPEATABLE-READ 下事务快照在第一次读时固定。
     * 加锁前读到的 reserve 流水可能是对方未提交前的版本，因此**拿锁后必须重读**，
     * 否则两个事务都会判定「对方没写过」而双双扣减（实测 reserved 变成 -500，
     * 在 grant 行锁生效后则表现为后者抛「额度账不平」）。
     *
     * 整个过程与调用方的任务状态条件更新处于同一事务（Tasks::finalizeWithWork），
     * 任务抢不到终态时不会走到这里。
     */
    public static function settle(int $taskId): void
    {
        self::finalize($taskId, 'settle');
    }

    /**
     * 返还：释放预占。重复调用安全。
     * 与 settle 走同一条实现，因此共用同一把锁、同一套互斥检查。
     */
    public static function refund(int $taskId): void
    {
        self::finalize($taskId, 'refund');
    }

    /**
     * settle / refund 的唯一实现。$type 为本次要写入的终态类型。
     *
     * 同一笔冻结额度只允许一个终态：谁先拿到 grant 行锁并写入流水，谁生效；
     * 后到者持锁后能看到对方的流水，直接跳过。
     */
    private static function finalize(int $taskId, string $type): void
    {
        $other = $type === 'settle' ? 'refund' : 'settle';
        $remark = $type === 'settle' ? '生成成功结算' : '生成失败返还';

        Db::transaction(function () use ($taskId, $type, $other, $remark) {
            $now = self::now();

            // 第一遍只取「涉及哪些 grant」，不加锁也不作为判断依据。
            $grantIds = Db::name('peiyin_ledger')->where('task_id', $taskId)->where('type', 'reserve')
                ->column('grant_id');
            if (!$grantIds) {
                return;
            }
            $grantIds = array_values(array_unique(array_map('intval', $grantIds)));
            sort($grantIds, SORT_NUMERIC);

            // 先把涉及的 grant 行按 id 升序全部锁住 —— 这是唯一的串行点。
            // 排序与 reserve() 的加锁顺序对齐，避免多批次任务交叉加锁成环。
            $locked = [];
            foreach ($grantIds as $gid) {
                $g = Db::name('peiyin_grant')->where('id', $gid)->lock(true)->find();
                if ($g) {
                    $locked[$gid] = $g;
                }
            }

            // 关键：拿到锁之后**重新读**预占流水。
            // REPEATABLE-READ 下，事务内第一次读就固定了快照，加锁前读到的
            // `reserve` 行（乃至随后查到的对方终态流水）可能还是对方未提交前的版本，
            // 于是两个事务都判定「对方没写过」而双双扣减。
            // 锁行的 SELECT ... FOR UPDATE 是当前读，会把快照推到最新已提交版本，
            // 因此这条重新查询能可靠看到抢占成功方写入的终态流水。
            $rows = Db::name('peiyin_ledger')->where('task_id', $taskId)->where('type', 'reserve')
                ->order('id', 'asc')->select()->toArray();

            foreach ($rows as $row) {
                $gid = (int)$row['grant_id'];
                if (!isset($locked[$gid])) {
                    continue; // grant 已不存在，无从调整
                }
                // 本类型已写过 → 幂等跳过
                $exists = Db::name('peiyin_ledger')
                    ->where('task_id', $taskId)->where('type', $type)->where('grant_id', $gid)->find();
                if ($exists) {
                    continue;
                }
                // 对方类型已写过 → 终态已定，不得再改。
                // 结算后再返还、返还后再结算，都会让 reserved 被扣两次而 used 只加一次，
                // 账面凭空多出额度（实测 reserved = -500）。
                $conflict = Db::name('peiyin_ledger')
                    ->where('task_id', $taskId)->where('type', $other)->where('grant_id', $gid)->find();
                if ($conflict) {
                    continue;
                }

                $chars = (int)$row['characters'];
                $reserved = (int)$locked[$gid]['reserved'];
                if ($reserved < $chars) {
                    // 走到这里说明预占行已被对方消耗但流水没读到，属于真正的账不平。
                    // 正常情况下上面的重读会先命中「对方已写过」而 continue，不会到这。
                    throw new PeiyinException(
                        'QUOTA_LEDGER_INCONSISTENT',
                        $type === 'settle' ? '额度账不平，已中止本次结算' : '额度账不平，已中止本次返还',
                        500
                    );
                }

                $q = Db::name('peiyin_grant')->where('id', $gid)->dec('reserved', $chars);
                if ($type === 'settle') {
                    $q->inc('used', $chars);
                }
                $q->update();

                $grant = Db::name('peiyin_grant')->where('id', $gid)->find();
                if ((int)$grant['reserved'] < 0) {
                    throw new PeiyinException(
                        'QUOTA_LEDGER_INCONSISTENT',
                        $type === 'settle' ? '额度账不平，已中止本次结算' : '额度账不平，已中止本次返还',
                        500
                    );
                }
                $locked[$gid] = $grant; // 同一 grant 多批次时保持最新

                Db::name('peiyin_ledger')->insert([
                    'user_id'       => (int)$row['user_id'],
                    'grant_id'      => $gid,
                    'task_id'       => $taskId,
                    'type'          => $type,
                    'characters'    => $chars,
                    'balance_after' => max(0, (int)$grant['characters'] - (int)$grant['used'] - (int)$grant['reserved']),
                    'remark'        => $remark,
                    'created_at'    => $now,
                ]);

                // V1.1 首用失败补偿：返还后，若该 grant 是「从未成功结算过字符」的邀请礼包，
                // 把它重置回待启用，避免用户因首次合成失败而损失使用期限。
                if ($type === 'refund') {
                    InvitePackage::compensateIfUnused($gid);
                }
            }
        });
    }

    /**
     * 该任务的额度处置实况，用于让失败提示反映真实返还结果，
     * 而不是统一写一句「将自动返还」。
     *
     * @return array{reserved:int,settled:int,refunded:int,pending:int}
     */
    public static function state(int $taskId): array
    {
        $sum = function (string $type) use ($taskId): int {
            return (int)Db::name('peiyin_ledger')
                ->where('task_id', $taskId)->where('type', $type)->sum('characters');
        };
        $reserved = $sum('reserve');
        $settled  = $sum('settle');
        $refunded = $sum('refund');

        return [
            'reserved' => $reserved,
            'settled'  => $settled,
            'refunded' => $refunded,
            // 既没结算也没返还的预占，说明处置尚未落账
            'pending'  => max(0, $reserved - $settled - $refunded),
        ];
    }
}
