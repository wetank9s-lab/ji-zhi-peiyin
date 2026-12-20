<script setup lang="ts">
import {ref} from 'vue'
import {onShow,onHide,onUnload} from '@dcloudio/uni-app'
import {api} from '../../services/api'
import {store} from '../../state/store'
import {priceYuan} from '../../domain/rules.mjs'
import PageState from '../../components/PageState.vue'
import type {Order} from '../../domain/types'
const list=ref<Order[]>([]),loading=ref(false),error=ref(''),labels:Record<string,string>={pending:'待付款／确认中',paid:'已支付',closed:'已关闭',refunding:'退款处理中',refunded:'已退款'}
let timer:ReturnType<typeof setTimeout>|null=null,tries=0,active=true

const grantNote=(o:Order)=>o.grantStatus==='failed'
 ?'权益发放待处理，系统会自动补偿，无需重复付款'
 :(o.status==='paid'&&o.grantStatus!=='issued'?'权益发放中':'')
// 只有服务端说这笔单还能付（payable）才给「继续支付」，其余情况不给入口
const canPay=(o:Order)=>o.payable&&o.status==='pending'

async function load(){if(!active||!store.requireLogin('/pages/orders/index'))return;if(timer)clearTimeout(timer);loading.value=true;error.value='';try{list.value=await api.orders();await store.refreshUser();if(active&&list.value.some(o=>o.status==='pending')&&tries++<6)timer=setTimeout(load,3000)}catch(e){error.value=store.message(e)}finally{loading.value=false}}
function stop(){active=false;if(timer)clearTimeout(timer);timer=null}
// 继续支付：订单号就够了，通道可以在收银台里选，也可以换
function payAgain(o:Order){
 uni.navigateTo({url:'/pages/pay/cashier?orderNo='+encodeURIComponent(o.orderNo)})
}
function viewResult(o:Order){
 uni.navigateTo({url:'/pages/pay/result?orderNo='+encodeURIComponent(o.orderNo)})
}
onShow(()=>{active=true;tries=0;load()});onHide(stop);onUnload(stop)
</script>
<template>
 <view class="page-body stack">
  <view class="row"><text class="title">订单记录</text><button class="text-button" :disabled="loading" @tap="load">刷新</button></view>
  <text class="description">付款结果以订单状态和实际权益到账为准。</text>
  <PageState :loading="loading&&!list.length" :error="error" :empty="!loading&&!error&&!list.length" title="还没有订单" description="开通正式会员后，订单会显示在这里。" @retry="load"/>
  <view v-for="o in list" :key="o.orderNo" class="panel stack">
   <view class="row"><text class="heading">{{o.planName}}</text><text class="pill">{{labels[o.status]}}</text></view>
   <text class="amount">¥{{priceYuan(o.amountFen)}}</text>
   <text class="fine">订单号 {{o.orderNo}}</text>
   <text v-if="grantNote(o)" class="fine">{{grantNote(o)}}</text>
   <text class="fine">{{o.createdAt}}</text>
   <view v-if="canPay(o)||o.status==='paid'" class="row start actions">
    <button v-if="canPay(o)" class="secondary small" @tap="payAgain(o)">继续支付</button>
    <button v-else class="secondary small" @tap="viewResult(o)">查看支付结果</button>
   </view>
  </view>
 </view>
</template>
<style scoped>
.actions{gap:8px;margin-top:2px}
.small{min-height:36px;padding:6px 14px;font-size:12px}
</style>
