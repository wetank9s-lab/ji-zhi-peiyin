import type {Api} from '../domain/types'
import {demoConfig,demoVoices} from './config'
import {session} from './session'
import {ApiError} from './errors'
export const isDemo=import.meta.env.VITE_API_MODE!=='live'
let onUnauthorized=()=>{}
export function registerUnauthorizedHandler(handler:()=>void){onUnauthorized=handler}
const LOCAL_HOSTS=['localhost','127.0.0.1','[::1]']
// 生产构建只允许 HTTPS；仅开发构建放行本机回环主机的 HTTP。
// 用 URL 解析后比对 hostname，不使用 startsWith / includes 之类的字符串判断。
// API 地址与音频下载地址共用这一条规则，避免两处判断标准不一致。
export function isAllowedEndpoint(raw?:string):boolean{
 if(!raw)return false
 if(!/^https?:\/\//i.test(raw))return false
 if(typeof URL==='undefined')return /^https:\/\//i.test(raw)
 let parsed:URL
 try{parsed=new URL(raw)}catch{return false}
 if(parsed.protocol==='https:')return true
 if(parsed.protocol!=='http:')return false
 if(!import.meta.env.DEV)return false
 return LOCAL_HOSTS.includes(parsed.hostname)
}

/**
 * 把试听/素材地址解析成可播放的绝对地址。
 *
 * 库里只存站内相对路径（/storage/...）。协议相对地址（//host/...）会跟着页面协议走，
 * 页面是 https 时就会去连 https://host，而本机服务只有 http —— 这类地址一律不用。
 * 规则与 API 地址同一条：开发构件的回环 http 放行，生产只认 https。
 */
export function resolveMediaUrl(raw?:string):string{
 const s=String(raw||'').trim()
 if(!s)return ''
 const base=String(import.meta.env.VITE_API_BASE_URL||'').replace(/\/$/,'')
 // 站内相对路径：按 API 服务地址解析，避免被解析到静态托管端口（如 5173）
 if(s.startsWith('/'))return isAllowedEndpoint(base)?base+s:''
 return isAllowedEndpoint(s)?s:''
}
function request<T>(path:string,method:'GET'|'POST'='GET',data?:unknown,key?:string):Promise<T>{
 const base=import.meta.env.VITE_API_BASE_URL as string;if(!isAllowedEndpoint(base))return Promise.reject(new Error('请先配置 HTTPS API 地址'))
 return new Promise((resolve,reject)=>uni.request({url:base.replace(/\/$/,'')+'/v1'+path,method,data:data as any,timeout:20000,header:{'Content-Type':'application/json',...(session.get()?{Authorization:'Bearer '+session.get()}:{}),...(key?{'Idempotency-Key':key}:{})},success(res){const body=(res.data&&typeof res.data==='object'?res.data:{}) as {code?:string;message?:string;data?:T};
   const extra=(res.data as {data?:Record<string,unknown>}|undefined)?.data;if(res.statusCode===401){session.clear();onUnauthorized();reject(new ApiError('登录已失效，请重新登录','UNAUTHORIZED'));return}if(res.statusCode<200||res.statusCode>=300||body.code!=='OK'){reject(new ApiError(body.message||'请求失败，请稍后重试',body.code||'REQUEST_FAILED',res.statusCode>=500||(res.statusCode>=200&&res.statusCode<300&&!body.code),extra&&typeof extra==='object'?extra:{}));return}resolve(body.data as T)},fail(){reject(new ApiError('网络连接失败，请检查网络后重试','NETWORK_ERROR',true))}}))
}
const liveApi:Api={config:(terminal)=>request('/config'+(terminal?'?terminal='+encodeURIComponent(terminal):'')),voices:()=>request('/voices'),voiceTags:()=>request('/voice-tags'),me:()=>request('/me'),grants:()=>request('/grants'),captcha:()=>request('/auth/captcha'),sendCode:(phone,captcha)=>request('/auth/sms','POST',{phone,...(captcha?{captchaId:captcha.captchaId,captchaCode:captcha.captchaCode}:{})}),login:(phone,code,invitation,legal)=>request('/auth/login','POST',{phone,code,invitation,...(legal?{termsVersion:legal.terms,privacyVersion:legal.privacy}:{})}),logout:()=>request('/auth/logout','POST'),works:()=>request('/works'),work:id=>request('/works/'+encodeURIComponent(id)),generate:(input,key)=>request('/generations','POST',input,key),download:id=>request('/works/'+encodeURIComponent(id)+'/download','POST'),redeem:code=>request('/redemptions','POST',{code}),orders:()=>request('/orders'),
 // 建单：终端必传（服务端要靠它判这一端能不能买）；通道随建单一起冻结到订单上
 checkout:(planId,key,fingerprint,pay)=>request('/checkout','POST',{planId,...(fingerprint?{quoteFingerprint:fingerprint}:{}),...(pay?{terminal:pay.terminal,...(pay.channel?{channel:pay.channel}:{})}:{})},key),
 // 重新取收款材料：收银码只在建单响应里出现一次，刷新/超时后必须重新要一份
 repay:(orderNo,pay)=>request('/orders/'+encodeURIComponent(orderNo)+'/pay','POST',{...(pay?{terminal:pay.terminal,...(pay.channel?{channel:pay.channel}:{})}:{})}),
 // 主动查单：由服务端去渠道核对，前端只显示返回的状态，不自己推断
 queryOrder:orderNo=>request('/orders/'+encodeURIComponent(orderNo)+'/query','POST',{}),
 order:orderNo=>request('/orders/'+encodeURIComponent(orderNo)),
 quote:(planId)=>request('/checkout/quote','POST',{planId}),
 // 邀请中心：分页参数交给服务端，前端不缓存全量记录
 invites:(page=1,size=10)=>request(`/invitations?page=${page}&size=${size}`),
 /**
  * 落地页校验邀请码。**游客态也会调用**：
  * 必须先把邀请来源记在服务端，否则用户进注册流程一刷新邀请码就丢了。
  * 返回的 attrId 只是归因凭证，不代表一定会发奖。
  */
 inviteLanding:(code:string,visitor:string,channel='h5')=>
   request(`/invitations/landing?code=${encodeURIComponent(code)}&visitor=${encodeURIComponent(visitor)}&channel=${channel}`),
 /** 登录后补绑（仅对从未绑定过归因的账号生效，不能覆盖已有归属） */
 inviteBind:(code:string,visitorKey:string,channel='h5')=>
   request('/invitations/bind','POST',{code,visitorKey,channel}),
 musicLibrary:()=>request('/music/library'),myMusic:()=>request('/music/mine'),
 // 上传音乐：走 multipart，只提交本地临时路径。服务端重新校验大小/真实格式/可解码性/时长，
 // 并自行生成存储名，不执行用户文件名、不接受任意路径。
 uploadMusic:(filePath,onProgress)=>new Promise((resolve,reject)=>{
  const base=import.meta.env.VITE_API_BASE_URL as string
  if(!isAllowedEndpoint(base)){reject(new ApiError('请先配置 HTTPS API 地址','ENDPOINT_INVALID'));return}
  const task=uni.uploadFile({url:base.replace(/\/$/,'')+'/v1/music/upload',filePath,name:'file',
   header:{...(session.get()?{Authorization:'Bearer '+session.get()}:{})},
   success(res){
    let body:any={}
    try{body=typeof res.data==='string'?JSON.parse(res.data):(res.data||{})}catch{body={}}
    if(res.statusCode===401){session.clear();onUnauthorized();reject(new ApiError('登录已失效，请重新登录','UNAUTHORIZED'));return}
    if(res.statusCode<200||res.statusCode>=300||body.code!=='OK'){
     const extra=body.data&&typeof body.data==='object'?body.data:{}
     reject(new ApiError(body.message||'上传失败，请稍后重试',body.code||'UPLOAD_FAILED',res.statusCode>=500,extra));return}
    resolve(body.data as never)},
   fail(){reject(new ApiError('上传失败，请检查网络后重试','NETWORK_ERROR',true))}})
  if(onProgress&&task)task.onProgressUpdate(r=>onProgress(Math.max(0,Math.min(100,r.progress||0))))})}
// 无后端时仅提供页面配置。不得通过 UI 执行假登录、假扣量或假付款。
const unavailable=async():Promise<never>=>{throw new ApiError('服务暂不可用，请稍后重试','SERVICE_UNAVAILABLE')}
const previewApi:Api={
 config:async()=>demoConfig,voices:async()=>demoVoices,voiceTags:async()=>[],
 me:async()=>{session.clear();onUnauthorized();throw new ApiError('请重新登录','UNAUTHORIZED')},
 captcha:unavailable,sendCode:unavailable,login:unavailable,logout:async()=>{},
 works:async()=>[],work:unavailable,generate:unavailable,download:unavailable,
 grants:async()=>({remaining:0,items:[]}),redeem:unavailable,orders:async()=>[],checkout:unavailable,repay:unavailable,queryOrder:unavailable,order:unavailable,quote:unavailable,invites:unavailable,
 // 预览态不伪造邀请数据：一律按「未开放」处理，前端据此隐藏入口
 inviteLanding:async()=>({valid:false,reason:'unavailable',attrId:0,window:{open:false,reason:'disabled'},config:null}),
 inviteBind:unavailable,
 // 预览态不伪造音乐库：功能一律按「未开放」处理，前端据此隐藏入口
 musicLibrary:async()=>({enabled:false,reason:'服务暂不可用，请稍后重试',categories:[],music:[],mine:[],levels:[],uploadEnabled:false,maxMb:10,maxMinutes:10,defaultLevel:2}),
 myMusic:async()=>[],uploadMusic:unavailable
}
export const api:Api=isDemo?previewApi:liveApi
