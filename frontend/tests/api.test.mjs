import test from 'node:test'
import assert from 'node:assert/strict'
import {build} from 'esbuild'
let response={statusCode:200,data:{code:'OK',data:{id:'user'}}},networkError=false,cleared=false
globalThis.uni={getStorageSync:()=>'',setStorageSync:()=>{},removeStorageSync:()=>{cleared=true},request:options=>{networkError?options.fail({}):options.success(response)}}
const result=await build({entryPoints:['src/services/api.ts'],bundle:true,write:false,platform:'node',format:'esm',define:{'import.meta.env.VITE_API_MODE':'"live"','import.meta.env.VITE_API_BASE_URL':'"https://api.example.com"'}})
const {api}=await import('data:text/javascript;base64,'+Buffer.from(result.outputFiles[0].text).toString('base64'))
test('真实接口适配：成功解包，确定失败和未知结果区分，401 清理会话',async()=>{
 assert.equal((await api.me()).id,'user')
 response={statusCode:422,data:{code:'QUOTA_INSUFFICIENT',message:'额度不足'}}
 await assert.rejects(()=>api.me(),e=>e.message==='额度不足'&&e.uncertain===false)
 response={statusCode:500,data:{code:'INTERNAL_ERROR',message:'稍后查询'}}
 await assert.rejects(()=>api.me(),e=>e.uncertain===true)
 response={statusCode:401,data:{code:'UNAUTHORIZED'}}
 await assert.rejects(()=>api.me(),/登录已失效/);assert.equal(cleared,true)
 response={statusCode:200,data:null}
 await assert.rejects(()=>api.me(),e=>e.uncertain===true)
 networkError=true
 await assert.rejects(()=>api.me(),e=>e.code==='NETWORK_ERROR'&&e.uncertain===true)
})
