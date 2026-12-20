<script setup lang="ts">
/**
 * 邀请注册落地页
 *
 * 入口形如 /pages/invite/landing?code=ABCD1234
 *
 * 六步流程：
 *   1. 校验邀请码及活动状态
 *   2. 产品介绍
 *   3. 引导首次注册 + 手机号验证
 *   4. 由现有注册服务建立归属
 *   5. 注册后返回正常流程
 *   6. 奖励状态按服务端真实结果更新
 *
 * ⚠️ 三条硬约束（改之前先读）：
 *
 * 1. **不靠 localStorage 判断是否新用户**。
 *    本地存储可以被清除、可以跨设备、可以被篡改。是否新用户只由服务端在
 *    注册事务里判定（uk_invitee 唯一约束），前端拿到的只是结果。
 *
 * 2. **注册成功后不在前端直接调发奖接口**。
 *    归属绑定发生在服务端注册事务内，奖励结算由服务端 settle 负责。
 *    前端没有任何「发奖」调用 —— 一旦允许前端触发发奖，这个接口就是提款机。
 *
 * 3. **多种边界都要有明确出口**，不能让用户看到白屏：
 *    老用户点击 / 新用户重复点击 / 多个邀请码先后点 / 刷新 /
 *    登录跳转 / 注册失败重试 / 归属过期 / 活动暂停或结束。
 */
import {computed,ref} from 'vue'
import {onLoad} from '@dcloudio/uni-app'
import BoxIcon from '../../components/BoxIcon.vue'
import PageState from '../../components/PageState.vue'
import {api} from '../../services/api'
import {store} from '../../state/store'
import type {InviteLanding} from '../../domain/types'

const code=ref('')
const res=ref<InviteLanding|null>(null)
const loading=ref(true)
const error=ref('')
/** 已登录用户点击邀请链接时的提示（老用户不能重复绑定） */
const loginHint=ref('')
const binding=ref(false)

/**
 * 游客标识：只用于让服务端把「这次点击」与后续注册串起来。
 * 它**不是**身份判据，也不参与是否新用户的决策 —— 那由服务端注册事务判定。
 */
function visitorKey(){
  const k='invite_visitor'
  let v=''
  try{v=uni.getStorageSync(k)||''}catch{v=''}
  if(!v){
    v='v'+Date.now().toString(36)+Math.random().toString(36).slice(2,8)
    try{uni.setStorageSync(k,v)}catch{/* 存储不可用也不影响主流程 */}
  }
  return v
}

/**
 * 从 URL 取邀请码。
 * history 模式下参数在 location.search；hash 模式（若将来切换）在 #/? 之后。
 * 两种都读，避免以后改路由模式时这里静默失效。
 */
function readCode():string{
  // #ifdef H5
  const search=window.location.search||''
  const hash=window.location.hash||''
  const q=search.replace(/^\?/,'')+'&'+(hash.split('?')[1]||'')
  const m=q.match(/code=([A-Za-z0-9]+)/)
  if(m)return m[1].toUpperCase()
  // #endif
  return ''
}

onLoad((opt:any)=>{
  const fromOpt=(opt&&opt.code)?String(opt.code):''
  code.value=(fromOpt||readCode()).toUpperCase()
  load()
})

async function load(){
  if(!code.value){
    loading.value=false
    error.value=''
    return
  }
  loading.value=true
  error.value=''
  loginHint.value=''
  try{
    // ⚠️ 必须先恢复登录态再判定「是否已登录」。
    // store.initialize() 才会用 session token 拉 /v1/me 填充 state.user；
    // 不调它的话 state.user 恒为 null，已登录用户被当成游客，
    // 按钮会错误地显示「立即注册」而不是「确认绑定」（实测截图暴露）。
    // 拉不动用户信息（未登录/过期）时不影响落地页本身，所以单独 catch。
    await store.initialize().catch(()=>{})

    res.value=await api.inviteLanding(code.value,visitorKey(),'h5')
    // 已登录用户：不自动补绑，先告知状态
    if(store.state.user){
      loginHint.value='你已登录。邀请奖励仅对首次注册的新用户生效，当前账号不会重复计入。'
    }
  }catch(e){
    error.value=store.message(e)
  }finally{
    loading.value=false
  }
}

/** 落地页自身是否可用：邀请码无效 / 活动关闭 都要给出明确结论 */
const state=computed(()=>{
  if(!code.value)return {kind:'nocode' as const}
  if(!res.value)return {kind:'unknown' as const}
  const r=res.value
  if(!r.valid){
    const map:Record<string,{title:string;desc:string}>={
      code_invalid:{title:'邀请码无效',desc:'这个邀请码不存在，可能是链接不完整，请向好友重新索取。'},
      not_found:{title:'邀请码无效',desc:'这个邀请码不存在，可能是链接不完整，请向好友重新索取。'},
      expired:{title:'邀请链接已过期',desc:'邀请链接有效期已过，请向好友重新索取新的链接。'},
      self_invite:{title:'不能邀请自己',desc:'这个邀请码属于你自己的账号，无法邀请自己。'},
      already_bound:{title:'已绑定邀请关系',desc:'当前账号已绑定过邀请关系，不能重复绑定。'},
      closed:{title:'活动已结束',desc:'邀请活动当前未开放，暂时无法参与。'},
      activity_closed:{title:'活动已结束',desc:'邀请活动当前未开放，暂时无法参与。'},
      activity_not_started:{title:'活动未开始',desc:'邀请活动还没开始，可以先了解产品。'},
    }
    const hit=map[r.reason]
    return {kind:'invalid' as const,title:hit?hit.title:'邀请链接不可用',desc:hit?hit.desc:'请向好友重新索取邀请链接。'}
  }
  if(!r.window.open){
    const map:Record<string,{title:string;desc:string}>={
      disabled:{title:'活动暂未开放',desc:'邀请活动当前未开启，你仍可正常注册体验产品。'},
      not_started:{title:'活动未开始',desc:'邀请活动还没开始，你仍可正常注册体验产品。'},
      ended:{title:'活动已结束',desc:'本期邀请活动已经结束，你仍可正常注册体验产品。'},
      not_configured:{title:'活动暂未开放',desc:'邀请活动尚未配置，你仍可正常注册体验产品。'},
    }
    const hit=map[r.window.reason]||map.disabled
    return {kind:'closed' as const,title:hit.title,desc:hit.desc}
  }
  return {kind:'ok' as const}
})

const cfg=computed(()=>res.value?.config||null)

const rewardText=computed(()=>{
  const c=cfg.value
  if(!c)return ''
  return `${c.rewardDays} 天会员使用时长＋${c.rewardCharacters.toLocaleString('en-US')} 配音字符`
})

function goRegister(){
  // 注册必须走现有登录流程，不在落地页自建表单。
  // 参数名用 invitation：与登录页既有约定一致，登录页会把它透传给
  // api.login(phone, code, invitation) → 服务端在注册事务内完成归属绑定。
  uni.navigateTo({url:'/pages/login/index?invitation='+encodeURIComponent(code.value)})
}

function goHome(){
  uni.switchTab?uni.switchTab({url:'/pages/index/index'}):uni.reLaunch({url:'/pages/index/index'})
}

/**
 * 老用户手动补绑入口。
 * 只在「从未绑定过任何归因」时才会成功 —— 这是服务端的硬约束，
 * 前端不预判，也不允许覆盖已有归属。
 */
async function tryBind(){
  if(binding.value)return
  if(!store.state.user){goRegister();return}
  binding.value=true
  try{
    const r=await api.inviteBind(code.value,visitorKey(),'h5')
    if(r.bound){
      uni.showToast({title:'绑定成功',icon:'none'})
      await load()
    }
  }catch(e){
    uni.showToast({title:store.message(e),icon:'none',duration:2500})
  }finally{
    binding.value=false
  }
}
</script>

<template>
  <view class="page-body landing-page stack">
    <PageState :loading="loading" :error="error" @retry="load"/>

    <template v-if="!loading&&!error">
      <!-- 链接缺失 -->
      <view v-if="state.kind==='nocode'" class="panel result-box">
        <BoxIcon name="circle-alert" :size="32"/>
        <text class="result-title">邀请链接不完整</text>
        <text class="result-desc">链接里缺少邀请码，请向好友重新索取。</text>
        <button class="secondary" @tap="goHome">去首页</button>
      </view>

      <!-- 码无效 / 过期 / 自己邀请自己 -->
      <view v-else-if="state.kind==='invalid'" class="panel result-box">
        <BoxIcon name="circle-alert" :size="32"/>
        <text class="result-title">{{(state as any).title}}</text>
        <text class="result-desc">{{(state as any).desc}}</text>
        <button class="secondary" @tap="goHome">去首页看看</button>
      </view>

      <!-- 活动关闭：仍可正常注册，只是不发邀请奖励 -->
      <view v-else class="stack">
        <view v-if="state.kind==='closed'" class="notice">
          <BoxIcon name="clock-3" :size="16"/>
          <view class="notice-body">
            <text class="notice-title">{{(state as any).title}}</text>
            <text class="notice-desc">{{(state as any).desc}}</text>
          </view>
        </view>

        <!-- 产品介绍 -->
        <view class="intro">
          <view class="intro-icon"><BoxIcon name="audio-lines" :size="30"/></view>
          <text class="intro-title">极致配音</text>
          <text class="intro-desc">输入文字就能生成自然流畅的配音，多种音色与参数可调，适合短视频、课件、有声内容。</text>
        </view>

        <!--
          奖励说明。
          ⚠️ 活动关闭（closed）时也要展示 —— 游客是「先看到奖励、再决定注册」，
          只写「怎么获得奖励」却不写奖励是什么，用户根本无从判断值不值得来
          （实测截图暴露：关闭态下只剩三步说明，奖励数字完全看不到）。
          关闭态用 muted 样式 + 顶部「活动暂未开放」提示，不暗示现在能领。
        -->
        <view v-if="state.kind==='ok'||state.kind==='closed'" class="reward-card" :class="{'is-muted':state.kind==='closed'}">
          <view class="row">
            <text class="reward-label">好友首次注册成功后</text>
            <text class="pill">邀请人可得</text>
          </view>
          <text class="reward-value">{{rewardText}}</text>
          <text class="reward-note">被邀请的好友注册后仍按现有新用户体验权益执行，与邀请奖励相互独立。</text>
          <text v-if="state.kind==='closed'" class="reward-note muted">以上为活动开放后的奖励标准，当前活动暂未开放。</text>
        </view>

        <!-- 邀请步骤：统一三步，不再提「首次成功生成」 -->
        <view class="panel steps-card">
          <text class="heading">怎么获得奖励</text>
          <view class="step"><text class="step-no">1</text><text class="step-text">好友通过你的链接进入并注册</text></view>
          <view class="step"><text class="step-no">2</text><text class="step-text">完成首次有效注册与手机号验证</text></view>
          <view class="step"><text class="step-no">3</text><text class="step-text">奖励自动发放到你的账号</text></view>
        </view>

        <!-- 已登录提示 -->
        <view v-if="loginHint" class="notice">
          <BoxIcon name="user-round" :size="16"/>
          <text class="notice-desc">{{loginHint}}</text>
        </view>

        <!-- 主行动 -->
        <button v-if="!store.state.user" class="primary full" @tap="goRegister">
          立即注册，领取体验权益
        </button>
        <template v-else>
          <button class="primary full" :disabled="binding" @tap="tryBind">
            {{binding?'处理中…':'确认绑定这层邀请关系'}}
          </button>
          <button class="text-button" @tap="goHome">返回首页</button>
        </template>

        <text class="fine foot-note">注册与登录均由官方流程完成，请勿向任何人透露验证码。</text>
      </view>
    </template>
  </view>
</template>

<style scoped>
.landing-page{max-width:560px}

.notice{align-items:flex-start}
.notice-body{display:flex;flex-direction:column;gap:2px;min-width:0}
.notice-title{font-size:13px;font-weight:600;color:var(--box-ink)}
.notice-desc{font-size:12px;color:var(--box-text);line-height:1.7}

.intro{display:flex;flex-direction:column;align-items:center;gap:10px;padding:28px 16px 8px;text-align:center}
.intro-icon{width:64px;height:64px;border-radius:22px;background:linear-gradient(135deg,#fff84c,#ffe500);
 border:1px solid #ffd900;display:flex;align-items:center;justify-content:center}
.intro-title{font-size:24px;font-weight:700;letter-spacing:-.5px;color:var(--box-ink)}
.intro-desc{font-size:13px;line-height:1.85;color:var(--box-text);max-width:340px}

.reward-card{background:linear-gradient(135deg,#fff84c,#ffe500);border:1px solid #ffd900;
 border-radius:var(--box-radius);padding:18px;display:flex;flex-direction:column;gap:8px}
.reward-label{font-size:12px;color:#4a4210}
.reward-value{font-size:20px;font-weight:700;line-height:1.4;color:var(--box-ink);letter-spacing:-.3px}
.reward-note{font-size:11px;line-height:1.7;color:#4a4210;opacity:.8}
/* 活动关闭时降饱和：仍然可读、能理解标准，但不暗示现在就能领 */
.reward-card.is-muted{background:var(--box-soft);border-color:var(--box-line)}
.reward-note.muted{font-weight:600;color:#6b5a1b}

.steps-card{gap:12px;display:flex;flex-direction:column}
.step{display:flex;gap:10px;align-items:flex-start}
.step-no{width:20px;height:20px;border-radius:999px;background:var(--box-soft);color:#6b5a1b;
 font-size:11px;font-weight:600;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px}
.step-text{font-size:13px;line-height:1.7;color:var(--box-text)}

.result-box{display:flex;flex-direction:column;align-items:center;gap:10px;text-align:center;padding:40px 20px}
.result-title{font-size:17px;font-weight:600;color:var(--box-ink)}
.result-desc{font-size:13px;line-height:1.75;color:var(--box-text);max-width:300px}

.foot-note{text-align:center;color:var(--box-muted)}
.full{width:100%}
</style>
