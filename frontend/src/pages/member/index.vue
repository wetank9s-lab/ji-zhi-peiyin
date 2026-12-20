<script setup lang="ts">
import {computed,ref,watch,onMounted,onUnmounted} from 'vue'
import {onShow} from '@dcloudio/uni-app'
import BoxIcon from '../../components/BoxIcon.vue'
import PageState from '../../components/PageState.vue'
import {store} from '../../state/store'
import {api,isDemo} from '../../services/api'
import {ApiError} from '../../services/errors'
import {detectTerminal} from '../../services/platform'
import {priceYuan} from '../../domain/rules.mjs'
import type {Plan,Quote} from '../../domain/types'

const s=store.state
// 收银环境在这台设备上是固定的，只在页面初始化时判定一次
const terminal=detectTerminal()
const selected=ref(''),busy=ref(false),error=ref(''),agreed=ref(false)
// 上一次下单请求用了哪个键。请求超时/结果未知时保留它，下次点击沿用同一个键查回原订单；
// 只有拿到明确结果（建成单，或被服务端明确拒绝）才清空。
const pendingKey=ref(''),pendingPlan=ref('')
// 服务端报价：前端只展示，不自己算价
const quotes=ref<Record<string,Quote>>({})
const member=computed(()=>s.user?.member||null)
const plan=computed<Plan|undefined>(()=>s.config?.plans.find(p=>p.id===selected.value)||s.config?.plans[0])
const quote=computed(()=>plan.value?quotes.value[plan.value.id]||null:null)
// 报价里的 entitlement 已经把「这次购买是续期 / 体验替换 / 到期重开」算清楚了，
// 前端只负责如实转述，不自己再猜一遍规则。
const buyMode=computed(()=>quote.value?.entitlement.mode||'')
// 购买入口按「本终端能不能买」显示，不再看那个全局 checkout 布尔值。
// 服务端下发的 checkout.allowed 已经把开关、配置、通道、终端四件事合起来判过了。
const checkoutReason=computed(()=>s.config?.checkout?.reason||'')
const checkoutOpen=computed(()=>{
 if(isDemo)return false
 const cap=s.config?.checkout
 if(cap)return cap.allowed
 // 老后端不返回 checkout 时退回全局能力位，避免整块入口消失
 return !!s.config?.capabilities.checkout
})

const day=(iso?:string|null)=>iso?iso.slice(0,10).replace(/-/g,'.'):''
const priceOf=(p:Plan)=>quotes.value[p.id]?.amountFen??p.priceFen
const wasFen=(p:Plan)=>quotes.value[p.id]?.listFen??p.originalPriceFen
const discountedOf=(p:Plan)=>{
 const q=quotes.value[p.id]
 return q?q.discountFen>0:p.priceFen<p.originalPriceFen
}
const tagOf=(p:Plan)=>quotes.value[p.id]?.promotionLabel||p.promotionLabel||'活动价'

// —— 1. 当前会员：一句话说清「还剩多少字、到哪天」 ——
const memberTitle=computed(()=>{
 const m=member.value
 if(!m||m.level==='none')return s.user?.membership==='expired'?'会员已到期':'还没有开通会员'
 if(m.level==='trial')return '体验会员'
 return m.planName||'正式会员'
})
const memberLine=computed(()=>{
 const m=member.value
 if(!m||m.level==='none'){
  // 曾有正式会员、现已过期：说清「重开才有新字数」，不承诺延续
  // 标题已经是「会员已到期」，这里接后半句，避免同一句话出现两遍
  return s.user?.membership==='expired'
   ?'重新开通后可获得新的配音字数。'
   :'开通后可解锁全部公共音色、声音调节和 MP3 下载。'
 }
 const left=Math.max(0,m.period?.available??0)
 if(m.level==='trial')return left>0?`还能配音 ${left.toLocaleString()} 字`:'体验字数已用完，开通会员后获得每月字数额度。'
 if(left>0)return `本期还能配音 ${left.toLocaleString()} 字`
 // 用完：有下一期就说恢复日期；没有下一期就说清续费只延长有效期
 if(m.nextRefreshAt)return `本月字数已用完，将于 ${monthDay(m.nextRefreshAt)} 恢复。`
 return '本月字数已用完。续费可延长有效期，不会立即增加本月字数。'
})
// 剩余字数用完时，按「有没有下一期」如实说明，不承诺「续费立刻补字数」
const monthDay=(iso:string)=>iso.slice(5,10).replace('-','月')+'日'
const usedUp=computed(()=>{
 const m=member.value
 return !!m&&m.level==='paid'&&Math.max(0,m.period?.available??0)<=0
})
const memberSub=computed(()=>{
 const m=member.value
 if(!m)return ''
 if(m.level==='none')return ''
 if(m.level==='trial')return m.endsAt?`体验有效期至 ${day(m.endsAt)}`:''
 const end=m.endsAt?`会员有效期至 ${day(m.endsAt)}`:''
 // 还有字数额度时，才提示下一次到账时间；用完的情况由上一行说明恢复方式
 if(!usedUp.value&&m.nextRefreshAt)return `${end} · 下次字数到账 ${day(m.nextRefreshAt)}`
 return end
})

// —— 3. 所选套餐摘要 ——
const summaryTitle=computed(()=>{
 const name=quote.value?.planName||plan.value?.name||''
 if(!name)return '所选套餐'
 // 以报价给出的模式为准：续期 / 体验转正式 / 到期重开，说成「开通」会和状态条打架
 if(buyMode.value==='renew')return `续费${name}`
 if(buyMode.value==='replace')return `转正式会员 · ${name}`
 return `开通${name}`
})
const monthlyText=computed(()=>{
 const n=quote.value?.charactersPerPeriod||plan.value?.monthlyCharacters||0
 return n?n.toLocaleString():''
})
// —— 会员中心新布局用的展示计算（不改报价与购买逻辑）——
const rulesOpen=ref(false)
const detailsOpen=ref(false)
const statusText=computed(()=>{
 if(!s.user)return '未登录'
 const m=member.value
 if(!m||m.level==='none')return s.user?.membership==='expired'?'已到期':'未开通'
 if(m.level==='trial')return '体验会员'
 return m.planName||'正式会员'
})
const availableText=computed(()=>{
 const m=member.value
 const n=Math.max(0,m?.available??0)
 return n.toLocaleString()
})
const endText=computed(()=>{
 const m=member.value
 const iso=m?.endsAt||s.user?.expiresAt||''
 return iso?day(iso):''
})
// 共享权益：字数取当前所选套餐的每期字数，音色数量取真实目录
const benefits=computed(()=>{
 const chars=quote.value?.charactersPerPeriod||plan.value?.monthlyCharacters||0
 return [
  {icon:'file-text',label:chars?chars.toLocaleString()+' 字/月':'每月字数',sub:'按月发放'},
  {icon:'mic',label:(s.voices?.length||0)+' 个公共音色',sub:'全部可用'},
  {icon:'sliders-horizontal',label:'声音调节',sub:'语速/音量/音调'},
  {icon:'download',label:'MP3 下载',sub:'保存 '+((s.config?.retentionDays)||30)+' 天'},
 ]
})
// 价格摘要一行：套餐 · 月数 → 首购省多少
const summaryLine=computed(()=>{
 const q=quote.value
 if(!q)return ''
 const name=q.planName||plan.value?.name||''
 const months=q.months?` · ${q.months} 个月`:''
 const save=q.discountFen>0?`　首购省¥${priceYuan(q.discountFen)}`:''
 return name+months+save
})
// 三种购买模式给三句话，不要把「体验替换」和「到期重开」混成一句通用说明
const isRenew=computed(()=>buyMode.value==='renew')
const payLabel=computed(()=>{
 if(!checkoutOpen.value)return '暂未开放购买'
 if(buyMode.value==='renew')return '立即续费'
 if(buyMode.value==='replace')return '转正式会员'
 return '立即开通'
})
const expiryLine=computed(()=>{
 const q=quote.value
 if(!q)return ''
 const d=day(q.entitlement.endsAt)
 return isRenew.value
  ?`续费后有效期延长至 ${d}（估算，以实际开通为准）`
  :`开通后有效期至 ${d}（估算，以实际开通为准）`
})
// 三种模式给三句话，不要把「体验替换」和「到期重开」混成一句通用说明
const startNote=computed(()=>{
 const q=quote.value
 if(!q)return ''
 const t=q.entitlement.trial
 if(buyMode.value==='renew')return '续费时长接在现有会员到期时间之后，不会重新计算有效期。'
 if(buyMode.value==='replace')return t&&t.remaining>0
  ?`转为正式会员即刻生效，当前体验剩余 ${t.remaining.toLocaleString()} 字将作废（不结转、不延期）。`
  :'转为正式会员即刻生效，当前体验额度同时结束。'
 return '从开通那一刻开始算，到期不会自动扣费，需要自己续费。'
})

async function loadQuotes(){
 if(!s.user||!s.config)return
 const out:Record<string,Quote>={}
 let firstErr=''
 for(const p of s.config.plans){
  try{out[p.id]=await api.quote(p.id)}catch(e){if(!firstErr)firstErr=store.message(e)}
 }
 quotes.value=out
 // 一个报价都没拿到：把服务端那句短提示显示出来（真正原因只在服务端日志里）
 if(!Object.keys(out).length&&firstErr)error.value=firstErr
}
// 报价变化（价格 / 时长 / 每月字数 / 活动条件任一变化）都要重新确认，不做静默按新价成交
function noticeQuoteChanged(){
 return new Promise<void>(resolve=>uni.showModal({
  title:'报价有更新',
  content:'价格或权益已按最新活动更新，请确认后再点一次「确认开通」。',
  showCancel:false, confirmText:'知道了',
  success:()=>resolve(), fail:()=>resolve(),
 }))
}
async function purchase(){
 if(busy.value||!plan.value)return
 if(!store.requireLogin())return
 if(!agreed.value){error.value='请先勾选并确认会员规则';return}
 if(!checkoutOpen.value){error.value=checkoutReason.value||quote.value?.blockedReason||'暂未开放购买';return}
 const q=quote.value
 if(!q){error.value='正在获取最新价格，请稍后再试';await loadQuotes();return}
 if(!q.payable){error.value=q.blockedReason||'当前暂不可购买';return}
 busy.value=true;error.value=''
 try{
  const planId=plan.value.id
  // 幂等键标识「这一次下单操作」：
  // - 上次请求超时/结果未知 → 沿用旧键，服务端会把原订单原样还回来，不会重复建单；
  // - 明确成功或被明确拒绝 → 清空，下次是一次全新的购买，键也换新。
  const idemKey=(pendingKey.value&&pendingPlan.value===planId)
   ?pendingKey.value
   :'m'+Date.now().toString(36)+Math.random().toString(36).slice(2)
  pendingKey.value=idemKey;pendingPlan.value=planId
  // 报价凭证原样回传：金额、时长、字数、生效方式都由服务端复核
  // 终端与已选通道一起带上：服务端凭终端判「这一端能不能买」，凭通道把付款方式冻结到订单上
  const checkout=await api.checkout(planId,idemKey,q.quoteFingerprint,{terminal})
  pendingKey.value='';pendingPlan.value=''
  if(checkout.order.status==='paid'){uni.redirectTo({url:'/pages/orders/index'});return}
  // 建单成功但拿不到收款材料：订单已经存在，直接进收银台让它重新取一份，
  // 不在这里报错重试，否则可能被当成「没建成」而重复下单。
  uni.navigateTo({url:'/pages/pay/cashier?orderNo='+encodeURIComponent(checkout.order.orderNo)})
 }catch(e){
  const msg=store.message(e)
  // 结果未知（超时/网络中断/网关错误）：保留这次操作的键，下次点击用它把原订单查回来
  if(!(e instanceof ApiError&&e.uncertain)){pendingKey.value='';pendingPlan.value=''}
  // 报价过期或条件变了：重新拉报价，并明确要求用户再确认一次
  if(msg.includes('已更新')||msg.includes('已过期')){
   await loadQuotes()
   await noticeQuoteChanged()
   error.value=''
  }else{
   error.value=msg
   await loadQuotes()
  }
 }finally{busy.value=false}
}
// —— 第二批（会员页迁移 Demo V1.1）新增：只做展示，不改报价 / 有效期 / 额度 / 订单逻辑 ——
// 头部副标题：与 Demo 一致的一句话，不承诺任何未实现的权益
const heroSub='选择适合你的使用周期，享受完整的配音能力。'
// 当前身份说明：已登录才展示会员身份，游客只做公开介绍，不伪造会员身份或余额
const statusHead=computed(()=>{
 if(!s.user)return '公开套餐，登录前也可了解'
 const m=member.value
 if(!m||m.level==='none')return s.user?.membership==='expired'?'会员已到期':'还没有开通会员'
 if(m.level==='trial')return '体验会员'
 return (m.planName||'正式会员')+' · 续费延长有效期'
})
const statusSub=computed(()=>{
 if(!s.user)return '价格与权益公开可见，开通后按月发放字数'
 const m=member.value
 if(!m||m.level==='none')return s.user?.membership==='expired'?'重新开通后可获得新的配音字数':'开通后解锁全部公共音色、声音调节与 MP3 下载'
 const end=m.endsAt?`有效期至 ${day(m.endsAt)}`:''
 if(m.level==='trial')return (m.endsAt?`体验至 ${day(m.endsAt)}`:'')+'，转正式不叠加体验字数'
 return end
})
// 是否展示「字可用」：只有真实登录且拿到真实额度才展示，游客不展示任何数字
const showAvailable=computed(()=>!!s.user&&!!member.value&&member.value.level!=='none')
// 每档套餐「每月多少字」：优先用所选套餐的服务端报价，其余用套餐自身配置；
// 两者都没有时如实显示「每月字数」，不凭空编一个数字。
function planChars(p:Plan):string{
 const n=(quote.value&&plan.value?.id===p.id?quote.value.charactersPerPeriod:0)||p.monthlyCharacters||0
 return n?n.toLocaleString()+' 字/月':'每月字数'
}
// 购买按钮文案：按「开通 / 续费 / 未开放」三态，不臆造可用性
const hasPlans=computed(()=>!!s.config&&s.config.plans.length>0)
const buyHint=computed(()=>{
 if(busy.value)return '正在创建订单…'
 if(!checkoutOpen.value)return '暂未开放购买'
 // 没有任何可售套餐：直接说明，不假装在加载
 if(!hasPlans.value)return '暂无可售套餐'
 // 已登录但报价还没拿到（加载中或加载失败）：不显示「确认开通」，避免让用户以为可以直接下单
 if(s.user&&!quote.value)return error.value?'重新获取报价':'正在获取报价…'
 if(buyMode.value==='renew')return '确认续费'
 if(buyMode.value==='replace')return '转正式会员'
 return '确认开通'
})
onShow(async()=>{await store.initialize();await loadQuotes()})
/**
 * 底部购买栏是 fixed 的，页面必须给它留出等高的底部空白，否则末尾的
 * 「会员说明与发放规则 / 查看价格明细」会被压住。
 * 高度不是常量：协议可能折两行、错误条出现会变高、不同机型安全区也不同，
 * 所以直接量它的真实高度写进 CSS 变量，不用拍一个数字。
 */
const buyReserve=ref(0)
let buyRO:any=null
function measureOnce(){
 uni.createSelectorQuery()
  .select('.buy-area')
  .boundingClientRect((r:any)=>{if(r&&r.height)buyReserve.value=Math.ceil(r.height)})
  .exec()
}
function watchBuyArea(){
 setTimeout(()=>{
  // #ifdef H5
  // H5 协议折行、错误条出现都会改变高度，用 ResizeObserver 持续跟踪
  const el=document.querySelector('.buy-area') as HTMLElement|null
  if(el&&typeof ResizeObserver!=='undefined'){
   buyRO=new ResizeObserver(()=>{buyReserve.value=Math.ceil(el.getBoundingClientRect().height)})
   buyRO.observe(el)
   buyReserve.value=Math.ceil(el.getBoundingClientRect().height)
   return
  }
  // #endif
  // 小程序（以及 H5 降级）用 selectorQuery 量一次；留白兜底值已覆盖高度变化
  measureOnce()
 },350)
}
onMounted(watchBuyArea)
onUnmounted(()=>{buyRO?.disconnect();buyRO=null})
watch([checkoutOpen,hasPlans,()=>s.user],()=>{setTimeout(measureOnce,120)})
</script>
<template>
 <view class="member-page" :style="buyReserve?'--buy-reserve:'+buyReserve+'px':''">
  <PageState :loading="s.loading&&!s.config" :error="s.error" @retry="store.initialize"/>
  <view v-if="s.config&&!s.error" class="member-body">

   <!-- A. 头部：让表达，更进一步。 -->
   <view class="membership-top">
    <text class="hero-title">让表达，<text class="hero-high">更进一步。</text></text>
    <text class="hero-sub">{{heroSub}}</text>
   </view>

   <!-- B. 当前会员状态：登录前只做公开介绍，不展示会员身份或任何数字 -->
   <view class="member-status" :class="{guest:!s.user}">
    <view class="status-mark"><BoxIcon :name="s.user?'audio-lines':'layers'" :size="17"/></view>
    <view class="status-main">
     <text class="status-head">{{statusHead}}</text>
     <text class="status-sub">{{statusSub}}</text>
    </view>
    <view v-if="showAvailable" class="status-amount">
     <text class="status-num">{{availableText}}</text>
     <text class="status-unit">字可用</text>
    </view>
   </view>

   <!-- C. 三档正式会员：相同权益，仅周期与额度规则不同；价格全部来自服务端报价 -->
   <!-- 判空用 length===0 显式比较：写成 !plans.length 时，v-for 所在的 v-else 分支会被编译成
        对数组本身取真值，而空数组在 JS 里是 truthy，结果空态永远不显示 -->
   <view v-if="s.config.plans.length===0" class="plans-empty">
    <BoxIcon name="circle-alert" :size="17"/>
    <text class="plans-empty-text">当前没有可售套餐，可能正在调整价格或暂停售卖。已开通的会员权益不受影响。</text>
   </view>
   <view v-else class="plans" :class="s.config.plans.length>3?'plans-many':''" role="group" aria-label="选择会员套餐">
    <button v-for="p in s.config.plans" :key="p.id" class="plan" :class="{selected:plan?.id===p.id}"
     :aria-pressed="plan?.id===p.id" hover-class="none" @tap="selected=p.id">
     <text class="plan-name">{{p.name}}</text>
     <view class="plan-price"><text class="plan-yen">¥</text><text class="plan-num">{{priceYuan(priceOf(p))}}</text></view>
     <text class="plan-dur">{{p.months}} 个月总价</text>
     <text class="plan-foot">{{planChars(p)}}</text>
     <text v-if="discountedOf(p)" class="plan-flag">{{tagOf(p)}}</text>
     <text v-if="discountedOf(p)" class="plan-was">¥{{priceYuan(wasFen(p))}}</text>
    </button>
   </view>

   <!-- D. 会员权益说明：只说真实存在的四项 -->
   <view class="panel benefit-panel">
    <text class="panel-head">每一档，都是完整体验</text>
    <view class="benefits">
     <view v-for="b in benefits" :key="b.label" class="benefit">
      <view class="benefit-icon"><BoxIcon :name="b.icon" :size="17"/></view>
      <text class="benefit-label">{{b.label}}</text>
      <text class="benefit-sub">{{b.sub}}</text>
     </view>
    </view>
   </view>

   <!-- E. 购买与续费说明 + F. 购买确认区 -->
   <view class="panel member-details">
    <text class="panel-head sm">{{summaryTitle}}</text>
    <view v-if="quote" class="detail-line"><text class="detail-key">{{quote.planName||plan?.name}} · {{quote.months||plan?.months}} 个月</text><text class="detail-val">¥{{priceYuan(quote.amountFen)}}</text></view>
    <view v-else class="detail-line"><text class="detail-key">{{s.user?'暂时无法获取服务端报价':'登录后可查看服务端报价'}}</text></view>
    <view v-if="quote" class="detail-line"><text class="detail-key">{{isRenew?'续费后有效期至':'开通后有效期至'}}</text><text class="detail-val">{{endText||'—'}}</text></view>
    <view v-if="quote&&buyMode==='replace'&&quote.entitlement.trial&&quote.entitlement.trial.remaining>0" class="detail-line"><text class="detail-key">当前体验剩余</text><text class="detail-val muted">{{quote.entitlement.trial.remaining.toLocaleString()}} 字，开通后作废</text></view>
    <view v-if="quote&&quote.discountFen>0" class="detail-line"><text class="detail-key">{{quote.promotionLabel||'活动优惠'}}</text><text class="detail-val">-¥{{priceYuan(quote.discountFen)}}</text></view>
    <view v-if="quote&&quote.listFen>quote.amountFen" class="detail-line"><text class="detail-key">原价</text><text class="detail-val muted">¥{{priceYuan(quote.listFen)}}</text></view>
    <text v-if="quote&&quote.firstPurchaseBlocked&&!quote.firstPurchase" class="detail-note">{{quote.firstPurchaseBlocked}}，本次按原价计算。</text>
    <text class="detail-note">{{startNote}}</text>
    <text class="detail-note">每期字数按月发放，当期未用完不结转；体验转正式不叠加体验字数。</text>
    <button class="rules-toggle" hover-class="none" :aria-expanded="rulesOpen" @tap="rulesOpen=!rulesOpen">
     <text>会员说明与发放规则</text>
     <BoxIcon :class="{rot:rulesOpen}" name="chevron-right" :size="13"/>
    </button>
    <view v-if="rulesOpen" class="rules-content">
     <text class="rule">· 每月 {{monthlyText||'—'}} 字，当期未用完不累计到下月。</text>
     <text class="rule">· 体验转正式不叠加体验字数。</text>
     <text class="rule">· 作品保存 {{s.config.retentionDays}} 天，会员到期后仍在保存期内可下载。</text>
     <text class="rule">· 到期不会自动扣费，需要自己续费。</text>
    </view>

    <button class="detail-toggle" hover-class="none" :aria-expanded="detailsOpen" @tap="detailsOpen=!detailsOpen">
     <text class="detail-text">{{detailsOpen?'收起价格明细':'查看价格明细'}}</text>
     <BoxIcon :class="{rot:detailsOpen}" name="chevron-right" :size="12"/>
    </button>
    <view v-if="detailsOpen&&quote" class="detail-box">
     <view class="row"><text class="muted">应付</text><text class="muted">¥{{priceYuan(quote.amountFen)}}</text></view>
     <text class="fine">每月 {{monthlyText||'—'}} 字，按月发放；每期未用完不结转。</text>
    </view>
   </view>

   <text v-if="checkoutOpen" class="fine center">支付结果以订单页显示为准。</text>
  </view>

  <!-- F. 购买确认区：移动端独立底部操作栏，不叠加主 Tab 与生成按钮 -->
  <view v-if="s.config&&!s.error" class="buy-area">
   <view v-if="error" class="buy-error" role="alert">{{error}}</view>
   <!-- 没有可售套餐时不渲染协议与合计：此时不存在可购买对象，让用户勾协议或看见「报价加载中」都是误导 -->
   <checkbox-group v-if="hasPlans&&checkoutOpen&&s.user" class="consent-group" @change="agreed=$event.detail.value.includes('agree')">
    <label class="consent">
     <checkbox value="agree" :checked="agreed" color="#49351f"/>
     <text class="consent-text">我已阅读并同意 <text class="consent-link" @tap.stop="rulesOpen=true">《会员服务规则》</text>，了解字数按期发放、到期不自动续费</text>
    </label>
   </checkbox-group>
   <view class="buy-row">
    <view v-if="hasPlans" class="buy-left">
     <text class="buy-label">合计</text>
     <view v-if="quote" class="buy-amount"><text class="buy-yen">¥</text><text class="buy-num">{{priceYuan(quote.amountFen)}}</text></view>
     <text v-else class="buy-hint">{{s.user?'报价加载中':'登录后查看'}}</text>
     <text v-if="quote&&quote.discountFen>0" class="buy-tag">{{quote.promotionLabel||'活动价'}}</text>
    </view>
    <view v-else class="buy-left">
     <text class="buy-hint">当前没有可购买套餐</text>
    </view>
    <button class="buy-btn" :class="{off:!checkoutOpen||!hasPlans}" :loading="busy" :disabled="busy||!plan||!checkoutOpen||!hasPlans" hover-class="none" @tap="purchase">{{buyHint}}</button>
   </view>
   <text v-if="checkoutReason&&!checkoutOpen" class="buy-off-reason">{{checkoutReason}}</text>
  </view>
 </view>
</template><style scoped>
/* 会员中心：按 Demo V1.1 的阅读节奏重排。
   页面自身是独立阅读宽度（比配音页主容器窄），不要求和 PC 工作区等宽。 */
/* 底部固定购买栏占据的高度：由 ResizeObserver 实测后写入 --buy-reserve。
   这里的 132px 只是 JS 还没跑起来时的兜底（实测 97~110px，留一点余量）。 */
.member-page{--buy-reserve:132px;min-height:100vh;padding-bottom:calc(var(--buy-reserve) + env(safe-area-inset-bottom));background-color:var(--box-bg);background-repeat:no-repeat;background-position:top center;background-size:100% 260px;background-image:radial-gradient(120% 210px at 16% -80px,#fff4b3 0%,rgba(255,244,179,0) 68%),radial-gradient(110% 200px at 86% -60px,#fffdf2 0%,rgba(255,253,242,0) 72%),radial-gradient(140% 250px at 50% -140px,#fffdf2 0%,rgba(255,253,242,0) 86%)}
.member-body{padding:20px 16px 24px;display:flex;flex-direction:column;gap:16px;max-width:640px;margin:0 auto}

/* A. 头部 */
.membership-top{display:flex;flex-direction:column;gap:8px;padding:6px 0 2px}
.hero-title{font-size:26px;line-height:1.36;font-weight:650;letter-spacing:-.02em;color:var(--box-ink)}
/* 黄色荧光下划线：只用一条背景渐变，不引入额外伪元素，小程序同样生效 */
.hero-high{position:relative;display:inline-block;color:var(--box-ink)}
.hero-high::after{content:'';position:absolute;left:-2px;right:-2px;bottom:1px;height:9px;border-radius:4px;background:linear-gradient(90deg,rgba(255,231,76,.85),rgba(255,214,0,.9));z-index:-1}
.hero-sub{font-size:13px;line-height:1.6;color:var(--box-muted)}

/* B. 当前会员状态 */
.member-status{display:flex;align-items:center;gap:12px;padding:15px 16px;border-radius:16px;background:linear-gradient(110deg,#fff9e2,#ffefb7)}
.member-status.guest{background:linear-gradient(110deg,#ffffff,#fbfbf6)}
.status-mark{flex:0 0 auto;width:36px;height:36px;border-radius:11px;display:flex;align-items:center;justify-content:center;background:rgba(255,255,255,.72);color:var(--box-ink)}
.member-status.guest .status-mark{background:var(--box-soft)}
.status-main{flex:1 1 auto;min-width:0;display:flex;flex-direction:column;gap:3px}
.status-head{font-size:14.5px;font-weight:650;line-height:1.4;color:var(--box-ink);display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2;overflow:hidden}
.status-sub{font-size:11.5px;line-height:1.5;color:#6b6552;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2;overflow:hidden}
.status-amount{flex:0 0 auto;display:flex;align-items:baseline;gap:3px}
.status-num{font-size:24px;font-weight:700;letter-spacing:-.5px;color:var(--box-ink);font-variant-numeric:tabular-nums}
.status-unit{font-size:11px;color:#6b6552}

/* C. 套餐：桌面三列，手机三列；超过三档才横向滚动 */
.plans{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.plans.plans-many{display:flex;overflow-x:auto;gap:10px;padding-bottom:2px}
.plans.plans-many .plan{flex:0 0 34%;min-width:132px}
.plans-empty{display:flex;align-items:flex-start;gap:9px;padding:16px;border-radius:16px;background:var(--box-surface);color:var(--box-muted)}
.plans-empty-text{flex:1 1 auto;min-width:0;font-size:12px;line-height:1.6}
.plan{position:relative;display:flex;flex-direction:column;align-items:flex-start;text-align:left;background:var(--box-surface);border:1px solid transparent;border-radius:16px;padding:14px 11px;min-height:140px;transition:background .2s}
.plan.selected{background:linear-gradient(140deg,#ffe65f,#ffdb21);border-color:#f0cf00}
.plan-name{font-size:13px;font-weight:650;color:var(--box-ink);max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.plan-price{display:flex;align-items:baseline;gap:1px;margin:10px 0 4px;color:var(--box-ink)}
.plan-yen{font-size:12px;font-weight:600}
.plan-num{font-size:26px;line-height:1.1;font-weight:700;letter-spacing:-.04em;font-variant-numeric:tabular-nums}
.plan-dur{font-size:10.5px;line-height:1.4;color:#5f6259}
.plan-foot{margin-top:auto;padding-top:8px;font-size:10.5px;line-height:1.3;color:#7b755c}
.plan-flag{position:absolute;right:11px;top:13px;font-size:10px;line-height:1.4;padding:2px 6px;border-radius:6px;background:rgba(255,255,255,.55);color:#5c4a12}
.plan-was{position:absolute;right:11px;bottom:12px;font-size:10px;color:#8a7f55;text-decoration:line-through}

/* D. 权益说明 */
.panel{background:var(--box-surface);border-radius:17px;padding:18px 16px}
.benefit-panel{display:flex;flex-direction:column;gap:14px}
.panel-head{font-size:15px;font-weight:650;color:var(--box-ink)}
.panel-head.sm{font-size:14px}
.benefits{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}
.benefit{display:flex;flex-direction:column;align-items:center;gap:5px;text-align:center;min-width:0}
.benefit-icon{width:34px;height:34px;border-radius:11px;display:flex;align-items:center;justify-content:center;background:var(--box-soft);color:var(--box-ink)}
.benefit-label{font-size:11px;line-height:1.35;font-weight:600;color:var(--box-ink);max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
/* 360px 下四列很窄，「语速/音量/音调」会被省略号切掉。
   允许多折一行，信息完整比保持单行更重要。 */
.benefit-sub{font-size:10px;line-height:1.35;color:var(--box-muted);max-width:100%;word-break:break-word}

/* E. 购买与续费说明 */
.member-details{display:flex;flex-direction:column;gap:2px}
.detail-line{display:flex;align-items:baseline;justify-content:space-between;gap:10px;font-size:12.5px;margin-top:10px;color:#6f7562}
.detail-key{flex:1 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.detail-val{flex:0 0 auto;font-weight:600;color:var(--box-ink);font-variant-numeric:tabular-nums}
.detail-val.muted{font-weight:400;color:var(--box-muted)}
.detail-note{font-size:11.5px;line-height:1.7;color:var(--box-muted);margin-top:6px}
.rules-toggle{display:flex;align-items:center;justify-content:space-between;width:100%;min-height:44px;margin-top:6px;font-size:12.5px;color:#6f7662;text-align:left}
.rules-content{display:flex;flex-direction:column;gap:3px;padding:2px 0 8px}
.rule{font-size:11.5px;line-height:1.8;color:#7b8370}
.detail-toggle{display:flex;align-items:center;gap:4px;min-height:40px;padding:0}
.detail-text{font-size:12px;color:#746047}
.detail-box{display:flex;flex-direction:column;gap:6px;border-top:1px solid var(--box-border);padding-top:8px;margin-top:2px}
.rot{transform:rotate(90deg)}

/* F. 购买确认区：独立底部操作栏，不叠加主 Tab / 生成按钮，适配 iOS 安全区 */
.buy-area{position:fixed;left:0;right:0;bottom:0;z-index:9;background:var(--box-surface);border-top:1px solid var(--box-border);border-radius:18px 18px 0 0;padding:10px 16px calc(10px + env(safe-area-inset-bottom));box-shadow:0 -4px 24px rgba(36,37,29,.06)}
.buy-error{margin:0 auto 8px;max-width:640px;padding:7px 12px;border-radius:10px;background:#fdecea;color:#8a2a20;font-size:12.5px;line-height:1.5}
.consent-group{display:flex;justify-content:center;padding-bottom:6px;max-width:640px;margin:0 auto}
.consent{display:flex;align-items:flex-start;gap:6px;font-size:11px;line-height:1.7;color:var(--box-muted)}
.consent-text{flex:1 1 auto;min-width:0}
.consent-link{color:#8a6f12;text-decoration:underline}
.buy-row{display:flex;align-items:center;gap:12px;max-width:640px;margin:0 auto}
.buy-left{flex:1 1 auto;min-width:0;display:flex;align-items:baseline;gap:5px}
.buy-label{font-size:11px;color:var(--box-muted)}
.buy-amount{display:flex;align-items:baseline;gap:1px;color:var(--box-ink)}
.buy-yen{font-size:12px;font-weight:600}
.buy-num{font-size:23px;font-weight:700;letter-spacing:-.03em;font-variant-numeric:tabular-nums}
.buy-hint{font-size:12px;color:var(--box-muted)}
.buy-tag{font-size:10px;color:#5c4a12;background:#ffe9a8;border-radius:999px;padding:2px 7px;max-width:46%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.buy-btn{flex:0 0 auto;min-width:148px;height:46px;border-radius:999px;background:var(--box-primary);color:var(--box-ink);font-size:15px;font-weight:650;display:flex;align-items:center;justify-content:center}
/* 微信小程序会把 disabled 按钮强制灰化，这里显式还原，保证「未开放」时仍按设计呈现 */
.buy-btn.off,.buy-btn[disabled],.buy-btn.uni-button-disabled{background:#e9e7dc;color:#8d8a7c}
.buy-off-reason{display:block;margin-top:6px;text-align:center;font-size:11px;color:var(--box-muted)}

/* 桌面：更宽的阅读宽度与三列套餐 */
@media(min-width:960px){
 .member-body{max-width:920px;padding:28px 28px 32px;gap:18px}
 .hero-title{font-size:30px}
 .hero-sub{font-size:14px}
 .plans{gap:14px}
 .plan{padding:22px 18px;min-height:182px}
 .plan-name{font-size:15px}
 .plan-num{font-size:33px}
 .plan-price{margin:17px 0 6px}
 .plan-dur{font-size:12px}
 .plan-foot{font-size:11.5px;padding-top:14px}
 .panel{padding:22px 24px}
 .panel-head{font-size:16px}
 .benefits{gap:16px}
 .benefit-icon{width:40px;height:40px;border-radius:12px}
 .benefit-label{font-size:12px}
 .benefit-sub{font-size:11px}
 .buy-area{position:sticky;bottom:0;border-radius:18px;margin:18px auto 0;max-width:920px;border:1px solid var(--box-border);box-shadow:0 6px 32px rgba(40,44,26,.05)}
 /* 桌面端购买区在文档流里（sticky），不再需要为它留底部空白 */
 .member-page{padding-bottom:32px}
 .buy-btn{min-width:168px;height:48px}
}
</style>
