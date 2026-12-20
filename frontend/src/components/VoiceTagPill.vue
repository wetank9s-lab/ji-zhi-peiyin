<script setup lang="ts">
/**
 * 音色标签胶囊（PC / H5 / 微信小程序共用）。
 *
 * 设计取舍：
 *   - 样式全部来自后台配置（iconKey / bgColor / textColor），组件内**不写死任何标签颜色**。
 *     这正是本轮要消除的问题：上一版把 `color:#746047;background:#fffbdc` 写死在 CSS 里，
 *     每加一个语义标签都得改前端代码。
 *   - H5 用内联 <svg>（stroke=currentColor，颜色跟着 textColor 走）；
 *     小程序用 <image> 指向预制 PNG（位图没有 currentColor，按背景亮度择深/浅两版）。
 *   - 图标查不到 / key 不认识 / 渲染异常时，**降级为纯文字标签**，
 *     绝不隐藏整个标签，也不让图标失败阻塞列表渲染。
 */
import { computed } from 'vue';
import { isTagIconKey, TAG_ICON_PATHS, miniProgramIconSrc } from '../static/tag-icons';

/** 尺寸档位：pc 用于音色库卡片，h5 更紧凑，mini 用于名称旁的推荐标识 */
type PillSize = 'pc' | 'h5' | 'mini';

const props = withDefaults(
  defineProps<{
    /** 标签名 */
    name: string;
    /** 图标 key（白名单内才渲染，其余降级为纯文字） */
    iconKey?: string;
    /** 背景色 #RRGGBB */
    bgColor?: string;
    /** 文字色 #RRGGBB */
    textColor?: string;
    /** 尺寸档位：pc 用于音色库卡片，h5 更紧凑，mini 用于名称旁的推荐标识 */
    size?: PillSize;
    /** 名称截断宽度上限（px）。默认 84；需要更紧凑时由调用方收紧 */
    maxTextWidth?: number;
  }>(),
  { iconKey: '', bgColor: '#F5F6F5', textColor: '#555B55', size: 'pc', maxTextWidth: 84 }
);

/** 只有白名单内的 key 才渲染图标；空串/未知 key 一律纯文字 */
const validIcon = computed(() => (isTagIconKey(props.iconKey) ? props.iconKey : ''));

/** H5：内联 SVG 的路径数据 */
const iconPaths = computed(() => (validIcon.value ? TAG_ICON_PATHS[validIcon.value as keyof typeof TAG_ICON_PATHS] : []));

/** 小程序：按背景亮度选深/浅 PNG */
const mpIconSrc = computed(() => (validIcon.value ? miniProgramIconSrc(validIcon.value, props.bgColor) : ''));

/**
 * 用内联 style 绑定颜色。
 * 值来自服务端且已过 HEX 白名单校验（只含 # 与 0-9A-F），
 * 不是任意字符串拼接，因此不存在样式注入面。
 */
const pillStyle = computed(() => ({
  backgroundColor: props.bgColor,
  color: props.textColor,
}));

/** 图标尺寸：mini 改用 11px 与字号同档（9px 图标配 11px 文字会显得头重脚轻） */
const iconSize = computed(() => (props.size === 'pc' ? 13 : props.size === 'mini' ? 11 : 12));
</script>

<template>
  <view class="tag-pill" :class="`tag-pill--${size}`" :style="pillStyle">
    <!-- #ifdef H5 -->
    <svg
      v-if="validIcon"
      class="tag-pill-icon"
      :width="iconSize"
      :height="iconSize"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      stroke-width="2.1"
      stroke-linecap="round"
      stroke-linejoin="round"
      aria-hidden="true"
      focusable="false"
    >
      <path v-for="(d, i) in iconPaths" :key="i" :d="d" />
    </svg>
    <!-- #endif -->

    <!-- #ifndef H5 -->
    <image
      v-if="mpIconSrc"
      class="tag-pill-icon"
      :src="mpIconSrc"
      :style="{ width: iconSize + 'px', height: iconSize + 'px' }"
      mode="aspectFit"
      aria-hidden="true"
    />
    <!-- #endif -->

    <text class="tag-pill-text" :style="{ maxWidth: maxTextWidth + 'px' }">{{ name }}</text>
  </view>
</template>

<style scoped>
.tag-pill {
  display: inline-flex;
  align-items: center;
  flex-shrink: 0;
  border-radius: 999px;
  white-space: nowrap;
  /* 字号与内距写在下面两档里，便于 PC/H5 分别收紧 */
}
.tag-pill--pc {
  height: 22px;
  padding: 0 8px;
  gap: 4px;
  font-size: 11px;
  line-height: 22px;
}
.tag-pill--h5 {
  height: 20px;
  padding: 0 7px;
  gap: 3px;
  font-size: 10px;
  line-height: 20px;
}
/* 名称旁的推荐标识：只保留「小标记」的视觉权重，不与卡片标签行争空间。
   仍读同一份后台配色，不因为变小就退回硬编码颜色。

   字号从 9px 提到 11px（第八轮 P1）：
   9px 在手机上已经低于可读下限——中文「推荐」两字在 9px 时笔画糊成一团，
   运营标识反而看不清就等于失效。11px 是可读性与紧凑性的折中点：
   名称行是 `align-items:center`，行高由 16px 的名称（line-height 23px）撑开，
   所以胶囊从 16px 抬到 20px **不会抬高整行高度**，不会挤压试听/选用。 */
.tag-pill--mini {
  height: 20px;
  padding: 0 6px;
  gap: 3px;
  font-size: 11px;
  line-height: 20px;
}
.tag-pill-icon {
  flex-shrink: 0;
  display: inline-block;
  vertical-align: middle;
}
.tag-pill-text {
  font-size: inherit;
  line-height: inherit;
  color: inherit;
  /* 单个标签名过长时截断，避免把卡片撑破。
     上限由调用方通过 maxTextWidth 传（默认 84px，正常标签名 ≤12 字极少触发；
     H5 单行布局会按真实可用宽度算一个更紧的上限）。 */
  overflow: hidden;
  text-overflow: ellipsis;
}
</style>
