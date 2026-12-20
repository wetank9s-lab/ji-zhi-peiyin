<template>
    <div class="peiyin-devtools">
        <el-alert type="warning" :closable="false" show-icon title="开发维护"
            description="以下页面面向开发与运维，请谨慎操作。" />

        <div class="dev-grid">
            <div class="dev-card" v-for="item in groups" :key="item.title">
                <div class="dev-title">{{ item.title }}</div>
                <div class="dev-links">
                    <el-link v-for="link in item.links" :key="link.path" type="primary" @click="go(link.path)">{{ link.text }}</el-link>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { useRouter } from 'vue-router'

const router = useRouter()
const go = (path: string) => router.push(path)

const groups = [
    {
        title: '权限与账号',
        links: [
            { text: '角色组管理', path: '/admin/auth/group' },
            { text: '菜单规则管理', path: '/admin/auth/rule' },
        ],
    },
    {
        title: '常规管理',
        links: [
            { text: '系统配置', path: '/admin/routine/config' },
            { text: '附件管理', path: '/admin/routine/attachment' },
        ],
    },
    {
        title: '数据安全',
        links: [
            { text: '数据回收站', path: '/admin/security/dataRecycle' },
            { text: '敏感数据修改记录', path: '/admin/security/sensitiveDataLog' },
            { text: '数据回收规则', path: '/admin/security/dataRecycleRule' },
            { text: '敏感字段规则', path: '/admin/security/sensitiveDataRule' },
        ],
    },
    {
        title: '开发工具',
        links: [
            { text: 'CRUD 代码生成', path: '/admin/crud/crud' },
            { text: '模块市场', path: '/admin/moduleStore/moduleStore' },
        ],
    },
]
</script>

<style scoped>
.dev-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
    gap: 12px;
    margin-top: 12px;
}
.dev-card {
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 10px;
    padding: 14px;
}
.dev-title {
    font-weight: 600;
    margin-bottom: 10px;
}
.dev-links {
    display: flex;
    flex-direction: column;
    gap: 8px;
    align-items: flex-start;
}
</style>
