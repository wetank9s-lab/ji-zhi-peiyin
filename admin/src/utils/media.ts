/**
 * 附件地址归一化。
 *
 * 只有「确实属于本服务附件域名」的绝对地址才转成站内相对路径；
 * 外部素材 / CDN 地址保留原样，不能把任意绝对 URL 都截成本站路径。
 */
export function toStoragePath(raw: string, allowedHosts: string[]): string {
    const s = String(raw || '').trim()
    if (!s) return ''
    // 相对路径或裸路径：原样返回，交给调用方按站点根解析
    if (!/^(https?:)?\/\//i.test(s)) return s

    let parsed: URL
    try {
        parsed = new URL(s.startsWith('//') ? 'http:' + s : s)
    } catch {
        return s
    }
    if (!allowedHosts.includes(parsed.host)) return s
    return parsed.pathname + parsed.search
}
