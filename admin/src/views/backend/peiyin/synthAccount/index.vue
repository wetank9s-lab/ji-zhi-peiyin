<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">合成账号</div>
            <div class="page-title-desc">凭据留空表示保持原值。</div>
        </div>

        <div class="list-bar">
            <el-button type="primary" @click="open()">新增账号</el-button>
            <el-button @click="load">刷新</el-button>
            <span class="bar-hint">共 {{ rows.length }} 个</span>
        </div>

        <el-table :data="rows" border size="small" empty-text="暂无合成账号">
            <el-table-column prop="name" label="内部名称" min-width="150" />
            <el-table-column prop="owner" label="账号归属" min-width="110" />
            <el-table-column prop="app_note" label="应用备注" min-width="130">
                <template #default="{ row }"><span class="one-line">{{ row.app_note || '—' }}</span></template>
            </el-table-column>
            <el-table-column prop="provider_label" label="供应商" width="130" />
            <el-table-column label="凭据" width="150">
                <template #default="{ row }">
                    <span v-if="row.credential === '已配置'">{{ row.credential_mask }}</span>
                    <el-tag v-else type="info" size="small">未配置</el-tag>
                </template>
            </el-table-column>
            <el-table-column prop="key_version" label="版本" width="70" />
            <el-table-column prop="voice_count" label="关联音色" width="90" />
            <el-table-column label="状态" width="90">
                <template #default="{ row }">
                    <el-tag :type="row.status === 1 ? 'success' : 'info'" size="small">{{ row.status === 1 ? '启用' : '停用' }}</el-tag>
                </template>
            </el-table-column>
            <el-table-column label="操作" width="90" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" @click="open(row)">编辑</el-button>
                </template>
            </el-table-column>
        </el-table>

        <el-dialog v-model="dialog" :title="form.id ? '编辑账号' : '新增账号'" width="680px" @closed="reset">
            <el-form :model="form" label-width="110px" class="set-form">
                <el-form-item label="内部名称">
                    <el-input v-model="form.name" class="field" maxlength="60" placeholder="如 豆包语音 · 主账号" />
                </el-form-item>
                <el-form-item label="账号归属">
                    <el-input v-model="form.owner" class="field" maxlength="60" placeholder="如 极致配音" />
                </el-form-item>
                <el-form-item label="应用备注">
                    <el-input v-model="form.app_note" class="field" maxlength="120" placeholder="如 控制台应用名 / 用途" />
                </el-form-item>
                <el-form-item label="供应商">
                    <el-radio-group v-model="form.provider">
                        <el-radio v-for="p in providers" :key="p.code" :value="p.code" :disabled="!p.open">
                            {{ p.label }}<span v-if="!p.open" class="inline-hint">未开放</span>
                        </el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="端点">
                    <el-input :model-value="endpointText" class="field" disabled />
                    <div class="block-help">端点由供应商固定。</div>
                </el-form-item>
                <el-form-item label="凭据">
                    <el-input
                        v-model="form.credential"
                        class="field"
                        type="password"
                        show-password
                        maxlength="200"
                        :placeholder="form.id ? '已配置，留空保持原值' : 'API Key'"
                    />
                </el-form-item>
                <el-form-item label="资源关联">
                    <el-input v-model="form.resource_hint" class="field" maxlength="200" placeholder="如 seed-icl-2.0 / 复刻版本说明" />
                </el-form-item>
                <el-form-item label="启用">
                    <el-switch v-model="form.status" :active-value="1" :inactive-value="0" />
                    <span v-if="form.id && form.status === 0 && voiceCount > 0" class="inline-hint">仍有 {{ voiceCount }} 个音色关联，先改关联再停用</span>
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="dialog = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="save">保存</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const rows = ref<any[]>([])
const providers = ref<any[]>([])
const dialog = ref(false)
const saving = ref(false)
const voiceCount = ref(0)

const empty = () => ({ id: 0, name: '', owner: '', app_note: '', provider: 'doubao_v3', credential: '', resource_hint: '', status: 1 })
const form = reactive<any>(empty())

const ENDPOINTS: Record<string, string> = {
    doubao_v3: 'https://openspeech.bytedance.com/api/v3/tts/unidirectional/sse',
    volcano: '',
}
const endpointText = computed(() => ENDPOINTS[form.provider] || '由供应商决定')

const load = async () => {
    const res: any = await get('/admin/peiyin.SynthAccount/index')
    rows.value = res.data?.list || []
    providers.value = res.data?.providers || []
}
const reset = () => { Object.assign(form, empty()); voiceCount.value = 0 }
const open = (row?: any) => {
    reset()
    if (row) {
        Object.assign(form, { ...row, credential: '' })
        voiceCount.value = row.voice_count || 0
    }
    dialog.value = true
}
const save = async () => {
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.SynthAccount/save', { ...form })
        ElMessage.success(res?.msg || '已保存')
        dialog.value = false
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

onMounted(load)
</script>

<style scoped>
.list-bar { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; }
.bar-hint { color: var(--el-text-color-secondary); font-size: 13px; }
.inline-hint { margin-left: 8px; color: var(--el-text-color-secondary); font-size: 13px; }
</style>
