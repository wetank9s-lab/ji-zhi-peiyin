<script setup lang="ts">
/**
 * 邀请中心（V1.1）
 *
 * 设计边界（改之前先读）：
 *
 * 1. **所有数字只认服务端**。成功人数、奖励天数、字符数、待审核数一律读
 *    `overview.summary`，前端不做任何累加或推算。一旦前端自己算，
 *    活动改配置、风控拦截、上限判定这些状态就会和后台对不上。
 *
 * 2. **奖励文案里的数字必须动态渲染**。任务书要求默认展示
 *    「每成功邀请 1 位新朋友，可获得 3 天会员使用时长＋1,000 配音字符。」，
 *    但 3 和 1,000 是**当前配置**的值，不能写死在模板里 ——
 *    运营把奖励调成 5 天，这里必须跟着变。
 *
 * 3. **不暗示被邀请人也拿邀请权益**。被邀请人只享受现有新用户体验权益，
 *    与邀请奖励是两回事。邀请步骤统一为：
 *    分享专属链接 → 好友首次有效注册 → 奖励自动发放。
 *
 * 4. **不做活动广告页**。不加排行榜、现金、积分商城、多级分销。
 */
import {computed,ref} from 'vue'
import {onShow} from '@dcloudio/uni-app'
import BoxIcon from '../../components/BoxIcon.vue'
import PageState from '../../components/PageState.vue'
import {api} from '../../services/api'
import {store} from '../../state/store'
import type {InviteInfo} from '../../domain/types'

const data=ref<InviteInfo|null>(null)
const loading=ref(false)
const error=ref('')
const page=ref(1)
const size=10
const loadingMore=ref(false)
const allLoaded=ref(false)
const copied=ref(false)
const showCode=ref(false)
const showRules=ref(false)
/** 复制失败时的兜底：把链接显示出来让用户手动复制 */
const manualLink=ref('')

/**
 * 微信小程序暂不开放有奖邀请入口。
 *
 * 原因不是技术做不到，而是**合规口径**：H5 分享链接不等于可以在微信生态
 * 内推广的有奖裂变活动。小程序的分享、群内传播属于微信生态内的营销行为，
 * 需要单独评估资质与规则，不能沿用 H5 的判断。
 *
 * 因此小程序端本轮只做技术适配（页面能编译、组件能渲染），
 * 但**不露出邀请入口、不下发邀请链接**，后端 channel_mp 也默认关闭。
 * 待合规评估通过后，再单独放开这个开关。
 */
const MP_INVITE_ENABLED=false
const isMp=computed(()=>{
  let flag=false
  // #ifdef MP-WEIXIN
  flag=true
  // #endif
  return flag
})
/** 小程序端是否真的要展示有奖邀请（当前恒为 false） */
const mpBlocked=computed(()=>isMp.value&&!MP_INVITE_ENABLED)

/* ---------- 链接 ---------- */

/**
 * 部署根地址。
 *
 * ⚠️ H5 用的是 **history 模式**（manifest.h5.router.mode = history），
 * 不是 hash 模式。链接必须拼成 `<根>/pages/invite/landing?code=XXX`；
 * 如果按 hash 拼成 `/#/pages/...`，uni-app 路由匹配不到，会回落到首页 ——
 * 用户点了链接看到首页，邀请链路直接断掉（实测踩过）。
 *
 * ⚠️ 也**不能**直接取 location.pathname 当根：
 * 邀请中心自己就挂在 /pages/invite/index 上，
 * 那样会拼出 /pages/invite/index/pages/invite/landing（实测踩过）。
 *
 * 正确做法：basename 用 uni 编译期注入的 BASE_URL（vite base），
 * 它只反映部署子目录，与当前页无关；为空时退回根目录。
 */
const baseUrl=computed(()=>{
  // #ifdef H5
  const loc=window.location
  const raw=String(import.meta.env.BASE_URL||'/')
  // BASE_URL 形如 '/' 或 '/sub/'，统一成前后带斜杠
  let base='/'+raw.replace(/^\/+|\/+$/g,'')+'/'
  base=base.replace(/^\/\/+/,'/')
  return loc.origin+base
  // #endif
  // #ifndef H5
  return ''
  // #endif
})

const link=computed(()=>{
  if(!data.value?.code)return ''
  const u=baseUrl.value||''
  // history 模式：路径直接跟 pages/...，不带 #
  return `${u}pages/invite/landing?code=${data.value.code}`
})

/* ---------- 活动状态 ---------- */

const windowOpen=computed(()=>!!data.value?.window?.open)

/** 活动不可用时的提示语。文案与后台「活动已关闭」保持一致口径 */
const closedHint=computed(()=>{
  const r=data.value?.window?.reason||''
  if(r==='disabled')return {title:'活动暂未开放',desc:'邀请奖励活动当前未开启，开放后即可获取专属链接。'}
  if(r==='not_configured')return {title:'活动暂未开放',desc:'邀请奖励活动尚未配置，请稍后再来。'}
  if(r==='not_started')return {title:'活动未开始',desc:'活动还没正式开始，可以先了解规则。'}
  if(r==='ended')return {title:'活动已结束',desc:'本期邀请活动已经结束，感谢你的参与。'}
  return {title:'活动暂未开放',desc:'邀请奖励活动当前不可用，请稍后再来。'}
})

/* ---------- 奖励文案（数字全部动态） ---------- */

const cfg=computed(()=>data.value?.config||null)

const rewardText=computed(()=>{
  const c=cfg.value
  if(!c)return ''
  const d=c.rewardDays,ch=c.rewardCharacters.toLocaleString('en-US')
  return `每成功邀请 1 位新朋友，得一份 ${d} 天 + ${ch} 字体验礼包，时间到或字符用完，礼包即结束。`
})

/**
 * Hero 主视觉的奖励数字（V1.1 第七节：强化奖励数字 + 缩短 Hero 文字）。
 * 把长句拆成「引导语 + 大号数字」，数字放大成主视觉焦点；
 * 数字仍全部来自服务端配置，运营改奖励这里自动跟随。
 */
const rewardCharsText=computed(()=>cfg.value?cfg.value.rewardCharacters.toLocaleString('en-US'):'')

/**
 * 副标题去重。
 *
 * 后台 subtitle 默认就写着「每成功邀请 1 位新朋友，可获得 3 天会员…」，
 * 和上面 rewardText 表达的是同一件事。两条都渲染 → 用户看到同一句话两遍。
 *
 * 判定要同时覆盖两种重复形态：
 *   1. 数字集合完全一致（运营原样抄了奖励长句）；
 *   2. **数字是奖励数字的子集**，且句子里出现奖励口径用语
 *      （如「邀请」「天体验会员」「配音字」「礼包」）。
 *
 * 第 2 条是为线上实测的那句话加的：subtitle 是「每成功邀请1人，得3天体验会员」，
 * 数字只有 {1,3}，而 rewardText 是 {1,3,1000}，第 1 条判不出来 —— 于是 Hero 里
 * 同时出现「3 天体验期＋1,000 配音字」和「得3天体验会员」，后者还是旧会员延期
 * 模型的说法（说"会员"却发的是礼包）。现在按「子集 + 口径用语」拦掉。
 *
 * 只影响 Hero 的副标题是否渲染，不改配置、不改其他页面的营销副标题。
 */
const REWARD_WORDS = /邀请|体验(会员|礼包)|礼包|配音字|会员/

const extraSubtitle=computed(()=>{
  const raw=String(cfg.value?.subtitle||'').trim()
  if(!raw)return ''
  const toNums=(s:string)=>(s.match(/\d[\d,]*/g)||[]).map(x=>Number(x.replace(/,/g,'')))
  const rawNums=toNums(raw)
  const rewardNums=toNums(rewardText.value)
  // 1) 数字指纹完全相同
  const key=(a:number[])=>a.slice().sort((x,y)=>x-y).join(',')
  if(key(rawNums)===key(rewardNums))return ''
  // 2) 子集 + 奖励口径用语 → 视为对同一奖励的另一种说法
  const isSubset=rawNums.length>0&&rawNums.every(n=>rewardNums.includes(n))
  if(isSubset&&REWARD_WORDS.test(raw)&&rawNums.length>=1)return ''
  // 3) 没有任何数字但仍在讲同一套奖励口径 → 也重复（如「邀请好友领体验礼包」）
  if(rawNums.length===0&&REWARD_WORDS.test(raw))return ''
  return raw
})

/**
 * 规则文案。
 *
 * 第三批 P0-1 之后，`rules` 已经是**服务端渲染好的最终文案**：
 * 模板里的 {reward_days} 等变量由服务端按当前活动版本的配置快照求值，
 * 运营改数值前台文案自动跟着变。所以这里**只做分行展示**，
 * 不再做任何数字修正、也不再向用户解释「后台文案和配置不一致」——
 * 那是内部实现细节，暴露给用户只会让人怀疑我们的规则是不是写错了。
 *
 * 第二批 B 曾在此处用正则修正数字并挂一条差异提示，属于过渡方案，
 * 现已随服务端模板上线一并移除。
 */
const rules=computed(()=>{
  const c=cfg.value
  if(!c)return []
  // 服务端存的是多行文本，逐行渲染
  return String(c.rules||'').split('\n').map(s=>s.trim()).filter(Boolean)
})

/* ---------- 我的礼包（V1.1） ---------- */

/**
 * 当前用户拥有的邀请礼包，来自服务端 InvitePackage::listFor()。
 * 前端只读状态、不自行计算：state/stateLabel/days/remaining 全是服务端判定结果。
 */
const packages=computed(()=>data.value?.packages||[])

/**
 * 用户是否已有「合法权益」需要保留展示：有礼包 或 有邀请记录。
 * 活动关闭时据此区分两种形态：
 *   - 无历史：只给一句关闭提示 + 简介 + 规则入口，不堆空模块；
 *   - 有历史：继续展示已获得的礼包状态与邀请记录，不误导用户以为权益被取消。
 */
const hasHistory=computed(()=>packages.value.length>0||(data.value?.records?.length??0)>0)

/**
 * 紧凑成果栏。
 *
 * 指令第七节 + 收口任务二：统计名称必须与后端真实口径一致，不允许前端为凑数改标签。
 * 三项全部来自服务端 summary 的既有字段，不做任何前端推算：
 *   - 已注册好友 = summary.invited（已绑定归因 bound 数）
 *   - 已到账礼包 = summary.grantedCount（status=granted 笔数）
 *   - 待审核    = summary.pendingCount（status=pending/approved 笔数）
 */
const achievementRows=computed(()=>{
  const s=data.value?.summary
  return [
    {label:'已注册好友',value:s?.invited??0},
    {label:'已到账礼包',value:s?.grantedCount??0},
    {label:'待审核',value:s?.pendingCount??0},
  ]
})

/** 礼包状态配色（与后台四态一致） */
const pkgTone=(state:string)=>state==='active'?'pkg-active':state==='pending'?'pkg-pending':state==='exhausted'?'pkg-exhausted':'pkg-expired'

/** 礼包到期/生效时间说明 */
function packageDateText(p:any){
  if(p.state==='pending'){
    // 待启用：优先展示「最晚启用日期」（服务端按保留期限快照计算），
    // 让用户知道礼包不是无限期保留；算不出时回退通用引导。
    const d=p.keepEndsAt?grantDate(p.keepEndsAt):''
    return d?`最晚 ${d} 前启用，逾期失效`:'首次使用后开始计时'
  }
  if(p.state==='active'){
    const d=p.endsAt?grantDate(p.endsAt):''
    return d?`使用中 · 至 ${d}`:'使用中'
  }
  if(p.state==='exhausted')return '字符已用完'
  return '已过期'
}
function grantDate(iso:string){const d=new Date(iso);return `${d.getFullYear()}.${String(d.getMonth()+1).padStart(2,'0')}.${String(d.getDate()).padStart(2,'0')}`}

/* ---------- 加载 ---------- */

async function load(reset=true){
  // ⚠️ 先恢复登录态再判登录。
  // store.state.user 只由 store.initialize() → /v1/me 填充；
  // 直接深链接进本页时 initialize 可能还没跑过，state.user 恒为 null，
  // 会把已登录用户错误地踢去登录页。
  await store.initialize().catch(()=>{})
  if(!store.requireLogin('/pages/invite/index'))return
  if(reset){page.value=1;allLoaded.value=false;loading.value=true}
  else loadingMore.value=true
  error.value=''
  try{
    const res=await api.invites(page.value,size)
    if(reset){
      data.value=res
    }else if(data.value){
      // 追加模式：只追加记录，汇总仍以服务端首次返回为准
      data.value={...data.value,records:[...data.value.records,...res.records]}
    }
    allLoaded.value=data.value?data.value.records.length>=res.total:true
  }catch(e){
    if(reset)error.value=store.message(e)
    else uni.showToast({title:store.message(e),icon:'none'})
  }finally{loading.value=false;loadingMore.value=false}
}

function loadMore(){
  if(loadingMore.value||allLoaded.value)return
  page.value+=1
  load(false)
}

/* ---------- 操作 ---------- */

async function copyLink(){
  if(!link.value)return
  try{
    await new Promise<void>((resolve,reject)=>{
      uni.setClipboardData({data:link.value,success:()=>resolve(),fail:()=>reject(new Error('copy failed'))})
    })
    copied.value=true
    manualLink.value=''
    uni.showToast({title:'链接已复制',icon:'none',duration:1500})
    setTimeout(()=>{copied.value=false},2000)
  }catch{
    // 复制失败不能只弹一个错误：用户需要另一条路把链接拿到手
    manualLink.value=link.value
    uni.showToast({title:'复制失败，请长按下方链接手动复制',icon:'none',duration:2500})
  }
}

function goLogin(){
  store.requireLogin('/pages/invite/index')
}

onShow(()=>load(true))
</script>

<template>
  <view class="page-body invite-page stack">
    <PageState :loading="loading" :error="error" @retry="load(true)"/>

    <template v-if="!loading&&!error">
      <!-- 活动不可用：先给结论，再给引导，不展示无法使用的按钮 -->
      <view v-if="data&&!windowOpen" class="notice closed-notice">
        <BoxIcon name="circle-alert" :size="16"/>
        <view class="closed-text">
          <text class="closed-title">{{closedHint.title}}</text>
          <text class="closed-desc">{{closedHint.desc}}</text>
        </view>
      </view>

      <!--
        关闭 + 无历史：极简形态。不显示明黄 Hero（那是「可领奖」的视觉暗示）、
        不显示四个全 0 的统计卡、不显示空礼包/空记录，也不显示无法使用的邀请按钮。
        只保留：一句关闭提示（上方）+ 简介 + 规则入口。
      -->
      <template v-if="!windowOpen&&!hasHistory">
        <view class="panel stack closed-intro">
          <view class="intro-head">
            <view class="intro-gift"><BoxIcon name="gift" :size="24"/></view>
            <view class="intro-head-text">
              <text class="intro-title">邀请好友，一起体验好声音</text>
              <text class="intro-desc">邀请新朋友首次注册成功，即可获得体验礼包。活动开放后即可在此获取专属邀请链接。</text>
            </view>
          </view>
          <button class="text-button rules-entry" @tap="showRules=true">
            <BoxIcon name="book-open" :size="14"/>查看活动规则
          </button>
        </view>
      </template>

      <!--
        开启态，或「关闭但有历史权益」态：展示完整主视觉与权益。
        明黄 Hero 仅在活动开启时使用；关闭有历史时顶部已给中性提示，
        Hero 仍展示奖励标准（但此时不能点复制），由下方 action-panel 控制按钮。
      -->
      <template v-else>
      <!-- 主视觉：明黄色（品牌 --box-hero 主视觉，与生成主操作明黄同一家族，不再是柔和浅黄） -->
      <view class="hero">
        <view class="hero-icon"><BoxIcon name="gift" :size="28"/></view>
        <view class="hero-body">
          <text class="hero-title">{{cfg?.title||'邀请好友，一起体验好声音'}}</text>
          <!--
            第七节视觉纠偏：Hero 不再渲染整段长句（rewardText），
            改为「一句话引导 + 大号奖励数字」，数字是主视觉的焦点。
            cfg 未就绪时整块不渲染，避免闪出占位数字。
          -->
          <template v-if="cfg">
            <view class="hero-reward">
              <view class="hero-reward-item"><text class="hero-num">{{cfg.rewardDays}}</text><text class="hero-unit">天体验期</text></view>
              <text class="hero-plus">＋</text>
              <view class="hero-reward-item"><text class="hero-num">{{rewardCharsText}}</text><text class="hero-unit">配音字</text></view>
            </view>
            <text class="hero-lead">每成功邀请 1 位好友可得，启用后时间到或字符用完，礼包即结束</text>
          </template>
          <!--
            副标题只在**与奖励文案不重复**时才显示。
            运营常把 subtitle 直接写成和奖励同义的一句话（默认文案就是这样），
            两行都渲染会让主视觉重复两遍一模一样的内容（实测截图暴露）。
          -->
          <text v-if="extraSubtitle" class="hero-extra">{{extraSubtitle}}</text>
        </view>
      </view>

      <!--
        邀请操作：仅在活动开启时可用。
        ⚠️ 第三批第七节明确要求「活动关闭时不能继续显示可点击的立即邀请领奖操作」。
        上一版只是把复制按钮置灰，但链接文本仍在页面上、仍可长按复制，
        等于让用户拿着一个当前一定领不到奖励的链接去发 —— 是变相的奖励承诺。
        所以这里整块（链接 + 复制 + 手动兜底）在关闭态**不渲染**，
        只留一句说明；规则入口保留，因为规则本身是「说明」不是「承诺」。
      -->
      <view class="panel action-panel stack">
        <view class="row">
          <text class="heading">我的专属邀请</text>
          <button v-if="windowOpen&&data?.code" class="text-button" @tap="showCode=!showCode">
            <BoxIcon name="file-text" :size="14"/>{{showCode?'收起邀请码':'查看邀请码'}}
          </button>
        </view>

        <template v-if="windowOpen">
          <view v-if="showCode&&data?.code" class="code-line">
            <text class="fine">邀请码</text>
            <text class="code-value">{{data.code}}</text>
          </view>

          <!-- 长链接必须能换行，否则 360 宽度会把按钮挤出屏幕 -->
          <view v-if="link" class="link-box">
            <text class="link-text">{{link}}</text>
          </view>

          <view class="action-row">
            <button class="primary flex1" :disabled="!link" @tap="copyLink">
              <BoxIcon :name="copied?'check':'copy'" :size="16"/>{{copied?'已复制':'复制邀请链接'}}
            </button>
          </view>

          <!-- 复制失败兜底：让用户能手动取到链接 -->
          <view v-if="manualLink" class="manual-box">
            <text class="fine">请长按选中下面链接后手动复制：</text>
            <text class="manual-link" selectable>{{manualLink}}</text>
          </view>
        </template>

        <view v-else class="action-closed">
          <text class="action-closed-text">活动当前未开放，开放后可在此获取专属邀请链接。</text>
        </view>

        <button class="text-button rules-entry" @tap="showRules=true">
          <BoxIcon name="book-open" :size="14"/>查看活动规则
        </button>
      </view>

      <!-- 紧凑成果栏：一行四格，数字全部来自服务端 summary + packageStats -->
      <view class="achievement-bar">
        <view v-for="a in achievementRows" :key="a.label" class="achievement-cell">
          <text class="achievement-value">{{a.value}}</text>
          <text class="achievement-label">{{a.label}}</text>
        </view>
      </view>

      <!-- 我的礼包：真实礼包状态（V1.1），来自服务端 InvitePackage::listFor() -->
      <view class="panel stack packages-panel">
        <view class="row">
          <text class="heading">我的礼包</text>
          <text v-if="packages.length" class="fine">共 {{packages.length}} 份</text>
        </view>

        <view v-if="!packages.length" class="empty-box">
          <BoxIcon name="gift" :size="28"/>
          <text class="empty-title">还没有体验礼包</text>
          <text class="empty-desc">{{windowOpen?'成功邀请好友后，礼包会自动到账':'邀请好友成功后即可获得体验礼包'}}</text>
        </view>

        <view v-for="p in packages" :key="p.grantId" class="pkg-card" :class="pkgTone(p.state)">
          <view class="pkg-main">
            <text class="pkg-title">{{p.days}} 天 + {{p.characters.toLocaleString('en-US')}} 字体验礼包</text>
            <text class="pkg-state">{{p.stateLabel}}</text>
          </view>
          <view class="pkg-sub">
            <text class="pkg-date">{{packageDateText(p)}}</text>
            <text v-if="p.state==='active'" class="pkg-remain">剩余 {{p.remaining.toLocaleString('en-US')}} 字</text>
          </view>
        </view>
      </view>

      <!-- 邀请记录 -->
      <view class="panel stack">
        <view class="row">
          <text class="heading">邀请记录</text>
          <text v-if="data?.total" class="fine">共 {{data.total}} 条</text>
        </view>

        <view v-if="!data?.records.length" class="empty-box">
          <BoxIcon name="user-round" :size="28"/>
          <text class="empty-title">还没有邀请记录</text>
          <text class="empty-desc">{{windowOpen?'复制上方链接分享给好友，对方首次注册后奖励会自动发放':'活动开放后再来邀请好友吧'}}</text>
        </view>

        <view v-for="r in data?.records||[]" :key="r.id" class="record">
          <view class="record-main">
            <view class="record-left">
              <text class="record-phone">{{r.phoneMasked}}</text>
              <text class="fine">{{r.joinedAt?'注册于 '+r.joinedAt.slice(0,10):'注册时间未知'}}</text>
            </view>
            <view class="record-right">
              <text class="record-status" :class="'st-'+r.statusCode">{{r.status}}</text>
              <text v-if="r.statusCode==='granted'" class="record-reward">一份 {{r.days}} 天／{{r.characters.toLocaleString('en-US')}} 字体验礼包</text>
              <text v-if="r.statusCode==='granted'&&r.packageStateLabel" class="fine record-pkg" :class="'pkg-'+r.packageState">{{r.packageStateLabel}}</text>
              <text v-else-if="r.note" class="fine record-note">{{r.note}}</text>
            </view>
          </view>
          <text v-if="r.statusCode==='granted'&&r.grantedAt" class="fine record-time">到账时间 {{r.grantedAt.slice(0,10)}}</text>
        </view>

        <button v-if="data?.records.length&&!allLoaded" class="secondary" :disabled="loadingMore" @tap="loadMore">
          {{loadingMore?'加载中…':'加载更多'}}
        </button>
      </view>
      </template>
    </template>

    <!-- 规则弹层 -->
    <view v-if="showRules" class="mask" @tap="showRules=false">
      <view class="sheet" @tap.stop>
        <view class="sheet-head">
          <text class="heading">活动规则</text>
          <button class="text-button" @tap="showRules=false"><BoxIcon name="x" :size="16"/></button>
        </view>
        <view class="sheet-body">
          <view v-for="(line,i) in rules" :key="i" class="rule-line">
            <text class="rule-text">{{line}}</text>
          </view>
          <view v-if="!rules.length" class="rule-line"><text class="rule-text">活动规则以官方公布为准。</text></view>
        </view>
        <view class="sheet-foot">
          <view class="divider"/>
          <text class="fine">邀请奖励与付费无关，也不会影响你已购买的会员权益。</text>
        </view>
      </view>
    </view>
  </view>
</template>

<style scoped>
.invite-page{max-width:640px}

/* ---- 关闭提示 ---- */
.closed-notice{align-items:flex-start;background:var(--box-soft)}
.closed-text{display:flex;flex-direction:column;gap:2px;min-width:0}
.closed-title{font-size:13px;font-weight:600;color:var(--box-ink)}
.closed-desc{font-size:12px;color:var(--box-text);line-height:1.7}

/* ---- 关闭态极简简介（无历史时） ---- */
.closed-intro{gap:14px}
.intro-head{display:flex;gap:12px;align-items:flex-start}
.intro-gift{width:44px;height:44px;border-radius:12px;background:var(--box-soft);display:flex;align-items:center;
 justify-content:center;flex-shrink:0}
.intro-head-text{display:flex;flex-direction:column;gap:4px;min-width:0}
.intro-title{font-size:16px;font-weight:600;color:var(--box-ink)}
.intro-desc{font-size:12px;line-height:1.7;color:var(--box-text)}

/* ---- 主视觉 ---- */
.hero{display:flex;gap:14px;align-items:flex-start;background:linear-gradient(135deg,#fff84c,#ffe500);
 border:1px solid #ffd900;border-radius:var(--box-radius);padding:20px}
.hero-icon{width:52px;height:52px;border-radius:16px;background:#fff;display:flex;align-items:center;
 justify-content:center;flex-shrink:0}
.hero-body{flex:1;min-width:0;display:flex;flex-direction:column;gap:6px}
.hero-title{font-size:20px;font-weight:700;line-height:1.35;color:var(--box-ink);letter-spacing:-.3px}
/* 第七节：奖励数字是主视觉焦点 —— 大号数字 + 小号单位，替代整段长句 */
.hero-reward{display:flex;align-items:baseline;flex-wrap:wrap;gap:2px 6px;margin-top:2px}
.hero-reward-item{display:flex;align-items:baseline;gap:2px}
.hero-num{font-size:28px;font-weight:800;line-height:1.1;color:var(--box-ink);letter-spacing:-.5px;
 font-variant-numeric:tabular-nums}
.hero-unit{font-size:13px;font-weight:600;color:#4a4210}
.hero-plus{font-size:16px;font-weight:700;color:#4a4210}
.hero-lead{font-size:12px;line-height:1.7;color:#4a4210;opacity:.85}
.hero-extra{font-size:12px;line-height:1.7;color:#4a4210;opacity:.8}

/* ---- 操作卡 ---- */
.action-panel{gap:14px}
.code-line{display:flex;align-items:center;gap:10px;background:var(--box-soft);border-radius:12px;padding:12px 14px}
.code-value{font-size:20px;font-weight:700;letter-spacing:2px;color:var(--box-ink);font-variant-numeric:tabular-nums}
.link-box{background:var(--box-bg);border:1px solid var(--box-border);border-radius:12px;padding:12px 14px}
/* 长链接必须 break-all，否则 360 宽度下会把整张卡片撑出横向滚动 */
.link-text{font-size:12px;line-height:1.7;color:var(--box-text);word-break:break-all;display:block}
.action-row{display:flex;gap:10px}
.flex1{flex:1}
/* 第七节：主按钮突出 —— 复制邀请链接是本页唯一主行动，加高加粗并给品牌黄投影 */
.action-row .primary{height:48px;min-height:48px;font-size:15px;font-weight:700;letter-spacing:.5px;
 box-shadow:0 6px 16px rgba(240,200,0,.4)}
.manual-box{background:#fff0ed;border-radius:12px;padding:12px;display:flex;flex-direction:column;gap:6px}
.manual-link{font-size:12px;color:var(--box-danger);word-break:break-all;line-height:1.7}
.rules-entry{margin:0 auto;color:var(--box-muted)}

/* ---- 紧凑成果栏 ---- */
/* 三列等宽用 grid 的 minmax(0,1fr)：数字变长时不会把某一列撑宽、挤压其他列 */
.achievement-bar{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));
 background:var(--box-surface);border-radius:14px;padding:12px 8px}
.achievement-cell{display:flex;flex-direction:column;align-items:center;gap:2px;padding:0 4px;
 position:relative;min-width:0}
.achievement-cell+.achievement-cell::before{content:'';position:absolute;left:0;top:50%;transform:translateY(-50%);
 width:1px;height:22px;background:var(--box-border)}
.achievement-value{font-size:18px;font-weight:700;letter-spacing:-.3px;color:var(--box-ink);font-variant-numeric:tabular-nums}
.achievement-label{font-size:10px;color:var(--box-muted)}

/* ---- 我的礼包 ---- */
.pkg-card{border:1px solid var(--box-border);border-radius:12px;padding:12px 14px;display:flex;flex-direction:column;gap:4px}
.pkg-main{display:flex;justify-content:space-between;align-items:flex-start;gap:10px}
.pkg-title{font-size:13px;font-weight:600;color:var(--box-ink)}
.pkg-state{font-size:11px;font-weight:600;padding:2px 8px;border-radius:999px;flex-shrink:0}
.pkg-sub{display:flex;justify-content:space-between;align-items:center;gap:10px}
.pkg-date{font-size:11px;color:var(--box-muted)}
.pkg-remain{font-size:11px;color:var(--box-text);font-variant-numeric:tabular-nums}
/* 礼包四态配色（与后台一致） */
.pkg-active{border-color:#f0e6b8;background:#fffdf2}
.pkg-active .pkg-state{background:#fff4c2;color:#6b5a1b}
.pkg-pending{border-color:var(--box-border)}
.pkg-pending .pkg-state{background:var(--box-soft);color:var(--box-text)}
.pkg-exhausted,.pkg-expired{border-color:var(--box-border);opacity:.72}
.pkg-exhausted .pkg-state,.pkg-expired .pkg-state{background:var(--box-neutral);color:var(--box-muted)}

/* ---- 关闭态的行动区说明 ---- */
/* 用中性灰底而不是黄色高亮：这不是「提示」，是「此处暂不可用」 */
.action-closed{background:var(--box-neutral);border-radius:10px;padding:12px 14px}
.action-closed-text{font-size:12px;color:var(--box-text);line-height:1.7}

/* ---- 记录 ---- */
.empty-box{display:flex;flex-direction:column;align-items:center;gap:8px;padding:32px 12px;text-align:center}
.empty-title{font-size:14px;font-weight:600;color:var(--box-ink)}
.empty-desc{font-size:12px;color:var(--box-text);line-height:1.7;max-width:260px}
.record{padding:14px 0;border-bottom:1px solid var(--box-border);display:flex;flex-direction:column;gap:4px}
.record:last-of-type{border-bottom:0}
.record-main{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
.record-left{display:flex;flex-direction:column;gap:2px;min-width:0}
.record-phone{font-size:14px;font-weight:500;color:var(--box-ink);font-variant-numeric:tabular-nums}
/* flex-shrink:0 会让右侧在窄屏强行占位、把左侧手机号挤到换行；
   改为允许收缩并限制最大宽度，窄屏时说明文字自然变窄而不是挤压左侧。 */
.record-right{display:flex;flex-direction:column;align-items:flex-end;gap:2px;flex-shrink:1;min-width:0;max-width:60%}
.record-status{font-size:12px;font-weight:500;padding:2px 8px;border-radius:999px;background:var(--box-neutral);color:var(--box-text)}
.record-status.st-granted{background:var(--box-soft);color:#6b5a1b}
.record-status.st-pending,.record-status.st-approved{background:#fff4e0;color:#8a5a1b}
.record-status.st-rejected,.record-status.st-revoked,.record-status.st-failed{background:#fff0ed;color:var(--box-danger)}
.record-reward{font-size:12px;color:var(--box-ink);font-variant-numeric:tabular-nums}
.record-pkg{font-size:11px}
.record-pkg.pkg-active{color:#6b5a1b}
.record-pkg.pkg-pending{color:var(--box-muted)}
.record-pkg.pkg-exhausted,.record-pkg.pkg-expired{color:var(--box-muted)}
/* ⚠️ max-width 曾是 160px：中文说明「系统检测到异常注册，人工审核中」能折成三行，
   而 flex 列 + align-items:flex-end 下 text 的换行高度算不准，末行被裁掉半个字
  （实测截图：末尾只剩一个「中」字且贴边）。
   改为更宽的 220px 并显式允许换行、行高留足，避免裁字。 */
.record-note{max-width:220px;text-align:right;line-height:1.7;white-space:normal;word-break:break-word}
.record-time{color:var(--box-muted)}

/* ---- 弹层 ---- */
.mask{position:fixed;inset:0;background:rgba(36,37,29,.42);display:flex;align-items:center;justify-content:center;z-index:99;padding:16px}
/* 规则弹窗：max-height 限制在可用视口内，头部/底部固定，正文独立滚动，圆角完整 */
.sheet{width:100%;max-width:640px;max-height:min(78vh,100%);display:flex;flex-direction:column;
 background:var(--box-surface);border-radius:16px;overflow:hidden}
.sheet-head{display:flex;justify-content:space-between;align-items:center;gap:10px;
 padding:16px 18px;flex-shrink:0;border-bottom:1px solid var(--box-border)}
.sheet-body{overflow-y:auto;padding:14px 18px;flex:1 1 auto;min-height:0;
 display:flex;flex-direction:column;gap:10px}
.sheet-foot{flex-shrink:0;padding:12px 18px 16px;display:flex;flex-direction:column;gap:10px}
.rule-line{display:flex;gap:8px}
.rule-text{font-size:13px;line-height:1.85;color:var(--box-text)}
.divider{height:1px;background:var(--box-border)}

/* ---- PC 左右分栏 ---- */
/* 第七节 PC 纠偏：黄色 Hero 改整行主视觉、统计栏移到 Hero 下方（不再挤在右侧窄列）；
   行动卡与礼包卡并排，记录区横向铺满。 */
@media(min-width:960px){
  .invite-page{max-width:1080px;display:grid;grid-template-columns:minmax(0,1fr) 460px;
   grid-template-areas:"hero hero" "stat stat" "action packages" "records records";gap:20px;align-items:start}
  .hero{grid-area:hero;align-items:center;padding:24px 28px}
  .hero-icon{width:60px;height:60px}
  .hero-title{font-size:24px}
  .hero-num{font-size:34px}
  .action-panel{grid-area:action}
  .packages-panel{grid-area:packages}
  /*
   * 统计栏与黄色 Hero 同宽。
   * 旧写法是 `max-width:640px;width:100%;margin:0 auto` —— 在 1080px 的容器里
   * 把 3 个格子挤在中间 640px，左右各留 220px 空白，于是 Hero 满宽、统计栏缩窄，
   * 两块的左右边界对不上（本条即问题一的真实原因）。
   * 现改为：横跨整行（grid-column:1/-1）由 grid 拉伸，去掉 max-width 与自动居中。
   */
  .achievement-bar{grid-area:stat;grid-column:1/-1;width:100%;max-width:none;margin:0;
   align-self:stretch;height:92px;padding:0 8px;border-radius:16px;
   border:1px solid var(--box-border);gap:0}
  .achievement-cell{justify-content:center;gap:4px;padding:0 8px}
  /* 分隔线用满高浅灰竖线，比原来的短横线更像专业数据条 */
  .achievement-cell+.achievement-cell::before{top:0;bottom:0;transform:none;height:auto;
   background:var(--box-border)}
  .achievement-value{font-size:28px;line-height:1.15}
  .achievement-label{font-size:13px}
  .closed-notice{grid-column:1/-1}
  .closed-intro{grid-column:1/-1;max-width:640px;width:100%;margin:0 auto}
  .invite-page>.panel:last-of-type{grid-area:records}
}
</style>
