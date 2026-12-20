<template>
    <div class="grant-actions">
        <el-dialog v-model="visible" :title="title" width="820px" append-to-body destroy-on-close>
            <div class="grant-summary">
                <div class="gs-item">
                    <div class="gs-label">用户</div>
                    <div class="gs-value">{{ user.nickname || '—' }} <span class="gs-sub">#{{ user.id }}</span></div>
                </div>
                <div class="gs-item">
                    <div class="gs-label">手机号</div>
                    <div class="gs-value tabular">{{ maskedMobile }}</div>
                </div>
                <div class="gs-item">
                    <div class="gs-label">可用字符</div>
                    <div class="gs-value tabular">{{ remaining }}</div>
                </div>
            </div>

            <el-tabs v-model="tab">
                <el-tab-pane label="额度批次" name="grants">
                    <el-table :data="detail.grants || []" border size="small" empty-text="暂无额度批次">
                        <el-table-column prop="source" label="来源" width="90" />
                        <el-table-column prop="characters" label="发放" width="90" />
                        <el-table-column prop="remaining" label="剩余" width="90" />
                        <el-table-column prop="starts_at" label="生效" width="160" />
                        <el-table-column prop="expires_at" label="到期" width="160" />
                        <el-table-column prop="state" label="状态" width="90" />
                    </el-table>
                </el-tab-pane>
                <el-tab-pane label="会员订阅" name="subs">
                    <el-table :data="detail.subscriptions || []" border size="small" empty-text="暂无订阅">
                        <el-table-column prop="plan_name" label="套餐" width="120" />
                        <el-table-column prop="periods" label="期数" width="80" />
                        <el-table-column prop="anchor_at" label="起算" width="160" />
                        <el-table-column prop="status" label="状态" width="90" />
                        <el-table-column prop="created_at" label="创建时间" width="160" />
                    </el-table>
                </el-tab-pane>
                <el-tab-pane label="额度流水" name="ledger">
                    <el-table :data="detail.ledger || []" border size="small" empty-text="暂无流水">
                        <el-table-column prop="type" label="类型" width="90" />
                        <el-table-column prop="characters" label="字符" width="90" />
                        <el-table-column prop="task_id" label="任务" width="90" />
                        <el-table-column prop="created_at" label="时间" width="170" />
                    </el-table>
                </el-tab-pane>
                <el-tab-pane label="发放会员" name="issue">
                    <el-form label-width="100px" label-position="right" class="comp-form">
                        <el-form-item label="套餐">
                            <el-select v-model="issueForm.plan_id" placeholder="选择上架套餐" class="comp-field">
                                <el-option v-for="p in plans" :key="p.id" :label="p.name + '（' + p.price_yuan + ' 元）'" :value="p.id" />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="原因">
                            <el-input v-model="issueForm.reason" maxlength="100" placeholder="必填，会记入操作日志" class="comp-field" />
                        </el-form-item>
                        <el-form-item label="发放预览">
                            <div v-if="preview" class="preview-box">
                                <div class="pv-row"><span class="pv-k">当前会员</span><span class="pv-v">{{ preview.current.levelLabel }}<template v-if="preview.current.planName"> · {{ preview.current.planName }}</template><template v-if="preview.current.endsAt"> · 有效期至 {{ shortDate(preview.current.endsAt) }}</template></span></div>
                                <div class="pv-row"><span class="pv-k">生效方式</span><span class="pv-v pv-strong">{{ preview.modeLabel }}</span></div>
                                <div class="pv-row"><span class="pv-k">发放后套餐</span><span class="pv-v">{{ preview.plan.name }} · {{ preview.plan.months }} 个月 · 每月 {{ preview.plan.charactersPerPeriod.toLocaleString() }} 字符</span></div>
                                <div class="pv-row"><span class="pv-k">生效与到期</span><span class="pv-v">{{ shortDate(preview.startsAt) }} 起，到 {{ shortDate(preview.endsAt) }} 止</span></div>
                                <div class="pv-row"><span class="pv-k">本期额度</span><span class="pv-v">{{ preview.period.available.toLocaleString() }} 字符<template v-if="preview.period.changed">（原 {{ preview.current.periodAvailable.toLocaleString() }} 字符）</template></span></div>
                                <div class="pv-row"><span class="pv-k">下次刷新</span><span class="pv-v">{{ preview.nextRefreshAt ? shortDate(preview.nextRefreshAt) : '没有下一期' }}</span></div>
                                <div v-if="preview.trial.remaining > 0" class="pv-row"><span class="pv-k">原体验</span><span class="pv-v">剩余 {{ preview.trial.remaining.toLocaleString() }} 字符，{{ preview.trial.handling }}</span></div>
                            </div>
                            <div v-else class="preview-box preview-empty">选择套餐后显示发放结果预览</div>
                        </el-form-item>
                        <el-form-item class="comp-actions">
                            <el-button @click="visible = false">取消</el-button>
                            <el-button type="primary" :loading="saving" @click="submitIssue">确认发放</el-button>
                        </el-form-item>
                    </el-form>
                </el-tab-pane>
                <el-tab-pane label="额度补偿" name="compensate">
                    <el-form label-width="100px" label-position="right" class="comp-form">
                        <el-form-item label="字符数">
                            <el-input-number v-model="compForm.characters" :min="1" :max="1000000" :step="100" class="comp-field" />
                        </el-form-item>
                        <el-form-item label="有效天数">
                            <el-input-number v-model="compForm.days" :min="1" :max="365" class="comp-field" />
                        </el-form-item>
                        <el-form-item label="原因">
                            <el-input v-model="compForm.reason" maxlength="100" placeholder="必填，会记入操作日志" class="comp-field" />
                        </el-form-item>
                        <el-form-item class="comp-actions">
                            <el-button @click="visible = false">取消</el-button>
                            <el-button type="primary" :loading="saving" @click="submitCompensate">确认补偿</el-button>
                        </el-form-item>
                    </el-form>
                </el-tab-pane>
            </el-tabs>


        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

const props = defineProps<{ renderRow: any }>()

const visible = ref(false)
const saving = ref(false)
const tab = ref<'grants' | 'subs' | 'ledger' | 'issue' | 'compensate'>('grants')
const user = reactive<any>({ id: 0, nickname: '', mobile: '' })
const detail = reactive<any>({ grants: [], subscriptions: [], ledger: [] })
const plans = ref<any[]>([])
const remaining = ref('—')
const issueForm = reactive<any>({ plan_id: null, reason: '' })
const preview = ref<any>(null)
const previewPlanId = ref<number | null>(null)
const compForm = reactive<any>({ characters: 1000, days: 7, reason: '' })

const title = computed(() => '用户权益')
const maskedMobile = computed(() => {
    const m = String(user.mobile || '')
    return m.length === 11 ? m.slice(0, 3) + '****' + m.slice(-4) : (m || '—')
})

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const shortDate = (iso: string | null | undefined) => (iso ? String(iso).slice(0, 10).replace(/-/g, '.') : '—')

/** 选中套餐后拉取预览：与服务端同一套规则，提交时带指纹复查 */
const loadPreview = async () => {
    if (!issueForm.plan_id) { preview.value = null; previewPlanId.value = null; return }
    try {
        const res: any = await get('/admin/peiyin.Grant/preview', { user_id: user.id, plan_id: issueForm.plan_id })
        preview.value = res.data || null
        previewPlanId.value = issueForm.plan_id
    } catch (e: any) {
        preview.value = null
        previewPlanId.value = null
        ElMessage.error(e?.message || '读取发放预览失败')
    }
}
watch(() => issueForm.plan_id, loadPreview)

const loadDetail = async () => {
    const res: any = await get('/admin/peiyin.Grant/query', { user_id: user.id })
    const d = res.data || {}
    Object.assign(detail, {
        grants: d.grants || [],
        subscriptions: d.subscriptions || [],
        ledger: d.ledger || [],
    })
    remaining.value = String(d.remaining ?? 0)
}
const loadPlans = async () => {
    const res: any = await get('/admin/peiyin.Plan/index')
    plans.value = (res.data?.list || []).filter((p: any) => p.status === 1)
}

const open = async (which: 'grants' | 'issue') => {
    const row = props.renderRow || {}
    user.id = Number(row.id || 0)
    user.nickname = row.nickname || row.username || ''
    user.mobile = row.mobile || ''
    tab.value = which === 'grants' ? 'grants' : 'issue'
    visible.value = true
    try {
        await Promise.all([loadDetail(), loadPlans()])
    } catch (e: any) {
        ElMessage.error(e?.message || '读取权益失败')
    }
}

const submitIssue = async () => {
    if (!issueForm.plan_id) { ElMessage.error('请选择套餐'); return }
    if (!issueForm.reason.trim()) { ElMessage.error('发放必须填写原因'); return }
    if (!preview.value) { ElMessage.error('请先查看发放预览'); await loadPreview(); return }
    saving.value = true
    try {
        await post('/admin/peiyin.Grant/issue', {
            user_id: user.id,
            plan_id: issueForm.plan_id,
            reason: issueForm.reason,
            fingerprint: preview.value.fingerprint,
        })
        ElMessage.success('已发放')
        issueForm.reason = ''
        preview.value = null
        await loadDetail()
    } catch (e: any) {
        ElMessage.error(e?.message || '发放失败')
        // 状态变化导致预览失效：重新拉一次预览，让运营看到最新结果再决定
        await loadPreview()
    } finally {
        saving.value = false
    }
}
const submitCompensate = async () => {
    if (!compForm.reason.trim()) { ElMessage.error('补偿必须填写原因'); return }
    saving.value = true
    try {
        await post('/admin/peiyin.Grant/compensate', { user_id: user.id, characters: compForm.characters, days: compForm.days, reason: compForm.reason })
        ElMessage.success('已补偿')
        compForm.reason = ''
        await loadDetail()
    } catch (e: any) {
        ElMessage.error(e?.message || '补偿失败')
    } finally {
        saving.value = false
    }
}
defineExpose({ open })
</script>

<style scoped>
.grant-summary {
    display: flex;
    gap: 32px;
    padding: 4px 0 12px;
    margin-bottom: 4px;
    border-bottom: 1px solid var(--el-border-color-lighter);
}
.gs-label {
    font-size: 13px;
    color: var(--el-text-color-secondary);
    margin-bottom: 4px;
}
.gs-value {
    font-size: 14px;
    font-weight: 600;
}
.gs-sub {
    font-weight: 400;
    color: var(--el-text-color-secondary);
}
.comp-form :deep(.el-form-item) {
    margin-bottom: 20px;
}
.comp-field {
    width: 360px;
    max-width: 100%;
}
.comp-actions :deep(.el-form-item__content) {
    gap: 12px;
}
.hint {
    margin-left: 10px;
    color: var(--el-text-color-secondary);
    font-size: 12px;
}
.preview-box {
    width: 520px;
    max-width: 100%;
    background: var(--el-fill-color-lighter);
    border-radius: 10px;
    padding: 12px 14px;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.preview-empty {
    color: var(--el-text-color-secondary);
    font-size: 13px;
}
.pv-row {
    display: flex;
    gap: 12px;
    font-size: 13px;
    line-height: 1.6;
}
.pv-k {
    flex: 0 0 84px;
    color: var(--el-text-color-secondary);
}
.pv-v {
    flex: 1;
    color: var(--el-text-color-primary);
}
.pv-strong {
    font-weight: 600;
}
</style>
