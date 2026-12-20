<script setup lang="ts">
import { onLaunch } from '@dcloudio/uni-app'
import { store } from './state/store'
import { APP_LABEL } from './domain/brand'
onLaunch(() => {
    // 真机反馈请带上这一行，用来确认跑的是哪一版
    try { console.log('[app] version', APP_LABEL) } catch (e) {}
    store.initialize()
})
</script>
<style lang="scss">@use './styles/theme.scss';</style>
