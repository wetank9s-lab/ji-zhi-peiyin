import type {PayTerminal} from '../domain/types'
import {isAllowedEndpoint,resolveMediaUrl} from './api'
declare const wx:any
let player:ReturnType<typeof uni.createInnerAudioContext>|null=null
let h5Audio:HTMLAudioElement|null=null
let activeStop:(()=>void)|null=null

// 会话序号：任何一次停止/新播放都会作废之前的回调，
// 避免旧实例的 onPlay/onError 在销毁后仍然改UI或弹提示。
let sessionSeq=0
let playCounter=0

export function stopAudio(){
 sessionSeq++
 activeStop=null
 if(player){try{player.stop()}catch(e){}try{player.destroy()}catch(e){}player=null}
 if(h5Audio){h5Audio.pause();h5Audio.src='';h5Audio=null}
}

export type AudioHooks={onPlaying?:()=>void;onEnded?:()=>void;onError?:(message:string)=>void;onPaused?:()=>void}
export type AudioHandle={stop:()=>void;pause:()=>void;resume:()=>void}

/**
 * 诊断只进开发日志，且做脱敏：只记录协议、域名、路径、是否带签名，
 * 绝不输出 query（里面可能有 token / COS 签名参数）、更不输出用户正文。
 */
export type AudioSourceInfo={type:string;host:string;path:string;signed:boolean}
export function describeAudioSource(raw:string):AudioSourceInfo{
 const s=String(raw||'').trim()
 if(!s)return {type:'empty',host:'',path:'',signed:false}
 const signed=/[?&](sig|q-signature|token|sign)=/i.test(s)
 let host='',path='',type='relative'
 if(/^https?:\/\//i.test(s)){
  type=s.split(':')[0].toLowerCase()
  try{const u=new URL(s);host=u.host;path=u.pathname}catch(e){host=s.split('/')[2]||''}
 }else if(s.startsWith('//')){
  type='protocol-relative';host=s.slice(2).split('/')[0]||''
 }else{
  path=s.split('?')[0]
 }
 return {type,host,path,signed}
}
/**
 * 诊断日志一律输出成一行 JSON 文本，真机 console 里不会被折叠成 Object，
 * 便于直接复制粘贴。值里不出现 token / 签名 query / 用户正文。
 */
function diag(event:string,extra?:Record<string,unknown>){
  try{console.log('[audio] '+event+' '+JSON.stringify(extra||{}))}catch(e){}
}

/** 读布尔属性并带出类型：真机上 undefined 和 false 要能分开 */
function readBoolFlag(target:any,key:string):{value:string;type:string}{
  let v:any
  try{v=target?.[key]}catch(e){v=undefined}
  return {value:v===undefined?'undefined':String(v),type:typeof v}
}

/** 真机对照开关：仅诊断用，默认关闭 */
function rawCompareEnabled():boolean{
 try{return uni.getStorageSync('peiyin.audio.raw')==='1'}catch(e){return false}
}

/** 安全读取播放器实例属性：读不到就是 null，不伪造 0 */
function pickAudioProp(audio:any,key:string):number|null{
 try{const v=audio?.[key];return (typeof v==='number'&&isFinite(v))?v:null}catch(e){return null}
}

/**
 * 把播放器错误翻译成一句人话。
 *
 * 只映射「平台明确给出、可以直接对号入座」的错误：
 * - 微信/uni 明确提示域名不在 downloadFile 白名单 → 域名未放行；
 * - 明确超时 → 网络超时；
 * - 明确解码失败 → 解析失败。
 * 其余（含 403、media error、abort 等）一律不猜原因，界面只给通用提示，
 * 真实 errCode/errMsg 留在开发日志里由人判断。
 */
export function audioErrorMessage(err:any):string{
 const raw=String(err?.errMsg||err?.message||'')
 if(/url not in domain list|not in domain list|不在以下 downloadFile 域名/i.test(raw))return '音频域名未在微信后台放行'
 if(/timeout|超时/i.test(raw))return '网络超时，请重试'
 if(/fail decode|decode audio|decode fail/i.test(raw))return '音频解析失败'
 return '播放失败，请重试'
}

/**
 * 播放一段音频，返回可控制的句柄。
 *
 * 同一时刻只保留一个播放器：开始新的会先停掉上一段。
 * 播放状态一律以播放器事件（onPlay/ended/error）为准，绝不点击即标记「播放中」。
 * 时间与音量一律读**实例属性**（audio.currentTime / audio.duration / audio.volume），
 * onTimeUpdate 的回调参数里没有这些值，从事件里取只会拿到 undefined。
 */
export function playAudioTrack(rawUrl:string,hooks:AudioHooks={}):AudioHandle{
 const url=resolveMediaUrl(rawUrl)
 const info=describeAudioSource(url||rawUrl)

 if(!url){
  diag('play-rejected',{reason:'地址不可用',source:describeAudioSource(rawUrl)})
  hooks.onError&&hooks.onError('暂无试听')
  return {stop:()=>{},pause:()=>{},resume:()=>{}}
 }

 stopAudio()
 const mySeq=++sessionSeq
 const playId=++playCounter
 const clickedAt=Date.now()
 let stopped=false
 let progressed=false
 const log=(event:string,extra?:Record<string,unknown>)=>diag(event,{playId,ms:Date.now()-clickedAt,...extra})

 // #ifdef H5
 const el=new Audio(url)
 h5Audio=el
 const h5Log=(event:string,extra?:Record<string,unknown>)=>log(event,{...extra,duration:Number.isFinite(el.duration)?el.duration:null,currentTime:Number.isFinite(el.currentTime)?el.currentTime:null})
 h5Log('play-request',{source:info,volume:el.volume})
 el.addEventListener('canplay',()=>{if(mySeq!==sessionSeq)return;h5Log('canplay')})
 el.addEventListener('playing',()=>{if(mySeq!==sessionSeq)return;h5Log('play');hooks.onPlaying&&hooks.onPlaying()})
 el.addEventListener('timeupdate',()=>{
  if(mySeq!==sessionSeq||progressed)return
  progressed=true
  h5Log('timeupdate',{paused:el.paused})
 })
 el.addEventListener('pause',()=>{if(mySeq!==sessionSeq)return;h5Log('pause');hooks.onPaused&&hooks.onPaused()})
 el.addEventListener('ended',()=>{if(mySeq!==sessionSeq)return;h5Log('ended',{elapsedLt1s:Date.now()-clickedAt<1000});hooks.onEnded&&hooks.onEnded()})
 el.addEventListener('error',()=>{
  if(mySeq!==sessionSeq)return
  h5Log('play-error',{phase:'media error event'})
  hooks.onError&&hooks.onError('播放失败，请重试')
 })
 const p=el.play()
 if(p&&typeof p.catch==='function')p.catch((e:unknown)=>{
  if(mySeq!==sessionSeq)return
  h5Log('play-error',{phase:'play() rejected',name:String((e as Error)?.name||e)})
  hooks.onError&&hooks.onError('播放失败，请重试')
 })
 const h5Stop=()=>{stopped=true;stopAudio()}
 const h5Handle:AudioHandle={stop:h5Stop,pause:()=>{try{el.pause()}catch(e){}},resume:()=>{try{void el.play()}catch(e){}}}
 activeStop=h5Stop
 return h5Handle
 // #endif

 // #ifndef H5
 // 诊断开关：真机对照用。置 1 后本次播放绕过全部封装，直接用原生实例最小调用。
 //   wx.setStorageSync('peiyin.audio.raw', '1') 开启 / '0' 关闭
 if(rawCompareEnabled()){
  const raw=uni.createInnerAudioContext()
  player=raw
  log('raw-play-request',{
   source:info,
   volume:pickAudioProp(raw,'volume'),
   obeyMuteSwitch:readBoolFlag(raw,'obeyMuteSwitch'),
   useWebAudio:readBoolFlag(raw,'useWebAudioImplement'),
  })
  raw.onCanplay(()=>{if(mySeq!==sessionSeq)return;log('raw-canplay',{duration:pickAudioProp(raw,'duration')})})
  raw.onPlay(()=>{if(mySeq!==sessionSeq)return;log('raw-play',{duration:pickAudioProp(raw,'duration'),volume:pickAudioProp(raw,'volume'),obeyMuteSwitch:readBoolFlag(raw,'obeyMuteSwitch')});hooks.onPlaying&&hooks.onPlaying()})
  raw.onTimeUpdate(()=>{if(mySeq!==sessionSeq||progressed)return;progressed=true;log('raw-timeupdate',{currentTime:pickAudioProp(raw,'currentTime'),duration:pickAudioProp(raw,'duration')})})
  raw.onEnded(()=>{if(mySeq!==sessionSeq)return;log('raw-ended',{duration:pickAudioProp(raw,'duration'),elapsedMs:Date.now()-clickedAt});hooks.onEnded&&hooks.onEnded()})
  raw.onError((e:any)=>{if(mySeq!==sessionSeq)return;log('raw-play-error',{errCode:e?.errCode??null,errMsg:e?.errMsg??null});hooks.onError&&hooks.onError(audioErrorMessage(e))})
  raw.src=url
  raw.play()
  const rawStop=()=>{stopped=true;stopAudio()}
  const rawHandle:AudioHandle={stop:rawStop,pause:()=>{try{raw.pause()}catch(e){}},resume:()=>{try{raw.play()}catch(e){}}}
  activeStop=rawStop
  return rawHandle
 }

 // 只用这一个真实实例：属性、事件、播放、时间读取都指向它，不做任何包装或复制
 // useWebAudioImplement=false：改走原生播放器通道。
 // 修复前真机只能确认「实例上赋 obeyMuteSwitch=false 后读回仍是 true」，未采集该开关的运行值，
 // 因此这里不写死因果，只记录：调整通道 + 全局静音选项后，iOS 真机调试恢复播放（v0.2.2 · 20261031-1310）。
 let audio:any
 // 传 options 需要绕过类型签名：低版本基础库会忽略这个参数，不影响创建
 try{audio=(uni.createInnerAudioContext as any)({useWebAudioImplement:false})}catch(e){audio=uni.createInnerAudioContext()}
 player=audio

 log('ctx-created',{
  useWebAudio:readBoolFlag(audio,'useWebAudioImplement'),
  source:info,
 })

 // 1) 实例属性：赋值前后都记录值与类型，确认是否真的写进去了
 log('obey-before',readBoolFlag(audio,'obeyMuteSwitch'))
 try{audio.obeyMuteSwitch=false}catch(e){log('obey-assign-error',{err:String(e)})}
 log('obey-after',readBoolFlag(audio,'obeyMuteSwitch'))

 audio.onCanplay(()=>{if(mySeq!==sessionSeq)return;log('canplay',{duration:pickAudioProp(audio,'duration')})})
 audio.onPlay(()=>{
  if(mySeq!==sessionSeq)return
  log('play',{
   duration:pickAudioProp(audio,'duration'),
   volume:pickAudioProp(audio,'volume'),
   obeyMuteSwitch:readBoolFlag(audio,'obeyMuteSwitch'),
  })
  hooks.onPlaying&&hooks.onPlaying()
 })
 // 关键：时间/时长读实例属性，回调参数里没有这两个值
 audio.onTimeUpdate(()=>{
  if(mySeq!==sessionSeq||progressed)return
  progressed=true
  log('timeupdate',{
   currentTime:pickAudioProp(audio,'currentTime'),
   duration:pickAudioProp(audio,'duration'),
   paused:(audio as any)?.paused??null,
   volume:pickAudioProp(audio,'volume'),
  })
 })
 audio.onPause(()=>{if(mySeq!==sessionSeq)return;log('pause',{currentTime:pickAudioProp(audio,'currentTime')});hooks.onPaused&&hooks.onPaused()})
 audio.onWaiting(()=>{if(mySeq!==sessionSeq)return;log('waiting')})
 try{audio.onStalled&&audio.onStalled(()=>{if(mySeq!==sessionSeq)return;log('stalled')})}catch(e){}
 audio.onEnded(()=>{
  if(mySeq!==sessionSeq)return
  log('ended',{
   duration:pickAudioProp(audio,'duration'),
   elapsedMs:Date.now()-clickedAt,
   // 只作参考：静音与有声都会正常 ended，声音要靠人耳确认
   elapsedLt1s:Date.now()-clickedAt<1000,
  })
  hooks.onEnded&&hooks.onEnded()
 })
 audio.onError((e:any)=>{
  if(mySeq!==sessionSeq)return
  log('play-error',{
   errCode:e?.errCode??null,
   errMsg:e?.errMsg??null,
   progressed,
   duration:pickAudioProp(audio,'duration'),
   currentTime:pickAudioProp(audio,'currentTime'),
   volume:pickAudioProp(audio,'volume'),
  })
  hooks.onError&&hooks.onError(audioErrorMessage(e))
 })

 // 2) 全局选项：设置回调回来再起播（只设一次，不重试、不静默）
 //    不传 mixWithOther / speakerOn，不改系统音量。
 const begin=()=>{
  if(mySeq!==sessionSeq)return
  log('obey-at-start',readBoolFlag(audio,'obeyMuteSwitch'))
  audio.src=url
  audio.play()
 }
 if(typeof wx!=='undefined'&&typeof wx.setInnerAudioOption==='function'){
  try{
   wx.setInnerAudioOption({
    obeyMuteSwitch:false,
    success:()=>{log('audio-option-ok',{obeyMuteSwitch:false});begin()},
    fail:(e:any)=>{log('audio-option-fail',{errMsg:e?.errMsg??String(e)});begin()},
   })
  }catch(e){
   log('audio-option-throw',{err:String(e)})
   begin()
  }
 }else{
  log('audio-option-unavailable',{reason:'wx.setInnerAudioOption 不存在'})
  begin()
 }

 const mpStop=()=>{stopped=true;stopAudio()}
 const mpHandle:AudioHandle={stop:mpStop,pause:()=>{try{audio.pause()}catch(e){}},resume:()=>{try{audio.play()}catch(e){}}}
 activeStop=mpStop
 return mpHandle
 // #endif
}

/** 兼容旧用法：等到真的开始播放才 resolve，失败只抛通用提示 */
export function playAudio(rawUrl:string):Promise<void>{
 return new Promise<void>((resolve,reject)=>{
  playAudioTrack(rawUrl,{
   onPlaying:()=>resolve(),
   onEnded:()=>{},
   onError:(m)=>reject(new Error(m)),
  })
 })
}

/** 播放并把原始错误码带出来（用于「刷新签名后重试」这类判断） */
export function playAudioDetailed(rawUrl:string):Promise<{errCode?:number;errMsg?:string}>{
 return new Promise((resolve,reject)=>{
  let settled=false
  const handle=playAudioTrack(rawUrl,{
   onPlaying:()=>{if(!settled){settled=true;resolve({})}},
   onEnded:()=>{if(!settled){settled=true;resolve({})}},
   onError:(m)=>{if(!settled){settled=true;reject(new Error(m))}},
  })
  void handle
 })
}

export async function downloadAudio(url:string,filename:string){
 // 与 API 地址同一条规则：生产只允许 HTTPS，仅开发构建放行本机回环主机的 HTTP
 if(!isAllowedEndpoint(url))throw new Error('下载地址无效')
 // #ifdef H5
 const a=document.createElement('a');a.href=url;a.download=filename;a.rel='noopener';document.body.appendChild(a);a.click();a.remove();return
 // #endif
 // #ifdef MP-WEIXIN
 await new Promise<void>((resolve,reject)=>uni.downloadFile({url,success(res){if(res.statusCode!==200){reject(new Error('文件下载失败'));return}if(typeof wx.shareFileMessage==='function'){wx.shareFileMessage({filePath:res.tempFilePath,fileName:filename,success:()=>resolve(),fail:()=>reject(new Error('文件未分享，可重新下载'))})}else{uni.saveFile({tempFilePath:res.tempFilePath,success:()=>{uni.showToast({title:'已保存至小程序本地文件',icon:'none'});resolve()},fail:()=>reject(new Error('保存失败'))})}},fail:()=>reject(new Error('下载失败，请检查网络'))}));return
 // #endif
 throw new Error('当前平台暂未接入下载能力')
}

/**
 * 判定当前终端属于哪一类收银环境。
 *
 * 与小豆易支付的可支付面一一对应：
 * - pc                 电脑浏览器
 * - mobileOutsideWechat 手机浏览器，但不在微信内
 * - mobileInsideWechat  手机微信内置浏览器
 * - mpWeixin            微信小程序（本轮固定不放开购买）
 *
 * H5 靠 UA 判断，小程序直接按条件编译常量返回，不猜。
 */
export function detectTerminal():PayTerminal{
 // #ifdef MP-WEIXIN
 return 'mpWeixin'
 // #endif
 // #ifdef H5
 const ua=(typeof navigator!=='undefined'?navigator.userAgent:'').toLowerCase()
 const mobile=/android|iphone|ipad|ipod|mobile|harmonyos|micromessenger/.test(ua)
 if(!mobile)return 'pc'
 return /micromessenger/.test(ua)?'mobileInsideWechat':'mobileOutsideWechat'
 // #endif
 return 'pc'
}

/**
 * 这一段是微信外打开链接时的固定文案。
 * 用户需要在微信里完成付款，而外部浏览器没法直接把链接塞进微信，
 * 所以只能提供「复制链接 → 去微信粘贴」这一条路。文案是产品定的，不许改写。
 */
export const WECHAT_OUTSIDE_COPY={
 title:'请在微信中打开完成支付',
 desc:'微信支付需要在微信内打开本链接；点击下方按钮复制链接并打开微信；链接发给自己即可。',
 primary:'复制链接并打开微信',
 steps:['点击上方按钮复制链接','打开微信，找一个聊天窗口','长按输入框粘贴并发送，点开链接付款'],
 copied:'已复制链接，正在打开微信…',
 copyFailed:'未能自动复制，请长按下方链接手动复制',
}

/** 支付宝在手机浏览器外的固定引导文案（同样不许改写） */
export const ALIPAY_GESTURE_COPY={
 primary:'打开支付宝',
 desc:'没打开？长按二维码识别；识别不了就截屏保存，打开支付宝 → 扫一扫 → 相册 → 选刚截的图',
}

/** 复制文本到剪贴板，返回是否成功。失败不抛错，交给界面给兜底文案 */
export async function copyText(text:string):Promise<boolean>{
 if(!text)return false
 // #ifdef H5
 try{
  if(typeof navigator!=='undefined'&&navigator.clipboard&&window.isSecureContext){
   await navigator.clipboard.writeText(text)
   return true
  }
 }catch(e){}
 // 非安全上下文（http）下 clipboard API 不可用，退回 execCommand
 try{
  const el=document.createElement('textarea')
  el.value=text
  el.setAttribute('readonly','')
  el.style.position='fixed'
  el.style.left='-9999px'
  document.body.appendChild(el)
  el.select()
  const ok=document.execCommand('copy')
  el.remove()
  return ok
 }catch(e){return false}
 // #endif
 // #ifdef MP-WEIXIN
 return await new Promise<boolean>(resolve=>{
  uni.setClipboardData({data:text,success:()=>resolve(true),fail:()=>resolve(false)})
 })
 // #endif
 return false
}

/** 尝试唤起某个 App 的 scheme。唤起成功与否浏览器不会告诉我们，所以只做尝试，不据此判断结果 */
export function tryOpenScheme(scheme:string){
 if(!scheme)return
 // #ifdef H5
 try{window.location.href=scheme}catch(e){}
 // #endif
}

/** 当前是否在微信内置浏览器里（只有这里才能直接唤起微信支付） */
export function isWechatUA():boolean{
 // #ifdef H5
 return typeof navigator!=='undefined'&&/micromessenger/i.test(navigator.userAgent)
 // #endif
 return false
}

/**
 * 把渠道给的收款地址转成二维码图片地址。
 *
 * 只做「把字符串画成二维码」这一件事：不改写、不代理、不转发原地址。
 * 返回空串表示画不出来（例如地址为空），由界面走文字兜底。
 */
export async function toQrImage(text:string,size=220):Promise<string>{
 const value=String(text||'').trim()
 if(!value)return ''
 try{
  const mod:any=await import('qrcode')
  const qr=mod?.default||mod
  return await qr.toDataURL(value,{margin:1,width:size,errorCorrectionLevel:'M',color:{dark:'#24251d',light:'#ffffff'}})
 }catch(e){
  return ''
 }
}
