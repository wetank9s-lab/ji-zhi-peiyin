<script setup lang="ts">
import BoxIcon from './BoxIcon.vue'
defineProps<{loading?:boolean;error?:string;empty?:boolean;title?:string;description?:string}>()
defineEmits<{(e:'retry'):void}>()
</script>
<template><view v-if="loading||error||empty" class="page-state" role="status"><view class="state-icon"><BoxIcon :name="error?'circle-alert':loading?'loader-circle':'audio-lines'" :size="30" /></view><text class="state-title">{{loading?'加载中':error?'暂时未能加载':title||'还没有内容'}}</text><text class="muted">{{error||description||(loading?'请稍等片刻':'')}}</text><button v-if="error" class="secondary" @tap="$emit('retry')">重新加载</button><slot /></view></template>
