<script setup lang="ts">
import {computed,ref} from 'vue'
import {onLoad} from '@dcloudio/uni-app'
import {store} from '../../state/store'
import PageState from '../../components/PageState.vue'
const document=ref('')
onLoad(query=>{document.value=String(query?.document||'')})
const supportEmail=computed(()=>store.state.config?.support?.email||'')
const documentTitle=computed(()=>document.value==='terms'?'用户协议':'隐私政策')
const documentDoc=computed(()=>document.value==='terms'?store.state.config?.legal?.terms:store.state.config?.legal?.privacy)
const documentContent=computed(()=>documentDoc.value?.content||'')
const documentMeta=computed(()=>{const d=documentDoc.value;if(!d)return '';const day=d.publishedAt?new Date(d.publishedAt):null;const text=day&&!isNaN(day.getTime())?`${day.getFullYear()}年${String(day.getMonth()+1).padStart(2,'0')}月${String(day.getDate()).padStart(2,'0')}日`:'';return `版本 v${d.version}${text?' · 发布于 '+text:''}`})
</script>
<template>
 <view class="page-body stack">
  <template v-if="document==='terms'||document==='privacy'">
   <view class="title">{{documentTitle}}</view>
   <text v-if="documentContent" class="fine legal-meta">{{documentMeta}}</text>
   <text v-if="documentContent" class="description legal-content">{{documentContent}}</text>
   <PageState v-else empty title="内容暂不可用" description="请稍后重试。"/>
  </template>
  <template v-else>
  <view class="title">帮助中心</view>
  <view class="panel stack"><text class="heading">如何生成配音？</text><text class="description">输入或粘贴文案，选择音色，按需调整语速、音量和音调，点击“生成配音”。</text></view>
  <view class="panel stack"><text class="heading">字符如何扣除？</text><text class="description">提交时预占额度，生成成功后扣除；系统失败自动返还。主动重新生成会再次消耗额度，播放和下载不重复扣量。文字、标点、空格和换行均计入字符数。</text></view>
  <view class="panel stack"><text class="heading">会员额度如何使用？</text><text class="description">体验与正式会员的音色和功能权限相同。体验权益自发放起计时；正式会员按月发放额度，当期未用额度到期清零。不同来源的额度独立记录，优先消耗符合条件且最早到期的额度。</text></view>
  <view class="panel stack"><text class="heading">作品能保存多久？</text><text class="description">作品自生成成功起保存 {{store.state.config?.retentionDays||30}} 天。会员到期后，保存期内仍可下载。请及时保存需要长期使用的作品。</text></view>
  <view class="panel stack"><text class="heading">使用与售后</text><text class="description">请确保文案具有合法使用权，并在发布前试听核对。系统失败自动返还额度；其他售后按适用法律、支付渠道规则和服务协议处理。</text></view>
  <view class="panel stack"><text class="heading">账号安全</text><text class="description">手机号用于登录与账号绑定。请勿向他人泄露验证码，使用公共设备后请退出账号。</text></view>
  <view class="panel stack"><text class="heading">联系我们</text><text class="description">客服邮箱 {{supportEmail || '暂未提供'}}。关于账号、权益与协议的问题都可以通过这个邮箱联系。</text></view>
  </template>
 </view>
</template>
<style scoped>.legal-content{white-space:pre-wrap;overflow-wrap:anywhere}.legal-meta{display:block;margin-bottom:8px}</style>
