<script setup lang="ts">
import {computed,ref} from 'vue'
import {onShow} from '@dcloudio/uni-app'
import {store} from '../../state/store'
import PageState from '../../components/PageState.vue'
import { APP_LABEL } from '../../domain/brand'
const busy=ref(false)
const appLabel=APP_LABEL
const confirmVisible=ref(false)
const masked=computed(()=>store.state.user?.phoneMasked||'')
const membership=computed(()=>{const m=store.state.user?.membership;return m==='paid'?'正式会员':m==='trial'?'体验会员':'无会员权益'})
const member=computed(()=>store.state.user?.member||null)
const memberLabel=computed(()=>{const m=member.value;if(!m)return membership.value;return m.level==='paid'?(m.planName||'正式会员'):m.level==='trial'?'体验会员':'无会员权益'})
const periodAvailable=computed(()=>member.value?.period?member.value.period.available:(store.state.user?.remainingCharacters||0))
const memberEndsAt=computed(()=>{const m=member.value;const raw=m?.endsAt||store.state.user?.expiresAt||'';return raw?raw.slice(0,10).replace(/-/g,'.'):''})
onShow(()=>{
  confirmVisible.value=false
  if(!store.state.user&&store.state.config)store.requireLogin('/pages/settings/index')
})
function openConfirm(){
  if(busy.value||!store.state.user)return
  confirmVisible.value=true
}
async function doLogout(){
  if(busy.value||!store.state.user)return
  busy.value=true
  try{
    await store.logout()
    confirmVisible.value=false
    uni.reLaunch({url:'/pages/index/index'})
  }finally{busy.value=false}
}
</script>
<template>
 <view class="page-body stack settings-page">
  <view class="title">账号与安全</view>
  <PageState v-if="!store.state.user" empty title="未登录" description="登录后可查看账号信息。"><button class="primary" @tap="store.requireLogin('/pages/settings/index')">去登录</button></PageState>
  <template v-else>
   <view class="panel stack">
    <view class="row"><text class="heading">手机号</text><text class="muted">{{masked}}</text></view>
    <text class="fine">手机号是账号的唯一标识。如需更换绑定手机号，请通过帮助与说明里的客服方式联系我们。</text>
   </view>
   <view class="panel stack">
    <view class="row"><text class="heading">会员状态</text><text class="muted">{{memberLabel}}</text></view>
    <view v-if="memberEndsAt" class="row"><text class="heading">会员有效期至</text><text class="muted">{{memberEndsAt}}</text></view>
    <view class="row"><text class="heading">本期剩余</text><text class="muted">{{periodAvailable.toLocaleString()}} 字符</text></view>
   </view>
   <button class="logout-button" :loading="busy" :disabled="busy" @tap="openConfirm">退出登录</button>
  </template>
  <text class="fine center">版本 {{appLabel}}</text>

  <view v-if="confirmVisible" class="overlay" @tap="confirmVisible=false">
   <view class="dialog stack" role="dialog" aria-modal="true" aria-label="退出登录" @tap.stop>
    <text class="dialog-title">退出登录</text>
    <text class="dialog-body">退出后需要重新用手机号验证码登录。账号、作品与已发放权益都会保留。</text>
    <view class="dialog-actions">
     <button class="secondary" :disabled="busy" @tap="confirmVisible=false">取消</button>
     <button class="primary" :loading="busy" :disabled="busy" @tap="doLogout">退出登录</button>
    </view>
   </view>
  </view>
 </view>
</template>
<style scoped>
.settings-page{padding-bottom:calc(24px + env(safe-area-inset-bottom))}
/* 次要动作样式：白底、深色文字、浅灰细边框，与上方卡片同宽同边距 */
.logout-button{
  width:100%;
  height:48px;
  min-height:48px;
  /* 父级 .stack 自带 16px 间距，这里补 8px，视觉上距上方卡片正好 24px */
  margin-top:8px;
  border-radius:16px;
  border:1px solid var(--box-border);
  background:var(--box-surface);
  color:var(--box-ink);
  font-size:16px;
  font-weight:500;
  display:flex;
  align-items:center;
  justify-content:center;
}
.overlay{position:fixed;inset:0;z-index:20;background:rgba(30,32,20,.36);display:flex;align-items:center;justify-content:center;padding:24px}
.dialog{width:100%;max-width:320px;background:var(--box-surface);border-radius:24px;padding:20px;gap:12px}
.dialog-title{font-size:18px;font-weight:600;text-align:center;color:var(--box-ink)}
.dialog-body{font-size:13px;line-height:1.8;color:var(--box-text);text-align:center}
.dialog-actions{display:flex;gap:12px;margin-top:4px}
.dialog-actions .secondary,.dialog-actions .primary{flex:1}
</style>
