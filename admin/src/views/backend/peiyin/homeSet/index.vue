<template>
    <div class="page--settings">
        <div class="page-head">
            <div class="page-title">首页设置</div>
            <div class="page-title-desc">保存后前台刷新即可生效；活动条价格来自「用户与会员 → 会员活动」，与会员页、报价接口同一来源。</div>
        </div>

        <!-- 主视觉 -->
        <div class="panel-card">
            <div class="card-title">主视觉</div>
            <el-form :model="form" class="set-form" label-width="110px" @submit.prevent>
                <el-form-item label="显示主视觉">
                    <el-switch v-model="form.heroEnabled" />
                </el-form-item>
                <el-form-item label="显示小标题">
                    <el-switch v-model="form.heroKickerEnabled" />
                    <span class="fine">关闭后前台不显示，也不会补默认文案</span>
                </el-form-item>
                <el-form-item label="小标题">
                    <el-input v-model="form.heroKicker" class="field" maxlength="30" placeholder="选填" :disabled="!form.heroKickerEnabled" />
                </el-form-item>
                <el-form-item label="主标题">
                    <el-input
                        v-model="form.heroTitlePlain"
                        class="field"
                        type="textarea"
                        :rows="2"
                        maxlength="120"
                        placeholder="把文字，变成"
                    />
                    <div class="block-help">标题的前半段普通文字，换行即分多行显示。</div>
                </el-form-item>
                <el-form-item label="高亮文本">
                    <el-input
                        v-model="form.heroHighlight"
                        class="field"
                        maxlength="30"
                        placeholder="好声音。"
                    />
                    <div class="block-help">加黄色底纹的部分。留空则只显示普通文字，不加高亮装饰。</div>
                </el-form-item>
                <el-form-item label="副标题">
                    <el-input v-model="form.heroSubtitle" class="field" maxlength="60" placeholder="输入文案，选择音色，一键生成配音。" />
                </el-form-item>
                <el-form-item label="显示辅助说明">
                    <el-switch v-model="form.heroAsideEnabled" />
                    <span class="fine">主视觉右侧的盾牌说明，关闭后前台不留空白</span>
                </el-form-item>
                <el-form-item label="辅助说明">
                    <el-input
                        v-model="form.heroAside"
                        class="field"
                        maxlength="60"
                        placeholder="文字安心保留，表达从容开始"
                        :disabled="!form.heroAsideEnabled"
                    />
                </el-form-item>
                <el-form-item label="标题预览">
                    <div class="hero-preview">
                        <span class="hp-plain">{{ form.heroTitlePlain || '把文字，变成' }}</span>
                        <span v-if="form.heroHighlight" class="hp-hl">{{ form.heroHighlight }}</span>
                    </div>
                </el-form-item>
            </el-form>
        </div>

        <!-- 首页形象 -->
        <div class="panel-card">
            <div class="card-title">首页形象</div>
            <el-form :model="form" class="set-form" label-width="110px" @submit.prevent>
                <el-form-item label="显示形象图">
                    <el-switch v-model="form.imageEnabled" />
                </el-form-item>
                <el-form-item label="形象图">
                    <div class="media-box" v-if="form.imageUrl">
                        <img :src="form.imageUrl" class="bear-img" alt="首页形象预览" />
                    </div>
                    <div class="media-actions">
                        <el-upload
                            :action="uploadUrl"
                            :headers="uploadHeaders"
                            :show-file-list="false"
                            accept="image/png,image/webp"
                            :before-upload="beforeImage"
                            :on-success="onUploaded"
                            :on-error="onUploadError"
                        >
                            <el-button size="small">{{ form.imageUrl ? '替换图片' : '上传图片' }}</el-button>
                        </el-upload>
                        <el-button v-if="form.imageUrl" size="small" link @click="form.imageUrl = ''">移除</el-button>
                    </div>
                    <span class="fine">建议 PNG 透明背景，≤ 2MB；移除后前台不显示形象图，布局保持不变</span>
                </el-form-item>
            </el-form>
        </div>

        <!-- 活动条 -->
        <div class="panel-card">
            <div class="card-title">活动条</div>
            <el-form :model="form" class="set-form" label-width="110px" @submit.prevent>
                <el-form-item label="显示活动条">
                    <el-switch v-model="form.promoEnabled" />
                </el-form-item>
                <el-form-item label="左侧文案">
                    <el-input v-model="form.promoLabel" class="field" maxlength="30" placeholder="如：新用户首购 5 折" />
                </el-form-item>
                <el-form-item label="右侧入口">
                    <el-input v-model="form.promoCta" class="field" maxlength="30" placeholder="月会员 ¥{price} ›" />
                    <div class="block-help">{price} 会替换成实际首购价。</div>
                </el-form-item>
                <el-form-item label="关联套餐">
                    <el-select v-model="form.promoPlanId" class="field" placeholder="选择套餐">
                        <el-option
                            v-for="p in plans"
                            :key="p.id"
                            :label="`${p.name}（${(p.priceFen / 100).toFixed(2)} 元${p.status === 1 ? '' : '，未上架'}）`"
                            :value="p.id"
                        />
                    </el-select>
                </el-form-item>
                <el-form-item label="跳转目标">
                    <el-select v-model="form.promoTarget" class="field">
                        <el-option v-for="t in targets" :key="t.value" :label="t.label" :value="t.value" />
                    </el-select>
                </el-form-item>
                <el-form-item label="当前实际展示">
                    <span class="preview-line">{{ promoPreview }}</span>
                </el-form-item>
            </el-form>
        </div>

        <!-- 运营广告位（V5.2） -->
        <div class="panel-card">
            <div class="card-title">运营广告位</div>
            <div class="card-desc">
                四个位置各自独立：开关、素材、投放时间、跳转互不影响。保存后前台刷新即生效；关闭或到期的位置不会下发到前台，等于不存在。
            </div>
            <div v-for="p in positionList" :key="p.key" class="pos-block">
                <div class="pos-head">
                    <div class="pos-name">
                        {{ p.label }}
                        <!-- 首购位标题原来写死「（预留，默认关闭）」，但线上已经有真实首购活动时
                             这块是可以启用的，写死会让运营以为它永远不生效、不敢开。
                             改成跟真实资格走：有活动就是「可用」，没活动才提示确认。 -->
                        <span v-if="p.key === 'pc_first_purchase_discount'" class="pos-state"
                              :class="firstPurchase.available ? 'ok' : 'warn'">
                            {{ firstPurchase.available ? '（线上有可用首购优惠）' : '（线上暂无可用首购优惠）' }}
                        </span>
                        <span class="pos-key">{{ p.key }}</span>
                    </div>
                    <div class="pos-badges">
                        <span class="badge" :class="p.active ? 'ok' : 'off'">{{ p.active ? '前台展示中' : '前台不展示' }}</span>
                        <span class="badge plain">{{ p.device === 'pc' ? 'PC' : 'H5' }} · {{ p.scene === 'guest' ? '游客' : '登录后' }}</span>
                    </div>
                </div>

                <!-- 首购位：先看真实业务资格，再决定是否启用 -->
                <div v-if="p.key === 'pc_first_purchase_discount'" class="fp-facts">
                    <template v-if="firstPurchase.available">
                        <div class="fp-row">
                            <span class="fp-label">当前活动</span>
                            <span class="fp-value">{{ firstPurchase.name }}（{{ firstPurchase.discountLabel }}）</span>
                        </div>
                        <div class="fp-row">
                            <span class="fp-label">覆盖套餐</span>
                            <span class="fp-value">{{ firstPurchase.planNames.join('、') }}</span>
                        </div>
                        <div class="fp-row">
                            <span class="fp-label">示例到手价</span>
                            <span class="fp-value">
                                {{ firstPurchase.samplePlan }}
                                <s class="fp-orig">¥{{ firstPurchase.sampleOriginal }}</s>
                                <b class="fp-now">¥{{ firstPurchase.samplePrice }}</b>
                            </span>
                        </div>
                        <div class="fp-row">
                            <span class="fp-label">结束时间</span>
                            <span class="fp-value">{{ firstPurchase.endsAt || '未设置（手动结束）' }}</span>
                        </div>
                        <div class="fp-tip ok">
                            线上确有可用的首购优惠。启用后仅对「未付费的游客与未付费用户」展示；已付费会员不会看到这条承诺。
                        </div>
                    </template>
                    <template v-else>
                        <div class="fp-tip warn">
                            当前没有生效中的首购优惠（{{ firstPurchase.phaseLabel }}）。此时即使打开开关，前端也不会展示——
                            不会出现「写了 5 折却拿不到」的情况。请先到「用户与会员 → 会员活动」配置首购活动。
                        </div>
                    </template>
                </div>

                <el-form :model="p" class="set-form" label-width="110px" @submit.prevent>
                    <el-form-item label="启用">
                        <el-switch v-model="p.enabled" />
                        <span class="fine">默认关闭；开启且素材与投放时间都满足时才展示</span>
                    </el-form-item>
                    <el-form-item label="素材图">
                        <div class="media-box wide" v-if="p.image">
                            <img :src="p.image" class="pos-img" alt="广告位预览" />
                        </div>
                        <div class="media-actions">
                            <el-upload
                                :action="uploadUrl"
                                :headers="uploadHeaders"
                                :show-file-list="false"
                                accept="image/png,image/jpeg,image/webp"
                                :before-upload="beforeBanner"
                                :on-success="(res: any) => onBannerUploaded(res, p)"
                                :on-error="onUploadError"
                            >
                                <el-button size="small">{{ p.image ? '替换图片' : '上传图片' }}</el-button>
                            </el-upload>
                            <el-button v-if="p.image" size="small" link @click="p.image = ''">移除</el-button>
                        </div>
                        <span class="fine">
                            {{ p.key === 'pc_guest_newcomer' ? 'PC 短横幅，建议 1200×170（约 7:1），页面按约 140px 可视高度裁切显示'
                                : p.key === 'h5_guest_newcomer' ? 'H5 竖版，建议 900×1270（约 1:1.41）'
                                : p.key === 'pc_first_purchase_discount' ? '选填；首购位以文字折扣为主，图片可留空'
                                : 'PC 顶部常规横幅，建议 1200×170' }}
                            ，≤ 2MB，PNG/JPG/WebP
                        </span>
                    </el-form-item>
                    <el-form-item label="投放开始">
                        <el-date-picker
                            v-model="p.effectiveFrom"
                            type="datetime"
                            value-format="YYYY-MM-DD HH:mm:ss"
                            placeholder="留空 = 立即生效"
                            class="field"
                        />
                    </el-form-item>
                    <el-form-item label="投放结束">
                        <el-date-picker
                            v-model="p.effectiveTo"
                            type="datetime"
                            value-format="YYYY-MM-DD HH:mm:ss"
                            placeholder="留空 = 不自动结束"
                            class="field"
                        />
                    </el-form-item>
                    <el-form-item label="跳转目标">
                        <el-select v-model="p.clickTarget" class="field">
                            <el-option v-for="t in targets" :key="t.value" :label="t.label" :value="t.value" />
                        </el-select>
                    </el-form-item>
                    <el-form-item>
                        <div class="form-actions">
                            <el-button type="primary" :loading="posSaving === p.key" @click="savePosition(p)">
                                保存此位置
                            </el-button>
                            <span class="fine" v-if="p.updatedAt">上次更新 {{ p.updatedAt }}</span>
                        </div>
                    </el-form-item>
                </el-form>
            </div>
        </div>

        <!-- H5 登录态编辑器黑栏（V5.3：已改为「会员信息栏」，横向单行） -->
        <div class="panel-card">
            <div class="card-title">H5 编辑器顶部信息栏</div>
            <div class="card-desc">
                只对已登录用户的 H5 配音编辑器生效：黑色信息栏在上、白色文案输入区在下，
                两者是<strong>同一个连续卡片</strong>（无间隙，黑栏只有顶部圆角）。
                横向单行、垂直居中：左侧是会员权益信息，右侧是真实价格 / 查看权益入口。
                游客走营销页不显示；PC 端不显示（顶部已有面包屑与广告位）。
            </div>
            <el-form :model="form" class="set-form" label-width="110px" @submit.prevent>
                <el-form-item label="显示信息栏">
                    <el-switch v-model="form.editorBannerEnabled" />
                    <span class="fine">默认关闭；关闭后编辑器顶部直接是文案卡，不留空白</span>
                </el-form-item>
                <el-form-item label="左侧文案">
                    <el-input v-model="form.editorBannerTitle" class="field" maxlength="20" placeholder="留空则显示真实会员身份" :disabled="!form.editorBannerEnabled" />
                    <div class="block-help">
                        留空时自动回落到真实会员状态（如「月度会员生效中」）与本活动条文案，
                        <strong>不会</strong>给所有登录用户硬编码「免费体验」这类承诺。
                    </div>
                </el-form-item>
                <el-form-item label="说明（旧字段）">
                    <el-input v-model="form.editorBannerDesc" class="field" maxlength="40" disabled />
                    <div class="block-help">
                        V5.3 起信息栏改为<strong>横向单行</strong>（左权益 / 右价格），
                        高度 42–48px，放不下第二行文案，因此这一行<strong>不再展示</strong>。
                        字段本身保留读写在库中，不会被清空——历史配置与旧接口调用保持兼容。
                    </div>
                </el-form-item>
                <el-form-item label="右侧价格">
                    <span class="fine" style="line-height: 1.7">
                        固定取自会员活动条（下方「会员活动条」配置）中的真实到手价与有效期，
                        <strong>不在此处单独配置</strong>，避免页面价格与结算金额不一致。
                    </span>
                </el-form-item>
                <el-form-item label="背景色">
                    <el-color-picker v-model="form.editorBannerBg" />
                    <el-input v-model="form.editorBannerBg" class="field narrow" maxlength="7" placeholder="#1e1f23" :disabled="!form.editorBannerEnabled" />
                    <div class="block-help">只接受 #rgb 或 #rrggbb，填错会自动回落到默认深色 #1e1f23。</div>
                </el-form-item>
                <el-form-item label="效果预览">
                    <div class="eh-wrap">
                        <div class="eh-bar" :style="{background: form.editorBannerEnabled ? (form.editorBannerBg || '#1e1f23') : '#f2f3f5'}">
                            <template v-if="form.editorBannerEnabled">
                                <span class="ehb-main">
                                    <span class="ehb-dot" aria-hidden="true"></span>
                                    <span class="ehb-title">{{ form.editorBannerTitle || '月度会员生效中' }}</span>
                                </span>
                                <span class="ehb-entry">
                                    <span class="ehb-price">{{ form.promoCta || '月会员 ¥19.5 ›' }}</span>
                                </span>
                            </template>
                            <span v-else class="ehp-off">未启用</span>
                        </div>
                        <div class="eh-card" :class="{ 'is-off': !form.editorBannerEnabled }">
                            <div class="ehc-title">配音文案</div>
                            <div class="ehc-line"></div>
                            <div class="ehc-line short"></div>
                        </div>
                    </div>
                    <div class="block-help">
                        这是信息栏与文案卡的<strong>连体</strong>预览：黑栏只有顶部圆角，
                        白卡承担底部圆角，中间无间隙。
                    </div>
                </el-form-item>
                <el-form-item>
                    <div class="form-actions">
                        <el-button type="primary" :loading="saving" @click="save">保存</el-button>
                    </div>
                </el-form-item>
            </el-form>
        </div>

        <!-- 输入区 -->
        <div class="panel-card">
            <div class="card-title">输入区域</div>
            <el-form :model="form" class="set-form" label-width="110px" @submit.prevent>
                <el-form-item label="输入提示">
                    <el-input v-model="form.inputPlaceholder" class="field" maxlength="60" placeholder="输入框里的灰字提示" />
                </el-form-item>
                <el-form-item label="试试示例">
                    <el-switch v-model="form.sampleEnabled" />
                    <span class="fine">开启后提供一键填入示例</span>
                </el-form-item>
                <el-form-item label="示例正文">
                    <el-input v-model="form.sampleText" class="field" type="textarea" :rows="2" maxlength="120" />
                </el-form-item>
                <el-form-item>
                    <div class="form-actions">
                        <el-button type="primary" :loading="saving" @click="save">保存</el-button>
                        <el-button :loading="loading" @click="load">还原</el-button>
                    </div>
                </el-form-item>
            </el-form>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'
import { useAdminInfo } from '/@/stores/adminInfo'
import { adminUploadUrl } from '/@/api/common'
import { toStoragePath } from '/@/utils/media'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const adminInfo = useAdminInfo()
const uploadUrl = adminUploadUrl
const uploadHeaders = computed(() => ({ batoken: adminInfo.token }))

const loading = ref(false)
const saving = ref(false)
const posSaving = ref('')
const plans = ref<any[]>([])
const targets = ref<any[]>([])
const promoPreview = ref('—')

/** 广告位：按「位置键」组织，每个位置一条独立表单 */
const positionList = ref<any[]>([])
const firstPurchase = reactive<any>({
    available: false,
    name: '',
    discountLabel: '',
    planNames: [] as string[],
    endsAt: '',
    phaseLabel: '',
    samplePlan: '',
    sampleOriginal: '',
    samplePrice: '',
})

const POSITION_ORDER = [
    'pc_guest_newcomer',
    'h5_guest_newcomer',
    'pc_logged_title_banner',
    'pc_first_purchase_discount',
]

/** 把接口返回的 positions（对象）转成有序数组，缺的补空壳，保证四个位置永远都在 */
const fillPositions = (raw: any) => {
    const src = raw && typeof raw === 'object' ? raw : {}
    const list: any[] = []
    POSITION_ORDER.forEach((key) => {
        const p = src[key] || {}
        list.push({
            key,
            label: p.label || key,
            device: p.device || (key.startsWith('h5') ? 'h5' : 'pc'),
            scene: p.scene || (key === 'pc_logged_title_banner' ? 'logged' : 'guest'),
            slot: p.slot || 'top',
            enabled: !!p.enabled,
            image: p.image || '',
            clickTarget: p.clickTarget || 'member',
            effectiveFrom: p.effectiveFrom || '',
            effectiveTo: p.effectiveTo || '',
            updatedAt: p.updatedAt || '',
            active: !!p.active,
        })
    })
    positionList.value = list
}

const fillFirstPurchase = (d: any) => {
    const f = d || {}
    firstPurchase.available = !!f.available
    firstPurchase.name = f.name || ''
    firstPurchase.discountLabel = f.discountLabel || ''
    firstPurchase.planNames = Array.isArray(f.planNames) ? f.planNames : []
    firstPurchase.endsAt = f.endsAt || ''
    firstPurchase.phaseLabel = f.phaseLabel || ''
    firstPurchase.samplePlan = f.samplePlan || ''
    firstPurchase.sampleOriginal = f.sampleOriginal || ''
    firstPurchase.samplePrice = f.samplePrice || ''
}

const form = reactive({
    heroEnabled: true,
    heroKickerEnabled: true,
    heroKicker: '',
    heroTitle: '',
    heroTitlePlain: '',
    heroHighlight: '',
    heroSubtitle: '',
    heroAsideEnabled: true,
    heroAside: '',
    imageEnabled: true,
    imageUrl: '',
    promoEnabled: true,
    promoLabel: '',
    promoCta: '',
    promoPlanId: 0,
    promoTarget: 'member',
    inputPlaceholder: '',
    sampleEnabled: true,
    sampleText: '',
    editorBannerEnabled: false,
    editorBannerTitle: '开始创作配音',
    editorBannerDesc: '输入文案，选择音色，一键生成。',
    editorBannerBg: '#1e1f23',
})

const fill = (d: any) => {
    form.heroEnabled = !!d.heroEnabled
    form.heroKickerEnabled = !!d.heroKickerEnabled
    form.heroKicker = d.heroKicker || ''
    form.heroTitle = d.heroTitle || ''
    form.heroTitlePlain = d.heroTitlePlain || ''
    form.heroHighlight = d.heroHighlight || ''
    form.heroSubtitle = d.heroSubtitle || ''
    form.heroAsideEnabled = !!d.heroAsideEnabled
    form.heroAside = d.heroAside || ''
    form.imageEnabled = !!d.imageEnabled
    form.imageUrl = d.imageUrl || ''
    form.promoEnabled = !!d.promoEnabled
    form.promoLabel = d.promoLabel || ''
    form.promoCta = d.promoCta || ''
    form.promoPlanId = Number(d.promoPlanId) || 0
    form.promoTarget = d.promoTarget || 'member'
    form.inputPlaceholder = d.inputPlaceholder || ''
    form.sampleEnabled = !!d.sampleEnabled
    form.sampleText = d.sampleText || ''
    form.editorBannerEnabled = !!d.editorBannerEnabled
    form.editorBannerTitle = d.editorBannerTitle || '开始创作配音'
    form.editorBannerDesc = d.editorBannerDesc || '输入文案，选择音色，一键生成。'
    form.editorBannerBg = d.editorBannerBg || '#1e1f23'
    plans.value = d.plans || []
    targets.value = d.targets || []
    fillPositions(d.positions)
    fillFirstPurchase(d.firstPurchase)
}

const loadPreview = async () => {
    try {
        const res: any = await get('/admin/peiyin.HomeSet/preview')
        const p = res.data?.promo
        promoPreview.value = p ? `${res.data?.hero?.kicker ? '' : ''}${p.label} ｜ ${p.cta}` : '活动条当前不展示'
    } catch {
        promoPreview.value = '—'
    }
}

const load = async () => {
    loading.value = true
    try {
        const res: any = await get('/admin/peiyin.HomeSet/index')
        fill(res.data || {})
        await loadPreview()
    } catch (e: any) {
        ElMessage.error(e?.message || '读取失败')
    } finally {
        loading.value = false
    }
}

const beforeImage = (file: any) => {
    const ok = ['image/png', 'image/webp'].includes(file.type)
    if (!ok) {
        ElMessage.error('只支持 PNG / WebP')
        return false
    }
    if (file.size > 2 * 1024 * 1024) {
        ElMessage.error('图片请小于 2MB')
        return false
    }
    return true
}

const onUploadError = () => ElMessage.error('上传失败，请重试')

/** 广告位素材：允许 jpg（横幅通常带底色，不需要透明），体积放宽到 2MB */
const beforeBanner = (file: any) => {
    const ok = ['image/png', 'image/jpeg', 'image/webp'].includes(file.type)
    if (!ok) {
        ElMessage.error('只支持 PNG / JPG / WebP')
        return false
    }
    if (file.size > 2 * 1024 * 1024) {
        ElMessage.error('图片请小于 2MB')
        return false
    }
    return true
}

const onBannerUploaded = (res: any, p: any) => {
    const file = res?.data?.file || {}
    const url = toStoragePath(file.url || file.full_url || '', [location.host])
    if (res?.code !== 1 || !url) {
        ElMessage.error(res?.msg || '上传失败')
        return
    }
    p.image = url
    ElMessage.success('已上传，点「保存此位置」后生效')
}

/**
 * 只保存一个位置。
 * 后端 savePositions 按传入的位置逐条写，未传的位置保持原状，
 * 所以这里必须只传一条，避免连带覆盖其它位置。
 */
const savePosition = async (p: any) => {
    posSaving.value = p.key
    try {
        const res: any = await post('/admin/peiyin.HomeSet/save', {
            positions: [
                {
                    key: p.key,
                    enabled: p.enabled,
                    image: p.image,
                    clickTarget: p.clickTarget,
                    effectiveFrom: p.effectiveFrom,
                    effectiveTo: p.effectiveTo,
                },
            ],
        })
        if (res.data) fill(res.data)
        ElMessage.success(res?.msg || '已保存')
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        posSaving.value = ''
    }
}

const onUploaded = (res: any) => {
    const file = res?.data?.file || {}
    const url = toStoragePath(file.url || file.full_url || '', [location.host])
    if (res?.code !== 1 || !url) {
        ElMessage.error(res?.msg || '上传失败')
        return
    }
    form.imageUrl = url
    ElMessage.success('已上传，保存后生效')
}

const save = async () => {
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.HomeSet/save', { ...form })
        ElMessage.success(res?.msg || '已保存')
        if (res.data) fill(res.data)
        await loadPreview()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

onMounted(load)
</script>

<style scoped>
.media-box {
    width: 200px;
    height: 200px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--el-fill-color-lighter);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 10px;
    margin-bottom: 10px;
    overflow: hidden;
}
.bear-img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
}
.media-actions {
    display: flex;
    align-items: center;
    gap: 12px;
}
.preview-line {
    font-size: 14px;
    color: var(--el-text-color-regular);
}
.fine {
    font-size: 13px;
    color: var(--el-text-color-secondary);
}
.form-actions {
    display: flex;
    gap: 12px;
}
/* 标题预览：与前台一致的高亮底纹（仅用于确认高亮段是否生效） */
.hero-preview {
    display: inline-block;
    font-size: 20px;
    font-weight: 650;
    line-height: 1.35;
    letter-spacing: -0.02em;
    color: var(--el-text-color-primary);
    white-space: pre-line;
}
.hp-hl {
    position: relative;
    display: inline-block;
    isolation: isolate;
    white-space: nowrap;
}
.hp-hl::after {
    content: '';
    position: absolute;
    left: -2px;
    right: -3px;
    bottom: 1px;
    height: 8px;
    border-radius: 3px;
    background: #ffe147;
    transform: rotate(-1.3deg);
    z-index: -1;
}

/* ---------- 运营广告位 ---------- */
.card-desc {
    font-size: 13px;
    line-height: 1.7;
    color: var(--el-text-color-secondary);
    margin-bottom: 14px;
}
.pos-block {
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 10px;
    padding: 16px 18px 4px;
    margin-bottom: 16px;
    background: var(--el-fill-color-blank);
}
.pos-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
    flex-wrap: wrap;
}
.pos-name {
    font-size: 15px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}
/* 首购位的实时状态标注：跟着真实业务资格变色，不是装饰。
   ok=线上确有可用首购优惠（可以开）；warn=暂无（开了也不会下发到前台）。 */
.pos-state {
    font-size: 12px;
    font-weight: 400;
    margin-left: 6px;
}
.pos-state.ok {
    color: #16a34a;
}
.pos-state.warn {
    color: #d97706;
}
.pos-key {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
    margin-left: 8px;
}
.pos-badges {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.badge {
    font-size: 12px;
    line-height: 1;
    padding: 5px 9px;
    border-radius: 6px;
    border: 1px solid transparent;
}
.badge.ok {
    color: #1a7f37;
    background: #e8f6ec;
    border-color: #b7e1c3;
}
.badge.off {
    color: var(--el-text-color-secondary);
    background: var(--el-fill-color-light);
    border-color: var(--el-border-color-lighter);
}
.badge.plain {
    color: var(--el-text-color-regular);
    background: transparent;
    border-color: var(--el-border-color-lighter);
}
.media-box.wide {
    width: 100%;
    max-width: 520px;
    height: auto;
    min-height: 60px;
    padding: 8px;
    align-items: flex-start;
}
.pos-img {
    display: block;
    width: 100%;
    max-height: 200px;
    object-fit: contain;
    border-radius: 6px;
}
/* 首购位业务资格 */
.fp-facts {
    background: var(--el-fill-color-light);
    border-radius: 8px;
    padding: 12px 14px;
    margin-bottom: 14px;
}
.fp-row {
    display: flex;
    gap: 12px;
    font-size: 13px;
    line-height: 1.9;
}
.fp-label {
    flex: 0 0 76px;
    color: var(--el-text-color-secondary);
}
.fp-value {
    color: var(--el-text-color-primary);
    display: flex;
    align-items: center;
    gap: 8px;
}
.fp-orig {
    color: var(--el-text-color-placeholder);
}
.fp-now {
    color: #c2410c;
}
.fp-tip {
    margin-top: 10px;
    font-size: 13px;
    line-height: 1.7;
    padding: 8px 10px;
    border-radius: 6px;
}
.fp-tip.ok {
    color: #1a7f37;
    background: #e8f6ec;
}
.fp-tip.warn {
    color: #92400e;
    background: #fef3c7;
}
/* H5 信息栏预览（V5.3：黑栏 + 白卡连体，与前台 .editor-card 结构一致） */
.field.narrow {
    width: 120px;
    margin-left: 10px;
}
.eh-wrap {
    width: 100%;
    max-width: 360px;
}
/* 黑栏：横向单行、垂直居中、只有顶部圆角，高度 44px —— 对齐前台 .editor-hero */
.eh-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    height: 44px;
    padding: 0 14px;
    box-sizing: border-box;
    border-radius: 14px 14px 0 0;
    color: #fff;
    overflow: hidden;
}
.ehb-main {
    display: flex;
    align-items: center;
    gap: 7px;
    min-width: 0;
}
.ehb-dot {
    width: 15px;
    height: 15px;
    flex: 0 0 15px;
    border-radius: 4px;
    background: #fff;
    opacity: 0.9;
}
.ehb-title {
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ehb-entry {
    display: flex;
    align-items: center;
    gap: 2px;
    flex: 0 0 auto;
    min-height: 28px;
    padding: 0 8px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.12);
}
.ehb-price {
    font-size: 12px;
    font-weight: 600;
    color: #ffe500;
    white-space: nowrap;
}
/* 白卡：承担底部圆角，与黑栏零间隙 */
.eh-card {
    border-radius: 0 0 14px 14px;
    background: #fff;
    padding: 14px 16px;
    box-shadow: 0 1px 2px rgba(30, 32, 20, 0.04);
}
.eh-card.is-off {
    border-radius: 14px;
}
.ehc-title {
    font-size: 13px;
    font-weight: 600;
    color: #24251d;
}
.ehc-line {
    height: 8px;
    margin-top: 10px;
    border-radius: 4px;
    background: #f1f2ec;
}
.ehc-line.short {
    width: 60%;
}
.ehp-off {
    font-size: 13px;
    color: var(--el-text-color-secondary);
}
</style>
