<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">作品保存提示</div>
            <div class="page-title-desc">
                用户端「我的作品」页顶部那条提示。这里改的是**说法**，不是保存期限——真实期限由系统配置决定，后台任何入口都改不了。
            </div>
        </div>

        <el-alert type="warning" :closable="false" show-icon class="truth-bar">
            <template #title>
                当前系统真实保存期限：<strong>{{ cfg.retentionDays }} 天</strong>（由配置文件决定，与本页文案无关）
            </template>
            <div class="truth-note">
                文案里的 <code>{{ cfg.placeholder }}</code> 会自动替换成上面的真实天数。如果文案里手写了别的天数，用户看到的就会和实际不符——请优先使用占位符。
            </div>
        </el-alert>

        <el-form :model="cfg" label-width="110px" class="set-form card">
            <el-form-item label="显示提示">
                <el-switch v-model="cfg.enabled" />
                <div class="block-help">关闭后用户端整块不渲染，不留空白占位。</div>
            </el-form-item>

            <el-form-item label="提示文案">
                <el-input
                    v-model="cfg.text"
                    type="textarea"
                    :rows="3"
                    :maxlength="cfg.maxLength"
                    show-word-limit
                    placeholder="作品保存 {retention_days} 天，请及时下载；播放、下载不消耗字符。"
                />
                <div class="ph-bar">
                    <el-button size="small" @click="insertPlaceholder">插入 {{ cfg.placeholder }}</el-button>
                    <el-button size="small" @click="cfg.text = cfg.defaultText">恢复默认文案</el-button>
                    <span class="bar-hint">建议保留占位符，让天数始终跟着真实配置走</span>
                </div>
            </el-form-item>

            <el-form-item label="提示图标">
                <el-select v-model="cfg.icon" style="width: 180px">
                    <el-option v-for="i in cfg.icons" :key="i.value" :label="i.label" :value="i.value" />
                </el-select>
                <div class="block-help">图标只存名称，用户端用内置图形渲染；选错会回落成时钟图标，不会空白。</div>
            </el-form-item>

            <el-form-item label="用户看到的样子">
                <div class="live-preview">
                    <span class="pv-icon">{{ iconLabel }}</span>
                    <span class="pv-text">{{ previewText }}</span>
                </div>
                <div class="block-help">这是按当前输入实时渲染的结果，与用户端同一套替换规则。</div>
            </el-form-item>

            <el-form-item>
                <el-button type="primary" :loading="saving" @click="save">保存</el-button>
                <el-button @click="load">还原</el-button>
            </el-form-item>
        </el-form>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

defineOptions({ name: 'peiyin/worksNotice' })

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const saving = ref(false)
const cfg = reactive<any>({
    enabled: true,
    text: '',
    icon: 'clock-3',
    retentionDays: 30,
    placeholder: '{retention_days}',
    defaultText: '',
    maxLength: 120,
    icons: [] as any[],
})

const iconLabel = computed(() => {
    const hit = (cfg.icons || []).find((i: any) => i.value === cfg.icon)
    return hit ? hit.label : '时钟'
})

// 与后端 WorksNotice::render 完全一致的替换：只替换占位符，不做其它处理
const previewText = computed(() =>
    String(cfg.text || '').split(cfg.placeholder).join(String(cfg.retentionDays))
)

const load = async () => {
    const res: any = await get('/admin/peiyin.WorksNotice/index')
    const d = res.data || {}
    Object.assign(cfg, {
        enabled: !!d.enabled,
        text: d.text || '',
        icon: d.icon || 'clock-3',
        retentionDays: Number(d.retentionDays || 30),
        placeholder: d.placeholder || '{retention_days}',
        defaultText: d.defaultText || '',
        maxLength: Number(d.maxLength || 120),
        icons: d.icons || [],
    })
}

const insertPlaceholder = () => {
    // 追加到末尾而不是光标处：textarea 的光标位置在 Element Plus 里拿不到可靠值，
    // 猜测反而会把字插到用户没预期的地方。末尾追加是明确、可撤销的行为。
    cfg.text = String(cfg.text || '').replace(/\s*$/, '') + ' ' + cfg.placeholder
}

const save = async () => {
    if (!String(cfg.text || '').trim()) {
        ElMessage.error('提示文案不能为空；如需隐藏请关闭「显示提示」')
        return
    }
    saving.value = true
    try {
        await post('/admin/peiyin.WorksNotice/save', {
            enabled: cfg.enabled, text: cfg.text, icon: cfg.icon,
        })
        ElMessage.success('已保存')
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
.truth-bar {
    margin-bottom: 16px;
}
.truth-note {
    margin-top: 4px;
    font-size: 12px;
    line-height: 1.6;
    color: var(--el-text-color-secondary);
}
.truth-note code {
    padding: 1px 5px;
    border-radius: 4px;
    background: var(--el-fill-color);
}
.card {
    max-width: 760px;
}
.ph-bar {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 8px;
    flex-wrap: wrap;
}
.live-preview {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    width: 100%;
    padding: 12px 14px;
    border-radius: 10px;
    background: var(--el-fill-color-light);
    font-size: 13px;
    line-height: 1.6;
}
.pv-icon {
    flex: 0 0 auto;
    font-size: 12px;
    color: var(--el-text-color-secondary);
}
.pv-text {
    color: var(--el-text-color-primary);
    white-space: pre-wrap;
    word-break: break-word;
}
</style>
