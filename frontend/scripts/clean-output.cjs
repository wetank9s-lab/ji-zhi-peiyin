// 仅清理指定平台的本地编译产物，避免交付旧哈希资源。
const fs = require('node:fs')
const path = require('node:path')
const platform = process.argv[2]
if (!['h5', 'mp-weixin'].includes(platform)) throw new Error('Unknown build platform')
fs.rmSync(path.resolve(__dirname, '../dist/build', platform), { recursive: true, force: true })
