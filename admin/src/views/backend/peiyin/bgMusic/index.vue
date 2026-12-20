<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">背景音乐</div>
            <div class="page-title-desc">
                分类与曲库只影响用户端可选范围；授权来源与备注仅后台可见。文件替换会生成新版本，已被任务引用的旧版本不会被覆盖或物理删除。
            </div>
        </div>

        <!-- ===== 处理能力与功能开关 ===== -->
        <el-card shadow="never" class="block">
            <template #header>
                <div class="card-head">
                    <span>处理能力与功能开关</span>
                    <el-button link type="primary" @click="loadCapability()">重新检查</el-button>
                </div>
            </template>

            <el-alert
                v-if="!capability.ready"
                type="error"
                :closable="false"
                show-icon
                class="mb10"
                :title="'服务端混音能力不完整：' + (capability.missing || []).join('、')"
                description="能力检查只能在服务器命令行执行（PHP-FPM 禁用了 proc_open）。请在服务器运行 php think peiyin:music-capability --refresh 后刷新本页。功能未就绪时前后端都不会暴露入口。"
            />
            <el-alert
                v-else
                type="success"
                :closable="false"
                show-icon
                class="mb10"
                title="处理能力正常"
                :description="'FFmpeg ' + (capability.version || '-') + '，编码器 libmp3lame 可用，检查时间 ' + (capability.checkedAt || '-')"
            />

            <el-descriptions :column="4" border size="small" class="mb10">
                <el-descriptions-item label="ffmpeg">{{ capability.ffmpeg || '未找到' }}</el-descriptions-item>
                <el-descriptions-item label="ffprobe">{{ capability.ffprobe || '未找到' }}</el-descriptions-item>
                <el-descriptions-item label="版本">{{ capability.version || '-' }}</el-descriptions-item>
                <el-descriptions-item label="混音参数版本">{{ paramsVersion }}</el-descriptions-item>
            </el-descriptions>

            <el-form :model="cfg" label-width="150px" class="set-form">
                <el-form-item label="背景音乐功能">
                    <el-switch v-model="cfg.enabled" :disabled="!capability.ready" />
                    <div class="block-help">
                        {{ capability.ready ? '关闭时用户端不显示入口，已生成的作品不受影响。' : '能力不完整，无法开启。' }}
                    </div>
                </el-form-item>
                <el-form-item label="允许用户上传 MP3">
                    <el-switch v-model="cfg.uploadEnabled" :disabled="!capability.ready" />
                    <div class="block-help">小程序端需从微信聊天中选择文件；H5 走本地文件选择。上传的音乐仅本人可见，不进入公共曲库。</div>
                </el-form-item>
                <el-form-item label="上传大小上限">
                    <el-input-number v-model="cfg.maxMb" :min="1" :max="10" :disabled="!capability.ready" />
                    <span class="hint-inline">MB（服务端硬上限 10MB，前端提示值同步下发）</span>
                </el-form-item>
                <el-form-item label="上传时长上限">
                    <el-input-number v-model="cfg.maxMinutes" :min="1" :max="10" :disabled="!capability.ready" />
                    <span class="hint-inline">分钟（服务端硬上限 10 分钟，以 ffprobe 真实解码结果为准）</span>
                </el-form-item>
                <el-form-item label="默认音乐音量档位">
                    <el-select v-model="cfg.defaultLevel" style="width: 160px" :disabled="!capability.ready">
                        <el-option v-for="l in levelInfo" :key="l.level" :label="l.level + ' 级 · ' + l.label" :value="l.level" />
                    </el-select>
                    <div class="block-help">
                        五档映射到固定的服务端增益参数（当前参数版本 {{ paramsVersion }}），不按设备音量百分比折算。音乐音量只作用于背景音乐，不改人声。
                    </div>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" :loading="cfgSaving" @click="saveConfig">保存设置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <!-- ===== 分类 ===== -->
        <el-card shadow="never" class="block">
            <template #header>
                <div class="card-head">
                    <span>分类（{{ categories.length }}）</span>
                    <el-button type="primary" size="small" @click="openCategory()">新增分类</el-button>
                </div>
            </template>
            <el-table :data="categories" border size="small" empty-text="暂无分类；未分类的音乐仍会出现在用户端「全部」下">
                <el-table-column prop="name" label="分类名称" min-width="160" />
                <el-table-column prop="sort" label="排序" width="90" />
                <el-table-column label="状态" width="100">
                    <template #default="{ row }">
                        <el-tag :type="Number(row.status) === 1 ? 'success' : 'info'" size="small">
                            {{ Number(row.status) === 1 ? '启用' : '停用' }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="200" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" @click="openCategory(row)">编辑</el-button>
                        <el-button link type="primary" @click="toggleCategory(row)">
                            {{ Number(row.status) === 1 ? '停用' : '启用' }}
                        </el-button>
                        <el-button link type="danger" @click="removeCategory(row)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
        </el-card>

        <!-- ===== 曲库 ===== -->
        <el-card shadow="never" class="block">
            <template #header>
                <div class="card-head">
                    <span>曲库（{{ music.length }}）</span>
                    <el-button type="primary" size="small" @click="openUpload()">上传音乐</el-button>
                </div>
            </template>

            <div class="list-bar">
                <el-select v-model="filter.categoryId" style="width: 150px" @change="load">
                    <el-option label="全部分类" :value="0" />
                    <el-option v-for="c in categories" :key="c.id" :label="c.name" :value="Number(c.id)" />
                </el-select>
                <el-select v-model="filter.status" style="width: 130px" @change="load">
                    <el-option label="全部状态" value="" />
                    <el-option label="启用" :value="1" />
                    <el-option label="停用" :value="0" />
                </el-select>
                <el-input v-model="filter.keyword" placeholder="搜索名称" style="width: 200px" clearable @keyup.enter="load" />
                <el-button @click="load">查询</el-button>
                <span class="bar-hint">同一个音乐替换文件后会多出一条新版本记录，旧版本自动停用</span>
            </div>

            <el-table :data="music" border size="small" empty-text="暂无音乐；不会自动下载商业歌曲填充曲库">
                <el-table-column label="名称" min-width="200">
                    <template #default="{ row }">
                        <span class="one-line">{{ row.name }}</span>
                        <el-tag v-if="Number(row.version) > 1" type="warning" size="small" class="ml6">v{{ row.version }}</el-tag>
                        <el-tag v-if="row.probing" type="warning" size="small" class="ml6">校验中</el-tag>
                        <el-tag v-else-if="Number(row.status) !== 1" type="info" size="small" class="ml6">已停用</el-tag>
                    </template>
                </el-table-column>
                <el-table-column prop="categoryName" label="分类" width="110" />
                <el-table-column prop="durationText" label="时长" width="90" />
                <el-table-column prop="sizeText" label="大小" width="90" />
                <el-table-column prop="sort" label="排序" width="80" />
                <el-table-column label="引用" width="80">
                    <template #default="{ row }">
                        <span :class="{ strong: Number(row.refCount) > 0 }">{{ row.refCount }} 次</span>
                    </template>
                </el-table-column>
                <el-table-column label="授权来源" min-width="140">
                    <template #default="{ row }">
                        <span class="one-line">{{ row.licenseSource || '-' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="280" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" @click="preview(row)">{{ playingId === row.id ? '停止' : '试听' }}</el-button>
                        <el-button link type="primary" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="primary" @click="openUpload(row)">替换文件</el-button>
                        <el-button link type="primary" @click="toggleMusic(row)">
                            {{ Number(row.status) === 1 ? '停用' : '启用' }}
                        </el-button>
                        <el-button link type="danger" @click="removeMusic(row)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
        </el-card>

        <!-- ===== 用户上传概览 ===== -->
        <el-card shadow="never" class="block">
            <template #header>
                <div class="card-head">
                    <span>用户上传素材</span>
                    <el-button link type="primary" @click="loadUploads">刷新</el-button>
                </div>
            </template>
            <div class="block-help mb10">
                用户上传的音乐为私有素材，只有本人可访问，不进入公共曲库。未被任务引用的素材超过 {{ retentionDays }} 天由清理任务回收；被作品引用的不会被删除。
            </div>
            <el-descriptions :column="5" border size="small" class="mb10">
                <el-descriptions-item label="总计">{{ uploadTotal }}</el-descriptions-item>
                <el-descriptions-item label="待使用（可引用）">{{ uploadStats.ready || 0 }}</el-descriptions-item>
                <el-descriptions-item label="已清理">{{ uploadStats.deleted || 0 }}</el-descriptions-item>
                <el-descriptions-item label="校验未通过">{{ uploadStats.invalid || 0 }}</el-descriptions-item>
                <el-descriptions-item label="处理中">{{ uploadStats.pending || 0 }}</el-descriptions-item>
            </el-descriptions>
            <el-table :data="uploads" border size="small" max-height="300" empty-text="暂无用户上传">
                <el-table-column prop="id" label="ID" width="80" />
                <el-table-column prop="userId" label="用户" width="90" />
                <el-table-column label="文件名" min-width="200">
                    <template #default="{ row }"><span class="one-line">{{ row.name }}</span></template>
                </el-table-column>
                <el-table-column prop="durationText" label="时长" width="90" />
                <el-table-column prop="sizeText" label="大小" width="90" />
                <el-table-column prop="status" label="状态" width="100" />
                <el-table-column prop="createdAt" label="上传时间" width="170" />
            </el-table>
        </el-card>

        <!-- ===== 分类弹层 ===== -->
        <el-dialog v-model="catDialog" :title="catForm.id ? '编辑分类' : '新增分类'" width="480px" @closed="resetCat">
            <el-form :model="catForm" label-width="90px">
                <el-form-item label="名称">
                    <el-input v-model="catForm.name" maxlength="12" show-word-limit placeholder="如：轻音乐 / 欢快 / 安静" />
                    <div class="block-help">最多 12 个字，同名不能重复。</div>
                </el-form-item>
                <el-form-item label="排序">
                    <el-input-number v-model="catForm.sort" :min="0" :max="9999" />
                    <span class="hint-inline">数字越大越靠前</span>
                </el-form-item>
                <el-form-item label="启用">
                    <el-switch v-model="catForm.enabled" />
                    <div class="block-help">停用后该分类下的音乐不再出现在用户端可选列表；已有作品不受影响。</div>
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="catDialog = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="saveCategory">保存</el-button>
            </template>
        </el-dialog>

        <!-- ===== 音乐编辑弹层 ===== -->
        <el-dialog v-model="editDialog" title="编辑音乐信息" width="560px" @closed="resetEdit">
            <el-form :model="editForm" label-width="100px">
                <el-form-item label="名称">
                    <el-input v-model="editForm.name" maxlength="30" show-word-limit />
                    <div class="block-help">用户端展示的名称；改名不会影响在途任务（任务按提交时的快照执行）。</div>
                </el-form-item>
                <el-form-item label="所属分类">
                    <el-select v-model="editForm.categoryId" style="width: 100%">
                        <el-option label="未分类（仍出现在「全部」）" :value="0" />
                        <el-option v-for="c in categories" :key="c.id" :label="c.name" :value="Number(c.id)" />
                    </el-select>
                </el-form-item>
                <el-form-item label="排序">
                    <el-input-number v-model="editForm.sort" :min="0" :max="9999" />
                </el-form-item>
                <el-form-item label="启用">
                    <el-switch v-model="editForm.enabled" />
                    <div class="block-help">停用只影响后续选择，不改已有成品。</div>
                </el-form-item>
                <el-form-item label="授权来源">
                    <el-input v-model="editForm.licenseSource" placeholder="如：自有录制 / 已购买商用授权 / CC0" />
                    <div class="block-help">仅后台可见，用于追溯来源，不会下发给用户端。</div>
                </el-form-item>
                <el-form-item label="授权备注">
                    <el-input v-model="editForm.licenseNote" type="textarea" :rows="2" placeholder="授权编号、购买日期、可供核对的凭据位置等" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="editDialog = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="saveEdit">保存</el-button>
            </template>
        </el-dialog>

        <!-- ===== 上传弹层 ===== -->
        <el-dialog v-model="upDialog" :title="upForm.id ? '替换文件（生成新版本）' : '上传音乐'" width="560px" @closed="resetUp">
            <el-alert
                v-if="upForm.id"
                type="warning"
                :closable="false"
                show-icon
                class="mb10"
                title="替换会保留旧版本记录并自动停用旧版本"
                description="已在处理中的任务仍引用旧版本文件，不会被覆盖；新选择将使用新版本。"
            />
            <el-form :model="upForm" label-width="100px">
                <el-form-item label="MP3 文件" required>
                    <input type="file" accept=".mp3,audio/mpeg" @change="onPick" />
                    <div class="block-help">
                        仅接受 MP3，单文件不超过 {{ cfg.maxMb }}MB、时长不超过 {{ cfg.maxMinutes }} 分钟；服务端会重新校验真实格式与可解码性。
                        <span v-if="upFile">已选：{{ upFile.name }}（{{ (upFile.size / 1024 / 1024).toFixed(2) }}MB）</span>
                    </div>
                </el-form-item>
                <el-form-item label="名称">
                    <el-input v-model="upForm.name" maxlength="30" placeholder="不填则用文件名" />
                </el-form-item>
                <el-form-item label="所属分类">
                    <el-select v-model="upForm.categoryId" style="width: 100%">
                        <el-option label="未分类" :value="0" />
                        <el-option v-for="c in categories" :key="c.id" :label="c.name" :value="Number(c.id)" />
                    </el-select>
                </el-form-item>
                <el-form-item label="排序">
                    <el-input-number v-model="upForm.sort" :min="0" :max="9999" />
                </el-form-item>
                <el-form-item label="授权来源">
                    <el-input v-model="upForm.licenseSource" placeholder="如：自有录制 / 已购买商用授权 / CC0" />
                    <div class="block-help">请如实填写。系统不会自动下载商业歌曲，也不会代为编造授权信息。</div>
                </el-form-item>
                <el-form-item label="授权备注">
                    <el-input v-model="upForm.licenseNote" type="textarea" :rows="2" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="upDialog = false">取消</el-button>
                <el-button type="primary" :loading="uploading" @click="doUpload">开始上传</el-button>
            </template>
        </el-dialog>

        <audio ref="audioEl" style="display: none" @ended="playingId = 0" />
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'

defineOptions({ name: 'peiyin/bgMusic' })

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const categories = ref<any[]>([])
const music = ref<any[]>([])
const uploads = ref<any[]>([])
const levelInfo = ref<any[]>([])
const paramsVersion = ref('')
const retentionDays = ref(30)
const uploadStats = ref<any>({})
const capability = ref<any>({ ready: false, missing: [] })

const uploadTotal = computed(() => {
    const s = uploadStats.value || {}
    return (Number(s.ready) || 0) + (Number(s.deleted) || 0) + (Number(s.invalid) || 0) + (Number(s.pending) || 0)
})

const cfg = reactive<any>({ enabled: false, uploadEnabled: true, maxMb: 10, maxMinutes: 10, defaultLevel: 2 })
const filter = reactive<any>({ categoryId: 0, status: '', keyword: '' })

const catDialog = ref(false)
const catForm = reactive<any>({ id: 0, name: '', sort: 0, enabled: true })

const editDialog = ref(false)
const editForm = reactive<any>({
    id: 0, name: '', categoryId: 0, sort: 0, enabled: true, licenseSource: '', licenseNote: '',
})

const upDialog = ref(false)
const upForm = reactive<any>({ id: 0, name: '', categoryId: 0, sort: 0, licenseSource: '', licenseNote: '' })
const upFile = ref<File | null>(null)
const uploading = ref(false)

const saving = ref(false)
const cfgSaving = ref(false)
const playingId = ref(0)
const audioEl = ref<HTMLAudioElement | null>(null)

const load = async () => {
    const res: any = await get('/admin/peiyin.BgMusic/index', {
        categoryId: filter.categoryId || 0,
        status: filter.status === '' ? '' : filter.status,
        keyword: filter.keyword || '',
    })
    const d = res.data || {}
    categories.value = d.categories || []
    music.value = d.music || []
    levelInfo.value = d.levels || []
    paramsVersion.value = d.paramsVersion || ''
    retentionDays.value = d.retentionDays || 30
    uploadStats.value = d.uploadStats || {}
    if (d.config) {
        Object.assign(cfg, {
            enabled: !!d.config.enabled,
            uploadEnabled: !!d.config.uploadEnabled,
            maxMb: Number(d.config.maxMb),
            maxMinutes: Number(d.config.maxMinutes),
            defaultLevel: Number(d.config.defaultLevel),
        })
        capability.value = d.config.capability || { ready: false, missing: [] }
    }
}

const loadCapability = async () => {
    const res: any = await get('/admin/peiyin.BgMusic/capability')
    capability.value = res.data || { ready: false, missing: [] }
    ElMessage.success(capability.value.ready ? '处理能力正常' : '能力不完整，详见提示')
}

const loadUploads = async () => {
    const res: any = await get('/admin/peiyin.BgMusic/uploads')
    uploads.value = res.data?.list || []
    retentionDays.value = res.data?.retentionDays || retentionDays.value
}

const saveConfig = async () => {
    cfgSaving.value = true
    try {
        await post('/admin/peiyin.BgMusic/saveConfig', {
            enabled: cfg.enabled, uploadEnabled: cfg.uploadEnabled,
            maxMb: cfg.maxMb, maxMinutes: cfg.maxMinutes, defaultLevel: cfg.defaultLevel,
        })
        ElMessage.success('已保存')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        cfgSaving.value = false
    }
}

// ---- 分类 ----
const resetCat = () => Object.assign(catForm, { id: 0, name: '', sort: 0, enabled: true })
const openCategory = (row?: any) => {
    Object.assign(catForm, row
        ? { id: Number(row.id), name: row.name, sort: Number(row.sort), enabled: Number(row.status) === 1 }
        : { id: 0, name: '', sort: 0, enabled: true })
    catDialog.value = true
}
const saveCategory = async () => {
    if (!String(catForm.name || '').trim()) { ElMessage.error('请填写分类名称'); return }
    saving.value = true
    try {
        await post('/admin/peiyin.BgMusic/saveCategory', {
            id: catForm.id, name: catForm.name, sort: catForm.sort, status: catForm.enabled ? 1 : 0,
        })
        ElMessage.success('已保存')
        catDialog.value = false
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}
const toggleCategory = async (row: any) => {
    try {
        await post('/admin/peiyin.BgMusic/saveCategory', {
            id: row.id, name: row.name, sort: row.sort, status: Number(row.status) === 1 ? 0 : 1,
        })
        ElMessage.success('已更新')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    }
}
const removeCategory = async (row: any) => {
    try {
        await ElMessageBox.confirm(`确定删除分类「${row.name}」？有音乐在用时会拒绝删除。`, '删除确认', { type: 'warning' })
    } catch { return }
    try {
        await post('/admin/peiyin.BgMusic/deleteCategory', { id: row.id })
        ElMessage.success('已删除')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '删除失败')
    }
}

// ---- 音乐 ----
const resetEdit = () => Object.assign(editForm, {
    id: 0, name: '', categoryId: 0, sort: 0, enabled: true, licenseSource: '', licenseNote: '',
})
const openEdit = (row: any) => {
    Object.assign(editForm, {
        id: Number(row.id), name: row.name, categoryId: Number(row.categoryId), sort: Number(row.sort),
        enabled: Number(row.status) === 1, licenseSource: row.licenseSource || '', licenseNote: row.licenseNote || '',
    })
    editDialog.value = true
}
const saveEdit = async () => {
    if (!String(editForm.name || '').trim()) { ElMessage.error('请填写名称'); return }
    saving.value = true
    try {
        await post('/admin/peiyin.BgMusic/save', {
            id: editForm.id, name: editForm.name, categoryId: editForm.categoryId, sort: editForm.sort,
            status: editForm.enabled ? 1 : 0, licenseSource: editForm.licenseSource, licenseNote: editForm.licenseNote,
        })
        ElMessage.success('已保存')
        editDialog.value = false
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}
const toggleMusic = async (row: any) => {
    try {
        await post('/admin/peiyin.BgMusic/status', { id: row.id, status: Number(row.status) === 1 ? 0 : 1 })
        ElMessage.success('已更新')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    }
}
const removeMusic = async (row: any) => {
    if (Number(row.refCount) > 0) {
        ElMessage.warning(`该版本已被 ${row.refCount} 个任务引用，不能物理删除；请改为停用`)
        return
    }
    try {
        await ElMessageBox.confirm(`确定删除「${row.name}」v${row.version}？`, '删除确认', { type: 'warning' })
    } catch { return }
    try {
        await post('/admin/peiyin.BgMusic/delete', { id: row.id })
        ElMessage.success('已删除')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '删除失败')
    }
}
const preview = async (row: any) => {
    const a = audioEl.value
    if (playingId.value === Number(row.id)) {
        a?.pause()
        playingId.value = 0
        return
    }
    try {
        const res: any = await get('/admin/peiyin.BgMusic/preview', { id: row.id })
        const url = res.data?.url
        if (!url) { ElMessage.error('试听地址生成失败'); return }
        if (a) { a.pause(); a.src = url; await a.play() }
        playingId.value = Number(row.id)
    } catch (e: any) {
        ElMessage.error(e?.message || '试听失败')
    }
}

// ---- 上传 ----
const resetUp = () => {
    Object.assign(upForm, { id: 0, name: '', categoryId: 0, sort: 0, licenseSource: '', licenseNote: '' })
    upFile.value = null
}
const openUpload = (row?: any) => {
    resetUp()
    if (row) {
        Object.assign(upForm, {
            id: Number(row.id), name: row.name, categoryId: Number(row.categoryId), sort: Number(row.sort),
            licenseSource: row.licenseSource || '', licenseNote: row.licenseNote || '',
        })
    }
    upDialog.value = true
}
const onPick = (e: Event) => {
    const f = (e.target as HTMLInputElement).files?.[0]
    upFile.value = f || null
    if (f && !upForm.name) upForm.name = f.name.replace(/\.mp3$/i, '')
    // 先在前端拦一次超限，避免白传一遍才被 Nginx 以 413 拒掉（那时拿不到 JSON 提示）
    if (f && cfg.maxMb > 0 && f.size > cfg.maxMb * 1024 * 1024) {
        ElMessage.error(`文件 ${(f.size / 1024 / 1024).toFixed(1)} MB，超过 ${cfg.maxMb} MB 上限`)
    }
}
const doUpload = async () => {
    if (!upFile.value) { ElMessage.error('请选择 MP3 文件'); return }
    // 兜底：不只是 onPick 时拦，用户换过文件/改过配置也要在提交前判一次
    if (cfg.maxMb > 0 && upFile.value.size > cfg.maxMb * 1024 * 1024) {
        ElMessage.error(`文件 ${(upFile.value.size / 1024 / 1024).toFixed(1)} MB，超过 ${cfg.maxMb} MB 上限`)
        return
    }

    const fd = new FormData()
    fd.append('file', upFile.value)
    if (upForm.id) fd.append('id', String(upForm.id))
    if (upForm.name) fd.append('name', upForm.name)
    fd.append('categoryId', String(upForm.categoryId || 0))
    fd.append('sort', String(upForm.sort || 0))
    fd.append('licenseSource', upForm.licenseSource || '')
    fd.append('licenseNote', upForm.licenseNote || '')

    uploading.value = true
    try {
        const res: any = await createAxios(
            {
                url: '/admin/peiyin.BgMusic/upload',
                method: 'post',
                data: fd,
                headers: { 'Content-Type': 'multipart/form-data' },
                timeout: 1000 * 60, // 大文件 + 落盘，10s 默认超时不够
            },
            {
                // 关掉全局 HTTP 错误提示：413/500 会被 httpErrorStatusHandle 换成
                // 中英文混杂的通用文案，和下面针对性的提示重复。这里自己统一给一句。
                showErrorMessage: false,
            }
        )
        const d = res?.data || {}
        // HTTP 侧只做容器初筛 + 落盘，正式 ffprobe 由命令行侧补齐；
        // 这时记录是「校验中」，不能当成上传成功来讲。
        if (d.pending) {
            ElMessage.success('文件已上传，正在校验音频信息，稍后自动生效')
        } else {
            ElMessage.success(upForm.id ? '已替换，已生成新版本' : '上传成功')
        }
        upDialog.value = false
        // 保留名称/分类不影响重试，这里只在成功后清空；失败时下面不动表单
        await load()
    } catch (e: any) {
        // 413 是 Nginx 层拒的，响应体是 HTML、没有 code/msg，axios 只会给出英文原文；
        // 500 则由后端兜底返回「上传失败，请稍后重试」。这两种都要换成能看懂的话。
        const status = e?.response?.status
        if (status === 413) {
            // Nginx client_max_body_size 已对齐到 12m（≥ 后端硬上限 10MB），
            // 正常不会走到这里；真出现说明网关侧文件和代码不同步，只讲清「太大」。
            ElMessage.error('文件太大，被服务器拒收。请压缩后再试')
        } else if (status === 500) {
            ElMessage.error('上传失败，请稍后重试')
        } else {
            ElMessage.error(e?.msg || e?.message || '上传失败')
        }
    } finally {
        uploading.value = false
    }
}

onMounted(async () => {
    await load()
    await loadUploads()
})
</script>

<style scoped>
.block {
    margin-bottom: 14px;
}
.card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-weight: 600;
}
.list-bar {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}
.bar-hint {
    color: var(--el-text-color-secondary);
    font-size: 12px;
}
.ml6 {
    margin-left: 6px;
}
.mb10 {
    margin-bottom: 10px;
}
.hint-inline {
    margin-left: 8px;
    color: var(--el-text-color-secondary);
    font-size: 12px;
}
.one-line {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    display: inline-block;
    max-width: 100%;
    vertical-align: middle;
}
.strong {
    font-weight: 600;
    color: var(--el-color-primary);
}
.block-help {
    color: var(--el-text-color-secondary);
    font-size: 12px;
    line-height: 1.6;
    margin-top: 2px;
}
</style>
