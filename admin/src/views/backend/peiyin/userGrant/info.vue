<template>
    <div class="user-info-cell" :title="fullText">
        <div class="ui-main">{{ nickname }}</div>
        <div class="ui-sub">{{ safeUsername }}</div>
    </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'

const props = defineProps<{ renderRow: any }>()

// 用户名里若带完整手机号，展示时同样脱敏，避免从这一列泄露
const safeUsername = computed(() => {
    const u = String(props.renderRow?.username || '')
    return u.replace(/(1\d{2})\d{4}(\d{4})/g, '$1****$2')
})
const nickname = computed(() => String(props.renderRow?.nickname || '') || '未命名')
const fullText = computed(() => `${nickname.value}（${safeUsername.value}）`)
</script>

<style scoped>
.user-info-cell {
    min-width: 0;
    line-height: 1.4;
}
.ui-main,
.ui-sub {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.ui-main {
    font-size: 14px;
    font-weight: 400;
}
.ui-sub {
    font-size: 13px;
    color: var(--el-text-color-secondary);
}
</style>
