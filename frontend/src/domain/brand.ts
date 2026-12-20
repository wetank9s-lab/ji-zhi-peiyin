// 产品名称的唯一来源（前端静态文案用）。
// 运行期文案应优先读 /v1/config 的 brand 字段，避免各处硬编码。
export const PRODUCT_NAME = '极致配音'
export const LOGIN_TITLE = `登录${PRODUCT_NAME}`

declare const __APP_VERSION__: string
declare const __APP_BUILD__: string
/** 版本号与构建标识：设置页展示，启动时打进日志，真机反馈必须带上它 */
export const APP_VERSION = typeof __APP_VERSION__ === 'string' ? __APP_VERSION__ : '0.0.0'
export const APP_BUILD = typeof __APP_BUILD__ === 'string' ? __APP_BUILD__ : 'dev'
export const APP_LABEL = `v${APP_VERSION} · ${APP_BUILD}`
