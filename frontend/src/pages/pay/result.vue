<script setup lang="ts">
/**
 * 支付结果页。
 *
 * 一条硬规矩：本页永远不根据 URL 参数、不根据「从哪个页面跳过来」判断是否付款成功。
 * 唯一依据是向服务端查一次订单，服务端返回 paid 才算成功。
 * 渠道回跳时带的参数只用于展示，不能拿来当结论。
 *
 * 结果只有四种展示，且都对应可核实的服务端状态：
 * - 已支付：order.status === 'paid'
 * - 待确认：查了，但渠道还没回调/还没确认
 * - 已关闭：订单关闭，需重新下单
 * - 查询失败：网络或服务异常，不能说成「未支付」，也不能说成「已支付」
 */
import {computed,onUnmounted,ref} from 'vue'
import {onLoad} from '@dcloudio/uni-app'
import BoxIcon from '../../components/BoxIcon.vue'
import {store} from '../../state/store'
import {api} from '../../services/api'
import {priceYuan} from '../../domain/rules.mjs'
import type {Order} from '../../domain/types'

const orderNo=ref('')
const order=ref<Order|null>(null)
const phase=ref<'loading'|'paid'|'pending'|'closed'|'error'>('loading')
// 没有订单号时「重新查询」必然查不到，不该给这个按钮，只留「查看我的订单」
const missingOrderNo=ref(false)
const errorText=ref('')
const tries=ref(0)
let timer:ReturnType<typeof setInterval>|null=null

// 同上：金额字段缺失时不能落到 priceYuan(undefined) →「¥NaN」。
// 拿不到有效金额返回空串，由模板决定不显示金额行。
const amountText=computed(()=>{
 const fen=Number(order.value?.amountFen)
 if(!order.value||!Number.isFinite(fen)||fen<0)return ''
 return priceYuan(fen)
})
const planLine=computed(()=>{
 const o=order.value
 if(!o)return ''
 return o.planName+(o.months?` · ${o.months} 个月`:'')
})
const paidAtText=computed(()=>{
 const t=order.value?.paidAt
 return t?t.replace('T',' ').slice(0,16):''
})
const grantText=computed(()=>{
 const g=order.value?.grantStatus
 if(g==='issued')return '会员权益已发放'
 if(g==='failed')return '权益发放遇到问题，系统会自动补偿，无需重复付款'
 return '权益发放中'
})
const title=computed(()=>{
 switch(phase.value){
  case 'paid':return '支付成功'
  case 'pending':return '支付结果确认中'
  case 'closed':return '订单已关闭'
  case 'error':return '暂时查不到结果'
  default:return '正在查询支付结果'
 }
})
const tip=computed(()=>{
 switch(phase.value){
  case 'paid':return grantText.value
  case 'pending':return '渠道可能还在处理。已付款的话稍等片刻会自动更新，不要重复支付。'
  case 'closed':return '这笔订单已关闭，无法继续支付，请重新下单。'
  case 'error':return errorText.value||'网络或服务暂时不可用，请稍后重试。'
  default:return '正在向服务端核对，请稍候…'
 }
})

function stopPoll(){if(timer){clearInterval(timer);timer=null}}

async function check(){
 if(!orderNo.value)return
 tries.value++
 try{
  const o=await api.queryOrder(orderNo.value)
  order.value=o
  errorText.value=''
  if(o.status==='paid'||o.payStatus==='paid'){phase.value='paid';stopPoll();return}
  if(o.status==='closed'){phase.value='closed';stopPoll();return}
  if(o.status==='refunding'||o.status==='refunded'){phase.value='closed';stopPoll();return}
  phase.value='pending'
  // 结果待确认时最多自查 10 次（约 50 秒）；超过就停手，交给用户手动刷新
  if(tries.value>=10)stopPoll()
 }catch(e){
  // 查询失败只改文案，不把订单状态改成「未支付」——那是编造结论
  errorText.value=store.message(e)
  if(phase.value!=='pending')phase.value='error'
 }
}

function refresh(){tries.value=0;phase.value='loading';void check();startPoll()}
function startPoll(){stopPoll();timer=setInterval(()=>{void check()},5000)}
function goOrders(){uni.redirectTo({url:'/pages/orders/index'})}
function goHome(){uni.reLaunch({url:'/pages/index/index'})}

onLoad((options?:AnyObject)=>{
 orderNo.value=String(options?.orderNo??'').trim()
 if(!orderNo.value){missingOrderNo.value=true;phase.value='error';errorText.value='缺少订单号，请到订单列表中查看';return}
 void check()
 startPoll()
})
onUnmounted(()=>stopPoll())
</script>

<template>
 <view class="page-body result">
  <view class="state-card">
   <view class="state-icon" :class="phase">
    <BoxIcon v-if="phase==='paid'" name="check" :size="26"/>
    <BoxIcon v-else-if="phase==='error'||phase==='closed'" name="circle-alert" :size="26"/>
    <BoxIcon v-else name="loader-circle" :size="26"/>
   </view>
   <text class="state-title">{{title}}</text>
   <text class="state-tip">{{tip}}</text>
  </view>

  <view v-if="order" class="panel detail">
   <view class="d-row"><text class="d-k">订单号</text><text class="d-v">{{order.orderNo}}</text></view>
   <view v-if="planLine" class="d-row"><text class="d-k">套餐</text><text class="d-v">{{planLine}}</text></view>
   <view v-if="amountText" class="d-row"><text class="d-k">金额</text><text class="d-v">¥{{amountText}}</text></view>
   <view v-if="paidAtText" class="d-row"><text class="d-k">支付时间</text><text class="d-v">{{paidAtText}}</text></view>
  </view>

  <view class="actions">
   <button v-if="(phase==='pending'||phase==='error')&&!missingOrderNo" class="primary" @tap="refresh">重新查询</button>
   <button v-if="phase==='closed'" class="primary" @tap="goHome">重新下单</button>
   <button class="secondary" @tap="goOrders">查看我的订单</button>
  </view>

  <text class="fine center footnote">页面显示的状态来自服务端实时查询，与渠道回跳参数无关。</text>
 </view>
</template>

<style scoped lang="scss">
.result{max-width:560px;display:flex;flex-direction:column;gap:16px}
.state-card{display:flex;flex-direction:column;align-items:center;gap:10px;padding:32px 20px 8px;text-align:center}
.state-icon{width:64px;height:64px;border-radius:22px;background:var(--box-soft);display:flex;align-items:center;justify-content:center}
.state-icon.error,.state-icon.closed{background:#fff0ed}
.state-title{font-size:19px;font-weight:600;color:var(--box-ink)}
.state-tip{font-size:13px;color:var(--box-text);line-height:1.7;max-width:320px}
.detail{display:flex;flex-direction:column;gap:12px}
.d-row{display:flex;align-items:flex-start;justify-content:space-between;gap:12px}
.d-k{font-size:13px;color:var(--box-text);flex-shrink:0}
.d-v{font-size:13px;color:var(--box-ink);text-align:right;word-break:break-all}
.actions{display:flex;flex-direction:column;gap:10px}
.center{text-align:center}
.footnote{margin-top:2px}
</style>
