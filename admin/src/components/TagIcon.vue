<script setup lang="ts">
/**
 * 标签图标缩略图（后台专用，H5 内联 SVG）。
 *
 * 后台是纯 Web（BuildAdmin），不涉及小程序，所以这里只需要一条渲染通道：
 * 内联 <svg>，颜色由 style.color 控制（stroke=currentColor）。
 *
 * 路径数据来自 /@/static/tag-icons 的白名单——
 * 与用户端同一份数据源，避免"后台看到的图标和用户端不一样"。
 */
import { computed } from 'vue'
import { isTagIconKey, TAG_ICON_PATHS } from '/@/static/tag-icons'

const props = withDefaults(defineProps<{ iconKey?: string; size?: number }>(), {
    iconKey: '',
    size: 16,
})

const paths = computed(() => (isTagIconKey(props.iconKey) ? TAG_ICON_PATHS[props.iconKey] : []))
</script>

<template>
    <svg
        v-if="paths.length"
        :width="size"
        :height="size"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2.1"
        stroke-linecap="round"
        stroke-linejoin="round"
        class="tag-icon-svg"
    >
        <path v-for="(d, i) in paths" :key="i" :d="d" />
    </svg>
</template>

<style scoped>
.tag-icon-svg {
    display: inline-block;
    vertical-align: middle;
    flex-shrink: 0;
}
</style>
