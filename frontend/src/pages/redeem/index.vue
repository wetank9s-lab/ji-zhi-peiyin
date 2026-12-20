<script setup lang="ts">
import {ref} from 'vue'
import {store} from '../../state/store'
import {api} from '../../services/api'
import BoxIcon from '../../components/BoxIcon.vue'
function start(){uni.reLaunch({url:'/pages/index/index'})}
const code=ref(''),error=ref(''),busy=ref(false),done=ref(false)
async function redeem(){if(busy.value)return;if(!store.requireLogin())return;error.value='';if(!code.value.trim()){error.value='请输入兑换码';return}busy.value=true;try{store.state.user=await api.redeem(code.value.trim());done.value=true}catch(e){error.value=store.message(e)}finally{busy.value=false}}
</script>
<template><view class="page-body stack"><view class="state-icon"><BoxIcon name="scan-line" :size="30"/></view><view class="title">兑换会员</view><text class="description">兑换成功后，权益立即生效并开始计时。</text><template v-if="!done"><label for="redeem" class="field-label">兑换码</label><input id="redeem" v-model="code" class="input" maxlength="64" placeholder="输入你的兑换码" :disabled="busy"/><view v-if="error" class="form-error" role="alert">{{error}}</view><button class="primary" :disabled="busy" :loading="busy" @tap="redeem">确认兑换</button></template><view v-else class="panel stack" role="status"><view class="row"><text class="heading">兑换成功</text><BoxIcon name="check"/></view><text class="description">权益已加入账号，可用字符 {{store.state.user?.remainingCharacters.toLocaleString()}}。</text><button class="primary" @tap="start">开始配音</button></view></view></template>
