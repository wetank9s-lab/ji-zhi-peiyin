<script setup lang="ts">
import {ref,watch,onUnmounted,computed} from 'vue'
import {onLoad,onShow} from '@dcloudio/uni-app'
import BoxIcon from '../../components/BoxIcon.vue'
import {api} from '../../services/api'
import {session} from '../../services/session'
import {store} from '../../state/store'
import {ApiError} from '../../services/errors'
import {PRODUCT_NAME} from '../../domain/brand'
import {validatePhone} from '../../domain/rules.mjs'
const productName=PRODUCT_NAME
const phone=ref(''),code=ref(''),agreed=ref(false),busy=ref(false),error=ref(''),notice=ref(''),invitation=ref(''),redirect=ref('')
// —— 三种状态分开管：图形验证（一次性）/ 短信发送 / 登录 ——
// 图形态：idle(无图) → ready(可填) → passed(本次发送所需校验已过，图保留且锁定) / failed(需重填，图已换新)
type CaptchaState='idle'|'ready'|'passed'|'failed'
const captchaState=ref<CaptchaState>('idle')
const captchaId=ref(''),captchaImage=ref(''),captchaInput=ref(''),captchaLoading=ref(false)
// passed 绑定的手机号：换号后不得沿用
const captchaPhone=ref('')
// 短信态：idle / sending / sent(已发送) / unsure(结果未确认)
type SendState='idle'|'sending'|'sent'|'unsure'
const sendState=ref<SendState>('idle')
const remaining=ref(0)
const smsNotice=ref('')
// 倒计时结束且旧图已核销：下一次点击先领新图，再发短信
const awaitingFreshCaptcha=ref(false)
// 就近提示：captchaHint 只出现在图形区，hint 出现在发送/短信区
const hint=ref(''),hintTone=ref<'info'|'danger'>('info')
const captchaHint=ref(''),captchaHintTone=ref<'info'|'danger'>('info')
// 协议区 2 秒强调 + 就近提示（点不可发送区域时用，不重复堆两处）
const agreeFlash=ref(false)
const agreeWarn=ref('')
let agreeTimer:ReturnType<typeof setTimeout>|null=null
// 焦点只引一次，避免反复弹键盘/滚动
const focusCode=ref(false)
// 用户勾选时看到的版本号；发布新版本后必须重新勾选
const agreedVersions=ref<{terms:number;privacy:number}|null>(null)
const agreeKey=ref(0)
const entering=ref(false)
let timer:ReturnType<typeof setInterval>|null=null
// 倒计时只认一个截止时间：后台被节流、切前后台都用同一个 deadline 重算，不做递减累加
let deadline=0
// 丢弃过期响应：图形码与发送各一条序号
let captchaSeq=0,sendSeq=0
onLoad(query=>{invitation.value=String(query?.invitation||'');const raw=String(query?.redirect||'');redirect.value=raw&&raw.indexOf('%2F')===0?decodeURIComponent(raw):raw})
onShow(async()=>{
  if(!captchaImage.value&&!captchaLoading.value)refreshCaptcha()
  // 从协议页返回时保留已填内容与发送状态，只刷新配置（后台可能刚发布或撤回了协议）
  if(store.state.config)await store.refreshConfig()
  syncAgreement()
  tickCountdown()   // 从后台回来按同一个截止时间重新对表，不重置成整分钟
  if(session.get()&&!entering.value){
    try{await store.refreshUser()}catch{/* 会话失效走正常登录 */}
    if(store.state.user)enter()
  }
})
onUnmounted(()=>{if(timer)clearInterval(timer);if(agreeTimer)clearTimeout(agreeTimer)})
const configReady=computed(()=>!!store.state.config)
const serviceOpen=computed(()=>!!store.state.config?.capabilities?.smsLogin&&!!store.state.config?.legal?.terms&&!!store.state.config?.legal?.privacy)
const phoneOk=computed(()=>validatePhone(phone.value))
const captchaReady=computed(()=>!!captchaId.value&&!!captchaImage.value&&!captchaLoading.value)
const captchaFilled=computed(()=>captchaReady.value&&/^\d{4}$/.test(captchaInput.value))
// 本次发送所需的图形校验已通过（且仍是当前手机号）
const captchaPassed=computed(()=>captchaState.value==='passed'&&captchaPhone.value===phone.value)
// 锁定：图保留、输入框只读、点图不换图
const captchaLocked=computed(()=>captchaPassed.value)
const codeOk=computed(()=>/^\d{6}$/.test(code.value))
const canSend=computed(()=>serviceOpen.value&&phoneOk.value&&captchaFilled.value&&agreed.value&&sendState.value!=='sending'&&remaining.value===0&&!captchaLocked.value&&!awaitingFreshCaptcha.value)
const sendLabel=computed(()=>{
  if(!serviceOpen.value)return '暂不可获取'
  if(sendState.value==='sending')return '发送中…'
  if(remaining.value>0)return remaining.value+' 秒后重发'
  if(awaitingFreshCaptcha.value)return '重新获取'
  if(captchaLocked.value)return '重新获取'
  return '获取验证码'
})
// 图形区辅助文字：通过后就地替换，不额外堆一条
const captchaHelper=computed(()=>{
  if(captchaLocked.value)return '图形验证已通过'
  if(captchaLoading.value)return '正在获取图形验证码…'
  if(!captchaReady.value)return '图形验证码加载失败，点击图片重试'
  return '看不清可点击图片换一张'
})
// 只缺协议时，在协议行就近说明
const agreeHint=computed(()=>serviceOpen.value&&!agreed.value&&phoneOk.value&&captchaFilled.value&&!captchaLocked.value&&!awaitingFreshCaptcha.value&&remaining.value===0&&sendState.value!=='sending')
function currentVersions(){const l=store.state.config?.legal;return l&&l.terms&&l.privacy?{terms:l.terms.version,privacy:l.privacy.version}:null}
function safeTarget(raw:string){const t=String(raw||'');if(!/^\/pages\/[a-z0-9\-_/]+$/i.test(t))return '';if(t.indexOf('/pages/login/index')===0)return '';return t}
function enter(){
  if(entering.value)return
  entering.value=true
  const dest=safeTarget(redirect.value)||'/pages/index/index'
  const stack=getCurrentPages()
  if(stack.length>1)uni.navigateBack({fail:()=>uni.reLaunch({url:dest})})
  else uni.reLaunch({url:dest})
}
function syncAgreement(){
  if(!agreed.value)return
  const now=currentVersions(),was=agreedVersions.value
  if(!now||!was||now.terms!==was.terms||now.privacy!==was.privacy){
    agreed.value=false;agreedVersions.value=null;agreeKey.value++
    notice.value='协议已更新，请重新阅读并同意'
  }
}
function onAgree(e:any){
  const v=!!(e?.detail?.value||[]).includes('agree')
  agreed.value=v
  agreedVersions.value=v?currentVersions():null
  if(v){notice.value='';agreeWarn.value=''}
}
function help(document:'terms'|'privacy'){uni.navigateTo({url:'/pages/help/index?document='+document})}
function flashAgreement(){
  agreeFlash.value=true
  if(agreeTimer)clearTimeout(agreeTimer)
  agreeTimer=setTimeout(()=>{agreeFlash.value=false;agreeWarn.value='';agreeTimer=null},2000)
}
function setHint(text:string,tone:'info'|'danger'='info'){hint.value=text;hintTone.value=tone}
async function refreshCaptcha(reason?:string,tone:'info'|'danger'='info'){
  if(captchaLoading.value)return
  // 换新图意味着要重新走一轮发送流程，上一条"已发送"不再适用
  smsNotice.value=''
  const seq=++captchaSeq
  captchaLoading.value=true
  // 换图期间不允许发送：新图没到之前提交的是旧图的数据
  captchaId.value=''
  try{
    const r=await api.captcha()
    if(seq!==captchaSeq)return
    captchaId.value=r.captchaId;captchaImage.value=r.image;captchaInput.value=''
    captchaState.value='ready';captchaPhone.value=''
    captchaHint.value=reason||'';captchaHintTone.value=tone
  }catch(e){
    if(seq!==captchaSeq)return
    captchaId.value='';captchaImage.value='';captchaState.value='idle'
    captchaHint.value='图形验证码加载失败，请点击图片重试';captchaHintTone.value='danger'
  }finally{
    if(seq===captchaSeq)captchaLoading.value=false
  }
}
function onCaptchaInput(){if(captchaHint.value)captchaHint.value=''}
function onCaptchaTap(){
  if(captchaLocked.value||captchaLoading.value)return
  refreshCaptcha()
}
// 换号：旧号的"图形已通过/已发送"都不能沿用
watch(phone,(nv,ov)=>{
  if(nv===ov)return
  clearCountdown()
  sendState.value='idle';awaitingFreshCaptcha.value=false;smsNotice.value='';code.value=''
  if(captchaState.value==='passed')refreshCaptcha('手机号已修改，已为你更换图形验证码，请重新填写')   // 上一张图已核销，换号后必须重新取图
  else captchaInput.value=''
})
// 点击"获取"区域：先按真实原因解释，再决定要不要发
function onSendTap(){
  if(sendState.value==='sending')return
  hint.value=''
  if(!configReady.value){setHint('正在加载配置，请稍候','info');return}
  if(!serviceOpen.value){setHint('登录暂未开放，请稍后再试','info');return}
  if(remaining.value>0)return   // 倒计时只在按钮上显示，不重复提示
  if(!phoneOk.value){setHint('请先填写正确的手机号','danger');return}
  // 上一张图已核销、倒计时也结束了：先领新图，不清空手机号与协议
  if(awaitingFreshCaptcha.value){
    awaitingFreshCaptcha.value=false
    refreshCaptcha('请填写新的图形验证码，再获取短信')
    return
  }
  if(!captchaReady.value){refreshCaptcha('图形验证码加载失败，已重新获取');return}
  if(!/^\d{4}$/.test(captchaInput.value)){setHint('请填写 4 位图形验证码','danger');return}
  if(!agreed.value){
    agreeWarn.value='请先阅读并同意用户协议和隐私政策'
    flashAgreement()
    return
  }
  send()
}
function tickCountdown(){
  if(!deadline)return
  const left=Math.max(0,Math.ceil((deadline-Date.now())/1000))
  remaining.value=left
  if(left===0){
    deadline=0
    if(timer){clearInterval(timer);timer=null}
    // 归零不换图、不发短信；只把"再发需要新图"标出来
    if(sendState.value==='sent')awaitingFreshCaptcha.value=true
  }
}
function startCountdown(sec:number){
  deadline=Date.now()+Math.max(0,sec|0)*1000
  if(timer){clearInterval(timer);timer=null}
  tickCountdown()
  if(remaining.value>0)timer=setInterval(tickCountdown,500)
}
function clearCountdown(){
  deadline=0;remaining.value=0
  if(timer){clearInterval(timer);timer=null}
}
async function send(){
  if(sendState.value==='sending')return
  // 实际发送守卫：上面的可点性判断在这里再判一次，不能只靠 UI
  if(!serviceOpen.value||!phoneOk.value||!captchaFilled.value||!agreed.value||remaining.value>0||captchaLocked.value)return
  const seq=++sendSeq
  const snapshotPhone=phone.value,snapshotCaptchaId=captchaId.value
  sendState.value='sending';error.value='';smsNotice.value='';hint.value=''
  try{
    const r=await api.sendCode(snapshotPhone,{captchaId:snapshotCaptchaId,captchaCode:captchaInput.value})
    // 旧异步响应（手机号已改 / 又发了一次）：丢弃
    if(seq!==sendSeq||phone.value!==snapshotPhone)return
    // 成功：保留当前图与已填内容并锁定；原辅助提示就地换成"图形验证已通过"
    captchaState.value='passed';captchaPhone.value=snapshotPhone
    sendState.value='sent';awaitingFreshCaptcha.value=false
    smsNotice.value='验证码已发送，请查收'
    startCountdown(r.retryAfter||60)
    if(!focusCode.value){focusCode.value=true;setTimeout(()=>{focusCode.value=false},400)}
  }catch(e:any){
    if(seq!==sendSeq||phone.value!==snapshotPhone)return
    const biz=e instanceof ApiError?e.code:''
    const consumed=!!(e instanceof ApiError&&e.data&&e.data.captchaConsumed)
    if(biz==='CAPTCHA_INVALID'||biz==='CAPTCHA_REQUIRED'){
      // 图形码不对/过期/已用：换图并清空旧输入，手机号与协议状态保留，不启动倒计时
      captchaState.value='failed'
      await refreshCaptcha(biz==='CAPTCHA_REQUIRED'?'请先填写图形验证码':'图形验证码不正确或已过期，请重新填写','danger')
      return
    }
    if(e instanceof ApiError&&e.uncertain){
      // 超时/结果不明：既不认定成功，也不认定用户填错，不自动重发
      sendState.value='unsure'
      if(consumed){
        // 图已核销：一条话同时说明"结果未确认"和"已换图"，不重复两处
        awaitingFreshCaptcha.value=true
        await refreshCaptcha('发送结果暂未确认，请稍后重试；已为你更换图形验证码，请重新填写')
      }else{
        setHint('发送结果暂未确认，请稍后重试','danger')
      }
      return
    }
    // 其他明确失败：照实说明；是否换图只看服务端有没有核销这张图
    sendState.value='idle'
    const msg=e instanceof Error?e.message:'发送失败，请稍后重试'
    if(consumed){
      awaitingFreshCaptcha.value=false
      await refreshCaptcha(msg+'，请重新填写图形验证码','danger')
    }else{
      setHint(msg,'danger')
    }
  }finally{
    if(seq===sendSeq&&sendState.value==='sending')sendState.value='idle'
  }
}
async function login(){
  if(busy.value)return
  hint.value='';error.value='';notice.value=''
  if(session.get()){
    try{await store.refreshUser()}catch{/* 失效则走正常登录 */}
    if(store.state.user){enter();return}
  }
  // 缺什么说什么，不发无效请求
  if(!configReady.value){setHint('正在加载配置，请稍候','info');return}
  if(!serviceOpen.value){error.value='登录暂未开放';return}
  if(!phoneOk.value){setHint('请填写正确的手机号','danger');return}
  if(!code.value){setHint('请填写短信验证码','danger');return}
  if(!codeOk.value){setHint('短信验证码为 6 位数字','danger');return}
  if(!agreed.value||!agreedVersions.value){
    agreeWarn.value='请先阅读并同意用户协议和隐私政策'
    flashAgreement()
    return
  }
  busy.value=true
  try{
    const r=await api.login(phone.value,code.value,invitation.value||undefined,agreedVersions.value)
    session.set(r.token)
    store.state.user=r.user
    enter()
  }catch(e){
    // 失败只展示真实原因，不清空手机号/短信码，也不刷新图形码
    error.value=store.message(e)
  }finally{busy.value=false}
}
</script>
<template>
  <view class="page-body stack login-page">
    <view class="login-mark"><BoxIcon name="audio-lines" :size="32" light/></view>
    <view class="title">手机号登录</view>
    <view v-if="configReady&&!serviceOpen" class="notice" role="status">登录暂未开放</view>

    <!-- 1 手机号 -->
    <view>
      <label class="field-label" for="phone">手机号</label>
      <input id="phone" v-model="phone" class="input" type="number" maxlength="11" placeholder="请输入手机号" :disabled="busy"/>
    </view>

    <!-- 2 图形验证码 -->
    <view>
      <label class="field-label" for="captcha">图形验证</label>
      <view class="row">
        <input id="captcha" v-model="captchaInput" class="input code-input" type="number" maxlength="4" placeholder="右侧 4 位数字" :disabled="captchaLocked||captchaLoading||busy" @input="onCaptchaInput"/>
        <view class="captcha-box" :class="{locked:captchaLocked}" role="button" :aria-label="captchaLocked?'图形验证已通过':'刷新图形验证码'" @tap="onCaptchaTap">
          <image v-if="captchaImage" :src="captchaImage" mode="aspectFit" class="captcha-img"/>
          <text v-else class="hint-sm">{{captchaLoading?'加载中…':'点击刷新'}}</text>
        </view>
      </view>
      <text class="hint" :class="{ok:captchaLocked,danger:!!captchaHint&&captchaHintTone==='danger'}">{{captchaLocked?captchaHelper:(captchaHint||captchaHelper)}}</text>
    </view>

    <!-- 3 协议勾选 -->
    <view class="agree-block" :class="{flash:agreeFlash}">
      <checkbox-group :key="agreeKey" @change="onAgree">
        <label class="agreement">
          <checkbox value="agree" :checked="agreed" color="#24251d"/>
          <view class="agree-text">我已阅读并同意<button class="text-button link" @tap.stop="help('terms')">《用户协议》</button>和<button class="text-button link" @tap.stop="help('privacy')">《隐私政策》</button></view>
        </label>
      </checkbox-group>
      <text v-if="agreeWarn" class="hint danger">{{agreeWarn}}</text>
      <text v-else-if="agreeHint" class="hint">勾选同意后，即可获取验证码</text>
      <text v-if="notice" class="hint warn">{{notice}}</text>
    </view>

    <!-- 4 短信验证码 -->
    <view>
      <label class="field-label" for="code">验证码</label>
      <view class="row">
        <input id="code" v-model="code" class="input code-input" type="number" maxlength="6" placeholder="6 位验证码" :disabled="busy" :focus="focusCode"/>
        <view class="send-wrap" role="button" :aria-disabled="!canSend" :aria-label="sendLabel" @tap="onSendTap">
          <view class="code-button" :class="{off:!canSend,sending:sendState==='sending'}">{{sendLabel}}</view>
        </view>
      </view>
      <text v-if="smsNotice" class="hint sent">{{smsNotice}}</text>
      <text v-if="hint" class="hint" :class="{danger:hintTone==='danger'}">{{hint}}</text>
    </view>

    <!-- 5 登录 -->
    <view v-if="error" class="form-error" role="alert">{{error}}</view>
    <button class="primary" :disabled="busy||!serviceOpen" :loading="busy" @tap="login">{{serviceOpen?'登录'+productName:'暂无法登录'}}</button>
  </view>
</template>
<style scoped>
.login-page{padding-top:40px}
.login-mark{background:var(--box-ink);width:64px;height:64px;border-radius:20px;display:flex;align-items:center;justify-content:center;margin-bottom:8px}
.code-input{flex:1;min-width:0}
/* 发送按钮：容器负责点击，内部只负责外观，避免 disabled 吞掉 tap */
.send-wrap{flex-shrink:0;display:flex}
.code-button{white-space:nowrap;padding:12px 14px;min-height:50px;display:flex;align-items:center;justify-content:center;border-radius:12px;background:var(--box-surface);border:1px solid var(--box-border);font-size:14px;font-weight:600;color:var(--box-ink)}
.code-button.off{background:var(--box-neutral);border-color:transparent;color:var(--box-muted);font-weight:500}
.code-button.sending{opacity:.8}
.captcha-box{width:110px;height:50px;flex-shrink:0;border:1px solid var(--box-border);border-radius:12px;background:var(--box-surface);display:flex;align-items:center;justify-content:center;overflow:hidden}
.captcha-box.locked{border-color:#e3d99a;background:#fffbe6}
.captcha-img{width:100%;height:100%}
/* 辅助文字 13px：可读，但不高调，也不做整块提示卡 */
.hint{display:block;margin-top:8px;font-size:13px;line-height:20px;color:var(--box-text)}
.hint.ok{color:#6b5a12}
.hint.sent{color:var(--box-ink)}
.hint.danger{color:var(--box-danger)}
.hint.warn{color:#8a6d1f}
.hint-sm{font-size:12px;color:var(--box-muted)}
/* 协议区：加大点击区，勾选提示就近显示，强调只持续 2 秒 */
.agree-block{margin-top:-4px;padding:6px 8px;border-radius:12px;transition:background-color .18s ease}
.agree-block.flash{background:#fff6c9}
.agreement{display:flex;gap:8px;align-items:flex-start;font-size:13px;line-height:20px;color:var(--box-text);padding:6px 0}
.agreement checkbox{transform:scale(.85);margin-top:0;flex-shrink:0}
.agree-text{flex:1;min-width:0}
.agreement .text-button{padding:6px 2px;min-height:32px;display:inline;font-size:13px;color:var(--box-ink)}
</style>
