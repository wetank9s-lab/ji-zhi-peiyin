import test from 'node:test'
import assert from 'node:assert/strict'
import {build} from 'esbuild'
const memory=new Map()
globalThis.uni={getStorageSync:k=>memory.has(k)?structuredClone(memory.get(k)):'',setStorageSync:(k,v)=>memory.set(k,structuredClone(v))}
const output=await build({entryPoints:['src/services/mock.ts'],bundle:true,write:false,platform:'node',format:'esm'})
const {mockApi}=await import('data:text/javascript;base64,'+Buffer.from(output.outputFiles[0].text).toString('base64'))
test('端到端演示：登录、生成幂等、兑换一次性、退出隔离、付款关闭',async()=>{
 const phone='13800000000'
 await assert.rejects(()=>mockApi.login(phone,'000000'))
 const session=await mockApi.login(phone,'123456');assert.equal(session.user.remainingCharacters,1000)
 const input={text:'你好，世界',voiceId:'demo-warm',speed:1,volume:1,pitch:0}
 const task=await mockApi.generate(input,'same-key')
 const replay=await mockApi.generate(input,'same-key')
 assert.equal(task.id,replay.id);assert.equal((await mockApi.me()).remainingCharacters,995)
 assert.equal((await mockApi.works()).length,1)
 assert.equal((await mockApi.work(task.id)).status,'running')
 const result=await mockApi.work(task.id);assert.equal(result.status,'succeeded');assert.equal(result.audioUrl,null);assert.equal(result.demo,true)
 await assert.rejects(()=>mockApi.download(task.id),/演示作品/)
 await mockApi.redeem('BOX-DEMO-7');assert.equal((await mockApi.me()).remainingCharacters,1995)
 await assert.rejects(()=>mockApi.redeem('BOX-DEMO-7'),/已使用/)
 await assert.rejects(()=>mockApi.generate({...input,text:'好'.repeat(2100)},'too-long'),/长度限制/)
 assert.equal((await mockApi.me()).remainingCharacters,1995)
 await assert.rejects(()=>mockApi.checkout('month','pay-key'),/不发起付款/)
 assert.equal((await mockApi.orders()).length,0)
 await mockApi.logout();await assert.rejects(()=>mockApi.me(),/登录/)
 await mockApi.login('13900000000','123456');assert.equal((await mockApi.works()).length,0)
 await mockApi.login(phone,'123456');assert.equal((await mockApi.me()).remainingCharacters,1995)
})
