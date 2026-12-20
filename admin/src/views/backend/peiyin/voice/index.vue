<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">音色管理</div>
            <div class="page-title-desc">对外 ID 创建后不可修改；下架不影响已有作品下载。</div>
        </div>

        <div class="list-bar">
            <el-button type="primary" @click="open()">新增音色</el-button>
            <el-button @click="load">刷新</el-button>
            <el-button @click="goTags">音色标签</el-button>
            <span class="bar-hint">共 {{ rows.length }} 个，按排序值从大到小</span>
        </div>

        <el-table :data="rows" border size="small" empty-text="暂无音色">
            <el-table-column prop="name" label="名称" min-width="150">
                <template #default="{ row }"><span class="one-line">{{ row.name }}</span></template>
            </el-table-column>
            <el-table-column label="合成账号" min-width="140">
                <template #default="{ row }"><span class="one-line">{{ row.account_name || '未关联' }}</span></template>
            </el-table-column>
            <el-table-column prop="sort" label="排序" width="80" />
            <el-table-column label="状态" width="90">
                <template #default="{ row }">
                    <el-tag :type="row.status === 1 ? 'success' : 'info'" size="small">{{ row.status === 1 ? '上架' : '下架' }}</el-tag>
                </template>
            </el-table-column>
            <el-table-column label="标签" min-width="170">
                <template #default="{ row }">
                    <template v-if="row.tags && row.tags.length">
                        <el-tag
                            v-for="t in row.tags"
                            :key="t.id"
                            size="small"
                            :type="t.status === 1 ? 'success' : 'info'"
                            class="tag-chip"
                        >{{ t.name }}{{ t.status === 1 ? '' : '·停用' }}</el-tag>
                    </template>
                    <span v-else class="muted">未设置（只出现在「全部」）</span>
                </template>
            </el-table-column>
            <el-table-column label="默认" width="80">
                <template #default="{ row }">
                    <el-tag v-if="row.is_default === 1" type="warning" size="small">默认</el-tag>
                    <span v-else class="muted">—</span>
                </template>
            </el-table-column>
            <el-table-column label="验证" width="100">
                <template #default="{ row }">
                    <el-tag :type="row.verify_state === 'validated' ? 'success' : 'info'" size="small">
                        {{ row.verify_state === 'validated' ? '已验证' : '未验证' }}
                    </el-tag>
                </template>
            </el-table-column>
            <el-table-column label="操作" width="130" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" @click="open(row)">编辑</el-button>
                    <el-button link type="primary" @click="showDetail(row)">详情</el-button>
                </template>
            </el-table-column>
        </el-table>

        <el-dialog v-model="dialog" :title="form.id ? '编辑音色' : '新增音色'" width="760px" @closed="reset">
            <el-form :model="form" label-width="110px" class="set-form">
                <el-form-item label="名称">
                    <el-input v-model="form.name" class="field" maxlength="60" />
                </el-form-item>
                <el-form-item label="内部 ID">
                    <el-input v-model="form.code" class="field" maxlength="40" :disabled="!!form.id" placeholder="小写字母、数字、下划线" />
                    <div class="block-help">内部 ID 仅用于系统对接，创建后不可修改；对外识别请用上方名称。</div>
                </el-form-item>

                <el-form-item label="封面">
                    <div class="media-row">
                        <div class="media-box" v-if="form.cover">
                            <img :src="form.cover" class="cover-img" alt="封面预览" />
                        </div>
                        <div class="media-actions">
                            <el-upload
                                :action="uploadUrl"
                                :headers="uploadHeaders"
                                :show-file-list="false"
                                accept="image/png,image/jpeg,image/webp"
                                :before-upload="beforeCover"
                                :on-success="(res:any) => onUploaded(res, 'cover')"
                                :on-error="onUploadError"
                            >
                                <el-button size="small">{{ form.cover ? '替换封面' : '上传封面' }}</el-button>
                            </el-upload>
                            <el-button v-if="form.cover" size="small" link type="danger" @click="form.cover = ''">移除</el-button>
                        </div>
                        <span class="fine">支持 JPG / PNG / WebP，≤ 2MB</span>
                    </div>
                </el-form-item>

                <el-form-item label="简介">
                    <el-input v-model="form.intro" class="field" maxlength="255" />
                </el-form-item>
                <!-- 简介文字颜色：只影响本音色卡片上的简介，不改变卡片底色、名称和标签 -->
                <el-form-item label="简介颜色">
                    <el-color-picker v-model="form.intro_color" :predefine="introPredefine" />
                    <el-input
                        v-model="form.intro_color"
                        class="intro-color-input"
                        placeholder="留空 = 默认色"
                        maxlength="7"
                        clearable
                        @blur="onIntroColorInput"
                    />
                    <el-button link type="primary" class="ml6" @click="form.intro_color = ''">恢复默认</el-button>
                    <div class="block-help">
                        仅当前音色的简介文字变色，不影响其他音色、音色名称与标签。
                        留空时使用默认次级文字色。
                        <span v-if="introColorPreview" class="intro-preview" :style="{ color: introColorPreview }">
                            预览：{{ form.intro || '这句话将显示为当前颜色' }}
                        </span>
                    </div>
                </el-form-item>
                <el-form-item v-if="introColorError" label=" ">
                    <span class="intro-color-error">{{ introColorError }}</span>
                </el-form-item>
                <el-form-item label="标签">
                    <el-select
                        v-model="form.tag_ids"
                        multiple
                        filterable
                        clearable
                        collapse-tags
                        collapse-tags-tooltip
                        placeholder="可多选，如 推荐 + 男声"
                        style="width: 320px"
                    >
                        <el-option
                            v-for="t in tagOptions"
                            :key="t.id"
                            :label="t.status === 1 ? t.name : t.name + '（已停用）'"
                            :value="Number(t.id)"
                            :disabled="t.status !== 1 && !form.tag_ids.includes(Number(t.id))"
                        />
                    </el-select>
                    <el-button link type="primary" class="tag-manage" @click="goTags">管理标签</el-button>
                    <div class="block-help">只影响用户端的筛选与标签展示，不参与上架、验证与合成参数；未选标签仍出现在「全部」。</div>
                    <!-- 选中标签的实际效果：图标与配色都来自标签管理，这里只读取展示，
                         让管理员在保存前就能看到用户端最终长什么样 -->
                    <div v-if="selectedTagPreview.length" class="tag-preview-row">
                        <span
                            v-for="t in selectedTagPreview"
                            :key="t.id"
                            class="tag-preview-pill"
                            :style="{ background: t.bgColor, color: t.textColor }"
                        >
                            <TagIcon :icon-key="t.iconKey" :size="12" />
                            <span>{{ t.name }}</span>
                        </span>
                        <span class="tag-preview-hint">按标签管理里的排序展示</span>
                    </div>
                </el-form-item>

                <el-form-item label="试听音频">
                    <div class="media-col">
                        <div class="media-actions">
                            <el-upload
                                :action="uploadUrl"
                                :headers="uploadHeaders"
                                :show-file-list="false"
                                accept="audio/mpeg,audio/wav,audio/mp4"
                                :before-upload="beforeAudio"
                                :on-success="(res:any) => onUploaded(res, 'sample_url')"
                                :on-error="onUploadError"
                            >
                                <el-button size="small">{{ form.sample_url ? '替换音频' : '上传音频' }}</el-button>
                            </el-upload>
                            <el-button v-if="form.sample_url" size="small" link type="danger" @click="form.sample_url = ''">移除</el-button>
                            <span class="fine">支持 MP3 / WAV / M4A，≤ 5MB</span>
                        </div>
                        <audio v-if="form.sample_url" :src="form.sample_url" controls class="sample-audio" />
                    </div>
                </el-form-item>

                <el-form-item label="排序">
                    <el-input-number v-model="form.sort" :min="0" :max="999" />
                    <span class="inline-hint">数字大的排前面</span>
                </el-form-item>
                <el-form-item label="所属账号">
                    <el-select v-model="form.account_id" class="field" placeholder="选择合成账号">
                        <el-option v-for="a in accounts" :key="a.id" :label="a.name + '（' + a.provider_label + '）'" :value="a.id" />
                    </el-select>
                </el-form-item>
                <el-form-item label="上游音色ID">
                    <el-input v-model="form.speaker" class="field" maxlength="60" placeholder="供应商侧的 Voice ID，如 S_..." />
                </el-form-item>
                <el-form-item label="资源版本">
                    <el-input v-model="form.resource_id" class="field" maxlength="60" placeholder="如 seed-icl-2.0" />
                    <div class="pending-row">
                        <el-switch v-model="form.resource_pending" :active-value="1" :inactive-value="0" />
                        <span class="inline-hint">资源版本待确认</span>
                        <span v-if="form.resource_pending" class="warn-hint">未核实前不能上架、不能标记验证成功、也不能测试</span>
                    </div>
                </el-form-item>
                <el-form-item label="参数能力">
                    <el-checkbox v-model="form.capabilities.speed">语速</el-checkbox>
                    <el-checkbox v-model="form.capabilities.volume">音量</el-checkbox>
                    <el-checkbox v-model="form.capabilities.pitch">音调</el-checkbox>
                </el-form-item>
                <el-form-item label="授权备注">
                    <el-input v-model="form.license_note" class="field" maxlength="255" />
                </el-form-item>
                <el-form-item label="上架">
                    <el-switch v-model="form.status" :active-value="1" :inactive-value="0" :disabled="form.resource_pending === 1" />
                    <span v-if="form.resource_pending === 1" class="warn-hint">资源版本待确认，暂不能上架</span>
                    <span v-else-if="!form.id" class="inline-hint">新增音色默认下架，确认可用后再上架</span>
                </el-form-item>
                <el-form-item v-if="mustPickReplacement" label="替代默认">
                    <el-select v-model="form.replacement_id" class="field" placeholder="下架默认音色前，指定新的默认音色">
                        <el-option v-for="v in replacementCandidates" :key="v.id" :label="v.name" :value="v.id" />
                    </el-select>
                    <div class="block-help">默认音色下架后必须有人接手，否则前台没有默认选中项。</div>
                </el-form-item>
                <el-form-item label="设为默认">
                    <el-switch v-model="form.is_default" :active-value="1" :inactive-value="0" :disabled="!canBeDefault" />
                    <span v-if="!canBeDefault" class="inline-hint">只有已上架且配置完整的音色能设为默认</span>
                </el-form-item>

                <el-form-item label="验证状态">
                    <el-tag :type="form.verify_state === 'validated' ? 'success' : 'info'" size="small">
                        {{ form.verify_state === 'validated' ? '已验证' : '未验证' }}
                    </el-tag>
                    <el-button size="small" style="margin-left: 12px" :loading="testing" :disabled="!form.id || form.resource_pending === 1" @click="testSynth">
                        测试合成
                    </el-button>
                    <div class="block-help">
                        {{ form.verify_note || '测试会真实调用供应商并可能计费，只在点击时执行；换 speaker、资源或账号后需重新测试。' }}
                    </div>
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="dialog = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="save">保存</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="detailVisible" title="音色详情" width="560px">
            <el-descriptions v-if="detailRow" :column="1" border size="small">
                <el-descriptions-item label="展示名">{{ detailRow.name }}</el-descriptions-item>
                <el-descriptions-item label="上游音色ID">{{ detailRow.speaker || '未填写' }}</el-descriptions-item>
                <el-descriptions-item label="资源版本">
                    {{ detailRow.resource_id || '未填写' }}
                    <el-tag v-if="detailRow.resource_pending === 1" type="warning" size="small" style="margin-left: 8px">待确认</el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="合成账号">{{ detailRow.account_name || '未关联' }}</el-descriptions-item>
                <el-descriptions-item label="验证状态">
                    {{ detailRow.verify_state === 'validated' ? '已验证' : '未验证' }}
                    <span v-if="detailRow.verified_at" class="muted"> · {{ detailRow.verified_at }}</span>
                </el-descriptions-item>
                <el-descriptions-item label="验证说明">{{ detailRow.verify_note || '—' }}</el-descriptions-item>
                <el-descriptions-item label="授权备注">{{ detailRow.license_note || '—' }}</el-descriptions-item>
                <el-descriptions-item label="内部 ID">{{ detailRow.code }}</el-descriptions-item>
            </el-descriptions>

            <div v-if="detailRow.latest_probe" class="probe-block">
                <div class="probe-title">最近一次测试音频</div>
                <audio :src="detailRow.latest_probe.url" controls class="sample-audio" />
                <div class="probe-actions">
                    <el-button size="small" :disabled="detailRow.latest_probe.used_as_sample === 1" @click="useProbeAsSample">
                        {{ detailRow.latest_probe.used_as_sample === 1 ? '已用作试听' : '用作该音色试听' }}
                    </el-button>
                    <span class="fine">{{ detailRow.latest_probe.created_at }}</span>
                </div>
            </div>
            <template #footer>
                <el-button @click="detailVisible = false">关闭</el-button>
            </template>
        </el-dialog>

    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'
import router from '/@/router'
import { adminUploadUrl } from '/@/api/common'
import { useAdminInfo } from '/@/stores/adminInfo'
import { toStoragePath } from '/@/utils/media'
import TagIcon from '/@/components/TagIcon.vue'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const adminInfo = useAdminInfo()
const uploadUrl = adminUploadUrl
const uploadHeaders = computed(() => ({ batoken: adminInfo.token }))

const rows = ref<any[]>([])
const accounts = ref<any[]>([])
const dialog = ref(false)
const saving = ref(false)
const testing = ref(false)
const detailVisible = ref(false)
const detailRow = ref<any>(null)

const empty = () => ({
    id: 0, code: '', name: '', cover: '', intro: '', tag_ids: [] as number[], sample_url: '', sort: 0,
    status: 0, is_default: 0, account_id: 0, provider: 'doubao_v3', speaker: '', resource_id: '',
    model: '', license_note: '', verify_state: 'pending', verify_note: '', resource_pending: 0,
    capabilities: { speed: true, volume: true, pitch: true },
    replacement_id: 0,
    originDefault: 0,
    // 简介文字色：空串 = 用默认次级文字色（与用户端一致）
    intro_color: '',
})
const form = reactive<any>(empty())
const tagOptions = ref<any[]>([])
const loadTags = async () => {
    const res: any = await get('/admin/peiyin.VoiceTag/index')
    tagOptions.value = res.data?.list || []
}

/* ---------------- 简介颜色 + 标签效果预览 ---------------- */
const introColorError = ref('')

/** 颜色选择器预置色：一组在白卡片上可读的深色，避免选到浅色导致看不清简介 */
const introPredefine = [
    '#8A8578', '#555B55', '#805800', '#355A91', '#286847',
    '#654B91', '#8B4162', '#24251D', '#6B7280', '#A16207',
]

/**
 * 预览用的简介色。
 * 空值 -> 默认色（用户端的实际默认是 #8A8578）；
 * 非法值 -> 也用默认色，避免后台预览崩掉/显示成浏览器默认黑。
 */
const introColorPreview = computed(() => {
    const v = String(form.intro_color || '').trim()
    if (!/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(v)) return '#8A8578'
    return v.toUpperCase()
})

/** HEX 校验：只接受 #RGB / #RRGGBB，空串合法（=默认色） */
function onIntroColorInput() {
    let v = String(form.intro_color || '').trim()
    if (v === '') {
        introColorError.value = ''
        return
    }
    if (v[0] !== '#') v = '#' + v
    if (!/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(v)) {
        introColorError.value = '简介颜色格式不正确，请填写 #RRGGBB（留空则用默认色）'
        return
    }
    introColorError.value = ''
    form.intro_color = v.toUpperCase()
}

/**
 * 已选标签的实际效果（含图标与配色）。
 * 后端 adminList 已带出 icon_key / bg_color / text_color，直接读即可，
 * 不在后台另算一套默认值，保证与用户端一致。
 */
const selectedTagPreview = computed(() => {
    const ids: number[] = Array.isArray(form.tag_ids) ? form.tag_ids : []
    // 顺序按 tagOptions 的顺序（后端已按 sort desc 排好），不是按勾选顺序
    return tagOptions.value
        .filter((t: any) => ids.includes(Number(t.id)))
        .map((t: any) => ({
            id: t.id,
            name: t.name,
            iconKey: t.icon_key || '',
            bgColor: t.bg_color || '#F5F6F5',
            textColor: t.text_color || '#555B55',
        }))
})
// 标签在独立页面维护；这里只提供入口，权限与后台登录一致
const goTags = () => router.push('/admin/peiyin/voiceTag')
const load = async () => {
    const res: any = await get('/admin/peiyin.Voice/index')
    rows.value = res.data?.list || []
}
const loadOptions = async () => {
    const res: any = await get('/admin/peiyin.Voice/options')
    accounts.value = res.data?.accounts || []
}

const reset = () => { Object.assign(form, empty()) }
const showDetail = (row: any) => { detailRow.value = row; detailVisible.value = true }

// 只有管理员点了这个按钮，才把测试音频换成正式试听
const useProbeAsSample = async () => {
    const probe = detailRow.value?.latest_probe
    if (!probe) return
    try {
        await ElMessageBox.confirm('将用这次测试音频替换该音色的试听素材，确认？', '用作试听', { type: 'warning' })
    } catch { return }
    try {
        const res: any = await post('/admin/peiyin.Voice/useSample', { probe_id: probe.id })
        ElMessage.success(res?.msg || '已替换')
        await load()
        const fresh = rows.value.find((v) => v.id === detailRow.value.id)
        if (fresh) detailRow.value = fresh
    } catch (e: any) {
        ElMessage.error(e?.message || '替换失败')
    }
}

const open = (row?: any) => {
    reset()
    if (row) {
        Object.assign(form, {
            ...row,
            // 回显用关联 id；停用标签同样带出来（下拉里标「已停用」，允许移除）
            tag_ids: Array.isArray(row.tag_ids) ? row.tag_ids.map((n: any) => Number(n)) : [],
            capabilities: { ...row.capabilities },
            // 简介颜色：后端可能返回 null/undefined，统一成空串（空 = 走默认次级文字色）
            intro_color: row.intro_color || '',
            replacement_id: 0,
            originDefault: row.is_default,
        })
    }
    introColorError.value = ''
    dialog.value = true
}

const mustPickReplacement = computed(() => !!form.id && form.originDefault === 1 && form.status === 0)
const replacementCandidates = computed(() =>
    rows.value.filter((v) => v.id !== form.id && v.status === 1 && v.available)
)
const canBeDefault = computed(() =>
    form.status === 1 && !!form.speaker && !!form.resource_id && !!form.account_id && form.verify_state === 'validated'
)

// 上传：只接受常见图片/音频，超出大小直接拦下
const beforeCover = (file: File) => {
    const okType = ['image/png', 'image/jpeg', 'image/webp'].includes(file.type)
    if (!okType) { ElMessage.error('封面只支持 JPG / PNG / WebP'); return false }
    if (file.size > 2 * 1024 * 1024) { ElMessage.error('封面不能超过 2MB'); return false }
    return true
}
const beforeAudio = (file: File) => {
    const okType = ['audio/mpeg', 'audio/wav', 'audio/x-wav', 'audio/mp4'].includes(file.type)
    if (!okType) { ElMessage.error('试听只支持 MP3 / WAV / M4A'); return false }
    if (file.size > 5 * 1024 * 1024) { ElMessage.error('试听音频不能超过 5MB'); return false }
    return true
}
// 统一存站内相对路径：full_url 是协议相对地址（//host/...），
// 在 https 页面里会被解析成 https，而本机服务只有 http，必然播放失败。
// 只转换属于本站（当前后台域名）的地址；外部 CDN/素材地址原样保留。
const toRelative = (raw: string): string => toStoragePath(raw, [location.host])

const onUploaded = (res: any, field: 'cover' | 'sample_url') => {
    const file = res?.data?.file || {}
    const url = toRelative(file.url || file.full_url || '')
    if (res?.code !== 1 || !url) {
        ElMessage.error(res?.msg || '上传失败')
        return
    }
    form[field] = url
    ElMessage.success('已上传，保存后生效')
}
const onUploadError = () => ElMessage.error('上传失败，请重试')

const save = async () => {
    if (mustPickReplacement.value && !form.replacement_id) {
        ElMessage.error('这是默认音色，下架前请先指定替代音色')
        return
    }
    saving.value = true
    try {
        const payload: any = { ...form }
        delete payload.tags          // 旧自由文本字段不再写
        delete payload.category_id   // 旧主分类字段不再写
        payload.tag_ids = form.tag_ids || []
        const res: any = await post('/admin/peiyin.Voice/save', payload)
        ElMessage.success(res?.msg || '已保存')
        dialog.value = false
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

// 测试合成：会真实调用供应商，先让管理员确认
const testSynth = async () => {
    try {
        await ElMessageBox.confirm(
            '测试会真实调用供应商，可能产生费用，且不扣用户额度。确认测试？',
            '测试合成',
            { type: 'warning', confirmButtonText: '开始测试', cancelButtonText: '取消' }
        )
    } catch { return }

    testing.value = true
    try {
        const res: any = await post('/admin/peiyin.Voice/testSynthesize', { id: form.id })
        ElMessage.success(res?.msg || '测试通过')
        await load()
        const fresh = rows.value.find((v) => v.id === form.id)
        if (fresh) Object.assign(form, { ...fresh, capabilities: { ...fresh.capabilities }, originDefault: fresh.is_default })
    } catch (e: any) {
        ElMessage.error(e?.message || '测试失败')
        await load()
        const fresh = rows.value.find((v) => v.id === form.id)
        if (fresh) form.verify_note = fresh.verify_note
    } finally {
        testing.value = false
    }
}

onMounted(async () => {
    await load()
    await loadOptions()
    await loadTags()
})
</script>

<style scoped>
.list-bar { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; }
.bar-hint { color: var(--el-text-color-secondary); font-size: 13px; }
.inline-hint { margin-left: 8px; color: var(--el-text-color-secondary); font-size: 13px; }
.muted { color: var(--el-text-color-secondary); }
.tag-chip { margin: 2px 6px 2px 0; }
.tag-manage { margin-left: 8px; }
.media-row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.media-col { display: flex; flex-direction: column; gap: 8px; width: 100%; }
.media-actions { display: flex; align-items: center; gap: 8px; }
.media-box { width: 72px; height: 72px; border-radius: 8px; overflow: hidden; border: 1px solid var(--el-border-color-lighter); }
.cover-img { width: 100%; height: 100%; object-fit: cover; display: block; }
.sample-audio { width: 320px; max-width: 100%; height: 36px; }
.fine { font-size: 13px; color: var(--el-text-color-secondary); }
.pending-row { display: flex; align-items: center; gap: 8px; margin-top: 8px; flex-wrap: wrap; }
.warn-hint { color: var(--el-color-warning); font-size: 13px; }
.probe-block { margin-top: 16px; }
.probe-title { font-size: 14px; font-weight: 600; margin-bottom: 8px; }
.probe-actions { display: flex; align-items: center; gap: 12px; margin-top: 8px; }

/* 简介颜色 */
.intro-color-input { width: 120px; margin-left: 8px; }
.ml6 { margin-left: 6px; }
.intro-preview { display: inline-block; margin-left: 10px; padding: 1px 8px; border-radius: 4px; background: #fff; border: 1px dashed var(--el-border-color); font-size: 12px; }
.intro-color-error { color: var(--el-color-danger); font-size: 12px; }

/* 已选标签的实际效果预览：与用户端胶囊尺寸接近，避免后台看起来比前端大一圈 */
.tag-preview-row { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
.tag-preview-pill {
    display: inline-flex; align-items: center; gap: 4px;
    height: 22px; padding: 0 8px; border-radius: 999px;
    font-size: 11px; line-height: 1; white-space: nowrap;
}
.tag-preview-hint { margin-left: 4px; font-size: 12px; color: var(--el-text-color-secondary); }
</style>
