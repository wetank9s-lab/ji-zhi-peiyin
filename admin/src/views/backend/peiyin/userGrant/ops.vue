<template>
    <div class="row-ops">
        <el-button link type="primary" @click="dlg?.open('grants')">查看权益</el-button>
        <el-button link type="primary" @click="dlg?.open('issue')">发放/补偿</el-button>
        <el-button link type="primary" @click="edit">编辑</el-button>
        <el-button link type="danger" @click="remove">删除</el-button>
        <GrantActions ref="dlg" :renderRow="renderRow" />
    </div>
</template>

<script setup lang="ts">
import { inject, ref } from 'vue'
import GrantActions from './actions.vue'
import type baTableClass from '/@/utils/baTable'

const props = defineProps<{ renderRow: any }>()
const baTable = inject('baTable') as baTableClass
const dlg = ref<any>(null)

const edit = () => baTable.onTableAction('edit', { row: props.renderRow })
const remove = () => baTable.onTableAction('delete', { row: props.renderRow })
</script>

<style scoped>
.row-ops {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    flex-wrap: nowrap;
}
.row-ops :deep(.el-button) {
    margin-left: 0;
}
</style>
