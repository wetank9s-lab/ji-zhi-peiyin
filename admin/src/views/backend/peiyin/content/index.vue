<template>
    <div class="peiyin-content">
        <el-alert type="info" :closable="false" show-icon title="内容管理（只读）"
            description="只读，不在此处修改用户内容。" />

        <el-row :gutter="12" style="margin: 12px 0">
            <el-col :span="6"><el-card shadow="never"><div class="metric"><div class="label">作品总数</div><div class="value">{{ data.works }}</div></div></el-card></el-col>
            <el-col :span="6"><el-card shadow="never"><div class="metric"><div class="label">任务总数</div><div class="value">{{ data.tasks }}</div></div></el-card></el-col>
            <el-col :span="6"><el-card shadow="never"><div class="metric"><div class="label">成功任务</div><div class="value">{{ data.byStatus.succeeded || 0 }}</div></div></el-card></el-col>
            <el-col :span="6"><el-card shadow="never"><div class="metric"><div class="label">失败任务</div><div class="value">{{ data.byStatus.failed || 0 }}</div></div></el-card></el-col>
        </el-row>

        <el-divider content-position="left">音色</el-divider>
        <el-table :data="data.voices" border size="small" empty-text="暂无音色">
            <el-table-column prop="id" label="标识" width="160" />
            <el-table-column prop="name" label="名称" width="160" />
            <el-table-column prop="description" label="说明" />
        </el-table>

        <el-divider content-position="left">最近作品</el-divider>
        <el-table :data="data.recent" border size="small" empty-text="暂无作品">
            <el-table-column prop="id" label="ID" width="70" />
            <el-table-column prop="user_id" label="用户" width="80" />
            <el-table-column prop="title" label="标题" min-width="160" />
            <el-table-column prop="status" label="状态" width="100" />
            <el-table-column prop="characters" label="字符" width="90" />
            <el-table-column prop="created_at" label="创建时间" width="170" />
        </el-table>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive } from 'vue'
import createAxios from '/@/utils/axios'

const data = reactive<any>({ works: 0, tasks: 0, byStatus: {}, voices: [], recent: [] })

const load = async () => {
    const res: any = await createAxios({ url: '/admin/peiyin.Content/index', method: 'get' })
    Object.assign(data, res.data || {})
}
onMounted(load)
</script>

<style scoped>
.metric .label {
    font-size: 13px;
    color: var(--el-text-color-secondary);
}
.metric .value {
    font-size: 24px;
    font-weight: 600;
    margin-top: 6px;
}
</style>
