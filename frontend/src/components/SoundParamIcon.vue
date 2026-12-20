<script setup lang="ts">
/**
 * 声音调节参数图标（语速 / 音量 / 音调）。
 *
 * 为什么单独做一个组件，而不复用 BoxIcon：
 * BoxIcon 被 9 个页面、56 处引用，它的契约是「name -> /static/icons/name.png」。
 * 本轮要求 H5 用**真实 SVG 矢量**（缩放到 14~16px 时笔画不被位图糊掉、可继承 currentColor），
 * 而小程序 <image> 不支持内联 <svg>。要同时满足两端，只能让「同一份语义」
 * 按平台走两条渲染通道，而不是把 BoxIcon 改造成既能又不确定能不能：
 *
 *   H5        -> 内联 <svg>（真矢量，stroke=currentColor，颜色随父级文字色）
 *   MP-WEIXIN -> <image src="/static/icons/<name>.png">（72x72 位图，由同一份 SVG 栅格化而来）
 *
 * 两端的路径定义完全同源（src/static/icons/svg/*.svg），只是输出格式不同，
 * 所以视觉上对齐：24 viewBox、stroke-width 1.75、round 端点、round 折角。
 *
 * 新增参数时：先在 src/static/icons/svg/ 放 SVG，跑 .local/make_sound_icons.cjs
 * 派生 PNG，再在下面 PATHS 里登记同名条目。构建前置脚本会校验两处都在。
 */
withDefaults(
  defineProps<{ name: 'gauge' | 'speaker-wave' | 'pitch-wave'; size?: number }>(),
  { size: 15 }
);

// 与 svg/ 目录下的源文件逐路径对应，避免用 v-html 拼接不可控字符串
const PATHS: Record<string, string[]> = {
  gauge: [
    'M3 17a9 9 0 1 1 18 0',
    'M12 17 16 11.5',
    'M5.2 9.4 6.4 10.1',
    'M12 6.2v1.5',
    'M18.8 9.4 17.6 10.1',
  ],
  'speaker-wave': [
    'M11 5.2 6.6 8.6H3.6a.8.8 0 0 0-.8.8v5.2a.8.8 0 0 0 .8.8h3L11 18.8a.6.6 0 0 0 .98-.47V5.67A.6.6 0 0 0 11 5.2Z',
    'M15.4 9.1a4 4 0 0 1 0 5.8',
    'M18.3 6.4a8 8 0 0 1 0 11.2',
  ],
  'pitch-wave': [
    'M2.6 12.4c1.6 0 1.6-3.2 3.2-3.2s1.6 6.4 3.2 6.4 1.6-8.4 3.2-8.4 1.6 6.6 3.2 6.6 1.6-4.6 3.2-4.6 1.6 3.2 2.8 3.2',
  ],
};
// gauge 中心的圆点用 <circle> 单独画（fill 实心），坐标与 SVG 源文件一致
const GAUGE_DOT = { cx: 12, cy: 17, r: 1.4 };
</script>

<template>
  <!-- #ifdef H5 -->
  <svg
    class="sound-param-icon"
    :width="size"
    :height="size"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.75"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
    focusable="false"
  >
    <path v-for="(d, i) in PATHS[name]" :key="i" :d="d" />
    <circle
      v-if="name === 'gauge'"
      :cx="GAUGE_DOT.cx"
      :cy="GAUGE_DOT.cy"
      :r="GAUGE_DOT.r"
      fill="currentColor"
      stroke="none"
    />
  </svg>
  <!-- #endif -->

  <!-- #ifndef H5 -->
  <image
    class="sound-param-icon"
    :src="`/static/icons/${name}.png`"
    :style="{ width: size + 'px', height: size + 'px' }"
    mode="aspectFit"
    aria-hidden="true"
  />
  <!-- #endif -->
</template>

<style scoped>
.sound-param-icon {
  flex-shrink: 0;
  display: inline-block;
  vertical-align: middle;
}
/* uni-app 把 <image> 编译成 <uni-image>，其内部 img 绝对定位，
   不显式撑开容器高度的话在小程序里会塌成 0 高——图标「存在但不显示」的典型坑 */
/* #ifndef H5 */
.sound-param-icon {
  width: 15px;
  height: 15px;
}
/* #endif */
</style>
