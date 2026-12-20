<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">会员活动</div>
            <el-button type="primary" @click="openForm()">新建活动</el-button>
        </div>

        <el-alert
            class="tip"
            type="info"
            :closable="false"
            title="同一时间只支持一个启用或预约中的活动；不做叠加、优惠券、满减。"
        />

        <el-table :data="rows" border size="small" empty-text="暂无活动">
            <el-table-column prop="name" label="活动名称" min-width="150" />
            <el-table-column label="折扣" width="90">
                <template #default="{ row }">{{ fmtDiscount(row.discount) }}</template>
            </el-table-column>
            <el-table-column label="适用套餐" min-width="160">
                <template #default="{ row }">
                    {{ row.scope === 'all' ? '全部在售套餐' : planNames(row.plan_ids_arr) }}
                </template>
            </el-table-column>
            <el-table-column label="活动时间" min-width="230">
                <template #default="{ row }">
                    <span>{{ fmtTime(row.starts_at, '立即') }}</span>
                    <span class="sep">→</span>
                    <span>{{ fmtTime(row.ends_at, '手动结束') }}</span>
                </template>
            </el-table-column>
            <el-table-column label="状态" width="100">
                <template #default="{ row }">
                    <el-tag :type="tagType(row.phase)" size="small">{{ row.phase_label }}</el-tag>
                </template>
            </el-table-column>
            <el-table-column label="操作" width="140">
                <template #default="{ row }">
                    <el-button link type="primary" @click="openForm(row)">编辑</el-button>
                    <el-button link :type="isOn(row) ? 'warning' : 'success'" @click="toggle(row)">
                        {{ isOn(row) ? '停用' : '启用' }}
                    </el-button>
                </template>
            </el-table-column>
        </el-table>

        <el-dialog v-model="formVisible" :title="form.id ? '编辑活动' : '新建活动'" width="720px" destroy-on-close>
            <el-form label-width="110px">
                <el-form-item label="活动名称">
                    <el-input v-model="form.name" maxlength="50" placeholder="如：新用户首购5折（仅作文案展示）" />
                </el-form-item>
                <el-form-item label="折扣">
                    <el-input v-model.number="form.discount" style="width: 120px" />
                    <span class="hint">填写 5，表示按原价的 50% 计算。</span>
                </el-form-item>
                <el-form-item label="活动时间">
                    <el-date-picker v-model="form.starts_at" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="开始（留空=立即）" style="width: 210px" />
                    <span class="sep">→</span>
                    <el-date-picker v-model="form.ends_at" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="结束（留空=手动结束）" style="width: 210px" />
                </el-form-item>
                <el-form-item label="适用套餐">
                    <el-radio-group v-model="form.scope">
                        <el-radio value="all">全部在售套餐（含以后新增的）</el-radio>
                        <el-radio value="plans">指定套餐</el-radio>
                    </el-radio-group>
                    <el-select v-if="form.scope === 'plans'" v-model="form.plan_ids" multiple style="width: 100%; margin-top: 8px" placeholder="选择套餐">
                        <el-option v-for="p in plans" :key="p.id" :label="p.name" :value="p.id" />
                    </el-select>
                </el-form-item>
                <el-form-item label="适用用户">
                    <el-select v-model="form.audience" style="width: 240px">
                        <el-option label="首次付费用户" value="first_paid" />
                    </el-select>
                </el-form-item>
                <el-form-item label="价格预览">
                    <table class="preview">
                        <thead><tr><th>套餐</th><th>原价</th><th>优惠价</th><th>优惠金额</th><th>适用</th></tr></thead>
                        <tbody>
                            <tr v-for="p in previewRows" :key="p.planId">
                                <td>{{ p.planName }}</td>
                                <td>¥{{ yuan(p.listFen) }}</td>
                                <td><b>¥{{ yuan(p.amountFen) }}</b></td>
                                <td>{{ p.discountFen ? '-¥' + yuan(p.discountFen) : '—' }}</td>
                                <td>{{ p.covered ? '是' : '否' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </el-form-item>
                <el-form-item label="启用">
                    <el-switch v-model="form.enabledBool" />
                    <span class="hint">同一时间只能有一个启用或预约中的活动。</span>
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="formVisible = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="save">保存</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const rows = ref<any[]>([])
const plans = ref<any[]>([])
const formVisible = ref(false)
const saving = ref(false)
const previewRows = ref<any[]>([])
const form = reactive<any>({
    id: 0, name: '', discount: 5, scope: 'all', plan_ids: [], audience: 'first_paid',
    starts_at: '', ends_at: '', enabledBool: true,
})

const yuan = (fen: number) => (Number(fen || 0) / 100).toFixed(2)
const fmtDiscount = (d: number) => `${Number(d)} 折`
// 只显示到分钟：秒对运营没有意义，还会把列撑宽
const fmtTime = (v: string | null, empty: string) => (v ? String(v).slice(0, 16) : empty)
const planNames = (ids: number[]) => (ids?.length ? ids.map((i) => plans.value.find((p) => p.id === i)?.name || `#${i}`).join('、') : '—')
const isOn = (row: any) => Number(row.enabled) === 1
const tagType = (phase: string) => ({ running: 'success', not_started: 'warning', ended: 'info', disabled: 'danger' } as any)[phase] || 'info'

const load = async () => {
    const res: any = await get('/admin/peiyin.Campaign/index')
    rows.value = res.data?.list || []
    plans.value = res.data?.plans || []
}
const refreshPreview = async () => {
    const res: any = await post('/admin/peiyin.Campaign/preview', {
        discount: form.discount, scope: form.scope, plan_ids: form.plan_ids,
        audience: form.audience, starts_at: form.starts_at, ends_at: form.ends_at,
    })
    previewRows.value = res.data?.plans || []
}
// 防抖：打开弹窗与实际改动会连续触发，合并成一次请求，避免同参请求被自动取消
let previewTimer: number | undefined
const schedulePreview = () => {
    window.clearTimeout(previewTimer)
    previewTimer = window.setTimeout(refreshPreview, 250)
}
watch(() => [form.discount, form.scope, form.plan_ids, form.starts_at, form.ends_at], schedulePreview)

const openForm = (row?: any) => {
    Object.assign(form, row ? {
        id: row.id, name: row.name, discount: Number(row.discount), scope: row.scope,
        plan_ids: row.plan_ids_arr || [], audience: row.audience,
        starts_at: row.starts_at || '', ends_at: row.ends_at || '', enabledBool: Number(row.enabled) === 1,
    } : { id: 0, name: '', discount: 5, scope: 'all', plan_ids: [], audience: 'first_paid', starts_at: '', ends_at: '', enabledBool: true })
    formVisible.value = true
    schedulePreview()
}

const save = async () => {
    saving.value = true
    try {
        await post('/admin/peiyin.Campaign/save', {
            id: form.id, name: form.name, discount: form.discount, scope: form.scope,
            plan_ids: form.plan_ids, audience: form.audience,
            starts_at: form.starts_at, ends_at: form.ends_at, enabled: form.enabledBool ? 1 : 0,
        })
        ElMessage.success('已保存')
        formVisible.value = false
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

const toggle = async (row: any) => {
    try {
        await post('/admin/peiyin.Campaign/toggle', { id: row.id, enabled: isOn(row) ? 0 : 1 })
        ElMessage.success(isOn(row) ? '已停用' : '已启用')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    }
}

onMounted(load)
</script>

<style scoped>
.tip { margin-bottom: 10px; }
.sep { margin: 0 6px; color: var(--el-text-color-secondary); }
.hint { margin-left: 8px; color: var(--el-text-color-secondary); font-size: 12px; }
.preview { width: 100%; border-collapse: collapse; font-size: 13px; }
.preview th, .preview td { border: 1px solid var(--el-border-color-lighter); padding: 6px 8px; text-align: left; }
.preview th { background: var(--el-fill-color-lighter); font-weight: 500; }
</style>
