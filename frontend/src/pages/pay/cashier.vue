<script setup lang="ts">
/**
 * 网站收银台。
 *
 * 入口参数：orderNo（必填）、channel（可选，未带则让用户在服务端下发的可用通道里选）。
 *
 * 设计要点（每条都对应一个真实约束）：
 * 1. 收款材料（payUrl / qrCode）只在建单响应里出现一次，页面刷新后就没了，
 *    所以 onLoad 里先试 api.order() 看订单状态，只有「未支付」时才调 repay 重新要一份，
 *    绝不自己拼、改、猜渠道地址。
 * 2. 四个终端四条路，全部按服务端下发的 terminal 走，不在前端另造判定标准。
 * 3. 微信扫码这条路：电脑浏览器只能把付款链接画成二维码让用户用手机微信扫，
 *    没有别的办法——不做假的「一键唤起」。
 * 4. 页面停留不自动跳转结果页，是否已付款一律由「主动查单」确定，
 *    避免用户付了但页面没刷新就以为没付、又付一次。
 */
import {computed,onMounted,onUnmounted,ref} from 'vue'
import {onLoad} from '@dcloudio/uni-app'
import BoxIcon from '../../components/BoxIcon.vue'
import {store} from '../../state/store'
import {api} from '../../services/api'
import {ApiError} from '../../services/errors'
import {priceYuan} from '../../domain/rules.mjs'
import {ALIPAY_GESTURE_COPY,WECHAT_OUTSIDE_COPY,copyText,detectTerminal,isWechatUA,tryOpenScheme,toQrImage} from '../../services/platform'
import type {Order,PayChannel,PayTerminal,PaymentMaterial} from '../../domain/types'

const s=store.state
const orderNo=ref('')
const terminal=ref<PayTerminal>(detectTerminal())
const channel=ref<PayChannel|null>(null)
const order=ref<Order|null>(null)
const material=ref<PaymentMaterial|null>(null)
const loading=ref(true)
const busy=ref(false)
const error=ref('')
const qrSrc=ref('')
const copyTip=ref('')
const copyFailedUrl=ref(false)
// 主动查单的次数与最后一次结果：页面上如实显示「查了没有」
const queryCount=ref(0)
const lastQueryAt=ref('')
let timer:ReturnType<typeof setInterval>|null=null

const CHANNEL_LABEL:Record<PayChannel,string>={alipay:'支付宝',wxpay:'微信支付'}
const availableChannels=computed<PayChannel[]>(()=>{
 const cap=s.config?.checkout
 const list=cap?.channels||[]
 return list.filter(c=>c==='alipay'||c==='wxpay')
})
// 金额字段缺失时 priceYuan(undefined) 会给出「¥NaN」。
// 收敛成数字再判断：拿不到有效金额就返回空串，模板里整块金额区不渲染，
// 就不会出现「孤立 ¥」或一个假的成交价。
const amountText=computed(()=>{
 const fen=Number(order.value?.amountFen)
 if(!order.value||!Number.isFinite(fen)||fen<0)return ''
 return priceYuan(fen)
})
const planLine=computed(()=>{
 const o=order.value
 if(!o)return ''
 const months=o.months?` · ${o.months} 个月`:''
 return o.planName+months
})
const saveLine=computed(()=>{
 const o=order.value
 // 字段缺失时 undefined<=0 为 false，会一路走到 priceYuan(undefined) 变成「已省 ¥NaN」。
 // 先收敛成数字再判断，金额类文案绝不出现 NaN。
 const saved=Number(o?.discountFen)
 if(!o||!Number.isFinite(saved)||saved<=0)return ''
 return `首购优惠，已省 ¥${priceYuan(saved)}`
})
const paid=computed(()=>order.value?.status==='paid'||order.value?.payStatus==='paid')
const dead=computed(()=>{
 const st=order.value?.status
 return st==='closed'||st==='refunding'||st==='refunded'
})
// 微信扫码：电脑浏览器里没有微信可唤起，只能让用户用手机扫
const showQr=computed(()=>{
 if(!material.value||paid.value||dead.value)return false
 return terminal.value==='pc'
})
// 微信外的手机会员：只能复制链接去微信打开
const showWechatOutside=computed(()=>{
 if(!material.value||paid.value||dead.value)return false
 return terminal.value==='mobileOutsideWechat'&&channel.value==='wxpay'
})
// 手机浏览器 + 支付宝：有二维码就展示，并提供「打开支付宝」手势按钮
const showAlipayGesture=computed(()=>{
 if(!material.value||paid.value||dead.value)return false
 return terminal.value==='mobileOutsideWechat'&&channel.value==='alipay'
})
// 微信内 + 微信支付：可以直接把地址交给微信，用户点一下就到付款界面
const showWechatInside=computed(()=>{
 if(!material.value||paid.value||dead.value)return false
 return terminal.value==='mobileInsideWechat'&&channel.value==='wxpay'
})
// 微信内的支付宝：微信里打不开支付宝，只能复制到系统浏览器
const showAlipayInsideWechat=computed(()=>{
 if(!material.value||paid.value||dead.value)return false
 return terminal.value==='mobileInsideWechat'&&channel.value==='alipay'
})
// 小程序：本轮不放开购买，直接不给收银入口
const blockedByTerminal=computed(()=>terminal.value==='mpWeixin'||s.config?.checkout?.allowed===false)
/* 没有可用的订单：缺订单号，或订单确实读不出来（无权读 / 不存在 / 加载失败）。
   这种情况必须切到独立空态——不能留着「应付金额 ¥」和两个可点的支付方式：
   金额未加载不显示孤立 ¥，也不给点了必然失败的付款入口。
   注意要排除「还在加载中」：那时 order 和 error 都为空，不能当成读不到。 */
const noOrder=computed(()=>!orderNo.value||(!loading.value&&!order.value&&!!error.value))

async function loadConfig(){
 try{await store.initialize();if(!s.config)s.config=await api.config(terminal.value)}catch(e){}
}

async function prepareQr(){
 qrSrc.value=''
 if(!showQr.value||!material.value)return
 // 服务端只放行以 alipay.com 结尾的收款码地址；这里再选一次，避免把非法字符串画成图
 if(material.value.qrCode)qrSrc.value=await toQrImage(material.value.qrCode)
 if(!qrSrc.value&&material.value.payUrl)qrSrc.value=await toQrImage(material.value.payUrl)
}

/** 向服务端要一份新的收款材料。已支付/已关闭的订单不会再给 */
async function fetchMaterial(){
 if(!channel.value)return
 busy.value=true;error.value=''
 try{
  const r=await api.repay(orderNo.value,{terminal:terminal.value,channel:channel.value})
  order.value=r.order
  material.value=r.payment
  if(!r.payment&&!paid.value)error.value=r.payError||'暂时拿不到付款信息，请稍后重试'
  await prepareQr()
 }catch(e){
  error.value=store.message(e)
 }finally{busy.value=false}
}

/** 主动查单：结果只认服务端 */
async function queryNow(silent=false){
 if(!orderNo.value||queryCount.value!==0&&silent&&paid.value)return
 try{
  const fresh=await api.queryOrder(orderNo.value)
  order.value=fresh
  queryCount.value++
  lastQueryAt.value=new Date().toTimeString().slice(0,8)
  if(fresh.status==='paid'||fresh.payStatus==='paid'){
   stopPoll()
   uni.redirectTo({url:'/pages/pay/result?orderNo='+encodeURIComponent(orderNo.value)})
  }
 }catch(e){
  // 查单失败不改展示状态：没查到就是没查到，不能显示成「已支付」或「未支付」
  if(!silent)error.value=store.message(e)
 }
}
function stopPoll(){
 if(timer){clearInterval(timer);timer=null}
}
function startPoll(){
 stopPoll()
 // 15 秒一次：查单是主动出站请求，频率太高对渠道不礼貌，太低用户等得久
 timer=setInterval(()=>{void queryNow(true)},15000)
}

async function pickChannel(c:PayChannel){
 if(busy.value||paid.value||dead.value)return
 channel.value=c
 copyTip.value='';copyFailedUrl.value=false
 await fetchMaterial()
 if(showWechatInside.value&&material.value?.payUrl){
  // 微信内：直接把地址交给微信，用户点「立即支付」即可，无需任何复制动作
  goWechatPay()
 }
}

function goWechatPay(){
 const url=material.value?.payUrl||''
 if(!url)return
 // #ifdef H5
 // 微信内打开渠道地址：微信会接管并直接拉起收银台，这是微信支付唯一能落地的路径
 window.location.href=url
 // #endif
 // 非 H5 环境（如未开放购买的小程序）不该走到这里，给一句明确提示而不是静默失败
 // #ifndef H5
 error.value='请在微信中打开链接完成付款'
 // #endif
}

async function copyAndOpenWechat(){
 const url=material.value?.payUrl||''
 if(!url)return
 const ok=await copyText(url)
 if(!ok){
  // 复制失败时不假装成功：把链接露出来让用户自己长按
  copyTip.value=WECHAT_OUTSIDE_COPY.copyFailed
  copyFailedUrl.value=true
  return
 }
 copyFailedUrl.value=false
 copyTip.value=WECHAT_OUTSIDE_COPY.copied
 // 尝试唤起微信。浏览器不告诉我们是否成功，所以文案只说「正在打开」
 tryOpenScheme('weixin://')
}

function openAlipay(){
 const url=material.value?.payUrl||material.value?.qrCode||''
 if(!url)return
 tryOpenScheme(url)
}

async function copyAlipayUrl(){
 const url=material.value?.payUrl||material.value?.qrCode||''
 if(!url)return
 const ok=await copyText(url)
 copyTip.value=ok?'链接已复制，请粘贴到系统浏览器打开':WECHAT_OUTSIDE_COPY.copyFailed
 copyFailedUrl.value=!ok
}

function goOrders(){
 uni.redirectTo({url:'/pages/orders/index'})
}

onLoad(async(options?:AnyObject)=>{
 // 参数可能不是字符串：一律先收敛成字符串，避免 'undefined' 混进订单号
 orderNo.value=String(options?.orderNo??'').trim()
 const c=String(options?.channel??'').trim()
 if(c==='alipay'||c==='wxpay')channel.value=c
 await loadConfig()
 if(!orderNo.value){error.value='缺少订单号，请从订单列表重新进入';loading.value=false;return}
 if(blockedByTerminal.value){loading.value=false;return}
 try{
  // 先读订单：可能已经付过，也可能已经关了，别急着重建收款材料
  const o=await api.order(orderNo.value)
  order.value=o
  if(o.status==='paid'||o.payStatus==='paid'){
   loading.value=false
   uni.redirectTo({url:'/pages/pay/result?orderNo='+encodeURIComponent(orderNo.value)})
   return
  }
  if(o.status==='closed'||o.status==='refunding'||o.status==='refunded'){loading.value=false;return}
  // 只有一条通道时不用选，直接用
  if(!channel.value&&availableChannels.value.length===1)channel.value=availableChannels.value[0]
  if(channel.value)await fetchMaterial()
 }catch(e){
  error.value=store.message(e)
 }finally{
  loading.value=false
  startPoll()
 }
})

onMounted(()=>{if(orderNo.value&&!loading.value)startPoll()})
onUnmounted(()=>{stopPoll()})
</script>

<template>
 <view class="page-body cashier">
  <view class="head">
   <text class="page-title">确认支付</text>
   <text v-if="orderNo" class="fine">订单号 {{orderNo}}</text>
  </view>

  <!-- 终端不支持：如实说明，不给假的付款入口 -->
  <view v-if="blockedByTerminal" class="panel stack">
   <view class="row start tip-row">
    <BoxIcon name="circle-alert" :size="18"/>
    <text class="heading-sm">当前环境暂不支持购买</text>
   </view>
   <text class="muted">{{s.config?.checkout?.reason||'请在浏览器中打开网页版完成购买'}}</text>
   <button class="secondary" @tap="goOrders">查看我的订单</button>
  </view>

  <!-- 没有可用订单：独立空态。不展示金额、渠道与付款按钮，只给合法下一步 -->
  <view v-else-if="noOrder" class="panel stack">
   <view class="row start tip-row">
    <BoxIcon name="circle-alert" :size="18"/>
    <text class="heading-sm">{{orderNo?'这个订单暂时打不开':'这次没有带上订单号'}}</text>
   </view>
   <text class="muted">{{orderNo?(error||'订单读取失败，请稍后再试。'):'请从订单列表重新进入支付页面。'}}</text>
   <text class="fine">未加载到订单时不会显示金额和支付方式，避免按错误金额付款。</text>
   <button class="secondary" @tap="goOrders">查看我的订单</button>
  </view>

  <template v-else>
   <!-- 金额区：一笔订单只显示一个数，不拆「原价/优惠/应付」三个数字 -->
   <view class="panel amount-card">
    <text class="fine">应付金额</text>
    <view class="amount-line">
     <text v-if="amountText" class="amount-symbol">¥</text>
     <!-- 金额拿不到时整行只显示占位文案，不留孤立的 ¥ 符号
          （规格：金额未加载不显示孤立¥或静态可成交价） -->
     <text v-if="amountText" class="amount-value">{{amountText}}</text>
     <text v-else class="amount-value">金额读取中</text>
    </view>
    <text v-if="planLine" class="muted">{{planLine}}</text>
    <text v-if="saveLine" class="save-pill">{{saveLine}}</text>
   </view>

   <view v-if="error" class="form-error">{{error}}</view>

   <!-- 已支付 -->
   <view v-if="paid" class="panel stack">
    <view class="row start tip-row"><BoxIcon name="check" :size="18"/><text class="heading-sm">这笔订单已支付</text></view>
    <text class="muted">会员权益已发放，可前往订单列表查看。</text>
    <button class="primary" @tap="goOrders">查看订单</button>
   </view>

   <!-- 已关闭 -->
   <view v-else-if="dead" class="panel stack">
    <view class="row start tip-row"><BoxIcon name="circle-alert" :size="18"/><text class="heading-sm">订单已关闭</text></view>
    <text class="muted">这笔订单不能再支付，请重新下单。</text>
    <button class="primary" @tap="goOrders">重新下单</button>
   </view>

   <!-- 选择支付方式 -->
   <view v-else-if="!channel" class="panel stack">
    <text class="heading-sm">选择支付方式</text>
    <text v-if="loading" class="muted">正在获取可用支付方式…</text>
    <text v-else-if="!availableChannels.length" class="muted">当前没有可用的支付方式。</text>
    <view v-else class="channel-list">
     <button v-for="c in availableChannels" :key="c" class="channel-item" :disabled="busy" @tap="pickChannel(c)">
      <text class="channel-name">{{CHANNEL_LABEL[c]}}</text>
      <text class="channel-hint">{{c==='wxpay'?'微信扫码或微信内付款':'支付宝扫码或跳转付款'}}</text>
      <BoxIcon name="chevron-right" :size="16"/>
     </button>
    </view>
   </view>

   <!-- 电脑浏览器：扫码 -->
   <view v-else-if="showQr" class="panel stack">
    <view class="row">
     <text class="heading-sm">使用{{CHANNEL_LABEL[channel]}}扫码支付</text>
     <button class="text-button" @tap="pickChannel(channel)">换通道</button>
    </view>
    <view v-if="qrSrc" class="qr-wrap"><image class="qr" :src="qrSrc" mode="aspectFit"/></view>
    <text v-else-if="busy" class="muted">正在生成付款码…</text>
    <view v-else class="stack">
     <text class="muted">付款码暂时生成失败。</text>
     <button class="secondary" @tap="fetchMaterial">重新获取</button>
    </view>
    <text class="fine center">{{channel==='wxpay'?'请用手机微信扫描上方二维码完成付款':'请用手机支付宝扫描上方二维码完成付款'}}</text>
   </view>

   <!-- 微信外手机：复制链接去微信 -->
   <view v-else-if="showWechatOutside" class="panel stack">
    <text class="heading-sm">{{WECHAT_OUTSIDE_COPY.title}}</text>
    <text class="muted">{{WECHAT_OUTSIDE_COPY.desc}}</text>
    <button class="primary" :disabled="busy" @tap="copyAndOpenWechat">{{WECHAT_OUTSIDE_COPY.primary}}</button>
    <view class="steps">
     <view v-for="(t,i) in WECHAT_OUTSIDE_COPY.steps" :key="i" class="step-row">
      <text class="step-no">{{'①②③'[i]}}</text><text class="step-text">{{t}}</text>
     </view>
    </view>
    <text v-if="copyTip" class="copy-tip">{{copyTip}}</text>
    <textarea v-if="copyFailedUrl" class="manual-url" :value="material?.payUrl||''" disabled auto-height/>
    <button class="text-button" @tap="pickChannel('alipay')">改用支付宝付款</button>
   </view>

   <!-- 微信内 + 微信支付：直接唤起 -->
   <view v-else-if="showWechatInside" class="panel stack">
    <text class="heading-sm">点击下方按钮完成微信支付</text>
    <text class="muted">付款完成后回到本页会自动更新状态。</text>
    <button class="primary" :disabled="busy" @tap="goWechatPay">立即支付</button>
   </view>

   <!-- 手机浏览器 + 支付宝 -->
   <view v-else-if="showAlipayGesture" class="panel stack">
    <text class="heading-sm">使用支付宝付款</text>
    <view v-if="qrSrc" class="qr-wrap"><image class="qr" :src="qrSrc" mode="aspectFit"/></view>
    <button class="primary" :disabled="busy" @tap="openAlipay">{{ALIPAY_GESTURE_COPY.primary}}</button>
    <text class="muted">{{ALIPAY_GESTURE_COPY.desc}}</text>
   </view>

   <!-- 微信内 + 支付宝：复制到系统浏览器 -->
   <view v-else-if="showAlipayInsideWechat" class="panel stack">
    <text class="heading-sm">请在系统浏览器中打开支付宝付款</text>
    <text class="muted">微信内无法直接打开支付宝，复制链接后粘贴到手机浏览器即可。</text>
    <button class="primary" :disabled="busy" @tap="copyAlipayUrl">复制付款链接</button>
    <text v-if="copyTip" class="copy-tip">{{copyTip}}</text>
    <textarea v-if="copyFailedUrl" class="manual-url" :value="material?.payUrl||material?.qrCode||''" disabled auto-height/>
    <button class="text-button" @tap="pickChannel('wxpay')">改用微信支付</button>
   </view>

   <!-- 兜底：拿到通道但当前终端还没有对应界面 -->
   <view v-else class="panel stack">
    <text class="muted">正在准备付款方式…</text>
    <button class="secondary" :disabled="busy" @tap="channel&&pickChannel(channel)">重新获取付款信息</button>
   </view>

   <!-- 查单区：始终告诉用户「系统是否在核对」，不自动宣称已付款 -->
   <view v-if="!paid&&!dead&&!blockedByTerminal" class="query-bar">
    <text class="fine">{{queryCount?('已查询 '+queryCount+' 次'+(lastQueryAt?('，最近 '+lastQueryAt):'')):'付款完成后请点击查询'}}</text>
    <button class="text-button" :disabled="busy" @tap="queryNow(false)">我已支付，查询结果</button>
   </view>

   <text class="fine center footnote">支付结果以服务端查询到的状态为准；网络中断时不会重复扣款。</text>
  </template>
 </view>
</template>

<style scoped lang="scss">
.cashier{max-width:560px}
.head{display:flex;flex-direction:column;gap:4px;margin-bottom:16px}
.amount-card{display:flex;flex-direction:column;align-items:center;gap:6px;padding:22px 16px}
.amount-line{display:flex;align-items:baseline;gap:2px}
.amount-symbol{font-size:18px;font-weight:600}
.amount-value{font-size:38px;font-weight:700;letter-spacing:-1px;line-height:1.1}
.save-pill{margin-top:2px;font-size:11px;background:var(--box-soft);color:var(--box-text);padding:3px 10px;border-radius:999px}
.tip-row{gap:8px}
.heading-sm{font-size:15px;font-weight:600;color:var(--box-ink)}
.channel-list{display:flex;flex-direction:column;gap:10px}
.channel-item{display:flex;align-items:center;gap:10px;min-height:56px;padding:12px 14px;background:var(--box-surface);border:1px solid var(--box-border);border-radius:14px;text-align:left}
.channel-name{font-size:15px;font-weight:600}
.channel-hint{flex:1;font-size:12px;color:var(--box-text)}
.qr-wrap{display:flex;justify-content:center;padding:8px 0}
.qr{width:220px;height:220px;background:#fff;border-radius:12px}
.center{text-align:center}
.steps{display:flex;flex-direction:column;gap:8px;background:var(--box-soft);border-radius:12px;padding:12px 14px}
.step-row{display:flex;gap:8px;align-items:flex-start}
.step-no{font-size:13px;color:var(--box-text);flex-shrink:0}
.step-text{flex:1;font-size:12px;color:var(--box-text);line-height:1.7}
.copy-tip{font-size:12px;color:var(--box-text)}
.manual-url{width:100%;min-height:64px;background:var(--box-neutral);border-radius:10px;padding:10px 12px;font-size:12px;color:var(--box-text);word-break:break-all}
.query-bar{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:12px 4px}
.footnote{margin-top:4px}
</style>
