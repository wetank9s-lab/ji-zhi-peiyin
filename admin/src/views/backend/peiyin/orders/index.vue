<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">订单管理</div>
        </div>

        <el-form inline class="filter-bar">
            <el-form-item label="订单号">
                <el-input v-model="q.order_no" style="width: 180px" placeholder="可选" />
            </el-form-item>
            <el-form-item label="手机号">
                <el-input v-model="q.mobile" style="width: 140px" maxlength="11" placeholder="可选" />
            </el-form-item>
            <el-form-item label="状态">
                <el-select v-model="q.status" style="width: 130px" clearable placeholder="全部">
                    <el-option label="待支付" value="pending" />
                    <el-option label="已支付" value="paid" />
                    <el-option label="已关闭" value="closed" />
                    <el-option label="退款处理中" value="refunding" />
                    <el-option label="已退款" value="refunded" />
                </el-select>
            </el-form-item>
            <el-form-item label="权益">
                <el-select v-model="q.grant_status" style="width: 120px" clearable placeholder="全部">
                    <el-option label="已发放" value="issued" />
                    <el-option label="发放失败" value="failed" />
                    <el-option label="未发放" value="none" />
                </el-select>
            </el-form-item>
            <el-form-item label="时间">
                <el-date-picker v-model="q.from" type="date" value-format="YYYY-MM-DD" placeholder="起" style="width: 130px" />
                <span class="sep">-</span>
                <el-date-picker v-model="q.to" type="date" value-format="YYYY-MM-DD" placeholder="止" style="width: 130px" />
            </el-form-item>
            <el-form-item>
                <el-button type="primary" @click="search">查询</el-button>
                <el-button @click="reset">重置</el-button>
            </el-form-item>
        </el-form>

        <el-table :data="rows" border size="small" empty-text="暂无订单">
            <el-table-column prop="order_no" label="订单号" width="200" />
            <el-table-column prop="mobile" label="手机号" width="120" />
            <el-table-column prop="plan_name" label="套餐" min-width="110" />
            <el-table-column label="原价/优惠/应付" width="170">
                <template #default="{ row }">
                    <span class="muted">¥{{ yuan(row.list_fen) }}</span>
                    <span v-if="row.discount_fen"> -{{ yuan(row.discount_fen) }}</span>
                    <b> ¥{{ yuan(row.amount_fen) }}</b>
                </template>
            </el-table-column>
            <el-table-column label="首购" width="70">
                <template #default="{ row }">
                    <el-tag v-if="row.first_purchase" size="small" type="success">是</el-tag>
                    <span v-else class="muted">否</span>
                </template>
            </el-table-column>
            <el-table-column label="支付" width="90">
                <template #default="{ row }">
                    <el-tag :type="row.pay_status === 'paid' ? 'success' : 'info'" size="small">
                        {{ row.pay_status === 'paid' ? '已支付' : '未支付' }}
                    </el-tag>
                </template>
            </el-table-column>
            <el-table-column label="权益" width="100">
                <template #default="{ row }">
                    <el-tag :type="row.grant_status === 'issued' ? 'success' : (row.grant_status === 'failed' ? 'danger' : 'info')" size="small">
                        {{ grantText(row.grant_status) }}
                    </el-tag>
                </template>
            </el-table-column>
            <el-table-column prop="paid_at" label="支付时间" width="160" />
            <el-table-column label="操作" width="120" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" @click="openDetail(row)">详情</el-button>
                </template>
            </el-table-column>
        </el-table>

        <el-pagination
            class="pager"
            layout="total, prev, pager, next"
            :total="total"
            :page-size="q.limit"
            :current-page="q.page"
            @current-change="(p: number) => { q.page = p; load(); }"
        />

        <el-drawer v-model="detailVisible" title="订单详情" size="520px">
            <div v-if="detail" class="detail">
                <div class="kv"><span>订单号</span><b>{{ detail.order.order_no }}</b></div>
                <div class="kv"><span>用户</span><b>{{ detail.order.mobile }}（#{{ detail.order.user_id }}）</b></div>
                <div class="kv"><span>套餐</span><b>{{ detail.order.plan_name }} · {{ detail.order.months }} 个月</b></div>
                <div class="kv"><span>原价 / 优惠 / 应付</span><b>¥{{ yuan(detail.order.list_fen) }} / -¥{{ yuan(detail.order.discount_fen) }} / ¥{{ yuan(detail.order.amount_fen) }}</b></div>
                <div class="kv"><span>首购价</span><b>{{ detail.order.first_purchase ? '是' : '否' }}{{ detail.order.promotion_label ? '（' + detail.order.promotion_label + '）' : '' }}</b></div>
                <div class="kv"><span>支付状态</span><b>{{ detail.order.pay_status }} · 实收 ¥{{ yuan(detail.order.paid_fen) }}</b></div>
                <div class="kv"><span>支付渠道/单号</span><b>{{ detail.order.channel || '—' }} / {{ detail.order.channel_trade_no || '—' }}</b></div>
                <div class="kv"><span>下单 / 支付时间</span><b>{{ detail.order.created_at }} / {{ detail.order.paid_at || '—' }}</b></div>
                <div class="kv"><span>权益状态</span><b>{{ grantText(detail.order.grant_status) }}</b></div>
                <div v-if="detail.grant" class="kv"><span>权益批次</span><b>#{{ detail.grant.id }} {{ detail.grant.characters }} 字符 · {{ detail.grant.starts_at }} → {{ detail.grant.expires_at }}</b></div>
                <div v-if="detail.subscription" class="kv"><span>订阅</span><b>#{{ detail.subscription.id }} · {{ detail.subscription.periods }} 期 · 起算 {{ detail.subscription.anchor_at }}</b></div>
                <div v-if="detail.order.flags" class="kv"><span>异常标记</span><b class="danger">{{ detail.order.flags }}</b></div>
                <div v-if="detail.order.remark" class="kv"><span>备注</span><b>{{ detail.order.remark }}</b></div>

                <el-button
                    v-if="detail.order.pay_status === 'paid' && detail.order.grant_status === 'failed'"
                    type="primary"
                    :loading="regranting"
                    @click="regrant"
                >
                    幂等补发权益
                </el-button>
            </div>
        </el-drawer>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const q = reactive<any>({ order_no: '', mobile: '', status: '', grant_status: '', from: '', to: '', page: 1, limit: 20 })
const rows = ref<any[]>([])
const total = ref(0)
const detailVisible = ref(false)
const detail = ref<any>(null)
const regranting = ref(false)

const yuan = (fen: number) => (Number(fen || 0) / 100).toFixed(2)
const grantText = (s: string) => ({ issued: '已发放', failed: '发放失败', none: '未发放' } as any)[s] || s

const load = async () => {
    const res: any = await get('/admin/peiyin.Orders/index', q)
    rows.value = res.data?.list || []
    total.value = res.data?.total || 0
}
const search = () => { q.page = 1; load() }
const reset = () => { Object.assign(q, { order_no: '', mobile: '', status: '', grant_status: '', from: '', to: '', page: 1 }); load() }

const openDetail = async (row: any) => {
    const res: any = await get('/admin/peiyin.Orders/detail', { order_no: row.order_no })
    detail.value = res.data
    detailVisible.value = true
}

const regrant = async () => {
    if (!detail.value) return
    regranting.value = true
    try {
        const res: any = await post('/admin/peiyin.Orders/regrant', { order_no: detail.value.order.order_no })
        ElMessage.success(res.msg || '已处理')
        await openDetail({ order_no: detail.value.order.order_no })
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '补发失败')
    } finally {
        regranting.value = false
    }
}

onMounted(load)
</script>

<style scoped>
.filter-bar { margin-bottom: 8px; }
.sep { margin: 0 6px; color: var(--el-text-color-secondary); }
.one-line { display: inline-block; max-width: 180px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.muted { color: var(--el-text-color-secondary); }
.danger { color: var(--el-color-danger); }
.pager { margin-top: 12px; justify-content: flex-end; }
.detail { display: flex; flex-direction: column; gap: 10px; }
.kv { display: flex; gap: 12px; font-size: 13px; line-height: 1.6; }
.kv > span { flex: 0 0 120px; color: var(--el-text-color-secondary); }
.kv > b { flex: 1; font-weight: 500; }
</style>
