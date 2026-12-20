<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">发送记录</div>
        </div>

        <div class="list-bar">
            <el-button @click="load">刷新</el-button>
            <span class="bar-hint">共 {{ total }} 条</span>
        </div>

        <el-table :data="rows" border size="small" empty-text="暂无发送记录">
            <el-table-column label="时间" width="170">
                <template #default="{ row }">
                    <span class="one-line">{{ row.sent_at || row.created_at || '—' }}</span>
                </template>
            </el-table-column>
            <el-table-column prop="mobile" label="手机号" width="140" />
            <el-table-column label="用途" width="110">
                <template #default="{ row }">{{ sceneText(row.scene) }}</template>
            </el-table-column>
            <el-table-column label="平台结果" min-width="160">
                <template #default="{ row }">
                    <el-tag :type="row.accepted ? 'success' : 'info'" size="small">
                        {{ row.accepted ? '已受理（0）' : (row.result_code || '未受理') }}
                    </el-tag>
                </template>
            </el-table-column>
            <el-table-column label="收件确认" min-width="170">
                <template #default="{ row }">
                    <el-tag :type="row.delivered ? 'success' : 'info'" size="small">{{ row.delivered ? '已确认' : '未确认' }}</el-tag>
                    <span v-if="row.delivered" class="cell-sub one-line">{{ row.delivery_confirmed_at }}</span>
                </template>
            </el-table-column>
            <el-table-column label="签名核验" min-width="150">
                <template #default="{ row }">
                    <el-tag :type="sigType(row.sig_status)" size="small">{{ sigText(row.sig_status) }}</el-tag>
                </template>
            </el-table-column>
            <el-table-column label="操作" width="110" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" @click="openDetail(row)">查看详情</el-button>
                </template>
            </el-table-column>
        </el-table>

        <el-drawer v-model="drawer" title="发送详情" size="480px" class="sms-detail-drawer">
            <template v-if="current.id">
                <el-descriptions :column="1" border size="small">
                    <el-descriptions-item label="记录编号">#{{ current.id }}</el-descriptions-item>
                    <el-descriptions-item label="手机号">{{ current.mobile }}</el-descriptions-item>
                    <el-descriptions-item label="用途">{{ sceneText(current.scene) }}</el-descriptions-item>
                    <el-descriptions-item label="创建时间">{{ current.created_at || '—' }}</el-descriptions-item>
                </el-descriptions>

                <div class="drawer-title">平台结果</div>
                <el-descriptions :column="1" border size="small">
                    <el-descriptions-item label="受理时间">{{ current.sent_at || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="结果码">{{ current.result_code || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="结果说明">
                        <span class="wrap-text">{{ current.result_msg || '—' }}</span>
                    </el-descriptions-item>
                </el-descriptions>

                <div class="drawer-title">收件确认</div>
                <el-descriptions :column="1" border size="small">
                    <el-descriptions-item label="确认状态">
                        <el-tag :type="current.delivered ? 'success' : 'info'" size="small">{{ current.delivered ? '已确认' : '未确认' }}</el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item label="确认时间">{{ current.delivery_confirmed_at || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="确认人">{{ current.delivery_operator || '—' }}</el-descriptions-item>
                    <el-descriptions-item label="确认备注">
                        <span class="wrap-text">{{ current.delivery_note || '—' }}</span>
                    </el-descriptions-item>
                </el-descriptions>

                <div class="drawer-title">签名核验</div>
                <el-descriptions :column="1" border size="small">
                    <el-descriptions-item label="核验结论">
                        <el-tag :type="sigType(current.sig_status)" size="small">{{ sigText(current.sig_status) }}</el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item label="核验说明">
                        <span class="wrap-text">{{ current.signature_note || '—' }}</span>
                    </el-descriptions-item>
                </el-descriptions>

                <div class="drawer-actions">
                    <el-button type="primary" plain @click="openVerdict">登记签名核验</el-button>
                </div>
            </template>
        </el-drawer>

        <el-dialog v-model="dialog" title="登记签名核验结论" width="560px">
            <el-form label-width="90px">
                <el-form-item label="记录">#{{ current.id }} · {{ current.mobile }}</el-form-item>
                <el-form-item label="结论">
                    <el-radio-group v-model="verdict.status">
                        <el-radio value="mismatch">与提交不一致</el-radio>
                        <el-radio value="match">一致</el-radio>
                        <el-radio value="unverified">无法判断</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="说明">
                    <el-input v-model="verdict.note" type="textarea" :rows="3" maxlength="200" show-word-limit
                        placeholder="填写实收签名与提交的差异" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="dialog = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="saveVerdict">保存</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const rows = ref<any[]>([])
const total = ref(0)
const drawer = ref(false)
const dialog = ref(false)
const saving = ref(false)
const current = reactive<any>({ id: 0, mobile: '' })
const verdict = reactive({ status: 'mismatch', note: '' })

// 用途同时存在于登录验证码与本地通道测试，列表里一律显示中文
const SCENE_TEXT: Record<string, string> = { login: '登录验证码', test: '通道测试' }
const sceneText = (s: string) => SCENE_TEXT[s] || s || '—'
const sigText = (s: string) => (s === 'match' ? '签名一致' : s === 'mismatch' ? '签名待确认' : '未核验')
const sigType = (s: string) => (s === 'match' ? 'success' : s === 'mismatch' ? 'danger' : 'warning')

const load = async () => {
    const res: any = await get('/admin/peiyin.SmsRecords/index', { page: 1, limit: 50 })
    rows.value = res.data?.list || []
    total.value = res.data?.total ?? rows.value.length
}
const openDetail = (row: any) => {
    Object.assign(current, row)
    drawer.value = true
}
const openVerdict = () => {
    verdict.status = current.sig_status === 'unverified' ? 'mismatch' : current.sig_status
    verdict.note = current.signature_note || ''
    dialog.value = true
}
const saveVerdict = async () => {
    if (!verdict.note.trim()) { ElMessage.error('请填写核验说明'); return }
    saving.value = true
    try {
        await post('/admin/peiyin.SmsRecords/signature', { id: current.id, status: verdict.status, note: verdict.note })
        ElMessage.success('已记录')
        dialog.value = false
        await load()
        // 刷新后把详情抽屉里的结论换成最新值
        const fresh = rows.value.find((r: any) => r.id === current.id)
        if (fresh) Object.assign(current, fresh)
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}
onMounted(load)
</script>

<style>
/* 抽屉被 teleport 到 body，scoped 样式够不到，这里单独约束标签不换行 */
.sms-detail-drawer .el-descriptions__label {
    white-space: nowrap;
}
</style>

<style scoped>
.list-bar {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
}
.bar-hint {
    color: var(--el-text-color-secondary);
    font-size: 13px;
}
.cell-sub {
    display: block;
    margin-top: 2px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
}
.drawer-title {
    font-size: 16px;
    font-weight: 600;
    margin: 20px 0 10px;
}
.drawer-actions {
    margin-top: 20px;
}
.wrap-text {
    white-space: pre-wrap;
    word-break: break-all;
}

</style>
