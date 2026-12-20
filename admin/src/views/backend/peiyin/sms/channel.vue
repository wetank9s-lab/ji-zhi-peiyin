<template>
    <div class="page--settings">
        <div class="page-head">
            <div class="page-title">短信通道</div>
            <div class="page-title-desc">凭据留空表示保持原值。</div>
        </div>

        <!-- 一、连接配置 -->
        <div class="panel-card">
            <div class="card-title">连接配置</div>
            <el-form :model="form" class="set-form" label-width="110px" @submit.prevent>
                <el-form-item label="通道开关">
                    <el-switch v-model="form.enabled" />
                </el-form-item>
                <el-form-item label="账号">
                    <el-input v-model="form.account" class="field" maxlength="64" placeholder="短信宝账号" />
                </el-form-item>
                <el-form-item>
                    <template #label>
                        <span class="label-help">
                            凭据类型
                            <el-tooltip placement="top" content="填 API Key 或登录密码，两者之一即可。">
                                <el-icon class="help-icon"><el-icon-QuestionFilled /></el-icon>
                            </el-tooltip>
                        </span>
                    </template>
                    <el-radio-group v-model="form.credential_type">
                        <el-radio value="api_key">API Key</el-radio>
                        <el-radio value="password">登录密码</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="凭据">
                    <el-input
                        v-model="form.credential"
                        class="field"
                        type="password"
                        show-password
                        maxlength="128"
                        :placeholder="status.credential_set ? '已填写，留空保持原值' : '未填写'"
                    />
                </el-form-item>
                <el-form-item>
                    <template #label>
                        <span class="label-help">
                            短信签名
                            <el-tooltip placement="top" content="短信开头展示的名称，需与平台报备一致。">
                                <el-icon class="help-icon"><el-icon-QuestionFilled /></el-icon>
                            </el-tooltip>
                        </span>
                    </template>
                    <el-input v-model="form.signature" class="field" maxlength="14" placeholder="【示例签名】" />
                </el-form-item>
                <el-form-item label="产品ID">
                    <el-input v-model="form.product_id" class="field" maxlength="20" placeholder="可不填" />
                </el-form-item>
                <el-form-item>
                    <div class="form-actions">
                        <el-button type="primary" :loading="saving" @click="save">保存配置</el-button>
                        <el-button @click="load">刷新状态</el-button>
                    </div>
                </el-form-item>
            </el-form>
        </div>

        <!-- 二、短信内容预览 -->
        <div class="panel-card">
            <div class="card-title">短信内容预览</div>
            <pre class="body-preview">{{ preview || '—' }}</pre>
        </div>

        <!-- 三、通道状态 -->
        <div class="panel-card">
            <div class="card-title">通道状态</div>
            <el-descriptions :column="2" border size="small">
                <el-descriptions-item label="配置">
                    <el-tag :type="status.configured ? 'success' : 'info'">{{ status.configured ? '已填写' : '未填写' }}</el-tag>
                    <span class="inline-hint">不代表可用</span>
                </el-descriptions-item>
                <el-descriptions-item label="最近平台返回">{{ status.last_result || '—' }}</el-descriptions-item>
                <el-descriptions-item label="最近发送时间">{{ status.last_result_at || '—' }}</el-descriptions-item>
                <el-descriptions-item label="平台受理次数">{{ status.accept_count }}</el-descriptions-item>
                <el-descriptions-item label="模板报备">
                    <el-tag :type="status.template_status === 'reported' ? 'success' : status.template_status === 'unreported' ? 'warning' : 'info'">
                        {{ status.template_status === 'reported' ? '已报备' : status.template_status === 'unreported' ? '未报备' : '未记录' }}
                    </el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="收件确认">
                    <el-tag v-if="status.delivery_confirmed_at" type="success" size="small">已确认</el-tag>
                    <el-tag v-else type="info" size="small">未确认</el-tag>
                    <span v-if="status.delivery_confirmed_at" class="inline-hint">{{ status.delivery_confirmed_at }}</span>
                </el-descriptions-item>
            </el-descriptions>

            <div class="status-actions">
                <el-button size="small" @click="setTemplateStatus('reported')">标记已报备</el-button>
                <el-button size="small" @click="setTemplateStatus('unreported')">标记未报备</el-button>
                <el-button size="small" type="success" plain @click="confirmReceived">记录「已收到」</el-button>
            </div>
            <div class="block-help">签名核验在「发送记录」登记。</div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const saving = ref(false)
const preview = ref('')
const form = reactive({ account: '', credential_type: 'api_key', credential: '', signature: '', product_id: '', enabled: true })
const status = reactive<any>({ configured: false, credential_set: false, last_result: '', last_result_at: '', accept_count: 0, template_status: 'unknown', delivery_confirmed_at: '', delivery_record_id: '' })

const load = async () => {
    const res: any = await get('/admin/peiyin.SmsChannel/index')
    const c = res.data?.config || {}
    Object.assign(form, {
        account: c.account || '', credential_type: c.credential_type || 'api_key', credential: '',
        signature: c.signature || '', product_id: c.product_id || '', enabled: !!c.enabled,
    })
    preview.value = res.data?.preview || ''
    Object.assign(status, res.data?.status || {}, { configured: !!c.configured, credential_set: !!c.credential_set })
}
const save = async () => {
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.SmsChannel/save', {
            account: form.account, credential_type: form.credential_type, credential: form.credential,
            signature: form.signature, product_id: form.product_id, enabled: form.enabled ? 1 : 0,
        })
        ElMessage.success(res?.msg || '已保存')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}
const setTemplateStatus = async (s: string) => {
    await post('/admin/peiyin.SmsChannel/templateStatus', { status: s })
    ElMessage.success('已记录')
    await load()
}
const confirmReceived = async () => {
    let note = ''
    try {
        const r: any = await ElMessageBox.prompt('仅在手机确实收到短信后记录。', '记录收件确认', {
            inputPlaceholder: '如：已收到，内容完整',
            inputValidator: (v: string) => (v && v.trim().length >= 2 ? true : '请填写备注'),
        })
        note = (r?.value || '').trim()
    } catch { return }
    try {
        const res: any = await post('/admin/peiyin.SmsChannel/confirmDelivery', { note })
        ElMessage.success(res?.msg || '已记录收件确认')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '记录失败')
    }
}
onMounted(load)
</script>

<style scoped>
.body-preview {
    white-space: pre-wrap;
    word-break: break-all;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;
    padding: 14px;
    margin: 0;
    font-family: inherit;
    font-size: 14px;
    line-height: 24px;
}
.status-actions {
    display: flex;
    gap: 12px;
    margin: 16px 0 8px;
}
.inline-hint {
    margin-left: 8px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
}
.label-help {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.help-icon {
    color: var(--el-text-color-secondary);
    cursor: help;
}
</style>
