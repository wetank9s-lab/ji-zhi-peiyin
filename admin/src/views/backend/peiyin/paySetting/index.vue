<template>
    <div class="page--settings">
        <div class="page-head">
            <div class="page-title">支付设置</div>
            <div class="page-title-desc">
                小豆支付（易支付协议兼容面）。密钥留空表示保持原值；保存配置不会自动打开购买。
            </div>
        </div>

        <!-- 购买状态总览 -->
        <div class="panel-card">
            <div class="card-title">
                购买状态
                <el-tag :type="status.ready ? 'success' : 'info'" size="small" style="margin-left: 8px">
                    {{ status.ready ? '可以收款' : '未开放购买' }}
                </el-tag>
            </div>
            <el-descriptions :column="4" border size="small">
                <el-descriptions-item label="购买开关">
                    <el-tag :type="status.switch ? 'success' : 'info'" size="small">{{ status.switch ? '已打开' : '已关闭' }}</el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="配置">
                    <el-tag :type="status.configured ? 'success' : 'warning'" size="small">{{ status.configured ? '已齐全' : '不完整' }}</el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="通道实现">
                    <el-tag :type="status.implemented ? 'success' : 'info'" size="small">{{ status.implemented ? '已完成' : '未完成' }}</el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="终端授权">
                    <el-tag :type="status.terminals ? 'success' : 'warning'" size="small">{{ status.terminals ? '已授权' : '无' }}</el-tag>
                </el-descriptions-item>
            </el-descriptions>
            <div v-if="status.reasons && status.reasons.length" class="block-help">
                未就绪原因：{{ status.reasons.join('；') }}
            </div>
            <div class="status-actions">
                <el-button
                    :type="status.switch ? 'danger' : 'success'"
                    :loading="toggling"
                    plain
                    @click="togglePurchase"
                >
                    {{ status.switch ? '关闭购买' : '打开购买' }}
                </el-button>
                <span class="inline-hint">
                    打开前会校验配置、通道实现与终端授权；任何一项不满足都不允许打开。
                </span>
            </div>
        </div>

        <!-- 一、基础配置 -->
        <div class="panel-card">
            <div class="card-title">基础配置</div>
            <el-form :model="form" class="set-form" label-width="130px" @submit.prevent>
                <el-form-item>
                    <template #label>
                        <span class="label-help">
                            配置名称
                            <el-tooltip placement="top" content="仅后台标识用，不对外展示。">
                                <el-icon class="help-icon"><el-icon-QuestionFilled /></el-icon>
                            </el-tooltip>
                        </span>
                    </template>
                    <el-input v-model="form.name" class="field" maxlength="40" placeholder="极致配音会员" />
                </el-form-item>
                <el-form-item>
                    <template #label>
                        <span class="label-help">
                            网关地址
                            <el-tooltip placement="top" content="小豆后台「易支付接口配置」页给的网关地址，只填到域名部分，不要带 submit.php。">
                                <el-icon class="help-icon"><el-icon-QuestionFilled /></el-icon>
                            </el-tooltip>
                        </span>
                    </template>
                    <el-input v-model="form.gateway" class="field" placeholder="https://pay.example.com" />
                </el-form-item>
                <el-form-item>
                    <template #label>
                        <span class="label-help">
                            商家 ID（PID）
                            <el-tooltip placement="top" content="8 位数字。不要把应用 ID（xdop_ 开头）填到这里。">
                                <el-icon class="help-icon"><el-icon-QuestionFilled /></el-icon>
                            </el-tooltip>
                        </span>
                    </template>
                    <el-input v-model="form.pid" class="field" maxlength="20" placeholder="商家 ID，一串纯数字" />
                </el-form-item>
                <el-form-item label="支付通道">
                    <el-checkbox v-model="form.channels.alipay">支付宝</el-checkbox>
                    <el-checkbox v-model="form.channels.wxpay" style="margin-left: 20px">微信支付</el-checkbox>
                    <div class="field-hint">
                        微信仅在「用户在微信内打开收银页」时能直接调起；微信外手机浏览器需要复制链接到微信打开。
                    </div>
                </el-form-item>
                <el-form-item label="可购买终端">
                    <div class="terminal-grid">
                        <el-checkbox v-model="form.terminals.pc">电脑浏览器</el-checkbox>
                        <el-checkbox v-model="form.terminals.mobileOutsideWechat">手机浏览器（微信外）</el-checkbox>
                        <el-checkbox v-model="form.terminals.mobileInsideWechat">手机微信内</el-checkbox>
                        <el-checkbox :model-value="false" disabled>微信小程序（本轮不开放）</el-checkbox>
                    </div>
                </el-form-item>
                <el-form-item>
                    <div class="form-actions">
                        <el-button type="primary" :loading="saving" @click="save">保存配置</el-button>
                        <el-button @click="load">刷新</el-button>
                    </div>
                </el-form-item>
            </el-form>
        </div>

        <!-- 二、签名与验签 -->
        <div class="panel-card">
            <div class="card-title">签名与验签</div>
            <el-alert
                type="info"
                :closable="false"
                show-icon
                title="共享密钥等同于收款凭证：找回后请立刻在小豆后台「重置密钥」，两边同时更换。"
            />
            <el-form :model="form" class="set-form" label-width="130px" style="margin-top: 16px" @submit.prevent>
                <el-form-item label="共享密钥">
                    <el-input
                        v-model="form.secret"
                        class="field"
                        type="password"
                        show-password
                        maxlength="128"
                        :placeholder="config.secretSet ? '已配置，留空保持原值' : '未配置，请从后台整串复制'"
                    />
                    <div class="field-hint">
                        当前状态：
                        <el-tag :type="config.secretSet ? 'success' : 'warning'" size="small">
                            {{ config.secretSet ? '已配置' : '未配置' }}
                        </el-tag>
                        <span v-if="config.secretSavedAt" class="inline-hint">最后保存 {{ config.secretSavedAt }}</span>
                    </div>
                </el-form-item>
                <el-form-item label="签名方式">
                    <span class="static-value">MD5（键名 ASCII 升序、剔除空值、末尾直接拼密钥）</span>
                </el-form-item>
                <el-form-item>
                    <el-button type="warning" plain :loading="rotating" @click="rotateSecret">重置密钥</el-button>
                    <span class="inline-hint">重置会立即改用新密钥，旧值不再保留。</span>
                </el-form-item>
            </el-form>
        </div>

        <!-- 三、通知与接入检查 -->
        <div class="panel-card">
            <div class="card-title">通知与接入检查</div>
            <el-form :model="form" class="set-form" label-width="130px" @submit.prevent>
                <el-form-item label="异步通知地址">
                    <el-input v-model="form.notifyUrl" class="field" :placeholder="autoUrls.notify" />
                    <el-button size="small" style="margin-left: 8px" @click="copyText(form.notifyUrl || autoUrls.notify)">
                        复制
                    </el-button>
                    <div class="field-hint">
                        留空则自动使用 <code>{{ autoUrls.notify }}</code>。必须是 https、公网可达。
                    </div>
                </el-form-item>
                <el-form-item label="回跳地址">
                    <el-input v-model="form.returnBase" class="field" :placeholder="autoUrls.return" />
                    <el-button size="small" style="margin-left: 8px" @click="copyText(form.returnBase || autoUrls.return)">
                        复制
                    </el-button>
                    <div class="field-hint">买家付完点「返回商家」的落地页。回跳不是支付成功。</div>
                </el-form-item>
                <el-form-item label="出口 IP">
                    <span class="static-value">{{ egressIp || '—' }}</span>
                    <div class="field-hint">
                        小豆按**边缘节点观测到的对端地址**判白名单。若开启了来源校验，请把这个出口（含灾备出口）加进门户白名单。
                    </div>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" plain :loading="checking" @click="runCheck">运行接入检查</el-button>
                    <span class="inline-hint">只读探测：不建单、不扣费、不动订单。</span>
                </el-form-item>
            </el-form>

            <div v-if="checkResult" class="check-box">
                <div class="check-head">
                    <el-tag :type="checkResult.ok ? 'success' : 'danger'" size="small">
                        {{ checkResult.ok ? '检查通过' : '检查未通过' }}
                    </el-tag>
                    <span class="inline-hint">{{ checkResult.at }}</span>
                </div>
                <el-table :data="checkResult.steps" size="small" border style="margin-top: 10px">
                    <el-table-column prop="name" label="检查项" width="160" />
                    <el-table-column label="结果" width="90">
                        <template #default="{ row }">
                            <el-tag :type="row.ok ? 'success' : 'danger'" size="small">{{ row.ok ? '通过' : '未通过' }}</el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column prop="note" label="说明" />
                </el-table>
                <el-alert
                    v-if="checkResult.summary"
                    :type="checkResult.ok ? 'warning' : 'error'"
                    :closable="false"
                    show-icon
                    :title="checkResult.summary"
                    style="margin-top: 12px"
                />
            </div>
        </div>

        <!-- 四、通道能力（如实展示，不假装有） -->
        <div class="panel-card">
            <div class="card-title">通道能力</div>
            <el-descriptions :column="3" border size="small">
                <el-descriptions-item label="建单">已实现</el-descriptions-item>
                <el-descriptions-item label="查单">已实现</el-descriptions-item>
                <el-descriptions-item label="异步通知验签">已实现</el-descriptions-item>
                <el-descriptions-item label="关单">
                    <el-tag type="info" size="small">协议不支持</el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="退款">
                    <el-tag type="info" size="small">协议不支持</el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="逐单费用投影">
                    <el-tag type="info" size="small">协议不支持</el-tag>
                </el-descriptions-item>
            </el-descriptions>
            <div class="block-help">
                易支付兼容面没有关单与退款接口：订单到期只能本地关、渠道侧靠查单确认；退款请到小豆商家后台操作。
                服务费固定由卖家承担（SELLER），买家支付金额即订单金额，不加价。
            </div>
        </div>

        <!-- 五、配置版本记录 -->
        <div class="panel-card">
            <div class="card-title">配置版本记录</div>
            <el-table :data="versions" size="small" border>
                <el-table-column prop="version" label="版本" width="70" />
                <el-table-column prop="pid" label="商家 ID" width="110" />
                <el-table-column prop="gateway" label="网关" min-width="200" show-overflow-tooltip />
                <el-table-column label="密钥" width="90">
                    <template #default="{ row }">
                        <el-tag :type="row.secretChanged ? 'warning' : 'info'" size="small">
                            {{ row.secretChanged ? '已更换' : row.secretSet ? '未变' : '无' }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="通道" width="120">
                    <template #default="{ row }">{{ Object.keys(row.channels || {}).join(',') || '—' }}</template>
                </el-table-column>
                <el-table-column label="购买" width="70">
                    <template #default="{ row }">{{ row.purchase ? '开' : '关' }}</template>
                </el-table-column>
                <el-table-column prop="createdAt" label="时间" width="170" />
            </el-table>
        </div>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const saving = ref(false)
const toggling = ref(false)
const rotating = ref(false)
const checking = ref(false)

const config = reactive<any>({ secretSet: false, secretSavedAt: '', secretMask: '' })
const status = reactive<any>({ switch: false, configured: false, implemented: false, terminals: false, ready: false, reasons: [] })
const autoUrls = reactive({ notify: '', return: '' })
const versions = ref<any[]>([])
const checkResult = ref<any>(null)
const egressIp = ref('')

const form = reactive({
    name: '',
    gateway: '',
    pid: '',
    secret: '',
    notifyUrl: '',
    returnBase: '',
    channels: { alipay: true, wxpay: true },
    terminals: { pc: true, mobileOutsideWechat: true, mobileInsideWechat: true },
})

const load = async () => {
    const res: any = await get('/admin/peiyin.PaySetting/index')
    const d = res.data || {}
    const c = d.config || {}

    Object.assign(config, {
        secretSet: !!c.secretSet,
        secretSavedAt: c.secretSavedAt || '',
        secretMask: c.secretMask || '',
    })
    Object.assign(status, d.status || {})

    form.name = c.name || ''
    form.gateway = c.gateway || ''
    form.pid = c.pid || ''
    form.secret = ''
    form.notifyUrl = c.notifyUrl || ''
    form.returnBase = c.returnBase || ''
    form.channels = { alipay: !!(c.channels && c.channels.alipay), wxpay: !!(c.channels && c.channels.wxpay) }
    form.terminals = {
        pc: !!(c.terminals && c.terminals.pc),
        mobileOutsideWechat: !!(c.terminals && c.terminals.mobileOutsideWechat),
        mobileInsideWechat: !!(c.terminals && c.terminals.mobileInsideWechat),
    }

    Object.assign(autoUrls, d.autoUrls || { notify: '', return: '' })
    versions.value = d.versions || []
    egressIp.value = d.egressIp || ''

    const lc = c.lastCheck
    if (lc && lc.at) checkResult.value = lc
}

const save = async () => {
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.PaySetting/save', {
            name: form.name,
            gateway: form.gateway,
            pid: form.pid,
            secret: form.secret,
            notifyUrl: form.notifyUrl,
            returnBase: form.returnBase,
            channels: {
                alipay: form.channels.alipay ? 1 : 0,
                wxpay: form.channels.wxpay ? 1 : 0,
            },
            terminals: {
                pc: form.terminals.pc ? 1 : 0,
                mobileOutsideWechat: form.terminals.mobileOutsideWechat ? 1 : 0,
                mobileInsideWechat: form.terminals.mobileInsideWechat ? 1 : 0,
            },
        })
        ElMessage.success(res?.msg || '已保存')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

const togglePurchase = async () => {
    const turningOn = !status.switch
    if (turningOn) {
        try {
            await ElMessageBox.confirm(
                '打开后买家将可以真实付款。请确认：配置已齐全、通道已在小豆侧放行、你已准备好接受真实收款。',
                '打开购买',
                { type: 'warning', confirmButtonText: '确认打开', cancelButtonText: '取消' }
            )
        } catch {
            return
        }
    }
    toggling.value = true
    try {
        const res: any = await post('/admin/peiyin.PaySetting/purchase', { enabled: turningOn ? 1 : 0 })
        ElMessage.success(res?.msg || '已更新')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    } finally {
        toggling.value = false
    }
}

const rotateSecret = async () => {
    let val = ''
    try {
        const r: any = await ElMessageBox.prompt(
            '请先在小豆后台完成「重置密钥」，再把新密钥粘贴到这里。旧密钥会立即失效。',
            '重置共享密钥',
            {
                inputPlaceholder: '粘贴新的共享密钥',
                inputType: 'password',
                inputValidator: (v: string) => (v && v.trim().length >= 16 ? true : '密钥长度不足'),
            }
        )
        val = (r?.value || '').trim()
    } catch {
        return
    }
    rotating.value = true
    try {
        const res: any = await post('/admin/peiyin.PaySetting/rotateSecret', { secret: val })
        ElMessage.success(res?.msg || '密钥已更新')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '重置失败')
    } finally {
        rotating.value = false
    }
}

const runCheck = async () => {
    checking.value = true
    try {
        const res: any = await post('/admin/peiyin.PaySetting/check', {})
        checkResult.value = res.data || null
        ElMessage.success(res?.msg || '检查完成')
    } catch (e: any) {
        ElMessage.error(e?.message || '检查失败')
    } finally {
        checking.value = false
    }
}

const copyText = async (text: string) => {
    try {
        await navigator.clipboard.writeText(text)
        ElMessage.success('已复制')
    } catch {
        ElMessage.warning('复制失败，请手动选择复制')
    }
}

onMounted(load)
</script>

<style scoped>
.field-hint {
    margin-top: 4px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
    line-height: 20px;
}
.inline-hint {
    margin-left: 8px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
}
.label-help {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.help-icon {
    color: var(--el-text-color-secondary);
    cursor: help;
}
.static-value {
    color: var(--el-text-color-regular);
    font-size: 14px;
}
.block-help {
    margin-top: 10px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
    line-height: 22px;
}
.status-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 16px;
}
.terminal-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 24px;
}
.form-actions {
    display: flex;
    gap: 12px;
}
.check-box {
    margin-top: 16px;
    padding: 14px;
    border-radius: 8px;
    background: var(--el-fill-color-lighter);
}
.check-head {
    display: flex;
    align-items: center;
    gap: 10px;
}
code {
    background: var(--el-fill-color);
    padding: 1px 6px;
    border-radius: 4px;
    font-size: 12px;
}
</style>
