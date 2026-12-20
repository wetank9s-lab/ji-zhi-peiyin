<?php

namespace app\admin\controller\peiyin;

use app\common\controller\Backend;
use think\facade\Db;

/**
 * 正式套餐
 *
 * GET  peiyin/plan/index    列表（含草稿/下架）
 * GET  peiyin/plan/read     单条详情（编辑回填用，含全部字段）
 * POST peiyin/plan/save     新增/编辑（id 定位；标识创建后不可改）
 * POST peiyin/plan/status   0下架 / 1上架 / 2草稿
 * POST peiyin/plan/delete   仅草稿且无引用时可删
 *
 * 状态：0=下架，1=上架，2=草稿。
 * 修改套餐只影响后续发放；已发权益用发放时的快照。
 */
class Plan extends Backend
{
    private const STATUS = [0 => '下架', 1 => '上架', 2 => '草稿'];

    public function index(): void
    {
        $list = Db::name('peiyin_plan')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        foreach ($list as &$row) {
            $row['subscribers']  = Db::name('peiyin_subscription')->where('plan_id', $row['id'])->count();
            $row['grant_count']  = Db::name('peiyin_grant')->where('source', 'plan')->where('source_id', $row['id'])->count();
            $row['status_text']  = self::STATUS[(int)$row['status']] ?? '未知';
            $row['price_yuan']   = number_format($row['price_fen'] / 100, 2, '.', '');
            $row['can_delete']   = (int)$row['status'] === 2 && $row['subscribers'] === 0 && $row['grant_count'] === 0;
        }

        $this->success('', ['list' => $list]);
    }

    /** 编辑回填：从服务端读全部字段 */
    public function read(): void
    {
        $id = (int)$this->request->get('id', 0);
        if ($id <= 0) {
            $this->error('参数错误');
        }

        $plan = Db::name('peiyin_plan')->where('id', $id)->find();
        if (!$plan) {
            $this->error('套餐不存在');
        }

        $plan['price_yuan'] = number_format($plan['price_fen'] / 100, 2, '.', '');

        $this->success('', $plan);
    }

    public function save(): void
    {
        $id          = (int)$this->request->post('id', 0);
        $name        = trim((string)$this->request->post('name', ''));
        $priceYuan   = (string)$this->request->post('price_yuan', '0');
        $months      = (int)$this->request->post('months', 0);
        $chars       = (int)$this->request->post('characters_per_period', 0);
        $description = trim((string)$this->request->post('description', ''));
        $sort        = (int)$this->request->post('sort', 0);
        $status      = (int)$this->request->post('status', 2);
        // 折扣已统一到「会员活动」（peiyin_campaign），套餐不再保存首购折扣：
        // 两个旧字段只保留写死的中性值，避免历史数据被重新当成折扣参与报价。
        $promoLabel  = '';
        $promoRate   = '1';

        // ---- 校验 ----
        if ($name === '' || mb_strlen($name) > 50) {
            $this->error('套餐名称必填，且不超过 50 字');
        }
        // 先校验格式（最多两位小数），再按字符串转分；不做静默四舍五入
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $priceYuan)) {
            $this->error('售价格式不正确：只允许数字，最多两位小数');
        }
        [$yuanInt, $yuanDec] = array_pad(explode('.', $priceYuan, 2), 2, '');
        $priceFen = (int)$yuanInt * 100 + (int)str_pad($yuanDec, 2, '0');
        if ($priceFen < 0) {
            $this->error('售价不能为负');
        }
        if ($months < 1 || $months > 120) {
            $this->error('会员月数需在 1 到 120 之间');
        }
        if ($chars < 1 || $chars > 100000000) {
            $this->error('每月发放字符数需大于 0');
        }
        if (mb_strlen($description) > 200) {
            $this->error('展示说明不能超过 200 字');
        }
        if (!array_key_exists($status, self::STATUS)) {
            $this->error('状态不合法');
        }
        $promoRateVal = 1.0;
        // 上架必须收费；免费体验走体验配置
        if ($status === 1 && $priceFen <= 0) {
            $this->error('上架的正式套餐售价必须大于 0；免费体验请使用体验配置');
        }

        $now = date('Y-m-d H:i:s');

        if ($id > 0) {
            $exists = Db::name('peiyin_plan')->where('id', $id)->find();
            if (!$exists) {
                $this->error('套餐不存在');
            }
            // 标识创建后不可修改：这里只更新业务字段，不读也不写 code
            Db::name('peiyin_plan')->where('id', $id)->update([
                'name'                  => $name,
                'months'                => $months,
                'price_fen'             => $priceFen,
                'characters_per_period' => $chars,
                'description'           => $description,
                'promotion_label'       => $promoLabel,
                'promotion_rate'        => $promoRateVal,
                'sort'                  => $sort,
                'status'                => $status,
                'updated_at'            => $now,
            ]);

            $this->success(__('Operation successful'), ['id' => $id, 'code' => $exists['code'], 'price_fen' => $priceFen]);
        }

        // 新增：标识自动生成，不接受前端传入
        $code = self::generateCode();

        $newId = Db::name('peiyin_plan')->insertGetId([
            'code'                  => $code,
            'name'                  => $name,
            'months'                => $months,
            'price_fen'             => $priceFen,
            'characters_per_period' => $chars,
            'description'           => $description,
            'promotion_label'       => $promoLabel,
            'promotion_rate'        => $promoRateVal,
            'sort'                  => $sort,
            'status'                => $status,
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);

        $this->success(__('Operation successful'), ['id' => $newId, 'code' => $code]);
    }

    public function status(): void
    {
        $id     = (int)$this->request->post('id', 0);
        $status = (int)$this->request->post('status', 0);

        if (!array_key_exists($status, self::STATUS)) {
            $this->error('状态不合法');
        }

        $plan = Db::name('peiyin_plan')->where('id', $id)->find();
        if (!$plan) {
            $this->error('套餐不存在');
        }
        if ($status === 1 && (int)$plan['price_fen'] <= 0) {
            $this->error('售价为 0 的套餐不能上架');
        }

        Db::name('peiyin_plan')->where('id', $id)->update(['status' => $status, 'updated_at' => date('Y-m-d H:i:s')]);

        $this->success(__('Operation successful'), ['id' => $id, 'status' => $status]);
    }

    /** 只有「草稿且无任何引用」的套餐允许删除；其余只能下架/归档 */
    public function delete(): void
    {
        $id = (int)$this->request->post('id', 0);

        $plan = Db::name('peiyin_plan')->where('id', $id)->find();
        if (!$plan) {
            $this->error('套餐不存在');
        }
        if ((int)$plan['status'] !== 2) {
            $this->error('只有草稿状态的套餐可以删除；已上架或下架的请改为下架保留');
        }

        $subs   = Db::name('peiyin_subscription')->where('plan_id', $id)->count();
        $grants = Db::name('peiyin_grant')->where('source', 'plan')->where('source_id', $id)->count();
        if ($subs > 0 || $grants > 0) {
            $this->error('该套餐已有订阅或发放记录，不能删除，请改为下架');
        }

        Db::name('peiyin_plan')->where('id', $id)->delete();

        $this->success(__('Operation successful'));
    }

    /** 生成不可猜测、不可读懂的标识，创建后不再变更 */
    private static function generateCode(): string
    {
        do {
            $code = 'p' . strtolower(bin2hex(random_bytes(4)));
        } while (Db::name('peiyin_plan')->where('code', $code)->find());

        return $code;
    }
}
