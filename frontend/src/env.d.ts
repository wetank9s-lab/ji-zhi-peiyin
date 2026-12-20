/// <reference types="vite/client" />

declare module '*.vue' {
  import { DefineComponent } from 'vue'
  // eslint-disable-next-line @typescript-eslint/no-explicit-any, @typescript-eslint/ban-types
  const component: DefineComponent<{}, {}, any>
  export default component
}

// qrcode 只用到「把字符串画成 dataURL」这一个能力：不引入它自带的
// Node 版类型（依赖 fs/stream），H5 与小程序两端都能用。
declare module 'qrcode' {
  interface QrToDataUrlOptions {
    margin?: number
    width?: number
    scale?: number
    errorCorrectionLevel?: 'L' | 'M' | 'Q' | 'H'
    color?: { dark?: string; light?: string }
  }
  export function toDataURL(text: string, options?: QrToDataUrlOptions): Promise<string>
  export function toString(text: string, options?: QrToDataUrlOptions): Promise<string>
  const QRCode: {
    toDataURL: typeof toDataURL
    toString: typeof toString
  }
  export default QRCode
}

/** uni-app onLoad/onShow 的查询参数：值可能是任意类型，使用前必须自己收敛 */
type AnyObject = Record<string, unknown>
