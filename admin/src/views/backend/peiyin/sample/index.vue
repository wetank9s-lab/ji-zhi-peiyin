<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">配音示例</div>
            <div class="page-title-desc">
                这里维护用户端「配音示例」里可选的文案。示例只把文字填进输入框，不触发合成、不消耗字符；用户点选后仍可自由编辑。
            </div>
        </div>

        <div class="list-bar">
            <el-button type="primary" @click="openForm()">新增示例</el-button>
            <el-button @click="load">刷新</el-button>
            <el-select v-model="filter.status" placeholder="全部状态" clearable style="width: 130px" @change="load">
                <el-option label="已发布" value="1" />
                <el-option label="草稿" value="0" />
            </el-select>
            <el-select v-model="filter.category" placeholder="全部分类" clearable style="width: 150px" @change="load">
                <el-option v-for="c in categories" :key="c" :label="c" :value="c" />
            </el-select>
            <el-input
                v-model="filter.keyword"
                placeholder="搜标题或正文"
                clearable
                style="width: 200px"
                @keyup.enter="load"
                @clear="load"
            />
            <el-button @click="load">搜索</el-button>
            <span class="bar-hint">
                共 {{ rows.length }} 条，排序数字越大越靠前；只有「已发布」的条目才会出现在用户端
            </span>
        </div>

        <el-table :data="rows" border size="small" empty-text="暂无示例">
            <el-table-column label="图标" width="70" align="center">
                <template #default="{ row }">
                    <span class="icon-preview">{{ iconLabel(row.iconKey) }}</span>
                </template>
            </el-table-column>
            <el-table-column label="标题" min-width="150">
                <template #default="{ row }">
                    <span class="one-line strong">{{ row.title }}</span>
                    <el-tag v-if="row.status !== 1" type="info" size="small" class="ml6">草稿</el-tag>
                </template>
            </el-table-column>
            <el-table-column prop="summary" label="说明" min-width="140" show-overflow-tooltip />
            <el-table-column label="正文预览" min-width="220">
                <template #default="{ row }">
                    <span class="one-line muted">{{ preview(row.content) }}</span>
                </template>
            </el-table-column>
            <el-table-column label="字数" width="70" align="right">
                <template #default="{ row }">{{ row.chars }}</template>
            </el-table-column>
            <el-table-column prop="category" label="分类" width="100">
                <template #default="{ row }">
                    <span :class="{ muted: !row.category }">{{ row.category || '未分类' }}</span>
                </template>
            </el-table-column>
            <el-table-column prop="terminalText" label="适用终端" width="150" />
            <el-table-column prop="sort" label="排序" width="70" align="right" />
            <el-table-column label="操作" width="200" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" @click="openForm(row)">编辑</el-button>
                    <el-button link type="primary" @click="toggle(row)">{{ row.status === 1 ? '下架' : '发布' }}</el-button>
                    <el-button link type="danger" @click="remove(row)">删除</el-button>
                </template>
            </el-table-column>
        </el-table>

        <el-dialog v-model="dialog" :title="form.id ? '编辑示例' : '新增示例'" width="640px" @closed="reset">
            <el-form :model="form" label-width="96px" class="set-form">
                <el-form-item label="标题">
                    <el-input v-model="form.title" class="field" :maxlength="limits.maxTitle" show-word-limit placeholder="如：产品介绍 / 睡前故事" />
                    <div class="block-help">列表里显示的名字，用户靠它挑内容，建议 4～10 个字。</div>
                </el-form-item>
                <el-form-item label="一句话说明">
                    <el-input v-model="form.summary" class="field" :maxlength="limits.maxSummary" show-word-limit placeholder="可留空" />
                    <div class="block-help">选填。填了会显示在标题下方，用来告诉用户这段文案适合什么场景。</div>
                </el-form-item>
                <el-form-item label="示例文案">
                    <el-input
                        v-model="form.content"
                        type="textarea"
                        :rows="7"
                        :maxlength="limits.maxContent"
                        show-word-limit
                        placeholder="点击示例后填入编辑框的完整文字，可以换行"
                    />
                    <div class="block-help">
                        这段文字会原样填进编辑框。字数按字符数计算，与编辑框里的计数规则一致。
                    </div>
                </el-form-item>
                <el-form-item label="所属分类">
                    <el-input v-model="form.category" class="field" maxlength="20" placeholder="如：广告 / 有声书（可留空）" list="sample-cats" />
                    <datalist id="sample-cats">
                        <option v-for="c in categories" :key="c" :value="c" />
                    </datalist>
                    <div class="block-help">自由填写，用户端按出现过的分类生成筛选条；留空的条目归到「全部」里。</div>
                </el-form-item>
                <el-form-item label="图标">
                    <el-select v-model="form.iconKey" style="width: 220px">
                        <el-option v-for="i in icons" :key="i.value" :label="`${i.label}（${i.value}）`" :value="i.value" />
                    </el-select>
                    <div class="icon-strip">
                        <span v-for="i in icons" :key="i.value" class="icon-chip" :class="{ on: form.iconKey === i.value }">
                            {{ i.label }}
                        </span>
                    </div>
                    <div class="block-help">
                        图标只存名称，用户端用内置图形渲染；选错了也只会回落成文档图标，不会出现空白。
                    </div>
                </el-form-item>
                <el-form-item label="适用终端">
                    <el-checkbox-group v-model="form.terminals">
                        <el-checkbox v-for="t in terminals" :key="t.value" :value="t.value" :label="t.value">{{ t.label }}</el-checkbox>
                    </el-checkbox-group>
                    <div class="block-help">全部不勾 = 所有终端都显示，这是默认行为。</div>
                </el-form-item>
                <el-form-item label="排序">
                    <el-input-number v-model="form.sort" :min="0" :max="9999" />
                    <span class="hint-inline">数字越大越靠前</span>
                </el-form-item>
                <el-form-item label="立即发布">
                    <el-switch v-model="form.published" />
                    <div class="block-help">关闭则存为草稿，用户端看不到。</div>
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
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'

defineOptions({ name: 'peiyin/sample' })

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const rows = ref<any[]>([])
const categories = ref<string[]>([])
const icons = ref<any[]>([])
const terminals = ref<any[]>([])
const limits = reactive({ maxTitle: 40, maxSummary: 80, maxContent: 600 })

const filter = reactive({ status: '', category: '', keyword: '' })

const dialog = ref(false)
const saving = ref(false)
const form = reactive<any>({
    id: 0, title: '', summary: '', content: '', category: '',
    iconKey: 'file-text', terminals: [] as string[], sort: 0, published: true,
})

const iconMap = computed<Record<string, string>>(() => {
    const m: Record<string, string> = {}
    icons.value.forEach((i) => { m[i.value] = i.label })
    return m
})
const iconLabel = (k: string) => iconMap.value[k] || '文档'
const preview = (s: string) => String(s || '').replace(/\s+/g, ' ').slice(0, 60)

const load = async () => {
    const params: any = {}
    if (filter.status !== '') params.status = filter.status
    if (filter.category) params.category = filter.category
    if (filter.keyword) params.keyword = filter.keyword
    const res: any = await get('/admin/peiyin.Sample/index', params)
    const d = res.data || {}
    rows.value = d.list || []
    categories.value = d.categories || []
    icons.value = d.icons || []
    terminals.value = d.terminals || []
    limits.maxTitle = Number(d.maxTitle || 40)
    limits.maxSummary = Number(d.maxSummary || 80)
    limits.maxContent = Number(d.maxContent || 600)
}

const reset = () => {
    Object.assign(form, {
        id: 0, title: '', summary: '', content: '', category: '',
        iconKey: 'file-text', terminals: [], sort: 0, published: true,
    })
}

const openForm = (row?: any) => {
    reset()
    if (row) {
        Object.assign(form, {
            id: row.id,
            title: row.title,
            summary: row.summary,
            content: row.content,
            category: row.category,
            iconKey: row.iconKey || 'file-text',
            terminals: String(row.terminals || '').split(',').filter((s: string) => !!s),
            sort: Number(row.sort || 0),
            published: Number(row.status) === 1,
        })
    }
    dialog.value = true
}

const save = async () => {
    if (!String(form.title || '').trim()) {
        ElMessage.error('请填写示例标题')
        return
    }
    if (!String(form.content || '').trim()) {
        ElMessage.error('请填写示例文案')
        return
    }
    saving.value = true
    try {
        await post('/admin/peiyin.Sample/save', {
            id: form.id,
            title: form.title,
            summary: form.summary,
            content: form.content,
            category: form.category,
            iconKey: form.iconKey,
            sort: form.sort,
            status: form.published ? 1 : 0,
            terminals: form.terminals.join(','),
        })
        ElMessage.success('已保存')
        dialog.value = false
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

const toggle = async (row: any) => {
    const next = Number(row.status) === 1 ? 0 : 1
    try {
        await post('/admin/peiyin.Sample/status', { id: row.id, status: next })
        ElMessage.success(next === 1 ? '已发布，用户端立即可见' : '已下架，用户端不再展示')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    }
}

const remove = async (row: any) => {
    try {
        await ElMessageBox.confirm(
            `确定删除示例「${row.title}」？删除后用户端立即不再展示，且无法恢复。建议只是暂时不需要时改为下架。`,
            '删除确认',
            { type: 'warning' }
        )
    } catch {
        return
    }
    try {
        await post('/admin/peiyin.Sample/delete', { id: row.id })
        ElMessage.success('已删除')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '删除失败')
    }
}

onMounted(load)
</script>

<style scoped>
.ml6 {
    margin-left: 6px;
}
.one-line {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.strong {
    font-weight: 600;
}
.muted {
    color: var(--el-text-color-secondary);
}
.icon-preview {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}
.icon-strip {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
}
.icon-chip {
    padding: 2px 8px;
    font-size: 12px;
    border-radius: 10px;
    background: var(--el-fill-color-light);
    color: var(--el-text-color-secondary);
}
.icon-chip.on {
    background: var(--el-color-primary-light-8);
    color: var(--el-color-primary);
}
</style>
