<script setup lang="ts">
withDefaults(defineProps<{name:string;size?:number;light?:boolean}>(),{size:20,light:false})
</script>
<template><image :src="`/static/icons/${name}${light?'-light':''}.png`" :style="{width:size+'px',height:size+'px'}" mode="aspectFit" class="box-icon" aria-hidden="true" /></template>
<style scoped>.box-icon{flex-shrink:0;vertical-align:middle;display:inline-block}</style>
