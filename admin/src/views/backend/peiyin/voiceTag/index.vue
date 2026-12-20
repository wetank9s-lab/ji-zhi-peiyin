<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">音色标签</div>
            <div class="page-title-desc">
                标签的图标与配色在这里统一配置：改一个标签，所有关联音色的卡片同步生效。
                标签只影响用户端的浏览与筛选，不影响音色上架、授权、验证与合成参数。
            </div>
        </div>

        <div class="list-bar">
            <el-button type="primary" @click="openForm()">新增标签</el-button>
            <el-button @click="load">刷新</el-button>
            <span class="bar-hint">共 {{ rows.length }} 个，排序数字越大越靠前；「全部」由用户端固定提供，不在这里维护</span>
        </div>

        <el-table :data="rows" border size="small" empty-text="暂无标签">
            <el-table-column prop="name" label="标签名称" min-width="130">
                <template #default="{ row }">
                    <span class="one-line">{{ row.name }}</span>
                    <el-tag v-if="row.status !== 1" type="info" size="small" class="ml6">已停用</el-tag>
                </template>
            </el-table-column>
            <!-- 最终效果预览：这一列是运营最关心的"改完长什么样"，
                 放在列表里可以直接横向比较，不用逐个点开编辑弹窗看 -->
            <el-table-column label="实际效果" min-width="150">
                <template #default="{ row }">
                    <span
                        class="preview-pill"
                        :style="{ background: row.bg_color || DEFAULT_BG, color: row.text_color || DEFAULT_TEXT }"
                    >
                        <TagIcon :icon-key="row.icon_key" :size="12" />
                        <span class="preview-pill-text">{{ row.name }}</span>
                    </span>
                </template>
            </el-table-column>
            <el-table-column label="图标" width="110">
                <template #default="{ row }">
                    <span v-if="row.icon_key" class="icon-cell">
                        <TagIcon :icon-key="row.icon_key" :size="15" />
                        <span class="icon-key">{{ row.icon_key }}</span>
                    </span>
                    <span v-else class="muted">纯文字</span>
                </template>
            </el-table-column>
            <el-table-column label="背景 / 文字" width="150">
                <template #default="{ row }">
                    <div class="color-cell">
                        <span class="swatch" :style="{ background: row.bg_color || DEFAULT_BG }" :title="row.bg_color || '默认'" />
                        <code class="hex">{{ row.bg_color || '默认' }}</code>
                    </div>
                    <div class="color-cell">
                        <span class="swatch" :style="{ background: row.text_color || DEFAULT_TEXT }" :title="row.text_color || '默认'" />
                        <code class="hex">{{ row.text_color || '默认' }}</code>
                    </div>
                </template>
            </el-table-column>
            <el-table-column prop="sort" label="排序" width="80" />
            <el-table-column label="状态" width="90">
                <template #default="{ row }">
                    <el-tag :type="row.status === 1 ? 'success' : 'info'" size="small">
                        {{ row.status === 1 ? '启用' : '停用' }}
                    </el-tag>
                </template>
            </el-table-column>
            <el-table-column label="关联音色" width="100">
                <template #default="{ row }">
                    <span :class="{ muted: row.voiceCount === 0 }">{{ row.voiceCount }} 个</span>
                </template>
            </el-table-column>
            <el-table-column label="操作" width="200" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" @click="openForm(row)">编辑</el-button>
                    <el-button link type="primary" @click="toggle(row)">
                        {{ row.status === 1 ? '停用' : '启用' }}
                    </el-button>
                    <el-button link type="danger" @click="remove(row)">删除</el-button>
                </template>
            </el-table-column>
        </el-table>

        <!-- ============ 编辑弹窗 ============
             尺寸策略（依据 1366×768 / 1280×720 / 125% 缩放三档实测）：
             - 宽度用 min(860px, 92vw)：小屏不超出视口，宽屏保持原设计宽度
             - 高度不写死，交给 .tag-dialog-body 的 max-height + 内部滚动，
               保证标题与底栏（保存/取消）始终在视口内可点
             - top 由 6vh 降到 3vh，给 768 高的屏幕腾出更多可见区 -->
        <el-dialog
            v-model="dialog"
            :title="form.id ? '编辑标签' : '新增标签'"
            class="tag-dialog"
            width="min(860px, 92vw)"
            top="3vh"
            :close-on-click-modal="false"
            @closed="reset"
        >
            <div class="form-grid">
                <!-- 左：配置区 -->
                <div class="form-left">
                    <!-- 共享标签影响范围：样式字段是所有关联音色共用的，
                         改一次会同步到全部关联音色的卡片上，运营需要知道这一点的代价。
                         数字来自 adminList 真实统计的 voiceCount，不是估的。 -->
                    <div v-if="form.id && form.voiceCount > 0" class="impact-bar">
                        <span class="impact-icon">!</span>
                        <span class="impact-text">
                            当前标签关联 <b>{{ form.voiceCount }}</b> 个音色，修改图标与配色将<b>同步应用</b>到这些音色的卡片上。
                            <span class="impact-weak">关联关系本身不受影响；改名只影响展示。</span>
                        </span>
                    </div>
                    <div v-else-if="form.id" class="impact-bar muted-bar">
                        <span class="impact-icon">i</span>
                        <span class="impact-text">
                            当前标签尚未关联任何音色，修改样式暂无实际影响范围。
                        </span>
                    </div>
                    <div class="block">
                        <div class="block-title">基础信息</div>
                        <el-form :model="form" label-width="76px" class="set-form">
                            <el-form-item label="名称">
                                <el-input
                                    v-model="form.name"
                                    class="field"
                                    maxlength="12"
                                    show-word-limit
                                    placeholder="如：推荐 / 男声 / 沉稳"
                                />
                            </el-form-item>
                            <el-form-item label="排序">
                                <el-input-number v-model="form.sort" :min="0" :max="9999" />
                                <span class="hint-inline">数字越大越靠前</span>
                            </el-form-item>
                            <el-form-item label="启用">
                                <el-switch v-model="form.enabled" />
                                <span class="hint-inline">停用后用户端不再展示，关联关系保留</span>
                            </el-form-item>
                        </el-form>
                    </div>

                    <div class="block">
                        <div class="block-title">
                            图标
                            <span class="block-note">只保存图标 Key，不保存 SVG 源码</span>
                        </div>
                        <div class="icon-toolbar">
                            <el-input
                                v-model="iconSearch"
                                placeholder="搜索图标名称或含义"
                                clearable
                                size="small"
                                class="icon-search"
                            />
                            <el-button size="small" :disabled="!form.iconKey" @click="form.iconKey = ''">
                                清除图标
                            </el-button>
                        </div>
                        <div class="icon-grid">
                            <!-- 「无图标」选项：标签可以只用颜色表达，不强制配图标 -->
                            <button
                                type="button"
                                class="icon-item"
                                :class="{ active: !form.iconKey }"
                                @click="form.iconKey = ''"
                            >
                                <span class="icon-none">Aa</span>
                                <span class="icon-label">无图标</span>
                            </button>
                            <button
                                v-for="ic in filteredIcons"
                                :key="ic.key"
                                type="button"
                                class="icon-item"
                                :class="{ active: form.iconKey === ic.key }"
                                @click="form.iconKey = ic.key"
                            >
                                <TagIcon :icon-key="ic.key" :size="18" />
                                <span class="icon-label">{{ ic.label }}</span>
                            </button>
                        </div>
                        <div v-if="!filteredIcons.length" class="icon-empty">没有匹配的图标</div>
                    </div>

                    <div class="block">
                        <div class="block-title">
                            配色
                            <span class="block-note">推荐预设，也可自定义</span>
                            <el-button link type="primary" size="small" class="reset-color" @click="resetColors">
                                恢复默认
                            </el-button>
                        </div>
                        <div class="preset-row">
                            <button
                                v-for="p in presets"
                                :key="p.key"
                                type="button"
                                class="preset-item"
                                :class="{ active: form.bgColor === p.bg && form.textColor === p.text }"
                                :title="`对比度 ${p.contrast}:1`"
                                @click="applyPreset(p)"
                            >
                                <span class="preset-pill" :style="{ background: p.bg, color: p.text }">
                                    <TagIcon :icon-key="form.iconKey" :size="11" />
                                    <span>{{ p.label }}</span>
                                </span>
                                <span class="preset-ratio" :class="{ bad: p.contrast < minContrast }">
                                    {{ p.contrast }}:1
                                </span>
                            </button>
                        </div>

                        <el-form :model="form" label-width="76px" class="set-form mt10 color-form">
                            <el-form-item label="背景颜色">
                                <el-color-picker v-model="form.bgColor" :predefine="predefine" :teleported="true" />
                                <el-input
                                    v-model="form.bgColor"
                                    class="hex-input"
                                    placeholder="#FFF3CC"
                                    maxlength="7"
                                    @blur="onColorInput('bgColor')"
                                />
                            </el-form-item>
                            <el-form-item label="文字颜色">
                                <el-color-picker v-model="form.textColor" :predefine="predefine" :teleported="true" />
                                <el-input
                                    v-model="form.textColor"
                                    class="hex-input"
                                    placeholder="#805800"
                                    maxlength="7"
                                    @blur="onColorInput('textColor')"
                                />
                            </el-form-item>
                        </el-form>

                        <!-- 对比度提示：输入时即时反馈，不用等保存才报错 -->
                        <div class="contrast-bar" :class="contrastOk ? 'ok' : 'bad'">
                            <template v-if="contrastOk">
                                <span class="dot ok" />对比度 {{ contrastRatio }}:1，符合可读性要求（≥{{ minContrast }}:1）
                            </template>
                            <template v-else>
                                <span class="dot bad" />
                                对比度仅 {{ contrastRatio }}:1，低于 {{ minContrast }}:1，无法保存。
                                <el-button link type="primary" size="small" @click="useSuggestion">
                                    改用建议文字色
                                </el-button>
                            </template>
                        </div>
                        <div v-if="colorError" class="color-error">{{ colorError }}</div>
                    </div>
                </div>

                <!-- 右：实时预览 -->
                <div class="form-right">
                    <div class="block-title">实时预览</div>
                    <div class="preview-box">
                        <div class="preview-caption">
                            用户端卡片上的效果
                            <!-- 数据来源必须明示：真实关联 vs 演示占位。
                                 之前这里混着硬编码示例标签，编辑「男声」时会出现两个「男声」，
                                 看着像 bug，实际是假数据撞了名字。 -->
                            <span class="src-tag" :class="previewSource === 'real' ? 'is-real' : 'is-demo'">
                                {{ previewSource === 'real' ? '其他标签取自真实关联' : '无关联音色，其他标签为演示占位' }}
                            </span>
                        </div>
                        <!-- 模拟音色卡片的简化结构：标签行是重点 -->
                        <div class="mock-card">
                            <div class="mock-cover" />
                            <div class="mock-main">
                                <div class="mock-name">示例音色</div>
                                <div class="mock-desc" :style="{ color: DEFAULT_INTRO }">沉稳且大气，适合宣传片旁白</div>
                                <div class="mock-tags">
                                    <!-- 当前编辑的标签：全卡只出现这一次 -->
                                    <span
                                        class="mock-pill"
                                        :style="{ background: effectiveBg, color: effectiveText }"
                                    >
                                        <TagIcon :icon-key="form.iconKey" :size="12" />
                                        <span>{{ form.name || '标签名' }}</span>
                                    </span>
                                    <!-- 其他标签：来自真实关联音色，按 id 去重且排除自身 -->
                                    <span
                                        v-for="p in previewPeers"
                                        :key="'peer-' + p.id"
                                        class="mock-pill ghost"
                                        :style="p.bgColor || p.textColor ? { background: p.bgColor, color: p.textColor } : undefined"
                                    >
                                        <TagIcon v-if="p.iconKey" :icon-key="p.iconKey" :size="12" />
                                        <span>{{ p.name }}</span>
                                    </span>
                                    <span v-if="previewRestCount > 0" class="mock-more">+{{ previewRestCount }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="preview-caption mt14">单看这个标签</div>
                        <div class="solo-pill-wrap">
                            <span
                                class="solo-pill"
                                :style="{ background: effectiveBg, color: effectiveText }"
                            >
                                <TagIcon :icon-key="form.iconKey" :size="14" />
                                <span>{{ form.name || '标签名' }}</span>
                            </span>
                        </div>

                        <!-- 颜色说明必须和预览同源：显示实际生效值，并标明它是自定义还是默认回落。
                             之前的写法把「默认」两个字无条件贴在后面，
                             于是出现「输入框 #FFF3CC、说明却写 #FFF3CC（默认）」这种自相矛盾。 -->
                        <div class="preview-meta">
                            <div>
                                <span class="k">背景</span>
                                <code>{{ effectiveBg }}</code>
                                <span class="k-src" :class="isBgCustom ? 'is-custom' : 'is-default'">
                                    {{ isBgCustom ? '自定义' : '默认' }}
                                </span>
                            </div>
                            <div>
                                <span class="k">文字</span>
                                <code>{{ effectiveText }}</code>
                                <span class="k-src" :class="isTextCustom ? 'is-custom' : 'is-default'">
                                    {{ isTextCustom ? '自定义' : '默认' }}
                                </span>
                            </div>
                            <div><span class="k">图标</span><code>{{ form.iconKey || '无（纯文字）' }}</code></div>
                        </div>

                        <div class="preview-note">
                            微信小程序使用预制 PNG 图标，会按背景深浅自动选深色/浅色版本，
                            颜色跟随上的差异与此处预览可能略有不同（位图无法像 SVG 一样完全继承文字色）。
                        </div>
                    </div>
                </div>
            </div>

            <template #footer>
                <el-button @click="dialog = false">取消</el-button>
                <el-button type="primary" :loading="saving" :disabled="!canSave" @click="save">
                    保存
                </el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'
import TagIcon from '/@/components/TagIcon.vue'
import { isTagIconKey } from '/@/static/tag-icons'

defineOptions({ name: 'peiyin/voiceTag' })

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const rows = ref<any[]>([])
const dialog = ref(false)
const saving = ref(false)
const iconSearch = ref('')
const colorError = ref('')

// 默认值来自后端，保证与用户端渲染逻辑同源（不在前端另写一套常量）
const DEFAULT_BG = ref('#F5F6F5')
const DEFAULT_TEXT = ref('#555B55')
const DEFAULT_INTRO = ref('#8A8578')
const minContrast = ref(4.5)

const icons = ref<{ key: string; label: string }[]>([])
const presets = ref<any[]>([])

const form = reactive<any>({
    id: 0,
    name: '',
    sort: 0,
    enabled: true,
    iconKey: '',
    bgColor: '',
    textColor: '',
    // 关联音色数：仅用于弹窗里的影响范围提示，来自列表接口的真实统计
    voiceCount: 0,
})

const predefine = computed(() => presets.value.map((p: any) => p.bg).concat(presets.value.map((p: any) => p.text)))

const filteredIcons = computed(() => {
    const q = iconSearch.value.trim().toLowerCase()
    if (!q) return icons.value
    return icons.value.filter(
        (i: any) => i.key.toLowerCase().includes(q) || String(i.label || '').toLowerCase().includes(q)
    )
})

/* ---------------- 对比度计算（与后端 TagStyle 同一套 WCAG 算法） ----------------
 * 前端算一遍是为了"输入即反馈"：不必每敲一个字符就发请求。
 * 但**保存时后端仍会独立校验**——前端只负责体验，不承担安全边界。
 * 两边算法必须一致，否则会出现"预览说行、保存却说不行"。
 */
function luminance(hex: string): number {
    const h = String(hex || '').replace('#', '')
    if (!/^[0-9a-fA-F]{6}$/.test(h)) return 1
    const ch = [0, 2, 4].map((i) => {
        const v = parseInt(h.slice(i, i + 2), 16) / 255
        return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)
    })
    return 0.2126 * ch[0] + 0.7152 * ch[1] + 0.0722 * ch[2]
}

const contrastRatio = computed(() => {
    const bg = form.bgColor || DEFAULT_BG.value
    const text = form.textColor || DEFAULT_TEXT.value
    const l1 = luminance(bg)
    const l2 = luminance(text)
    return Math.round(((Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05)) * 100) / 100
})

const contrastOk = computed(() => contrastRatio.value >= minContrast.value)

/* ---------------- 预览用的派生状态 ----------------
 * 三件事必须严格同源，否则运营会看到自相矛盾的界面：
 *   ① 输入框里显示的值   ② 预览标签的实际颜色   ③ 下方的颜色说明
 * 这里的 effectiveBg / effectiveText 就是这三者共用的唯一真值。
 * form.bgColor === '' 表示"库里没配过"，此时回落到后端给的默认色——
 * 这个"空串代表未配置"的存储语义保留不动，只是不再让展示层去猜。
 */
const isBgCustom = computed(() => String(form.bgColor || '').trim() !== '')
const isTextCustom = computed(() => String(form.textColor || '').trim() !== '')
const effectiveBg = computed(() => (isBgCustom.value ? form.bgColor : DEFAULT_BG.value))
const effectiveText = computed(() => (isTextCustom.value ? form.textColor : DEFAULT_TEXT.value))

/* ---------------- 预览里的「其他标签」 ----------------
 * 数据全部来自后端 adminList 的 peerTags（真实关联关系聚合，只读）。
 * 去重规则（本次 P0 的核心）：
 *   1) 排除正在编辑的这个标签自己——它是主标签，已经单独渲染在最前面；
 *   2) 其余按 id 去重（不按名称，名称可改而 id 稳定）；
 *   3) 再做一次名称兜底去重：同名不同 id 的历史脏数据也不该在预览里重复出现。
 * 去重只作用于**预览渲染**，不写回任何关联关系。
 */
type PeerTag = { id: string; name: string; iconKey?: string; bgColor?: string; textColor?: string }

/** 当前编辑行的同伴标签（打开弹窗时快照下来，避免编辑中列表刷新导致预览跳动） */
const peerTags = ref<PeerTag[]>([])
const previewSource = ref<'real' | 'demo'>('demo')

const previewPeers = computed<PeerTag[]>(() => {
    const selfId = String(form.id || '')
    const selfName = String(form.name || '').trim()
    const seenId = new Set<string>()
    const seenName = new Set<string>()
    if (selfName) seenName.add(selfName)
    const out: PeerTag[] = []
    for (const p of peerTags.value) {
        if (!p || p.id == null) continue
        const pid = String(p.id)
        if (pid === selfId) continue          // 排除自身：当前标签只出现一次
        if (seenId.has(pid)) continue         // 按 id 去重
        const pname = String(p.name || '').trim()
        if (pname && seenName.has(pname)) continue  // 同名兜底
        seenId.add(pid)
        if (pname) seenName.add(pname)
        out.push(p)
    }
    return out
})

/** 被折叠的数量：仅作视觉示意，真实折叠规则由用户端按可用宽度决定 */
const previewRestCount = computed(() => (previewSource.value === 'real' ? 0 : 2))


/** 非法颜色无法保存；对比度不足也不允许保存（任务书要求"提示并阻止发布"） */
const canSave = computed(() => {
    if (!String(form.name || '').trim()) return false
    if (colorError.value) return false
    if (!contrastOk.value) return false
    return true
})

/** 建议文字色：与后端 TagStyle::readableTextOn 同策略（背景偏亮用深字，反之白字） */
function useSuggestion() {
    form.textColor = luminance(form.bgColor || DEFAULT_BG.value) > 0.18 ? '#24251D' : '#FFFFFF'
    colorError.value = ''
}

/** HEX 输入校验：只允许 #RGB / #RRGGBB（与后端 normalizeColor 一致） */
function onColorInput(field: 'bgColor' | 'textColor') {
    let v = String(form[field] || '').trim()
    if (v === '') {
        colorError.value = ''   // 空 = 用默认色，合法
        return
    }
    if (v[0] !== '#') v = '#' + v
    if (!/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(v)) {
        colorError.value = `${field === 'bgColor' ? '背景' : '文字'}颜色格式不正确，请填写 #RRGGBB`
        return
    }
    colorError.value = ''
    form[field] = v.toUpperCase()
}

function applyPreset(p: any) {
    form.bgColor = p.bg
    form.textColor = p.text
    colorError.value = ''
}

function resetColors() {
    form.bgColor = ''
    form.textColor = ''
    colorError.value = ''
    ElMessage.success('已恢复默认配色')
}

/* ---------------- 数据加载 ---------------- */
const load = async () => {
    const res: any = await get('/admin/peiyin.VoiceTag/index')
    rows.value = res.data?.list || []
}

const loadOptions = async () => {
    const res: any = await get('/admin/peiyin.VoiceTag/options')
    const d = res.data || {}
    icons.value = d.icons || []
    presets.value = d.presets || []
    if (d.defaultBg) DEFAULT_BG.value = d.defaultBg
    if (d.defaultText) DEFAULT_TEXT.value = d.defaultText
    if (d.defaultIntro) DEFAULT_INTRO.value = d.defaultIntro
    if (d.minContrast) minContrast.value = Number(d.minContrast)
}

const reset = () => {
    Object.assign(form, {
        id: 0, name: '', sort: 0, enabled: true, iconKey: '', bgColor: '', textColor: '', voiceCount: 0,
    })
    peerTags.value = []
    previewSource.value = 'demo'
    iconSearch.value = ''
    colorError.value = ''
}

const openForm = (row?: any) => {
    Object.assign(
        form,
        row
            ? {
                  id: row.id,
                  name: row.name,
                  sort: Number(row.sort),
                  enabled: Number(row.status) === 1,
                  iconKey: isTagIconKey(row.icon_key) ? row.icon_key : '',
                  // 后端 adminList 已把空样式填成默认值并回传一个 __styleSet 标记，
                  // 这里据此还原"哪些字段原本是空的"，避免一编辑就把空值写死成默认色，
                  // 以后调默认配色时老标签不会跟着变。
                  bgColor: row.__styleSet && row.__styleSet.bg ? String(row.bg_color || '') : '',
                  textColor: row.__styleSet && row.__styleSet.text ? String(row.text_color || '') : '',
                  voiceCount: Number(row.voiceCount) || 0,
              }
            : { id: 0, name: '', sort: 0, enabled: true, iconKey: '', bgColor: '', textColor: '', voiceCount: 0 }
    )
    // 预览的其他标签：取后端聚合好的真实关联同伴（只读快照）。
    // 没有同伴标签时退回 demo 并显式告知，绝不把示例文字伪装成真实数据。
    peerTags.value = Array.isArray(row?.peerTags) ? JSON.parse(JSON.stringify(row.peerTags)) : []
    previewSource.value = String(row?.previewSource || (peerTags.value.length ? 'real' : 'demo')) as 'real' | 'demo'
    iconSearch.value = ''
    colorError.value = ''
    dialog.value = true
}

const save = async () => {
    if (!String(form.name || '').trim()) {
        ElMessage.error('请填写标签名称')
        return
    }
    if (!contrastOk.value) {
        ElMessage.error(`对比度 ${contrastRatio.value}:1 不足 ${minContrast.value}:1，请调整颜色`)
        return
    }
    saving.value = true
    try {
        await post('/admin/peiyin.VoiceTag/save', {
            id: form.id,
            name: form.name,
            sort: form.sort,
            status: form.enabled ? 1 : 0,
            iconKey: form.iconKey,
            bgColor: form.bgColor,
            textColor: form.textColor,
        })
        ElMessage.success('已保存，用户端卡片将同步更新')
        dialog.value = false
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

const toggle = async (row: any) => {
    try {
        // 只传名称/排序/状态，不带样式字段 -> 后端按"未传即不改"处理，配色不会被冲掉
        await post('/admin/peiyin.VoiceTag/status', {
            id: row.id,
            name: row.name,
            sort: row.sort,
            status: Number(row.status) === 1 ? 0 : 1,
        })
        ElMessage.success(Number(row.status) === 1 ? '已停用（用户端不再展示）' : '已启用')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    }
}

const remove = async (row: any) => {
    if (Number(row.voiceCount) > 0) {
        ElMessage.warning(`还有 ${row.voiceCount} 个音色在用这个标签，请先解除关联，或改为停用`)
        return
    }
    try {
        await ElMessageBox.confirm(`确定删除标签「${row.name}」？`, '删除确认', { type: 'warning' })
    } catch {
        return
    }
    try {
        await post('/admin/peiyin.VoiceTag/delete', { id: row.id })
        ElMessage.success('已删除')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '删除失败')
    }
}

onMounted(async () => {
    await loadOptions()
    await load()
})
</script>

<style scoped>
.ml6 {
    margin-left: 6px;
}
.mt10 {
    margin-top: 10px;
}
.mt14 {
    margin-top: 14px;
}
.one-line {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.muted {
    color: #9aa0a6;
}

/* ---- 列表里的效果预览 ---- */
.preview-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    height: 22px;
    padding: 0 9px;
    border-radius: 999px;
    font-size: 12px;
    line-height: 22px;
    white-space: nowrap;
    max-width: 140px;
}
.preview-pill-text {
    overflow: hidden;
    text-overflow: ellipsis;
}
.icon-cell {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.icon-key {
    font-size: 11px;
    color: #8a8f98;
}
.color-cell {
    display: flex;
    align-items: center;
    gap: 6px;
    line-height: 18px;
}
.swatch {
    width: 14px;
    height: 14px;
    border-radius: 4px;
    border: 1px solid rgba(0, 0, 0, 0.12);
    flex-shrink: 0;
}
.hex {
    font-size: 11px;
    color: #6b7280;
}

/* ---- 弹窗布局：左配置右预览 ---- */
/* 关键：整块内容用视口单位限高 + 自身滚动。
   这样标题栏与底栏（保存/取消）由 el-dialog 自己撑在视口内，
   中间内容再多也只在内部滚，不会把按钮顶出屏幕。
   68vh ≈ 视口 - 标题栏 - 底栏 - 上下留白，实测 768/720 高都能完整露出底栏。 */
.form-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 320px;
    gap: 18px;
    max-height: min(68vh, 720px);
    overflow-y: auto;
    overflow-x: hidden;
    padding-right: 4px;
    /* 滚动条不压内容，窄屏更好点 */
    scrollbar-gutter: stable;
}
.form-left {
    min-width: 0;
}
.block {
    margin-bottom: 16px;
}

/* ---- 配色区两栏化（第八轮 P1） ----
 * 起因：小屏（125% 缩放后 1093×614）下，配色是整个弹窗的最后一屏，
 * 「文字颜色」需要滚到内容 100% 处才看得到——运营反馈"找不到文字颜色在哪"。
 * 这里把「背景颜色 / 文字颜色」并从上下两行改成左右两栏，
 * 顺带省掉一整行高度（约 32px），让配色块更接近首屏。
 * 只调整颜色这一块的排布，不改表单其它分组的顺序与语义。 */
.color-form :deep(.el-form-item) {
    margin-bottom: 10px;
}
@media (min-width: 1181px) {
    /* 双栏布局下左侧栏本身较窄，两栏并排会挤，保持单列 */
    .color-form :deep(.el-form-item) {
        margin-bottom: 6px;
    }
}
@media (max-width: 1180px) {
    /* 单栏布局：宽度足够，两栏并排 */
    .color-form {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 0 12px;
    }
    /* 两栏里每栏各 1/2 宽，取色器 + 7 位 HEX 输入框并排会把输入框压到看不清，
       所以这一项内部改成上下两行：上面色块、下面完整宽的输入框。 */
    .color-form :deep(.el-form-item__content) {
        flex-wrap: wrap;
        gap: 6px 0;
    }
    .color-form :deep(.hex-input) {
        width: 100%;
        min-width: 0;
    }
}
.block-title {
    font-size: 13px;
    font-weight: 600;
    color: #303133;
    margin-bottom: 8px;
    display: flex;
    align-items: center;
    gap: 8px;
}
.block-note {
    font-size: 11px;
    font-weight: 400;
    color: #9aa0a6;
}
.reset-color {
    margin-left: auto;
}
.hint-inline {
    margin-left: 8px;
    font-size: 11px;
    color: #9aa0a6;
}

/* ---- 图标选择器 ---- */
.icon-toolbar {
    display: flex;
    gap: 8px;
    margin-bottom: 8px;
}
.icon-search {
    flex: 1;
}
.icon-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(72px, 1fr));
    gap: 6px;
    /* 图标网格是「内层」滚动区，外面 .form-grid 是「外层」滚动区。
       两层都设 overflow 会产生滚动手感打架（滚轮在网格上停住不动），
       所以这里不写死高度，改用 max-height 由内容撑开：只有图标多到真的放不下
       才出现内部滚动；小屏时外层已经能提供足够纵向空间就完全不滚。
       另加 overscroll-behavior 防止内层滚到底后把滚动链传给外层弹窗。 */
    max-height: 176px;
    overflow-y: auto;
    overscroll-behavior: contain;
    padding: 2px;
}
.icon-item {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    height: 56px;
    border: 1px solid #dcdfe6;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
    color: #303133;
    transition: all 0.15s;
}
.icon-item:hover {
    border-color: #c0c4cc;
    background: #fafafa;
}
.icon-item.active {
    border-color: #409eff;
    background: #ecf5ff;
    color: #337ecc;
}
.icon-label {
    font-size: 10px;
    line-height: 1;
}
.icon-none {
    font-size: 12px;
    font-weight: 600;
    letter-spacing: 0.5px;
}
.icon-empty {
    font-size: 12px;
    color: #9aa0a6;
    padding: 8px 2px;
}

/* ---- 配色预设 ---- */
.preset-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.preset-item {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    padding: 5px 7px;
    border: 1px solid #dcdfe6;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
    transition: all 0.15s;
}
.preset-item:hover {
    border-color: #c0c4cc;
}
.preset-item.active {
    border-color: #409eff;
    background: #ecf5ff;
}
.preset-pill {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    height: 20px;
    padding: 0 7px;
    border-radius: 999px;
    font-size: 11px;
    line-height: 20px;
    white-space: nowrap;
}
.preset-ratio {
    font-size: 10px;
    color: #67c23a;
}
.preset-ratio.bad {
    color: #f56c6c;
}
.hex-input {
    width: 120px;
    margin-left: 8px;
}

/* ---- 对比度提示条 ---- */
.contrast-bar {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    padding: 7px 10px;
    border-radius: 6px;
    margin-top: 4px;
}
.contrast-bar.ok {
    background: #f0f9eb;
    color: #529b2e;
}
.contrast-bar.bad {
    background: #fef0f0;
    color: #c45656;
}
.dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    flex-shrink: 0;
}
.dot.ok {
    background: #67c23a;
}
.dot.bad {
    background: #f56c6c;
}
.color-error {
    font-size: 12px;
    color: #f56c6c;
    margin-top: 4px;
}

/* ---- 右侧预览 ---- */
.form-right {
    position: sticky;
    top: 0;
    align-self: start;
}
.preview-box {
    border: 1px solid #ebeef5;
    border-radius: 10px;
    padding: 12px;
    background: #fafbfc;
}
.preview-caption {
    font-size: 11px;
    color: #9aa0a6;
    margin-bottom: 8px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}
.src-tag {
    display: inline-flex;
    align-items: center;
    height: 16px;
    padding: 0 6px;
    border-radius: 3px;
    font-size: 10px;
    line-height: 16px;
    white-space: nowrap;
}
.src-tag.is-real {
    background: #e7f5ec;
    color: #286847;
}
.src-tag.is-demo {
    background: #f5f6f5;
    color: #8a8f8a;
}
.mock-card {
    display: flex;
    align-items: center;
    gap: 10px;
    background: #fff;
    border-radius: 12px;
    padding: 10px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
}
.mock-cover {
    width: 40px;
    height: 48px;
    border-radius: 9px;
    background: #fffbdc;
    flex-shrink: 0;
}
.mock-main {
    flex: 1;
    min-width: 0;
}
.mock-name {
    font-size: 13px;
    font-weight: 600;
    color: #2b2a24;
}
.mock-desc {
    font-size: 11px;
    line-height: 16px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.mock-tags {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 5px;
    margin-top: 4px;
}
.mock-pill {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    height: 20px;
    padding: 0 7px;
    border-radius: 999px;
    font-size: 10px;
    line-height: 20px;
    white-space: nowrap;
}
.mock-pill.ghost {
    background: #f5f6f5;
    color: #555b55;
}
.mock-more {
    font-size: 10px;
    height: 18px;
    line-height: 18px;
    padding: 0 5px;
    border-radius: 999px;
    background: #f0f1ea;
    color: #6b6a60;
}
.solo-pill-wrap {
    display: flex;
    justify-content: center;
    padding: 14px 0;
    background: #fff;
    border-radius: 8px;
}
.solo-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    height: 24px;
    padding: 0 10px;
    border-radius: 999px;
    font-size: 12px;
    line-height: 24px;
}
.preview-meta {
    margin-top: 10px;
    font-size: 11px;
    color: #6b7280;
    line-height: 20px;
}
.preview-meta .k {
    display: inline-block;
    width: 32px;
    color: #9aa0a6;
}
.preview-meta code {
    font-size: 11px;
    color: #303133;
}
.k-src {
    display: inline-flex;
    align-items: center;
    height: 15px;
    padding: 0 4px;
    margin-left: 5px;
    border-radius: 3px;
    font-size: 10px;
    line-height: 15px;
    vertical-align: 1px;
}
.k-src.is-custom {
    background: #eaf2ff;
    color: #355a91;
}
.k-src.is-default {
    background: #f5f6f5;
    color: #8a8f8a;
}
.preview-note {
    margin-top: 10px;
    font-size: 11px;
    line-height: 17px;
    color: #9aa0a6;
    border-top: 1px dashed #e4e7ed;
    padding-top: 8px;
}

/* ---- 共享标签影响范围提示 ---- */
.impact-bar {
    display: flex;
    align-items: flex-start;
    gap: 7px;
    padding: 8px 10px;
    margin-bottom: 14px;
    border-radius: 6px;
    background: #fdf6ec;
    border: 1px solid #f5dab1;
    font-size: 12px;
    line-height: 18px;
    color: #8a5a14;
}
.impact-bar.muted-bar {
    background: #f4f4f5;
    border-color: #e0e0e2;
    color: #73767a;
}
.impact-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 15px;
    height: 15px;
    margin-top: 1.5px;
    border-radius: 50%;
    background: #e6a23c;
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    flex-shrink: 0;
}
.muted-bar .impact-icon {
    background: #b1b3b8;
}
.impact-text {
    min-width: 0;
}
.impact-text b {
    color: #c97a10;
}
.impact-weak {
    color: #a5834b;
}

/* ---- 小屏 / 缩放适配 ----
   1366×768、1280×720、以及浏览器 125% 缩放后，视口逻辑宽度会掉到 1100~1200 区间，
   此时左配置 + 右 320px 预览双栏会把输入框挤得很窄（颜色选择器弹层也容易顶到边缘）。
   降到单栏后：预览固定在配置下方，无需左右兼顾，输入区获得整幅宽度。 */
@media (max-width: 1180px) {
    .form-grid {
        grid-template-columns: minmax(0, 1fr);
        max-height: min(66vh, 660px);
    }
    .form-right {
        position: static;
    }
    .hex-input {
        width: 110px;
    }
}

/* 视口矮（768 高及以上扣掉标题底栏后余量不多）时进一步压高度上限，
   保证底栏不被推出屏幕。这里用 800px 作阈值，正好覆盖 720/768 两档。 */
@media (max-height: 800px) {
    .form-grid {
        max-height: calc(100vh - 150px);
    }
    .icon-grid {
        max-height: 132px;
    }
    .block {
        margin-bottom: 12px;
    }
}

/* 颜色选择器弹层：Element Plus 默认挂到 body，这里只约束它不要超出视口右/下边。 */
:deep(.el-color-dropdown) {
    max-width: calc(100vw - 24px);
}
</style>
