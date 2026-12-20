<template>
    <div class="page--settings">
        <div class="page-head">
            <div class="page-title">合成设置</div>
            <div class="page-title-desc">保存后对新提交的任务生效。</div>
        </div>

        <div class="panel-card">
            <div class="card-title">基础限制</div>
            <el-form :model="form" class="set-form" label-width="130px" @submit.prevent>
                <el-form-item label="单次最大字符数">
                    <el-input-number v-model="form.maxChars" :min="50" :max="20000" :step="100" />
                </el-form-item>
                <el-form-item label="并发任务上限">
                    <el-input-number v-model="form.maxRunning" :min="1" :max="10" />
                    <div class="block-help">每个用户同时进行中的任务数，超出的提交会被直接拒绝。</div>
                </el-form-item>
            </el-form>
        </div>

        <div class="panel-card">
            <div class="card-title">参数默认值与可调范围</div>
            <el-form :model="form" class="set-form" label-width="130px" @submit.prevent>
                <template v-for="k in KEYS" :key="k">
                    <el-form-item :label="LABELS[k]">
                        <div class="param-row">
                            <el-switch v-model="form.limits[k].enabled" />
                            <span class="row-label">允许调节</span>
                            <el-input-number v-model="form.defaults[k]" :min="form.limits[k].min" :max="form.limits[k].max" :step="form.limits[k].step" size="small" />
                            <span class="row-label">默认</span>
                        </div>
                        <div class="param-row">
                            <el-input-number v-model="form.limits[k].min" :min="hard[k].min" :max="hard[k].max" :step="hard[k].step" size="small" />
                            <span class="row-label">到</span>
                            <el-input-number v-model="form.limits[k].max" :min="hard[k].min" :max="hard[k].max" :step="hard[k].step" size="small" />
                            <span class="row-label">步长</span>
                            <el-input-number v-model="form.limits[k].step" :min="0.1" :max="hard[k].max - hard[k].min" :step="0.1" size="small" />
                        </div>
                        <div class="block-help">不能超出供应商允许的 {{ hard[k].min }} 到 {{ hard[k].max }}；音色自身不支持时以音色为准。</div>
                    </el-form-item>
                </template>
                <el-form-item>
                    <div class="form-actions">
                        <el-button type="primary" :loading="saving" @click="save">保存设置</el-button>
                    </div>
                </el-form-item>
            </el-form>
        </div>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const KEYS = ['speed', 'volume', 'pitch'] as const
const LABELS: Record<string, string> = { speed: '语速', volume: '音量', pitch: '音调' }
const hard = reactive<any>({
    speed: { min: 0.5, max: 2.0, step: 0.1 },
    volume: { min: 0.5, max: 2.0, step: 0.1 },
    pitch: { min: -12, max: 12, step: 1 },
})

const saving = ref(false)
const form = reactive<any>({
    maxChars: 2000,
    maxRunning: 1,
    defaults: { speed: 1, volume: 1, pitch: 0 },
    limits: {
        speed: { enabled: true, min: 0.5, max: 2.0, step: 0.1 },
        volume: { enabled: true, min: 0.5, max: 2.0, step: 0.1 },
        pitch: { enabled: true, min: -12, max: 12, step: 1 },
    },
})

const load = async () => {
    const res: any = await get('/admin/peiyin.SynthSetting/index')
    const s = res.data?.settings || {}
    if (s.maxChars) form.maxChars = s.maxChars
    if (s.maxRunning) form.maxRunning = s.maxRunning
    for (const k of KEYS) {
        if (s.defaults?.[k] !== undefined) form.defaults[k] = Number(s.defaults[k])
        if (s.limits?.[k]) Object.assign(form.limits[k], s.limits[k])
    }
}
const save = async () => {
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.SynthSetting/save', {
            maxChars: form.maxChars,
            maxRunning: form.maxRunning,
            defaults: form.defaults,
            limits: form.limits,
        })
        ElMessage.success(res?.msg || '已保存')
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
.param-row { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
.row-label { color: var(--el-text-color-secondary); font-size: 13px; }
</style>
