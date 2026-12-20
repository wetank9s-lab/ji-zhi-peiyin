<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">生成记录</div>
            
        </div>

        <el-form inline class="filter-bar">
            <el-form-item label="手机号">
                <el-input v-model="q.mobile" style="width: 140px" maxlength="11" placeholder="可选" />
            </el-form-item>
            <el-form-item label="状态">
                <el-select v-model="q.status" style="width: 120px" clearable placeholder="全部">
                    <el-option label="等待生成" value="queued" />
                    <el-option label="生成中" value="running" />
                    <el-option label="成功" value="succeeded" />
                    <el-option label="失败" value="failed" />
                    <el-option label="待核查" value="uncertain" />
                </el-select>
            </el-form-item>
            <el-form-item label="音色">
                <el-select v-model="q.voice_id" style="width: 140px" clearable placeholder="全部">
                    <el-option v-for="v in voices" :key="v.code" :label="v.name" :value="v.code" />
                </el-select>
            </el-form-item>
            <el-form-item label="账号">
                <el-select v-model="q.account_id" style="width: 150px" clearable placeholder="全部">
                    <el-option v-for="a in accounts" :key="a.id" :label="a.name" :value="a.id" />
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

        <el-table :data="rows" border size="small" empty-text="暂无生成记录">
            <el-table-column prop="id" label="任务" width="80" />
            <el-table-column label="用户" width="90">
                <template #default="{ row }">#{{ row.user_id }}</template>
            </el-table-column>
            <el-table-column label="音色" min-width="120">
                <template #default="{ row }"><span class="one-line">{{ row.voice_name }}</span></template>
            </el-table-column>
            <el-table-column prop="characters" label="字符数" width="90" />
            <el-table-column label="状态" width="100">
                <template #default="{ row }">
                    <el-tag :type="statusType(row.status)" size="small">{{ statusText(row.status) }}</el-tag>
                </template>
            </el-table-column>
            <el-table-column label="扣量/返还" width="120">
                <template #default="{ row }">
                    <span v-if="row.used">{{ row.used }}</span>
                    <span v-else class="muted">0</span>
                    <span v-if="row.refunded" class="refund">／退 {{ row.refunded }}</span>
                </template>
            </el-table-column>
            <el-table-column label="耗时" width="100">
                <template #default="{ row }">
                    {{ row.duration_ms === null ? '—' : (row.duration_ms / 1000).toFixed(1) + ' 秒' }}
                </template>
            </el-table-column>
            <el-table-column label="提交时间" width="170">
                <template #default="{ row }"><span class="one-line">{{ row.created_at }}</span></template>
            </el-table-column>
            <el-table-column label="操作" width="100" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" @click="detail(row)">查看详情</el-button>
                </template>
            </el-table-column>
        </el-table>

        <div class="pager">
            <el-pagination
                layout="total, prev, pager, next"
                :total="total"
                :page-size="pageSize"
                :current-page="page"
                @current-change="turn"
            />
        </div>

        <el-drawer v-model="drawer" title="任务详情" size="480px" class="gen-detail-drawer">
            <template v-if="cur.id">
                <el-descriptions :column="1" border size="small">
                    <el-descriptions-item label="任务">#{{ cur.id }}</el-descriptions-item>
                    <el-descriptions-item label="状态">{{ statusText(cur.status) }}</el-descriptions-item>
                    <el-descriptions-item label="字符数">{{ cur.characters }}</el-descriptions-item>
                    <el-descriptions-item label="供应商用量">
                        {{ cur.usage_characters === null || cur.usage_characters === 0 ? '未返回' : cur.usage_characters }}
                    </el-descriptions-item>
                    <el-descriptions-item label="请求标识">{{ cur.provider_request_id || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="错误码">{{ cur.error_code || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="错误信息">{{ cur.error_message || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="尝试次数">{{ cur.attempts }}</el-descriptions-item>
                    <el-descriptions-item label="提交">{{ cur.created_at }}</el-descriptions-item>
                    <el-descriptions-item label="开始">{{ cur.started_at || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="结束">{{ cur.finished_at || '—' }}</el-descriptions-item>
                </el-descriptions>

                <div class="drawer-title">提交时的配置</div>
                <el-descriptions :column="1" border size="small">
                    <el-descriptions-item label="音色">{{ cur.voice_snapshot?.name }}（{{ cur.voice_snapshot?.code }}）</el-descriptions-item>
                    <el-descriptions-item label="speaker">{{ cur.voice_snapshot?.speaker }}</el-descriptions-item>
                    <el-descriptions-item label="resource">{{ cur.voice_snapshot?.resource_id }}</el-descriptions-item>
                    <el-descriptions-item label="账号版本">#{{ cur.config_snapshot?.account_id }} / v{{ cur.config_snapshot?.account_version }}</el-descriptions-item>
                    <el-descriptions-item label="参数">
                        语速 {{ cur.config_snapshot?.params?.speed }}，音量 {{ cur.config_snapshot?.params?.volume }}，音调 {{ cur.config_snapshot?.params?.pitch }}
                    </el-descriptions-item>
                </el-descriptions>
            </template>
        </el-drawer>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })

const rows = ref<any[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = 20
const drawer = ref(false)
const cur = reactive<any>({})
const voices = ref<any[]>([])
const accounts = ref<any[]>([])

const q = reactive<any>({ mobile: '', status: '', voice_id: '', account_id: '', from: '', to: '' })

const STATUS: Record<string, string> = { queued: '等待生成', running: '生成中', succeeded: '成功', failed: '失败', uncertain: '待核查' }
const statusText = (s: string) => STATUS[s] || s
const statusType = (s: string) =>
    s === 'succeeded' ? 'success' : s === 'failed' ? 'danger' : s === 'uncertain' ? 'warning' : 'info'

const load = async () => {
    const res: any = await get('/admin/peiyin.GenerationRecord/index', { page: page.value, limit: pageSize, ...q })
    rows.value = res.data?.list || []
    total.value = res.data?.total || 0
}
const search = () => { page.value = 1; load() }
const reset = () => {
    Object.assign(q, { mobile: '', status: '', voice_id: '', account_id: '', from: '', to: '' })
    search()
}
const turn = (p: number) => { page.value = p; load() }
const detail = async (row: any) => {
    const res: any = await get('/admin/peiyin.GenerationRecord/detail', { id: row.id })
    Object.assign(cur, res.data || {})
    drawer.value = true
}

onMounted(async () => {
    await load()
    try {
        const v: any = await get('/admin/peiyin.Voice/index')
        voices.value = v.data?.list || []
        const a: any = await get('/admin/peiyin.SynthAccount/index')
        accounts.value = a.data?.list || []
    } catch { /* 下拉失败不影响列表 */ }
})
</script>

<style scoped>
.filter-bar { margin-bottom: 8px; }
.sep { margin: 0 6px; color: var(--el-text-color-secondary); }
.muted { color: var(--el-text-color-secondary); }
.refund { color: var(--el-color-warning); }
.pager { margin-top: 16px; display: flex; justify-content: flex-end; }
.drawer-title { font-size: 16px; font-weight: 600; margin: 20px 0 10px; }
</style>
