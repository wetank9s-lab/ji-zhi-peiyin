<template>
    <div class="peiyin-settings">
        <el-alert type="info" :closable="false" show-icon title="基础设置（只读）"
            description="只读，随版本发布。" />

        <el-descriptions :column="2" border size="small" style="margin-top: 12px">
            <el-descriptions-item label="产品名称">{{ data.brand }}</el-descriptions-item>
            <el-descriptions-item label="单次文案上限">{{ data.maxTextLength }} 字符</el-descriptions-item>
            <el-descriptions-item label="作品保存期">{{ data.retentionDays }} 天</el-descriptions-item>
            <el-descriptions-item label="登录状态有效期">{{ data.sessionHours }} 小时</el-descriptions-item>
            <el-descriptions-item label="注册体验">
                {{ data.trial?.enabled ? (data.trial.days + ' 天 / ' + data.trial.characters + ' 字') : '已关闭' }}
            </el-descriptions-item>
            <el-descriptions-item label="客服联系方式">{{ data.supportReady ? '已配置' : '未配置' }}</el-descriptions-item>
            <el-descriptions-item label="短信总闸">{{ data.smsEnabled ? '开启' : '关闭' }}</el-descriptions-item>
            <el-descriptions-item label="短信通道">{{ data.smsConfigured ? '已配置' : '未配置' }}</el-descriptions-item>
            <el-descriptions-item label="协议线上版本">
                v{{ data.legal?.terms || 0 }} / v{{ data.legal?.privacy || 0 }}
                <el-tag v-if="!(data.legal?.terms && data.legal?.privacy)" size="small" type="info" style="margin-left: 6px">未发布，登录关闭</el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="下载鉴权">{{ data.downloadRequiresLogin ? '需登录 + 归属校验' : '—' }}</el-descriptions-item>
        </el-descriptions>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive } from 'vue'
import createAxios from '/@/utils/axios'

const data = reactive<any>({ trial: {}, legal: {} })

const load = async () => {
    const res: any = await createAxios({ url: '/admin/peiyin.Settings/index', method: 'get' })
    Object.assign(data, res.data || {})
}
onMounted(load)
</script>
