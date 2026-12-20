// 本地静态检查：附件地址归一化的边界行为（不访问网络、不生成音频）
// 运行：npx esno scripts/check-media-url.ts
import { toStoragePath } from '../src/utils/media'

const HOSTS = ['127.0.0.1:8000']

const cases: Array<[string, string, string]> = [
    ['协议相对的本站地址', '//127.0.0.1:8000/storage/a.mp3', '/storage/a.mp3'],
    ['http 本站地址', 'http://127.0.0.1:8000/storage/a.mp3', '/storage/a.mp3'],
    ['https 本站地址', 'https://127.0.0.1:8000/storage/a.mp3', '/storage/a.mp3'],
    ['带查询串', '//127.0.0.1:8000/storage/a.mp3?x=1', '/storage/a.mp3?x=1'],
    ['站内相对路径', '/storage/a.mp3', '/storage/a.mp3'],
    ['外部 CDN 保留域名', 'https://cdn.example.com/voice/a.mp3', 'https://cdn.example.com/voice/a.mp3'],
    ['外部协议相对保留', '//cdn.example.com/voice/a.mp3', '//cdn.example.com/voice/a.mp3'],
    ['同主机不同端口保留', 'http://127.0.0.1:9000/storage/a.mp3', 'http://127.0.0.1:9000/storage/a.mp3'],
    ['空值', '', ''],
]

let fail = 0
for (const [name, input, expect] of cases) {
    const got = toStoragePath(input, HOSTS)
    const ok = got === expect
    if (!ok) fail++
    console.log((ok ? '  [PASS] ' : '  [FAIL] ') + name + ' → ' + JSON.stringify(got))
}
console.log(fail === 0 ? '\nALL PASS' : '\nFAILED: ' + fail)
if (fail > 0) process.exit(1)
