<script setup lang="ts">
import {computed,ref} from 'vue'
import {onLoad,onShow,onHide,onUnload} from '@dcloudio/uni-app'
import PageState from '../../components/PageState.vue'
import BoxIcon from '../../components/BoxIcon.vue'
import {api} from '../../services/api'
import {session} from '../../services/session'
import {store} from '../../state/store'
import {playAudioDetailed,stopAudio,downloadAudio} from '../../services/platform'
import type {AudioHandle} from '../../services/platform'
import {isExpired} from '../../domain/rules.mjs'
import type {Work} from '../../domain/types'
const id=ref(''),work=ref<Work|null>(null),loading=ref(false),error=ref(''),busy=ref(false)
function localDate(iso:string){const d=new Date(iso),p=(n:number)=>String(n).padStart(2,'0');return `${d.getFullYear()}.${p(d.getMonth()+1)}.${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`}
const expired=computed(()=>!!work.value&&isExpired(work.value.expiresAt))
const label=computed(()=>{const st=work.value?.status;if(expired.value)return'已超过保存期';if(st==='queued')return'等待生成';if(st==='running')return'正在生成';if(st==='failed')return'生成失败';return work.value?.demo||!work.value?.audioUrl?'音频暂不可用':'配音已生成'})
let timer:ReturnType<typeof setTimeout>|null=null,tries=0,active=true
async function load(){if(!active||!id.value||!store.requireLogin())return;if(timer)clearTimeout(timer);loading.value=true;error.value='';try{work.value=await api.work(id.value);if(active&&['queued','running'].includes(work.value.status)&&tries++<60)timer=setTimeout(load,1500)}catch(e){error.value=store.message(e)}finally{loading.value=false}}
const playing=ref(false),paused=ref(false),starting=ref(false)
let player:AudioHandle|null=null,playSeq=0
/**
 * 播放作品。
 *
 * 作品地址是私有 COS 短时签名（约 10 分钟），页面停留久了会过期：
 * 失败后重新取一次作品（服务端每次请求都会重新签名，已核对）再试，**只重试一次**。
 * 用户暂停、切换或离开页面后，序号失效，不得自动恢复播放；状态只由播放器事件推进。
 */
async function play(){
 if(!work.value?.audioUrl){uni.showToast({title:'音频暂不可用，请稍后重试',icon:'none'});return}
 if(starting.value)return
 if(playing.value){if(player)player.pause();playing.value=false;paused.value=true;return}
 if(paused.value&&player){player.resume();playing.value=true;paused.value=false;return}

 const seq=++playSeq
 error.value='';starting.value=true;playing.value=false;paused.value=false
 try{
  await playAudioDetailed(work.value.audioUrl)
  if(seq!==playSeq)return
  starting.value=false;playing.value=true
 }catch(e){
  if(seq!==playSeq)return
  starting.value=false;playing.value=false;paused.value=false
  try{
   await load()
   // 用户已暂停/离开/切换 → 不再自动播放
   if(seq!==playSeq||!active)return
   const fresh=work.value?.audioUrl
   if(!fresh)throw e
   await playAudioDetailed(fresh)
   if(seq!==playSeq)return
   starting.value=false;playing.value=true
   return
  }catch(e2){ if(seq!==playSeq)return }
  error.value=store.message(e)
 }
}
async function download(){if(busy.value||!work.value)return;busy.value=true;error.value='';try{const r=await api.download(work.value.id);await downloadAudio(r.url,r.filename)}catch(e){error.value=store.message(e)}finally{busy.value=false}}
function copy(){if(work.value)uni.setClipboardData({data:work.value.text})}
function stop(){playSeq++;active=false;if(timer)clearTimeout(timer);timer=null;stopAudio();player=null;starting.value=false;playing.value=false;paused.value=false}
const missingId=computed(()=>!id.value)
// 缺少作品编号属于入口错误，不是网络失败：给回列表的出口，不提供无意义的重试
function backToList(){const stack=getCurrentPages();if(stack.length>1)uni.navigateBack();else uni.reLaunch({url:'/pages/index/index'})}
onLoad(query=>{id.value=String(query?.id||'')})
// 直接进入/刷新本页时 store 里还没有用户信息，先把会话恢复出来，
// 否则 requireLogin 会把已登录用户误判为未登录并踢到登录页。
onShow(async()=>{active=true;tries=0;if(session.get()&&!store.state.user)await store.initialize();load()});onHide(stop);onUnload(stop)
</script>
<template><view class="page-body stack"><PageState v-if="missingId" empty title="缺少作品编号" description="请从作品列表进入作品详情。"><button class="primary" @tap="backToList">返回作品列表</button></PageState><template v-else><PageState :loading="loading&&!work" :error="error&&!work?error:''" @retry="load"/><template v-if="work"><view class="row"><text class="pill" :class="{'status-bad':expired||work.status==='failed'}">{{label}}</text><text class="muted">MP3</text></view><view class="title">{{work.title}}</view><text class="description">{{work.voiceName}} · {{work.characters}} 字符</text><view class="panel stack"><view class="row"><BoxIcon name="file-audio" :size="30"/><text class="heading">{{label}}</text></view><view v-if="!expired&&work.status==='succeeded'" class="row"><button class="secondary full" :disabled="work.demo||!work.audioUrl" @tap="play"><BoxIcon name="play"/>{{starting?'连接中':(playing?'暂停':(paused?'继续播放':'播放'))}}</button><button class="primary full" :disabled="work.demo||!work.audioUrl||busy" :loading="busy" @tap="download"><BoxIcon name="download"/>下载 MP3</button></view><text v-if="!expired" class="fine">保存至 {{localDate(work.expiresAt)}}。会员到期不影响保存期内下载。</text><text v-else class="error-text">文件已过保存期，不能继续播放或下载。</text><text v-if="work.status==='failed'" class="error-text">{{work.error||'生成失败，请重试'}}</text><button v-if="['queued','running'].includes(work.status)" class="secondary" :disabled="loading" @tap="load">刷新任务状态</button></view><view v-if="error" class="form-error" role="alert">{{error}}</view><view class="panel stack"><view class="row"><text class="heading">原始文案</text><button class="text-button" @tap="copy">复制文案</button></view><text class="work-text">{{work.text}}</text></view></template></template></view></template>
<style scoped>.work-text{white-space:pre-wrap;overflow-wrap:anywhere;font-size:16px;line-height:1.9}</style>
