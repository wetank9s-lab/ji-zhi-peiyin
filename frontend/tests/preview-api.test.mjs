import test from 'node:test'
import assert from 'node:assert/strict'
import {build} from 'esbuild'
let writes=0
globalThis.uni={getStorageSync:()=>'',setStorageSync:()=>{writes++},removeStorageSync:()=>{}}
const output=await build({entryPoints:['src/services/api.ts'],bundle:true,write:false,platform:'node',format:'esm',define:{'import.meta.env.VITE_API_MODE':'"mock"','import.meta.env.VITE_API_BASE_URL':'"https://api.example.com"'}})
const {api}=await import('data:text/javascript;base64,'+Buffer.from(output.outputFiles[0].text).toString('base64'))
test('未接后端时，不发假短信、不假登录、不产生模拟扣量或付款成功',async()=>{
 const config=await api.config();assert.equal(config.capabilities.smsLogin,false);assert.equal(config.capabilities.checkout,false)
 assert.equal((await api.voices()).length,3)
 for(const action of [()=>api.sendCode('13800000000'),()=>api.login('13800000000','123456'),()=>api.generate({text:'你好',voiceId:'demo-warm',speed:1,volume:1,pitch:0},'key'),()=>api.redeem('BOX-DEMO-7'),()=>api.checkout('month','key')]){
  await assert.rejects(action,e=>e.code==='SERVICE_UNAVAILABLE')
 }
 assert.equal(writes,0);assert.deepEqual(await api.works(),[]);assert.deepEqual(await api.orders(),[])
})
