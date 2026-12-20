/**
 * 音色标签图标登记表（H5 SVG 路径 + 小程序 PNG 资源 + 配色策略）。
 *
 * 为什么需要这张表，而不直接用 <image src>：
 *   标签图标要在 H5 与微信小程序两端都正确显示，而两端能力不同：
 *     H5        -> 内联 <svg>，stroke="currentColor"，颜色随标签文字色自动变化
 *     小程序    -> <image src="...">，PNG 是位图，**没有 currentColor 这个概念**
 *
 *   项目既有做法（见 SoundParamIcon.vue）就是「同一语义、两条渲染通道」。
 *   本轮沿用同一思路，并额外解决一个既有方案没碰到的问题：
 *   标签背景色是运营可配的（可能深可能浅），单色 PNG 在某种背景上必然看不清。
 *
 *   因此小程序端准备**深/浅两份 PNG**，按标签背景的亮度二选一：
 *     背景偏亮 -> 用深色图标（#24251D）
 *     背景偏暗 -> 用浅色图标（#FFFBDC）
 *   这是"真实可用的着色"，而不是谎称任意自定义色值下图标都完全同步着色
 *   （位图无法做到——这点必须在交付里如实说明）。
 *
 * 增删图标要三处同步：
 *   1. 本表 TAG_ICON_KEYS / TAG_ICON_LABELS
 *   2. src/static/icons/svg/<key>.svg  （H5 内联 SVG 的路径来源）
 *   3. 由 .local/make_tag_icons_png.cjs 派生 <key>.png 与 <key>-light.png（小程序用）
 *   以及后端 app/common/service/peiyin/TagStyle.php 的 ICONS 常量。
 *   scripts/check-icons.cjs 会在构建前交叉校验这几处是否一致。
 */

/** 图标键（顺序即后台选择器里的展示顺序） */
export const TAG_ICON_KEYS = [
  'star', 'mic', 'user-round', 'audio-lines', 'volume-2', 'book-open',
  'megaphone', 'graduation-cap', 'radio', 'sparkles', 'headphones', 'badge-check',
] as const;

export type TagIconKey = (typeof TAG_ICON_KEYS)[number];

/** 中文名：用于后台图标选择器展示 */
export const TAG_ICON_LABELS: Record<string, string> = {
  star: '推荐',
  mic: '声音',
  'user-round': '人声属性',
  'audio-lines': '声音表现',
  'volume-2': '音量响亮',
  'book-open': '故事旁白',
  megaphone: '宣传推广',
  'graduation-cap': '知识解说',
  radio: '广播',
  sparkles: '特色声音',
  headphones: '试听',
  'badge-check': '精选',
};

/**
 * H5 内联 SVG 的路径数据。
 *
 * ⚠️ 这里存的是**路径字符串**，不是外部 SVG 文件内容。
 * 原因：小程序编译时 <image src="/static/icons/x.svg"> 不生效，而 v-html 拼 SVG
 * 在小程序里也不会渲染。所以 H5 走内联 <svg>（数据来自本表），
 * 小程序走 <image>（src 指向 PNG）。两端各自走自己那条路，互不干扰。
 *
 * 取值必须与 src/static/icons/svg/<key>.svg 的内容一致
 * （同 viewBox 0 0 24 24、stroke-width 1.75、round 端点）。
 */
export const TAG_ICON_PATHS: Record<TagIconKey, string[]> = {
  star: [
    'M11.5 3.2 14.1 8.5 19.9 9.3 15.7 13.4 16.7 19.1 11.5 16.4 6.3 19.1 7.3 13.4 3.1 9.3 8.9 8.5Z',
  ],
  mic: [
    'M12 3.4a2.6 2.6 0 0 0-2.6 2.6v4.4a2.6 2.6 0 0 0 5.2 0V6a2.6 2.6 0 0 0-2.6-2.6Z',
    'M6.6 10.6v.6a5.4 5.4 0 0 0 10.8 0v-.6',
    'M12 16.6v3.2',
  ],
  'user-round': [
    'M19.4 20.2a7.6 7.6 0 0 0-14.8 0',
    'M12 4.2a3.8 3.8 0 1 1 0 7.6 3.8 3.8 0 0 1 0-7.6Z',
  ],
  'audio-lines': [
    'M3.4 10v4',
    'M7.2 6.6v10.8',
    'M11 3.4v17.2',
    'M14.8 7.4v9.2',
    'M18.6 9.4v5.2',
    'M22.4 11v2',
  ],
  'volume-2': [
    'M11 5.2 6.6 8.6H3.6a.8.8 0 0 0-.8.8v5.2a.8.8 0 0 0 .8.8h3L11 18.8a.6.6 0 0 0 .98-.47V5.67A.6.6 0 0 0 11 5.2Z',
    'M15.4 9.1a4 4 0 0 1 0 5.8',
    'M18.3 6.4a8 8 0 0 1 0 11.2',
  ],
  'book-open': [
    'M12 6.6C10.6 5.4 8.6 4.8 6.2 4.8H3.6a.6.6 0 0 0-.6.6v11.4a.6.6 0 0 0 .6.6h2.6c2.4 0 4.4.6 5.8 1.8',
    'M12 6.6c1.4-1.2 3.4-1.8 5.8-1.8h2.6a.6.6 0 0 1 .6.6v11.4a.6.6 0 0 1-.6.6h-2.6c-2.4 0-4.4.6-5.8 1.8',
  ],
  megaphone: [
    'M20.6 5.2v13.6a.8.8 0 0 1-1.32.6L15 15.2H9.4l-3.9 5.3a.8.8 0 0 1-1.16.16l-1.3-1a.8.8 0 0 1-.16-1.16l3.3-4.5a5.2 5.2 0 0 1 .22-6.2L14.9 3.3a.8.8 0 0 1 1.32.6Z',
    'M9.4 15.2a5.2 5.2 0 0 1 0-6.2',
  ],
  'graduation-cap': [
    'M12 4 2.6 8.8 12 13.6l9.4-4.8L12 4Z',
    'M6.2 11v4.6c0 1.6 2.6 2.9 5.8 2.9s5.8-1.3 5.8-2.9V11',
  ],
  radio: [
    'M12 3.6v16.8',
    'M8.4 20.4 12 3.6l3.6 16.8',
    'M7.2 14.4h9.6',
    'M5.6 9.2a8.4 8.4 0 0 1 0-2',
    'M2.8 11.6a13.2 13.2 0 0 1 0-6.8',
    'M18.4 9.2a8.4 8.4 0 0 0 0-2',
    'M21.2 11.6a13.2 13.2 0 0 0 0-6.8',
  ],
  sparkles: [
    'M11.4 3.4 13 8 17.6 9.6 13 11.2 11.4 15.8 9.8 11.2 5.2 9.6 9.8 8Z',
    'M18.4 14.6 19.2 17 21.6 17.8 19.2 18.6 18.4 21 17.6 18.6 15.2 17.8 17.6 17Z',
  ],
  headphones: [
    'M4 15.4v-3a8 8 0 0 1 16 0v3',
    'M4 15.4a1.8 1.8 0 0 1 1.8-1.8h.6a1.2 1.2 0 0 1 1.2 1.2v4a1.2 1.2 0 0 1-1.2 1.2h-.6A1.8 1.8 0 0 1 4 18.2Z',
    'M20 15.4a1.8 1.8 0 0 0-1.8-1.8h-.6a1.2 1.2 0 0 0-1.2 1.2v4a1.2 1.2 0 0 0 1.2 1.2h.6a1.8 1.8 0 0 0 1.8-1.8Z',
  ],
  'badge-check': [
    'M12 2.8 14.2 4.4 16.9 4.2 17.8 6.7 20.2 8 19.6 10.6 20.8 13 18.8 14.8 18.2 17.5 15.5 17.9 13.8 20.1 11.4 19.1 8.8 19.9 7.4 17.6 4.8 16.6 4.9 13.9 3.2 11.8 4.8 9.7 4.8 7 7.5 6.2 8.9 3.9Z',
    'M9 12.2 11 14.2 15.2 10',
  ],
};

/** 是否为白名单内的合法图标键（未知 key 一律降级为无图标，绝不拼任意路径） */
export function isTagIconKey(key: unknown): key is TagIconKey {
  return typeof key === 'string' && (TAG_ICON_KEYS as readonly string[]).includes(key);
}

/** #RRGGBB -> 0~1 相对亮度，用于决定小程序端用深色还是浅色 PNG */
export function colorLuminance(hex: string): number {
  const h = String(hex || '').replace('#', '');
  if (h.length !== 6) return 1; // 解析不了就当亮背景，用深色图标（安全默认）
  const ch = [0, 2, 4].map((i) => {
    const v = parseInt(h.slice(i, i + 2), 16) / 255;
    return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * ch[0] + 0.7152 * ch[1] + 0.0722 * ch[2];
}

/**
 * 小程序端该用哪份 PNG。
 *
 * 阈值 0.18 是经验值：低于它（深色背景）用浅色图标，否则用深色图标。
 * 这与后端 TagStyle::readableTextOn 的判定阈值保持一致，
 * 保证「文字选白还是选黑」与「图标选深还是选浅」总是同向，不会出现
 * 白字配深色图标这种割裂组合。
 */
export function miniProgramIconSrc(key: string, bgColor: string): string {
  const suffix = colorLuminance(bgColor) > 0.18 ? '' : '-light';
  return `/static/icons/${key}${suffix}.png`;
}
