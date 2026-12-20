<script setup lang="ts">
import { computed,ref,watch,onMounted } from 'vue'
import { onShow,onHide,onUnload,onBackPress } from '@dcloudio/uni-app'
import BoxIcon from '../../components/BoxIcon.vue'
import SoundParamIcon from '../../components/SoundParamIcon.vue'
import PageState from '../../components/PageState.vue'
// 音色标签胶囊：H5 用内联 SVG、小程序用预制 PNG，样式全部来自后台配置
import VoiceTagPill from '../../components/VoiceTagPill.vue'
import { store } from '../../state/store'
import { PRODUCT_NAME } from '../../domain/brand'
import { api, resolveMediaUrl } from '../../services/api'
import { ApiError } from '../../services/errors'
import { countCharacters,isExpired } from '../../domain/rules.mjs'
import { playAudioTrack,stopAudio,playAudioDetailed,downloadAudio } from '../../services/platform'
import { session } from '../../services/session'
import { activeTask } from '../../services/activeTask'
import type { AudioHandle } from '../../services/platform'
import type {Tab,Voice,Work,GrantDetail,MusicItem,MusicLibrary,VoiceSample} from '../../domain/types'
const s=store.state,tab=computed(()=>s.tab as Tab),voice=computed(()=>s.voices.find(v=>v.id===s.voiceId)),count=computed(()=>countCharacters(s.text))
const productName=PRODUCT_NAME
const tabs:{id:Tab;name:string;icon:string}[]=[{id:'create',name:'配音',icon:'audio-lines'},{id:'voices',name:'音色',icon:'mic'},{id:'works',name:'作品',icon:'folder-open'},{id:'account',name:'我的',icon:'user-round'}]
// 顶栏面包屑的「当前页」名称：与侧栏/底栏同名，不再单独维护一套文案
const currentTabName=computed(()=>tabs.find(t=>t.id===tab.value)?.name||'配音')
// 面包屑末级名称：导航受宽度限制用短名（「音色」），面包屑有空间用页面真实标题。
// 只影响面包屑一处文案，侧栏/底栏标签仍是短名，不改路由与任何业务状态。
const CRUMB_NAME:{[k in Tab]?:string}={voices:'音色库'}
const crumbName=computed(()=>CRUMB_NAME[tab.value]||currentTabName.value)
const catId=ref('')
// 搜索只做本地过滤，不新开接口、不改任何业务状态（v1.1 交互合同：
// 列表类筛选一律在已下发的数据里筛，不发新请求、不动已选音色）。
const voiceQuery=ref('')
const workQuery=ref('')
// 封面加载失败过的音色：只回退到占位图，不再重试（避免破图或死循环）
const coverBroken=ref<Record<string,boolean>>({})
function onCoverError(id:string){if(!coverBroken.value[id])coverBroken.value={...coverBroken.value,[id]:true}}
const voiceList=computed(()=>{
 const list=s.voices||[]
 const q=voiceQuery.value.trim().toLowerCase()
 // 一个音色可以挂多个标签：按 id 判断，不按名称；「全部」不做去重以外的处理
 const byCat=catId.value?list.filter((v:any)=>(v.tags||[]).some((t:any)=>String(t.id)===catId.value)):list
 if(!q)return byCat
 // 名称和描述都参与匹配：用户可能记得的是「沉稳」而不是「牧川」
 return byCat.filter((v:any)=>String(v.name||'').toLowerCase().includes(q)||String(v.description||'').toLowerCase().includes(q))
})
// 是否处于「用户主动筛选过」的状态：决定要不要在列表上方显示结果计数。
// 只看筛选条件本身，不看结果数量——数量为 0 时由空状态负责表达，不再重复计数。
const voiceFiltered=computed(()=>!!catId.value||!!voiceQuery.value.trim())

/* ---------------- 音色标签展示（第七轮 + 补充精修） ----------------
 * 标签的图标与配色全部来自后台配置，前端不再硬编码任何"某个标签长什么样"。
 *
 * 折叠规则（补充精修后）：
 *   - PC 卡片横向空间大：最多 3 个，超出「+N」。
 *   - H5：**按真实可用宽度算能放几个**，保证「+N」不单独折到第二行。
 *     宽度来源是页面级测量（见 tagRowWidth），不是写死的数字——
 *     360 / 375 / 390 / 430 四档的文本区宽度本来就不同。
 *   - 展开后全给，绝不静默丢弃。
 *
 * 优先级（只决定"先砍谁"，不改筛选语义、不改数据）：
 *   声音属性 > 适用场景 > 声音风格 > 运营推荐
 *   「推荐」这类运营标识不再占用标签行，而是移到名称右侧做小标记（recommendTagOf），
 *   它读的仍是同一个标签对象，所以筛选/后台改名/停用全都照旧生效。
 */
/** 是否窄屏（与全局 960 断点一致，H5 的 390/430 都算窄屏） */
const isNarrow=ref(false)
function syncNarrow(){
 try{
  const w=uni.getSystemInfoSync().windowWidth||0
  isNarrow.value=w>0&&w<960
  // 窗口宽度变了，此前算出来的「一行能放几个」可能已经不准
  pendingRecalibrate=true
  // 首帧之前就按最保守值渲染：等 DOM 量完再放开，
  // 否则窄屏上会先按 3 个画一帧再收敛，用户会看到一次折行闪烁。
  if(measured===false)h5TagFit.value=1
 }catch(e){isNarrow.value=false}
}
// 哪些音色卡片的标签被展开了（key=音色 id）。默认折叠，避免一进页面就挤爆卡片。
const tagExpand=ref<Record<string,boolean>>({})
function toggleTagExpand(id:string){
 // 阻止冒泡到卡片本身：卡片整体可点（=选用该音色），展开标签不应顺带选中音色
 tagExpand.value={...tagExpand.value,[id]:!tagExpand.value[id]}
}

/* ---- H5 单行裁切：按真实可用宽度决定放几个 ----
 * 名字里带「推荐/精选/热门」等运营语义的标签，按名称识别后上提为名称旁的小标记；
 * 这是**识别**而不是**改数据**：标签对象原样保留，id 不变，筛选仍按 id 走。
 * 未来更稳的做法是后台给标签加一个 "role=recommend" 字段，届时只需改这一条正则。 */
const RECOMMEND_TAG_RE=/^(推荐|精选|热门|主推|新品|人气|官方推荐)$/
function isRecommendTag(t:any){return !!t&&RECOMMEND_TAG_RE.test(String(t.name||'').trim())}

/** 声音属性：决定音色的最基本分类，用户最先看这个 */
const TAG_GROUP_VOICE=['男声','女声','童声','少年','青年','中年','老年','中性','磁性','清亮','沙哑','甜美女声']
/** 适用场景：用户按用途找音色时最先扫的一列 */
const TAG_GROUP_SCENE=['故事旁白','宣传推广','知识解说','通知播报','广告','解说','播报','有声书','朗读','新闻','课程','带货','片头','片尾','旁白']
/** 声音风格 */
const TAG_GROUP_STYLE=['沉稳','大气','温柔','活泼','亲切','严肃','幽默','治愈','激情','清新','成熟','可爱','干练','磁性']
/**
 * 标签优先级分（越小越靠前）。
 * 未登记的名称按 50 处理——新标签默认排在「风格」附近，
 * 不会被无理由地压到最后，也不会莫名其妙抢到最前。
 */
function tagRank(t:any){
 const n=String(t&&t.name||'').trim()
 if(TAG_GROUP_VOICE.includes(n))return 10
 if(TAG_GROUP_SCENE.includes(n))return 20
 if(TAG_GROUP_STYLE.includes(n))return 30
 return 50
}
/**
 * 卡片标签行要展示的候选列表：
 *   1) 去掉运营标识（推荐等已上提到名称旁，不再占行）
 *   2) 按优先级**稳定排序**（同级保持后台给的 sort 顺序，不依赖数据库无序返回）
 *   3) 同名/同 id 去重
 */
function cardTagPool(v:any){
 const all:any[]=(v&&v.tags)||[]
 const seen=new Set<string>()
 const kept:any[]=[]
 all.forEach((t:any,i:number)=>{
  if(!t||isRecommendTag(t))return
  const k=String(t.id||t.name)
  if(seen.has(k))return
  seen.add(k)
  kept.push({tag:t,rank:tagRank(t),idx:i})
 })
 kept.sort((a,b)=>a.rank-b.rank||a.idx-b.idx)
 return kept.map(x=>x.tag)
}
/** 卡片上要显示的推荐标识（没有则 null） */
function recommendTagOf(v:any){
 const all:any[]=(v&&v.tags)||[]
 return all.find((t:any)=>isRecommendTag(t))||null
}
/** 某端最多常驻展示几个标签（PC 固定 3；H5 由宽度测量决定，见 tagRowWidth） */
function tagLimit(){return isNarrow.value?Math.max(1,h5TagFit.value):3}
/** 该音色实际要展示的标签 */
function visibleTags(v:any){
 const pool=cardTagPool(v)
 if(!pool.length)return []
 if(tagExpand.value[v.id])return pool
 return pool.slice(0,tagLimit())
}
/** 被折叠掉的数量（0 表示无需显示 +N） */
function hiddenTagCount(v:any){
 const pool=cardTagPool(v)
 if(tagExpand.value[v.id])return 0
 return Math.max(0,pool.length-tagLimit())
}

/* ---- H5 标签行可用宽度测量 ----
 * 为什么要在 JS 里算而不是纯 CSS：
 *   「标签 + +N 必须在一行、且 +N 不能被挤到第二行」是硬约束。
 *   纯 CSS 的 flex-wrap 只能做到「放不下就换行」，无法保证 +N 跟随；
 *   而 max-width + ellipsis 又会在不适合的位置截断文字。
 *   这里先用一次真实布局把「文本区可用宽度」量出来，再据此决定放 1/2/3 个，
 *   逻辑是确定性的，不依赖对字体宽度的估算（估算在中文/图标混排时误差很大）。
 */
const h5TagFit=ref(1)
const tagRowWidth=ref(0)
/**
 * 「需要重新校准」的开关：syncNarrow 在模块顶层定义，
 * 而校准函数作用于 DOM，必须等挂载后才安全，所以用一个标记做交接，
 * 避免在 syncNarrow 里直接调 DOM 造成 SSR / 小程序端报错。
 */
let pendingRecalibrate=false
/** 是否已经做过一次真实 DOM 测量：未测量时一律按 1 个渲染，避免首帧折行 */
let measured=false
/** 首帧用保守下限，等 DOM 出来再校准——宁可先少显示一个，也不闪一次折行 */
function measureTagRowWidth(){
 // #ifdef H5
 try{
  const el=document.querySelector('.voice-card2 .voice-main') as HTMLElement|null
  if(el&&el.clientWidth>0){
   tagRowWidth.value=el.clientWidth
   h5TagFit.value=fitTagsInto(el.clientWidth)
  }
 }catch(e){/* 测量失败保持默认值，不阻塞渲染 */}
 // #endif
}
/**
 * 反推能放几个标签。
 *
 * ⚠️ 这里刻意**不做字体宽度估算**：中文 + 内联 SVG 混排时估算误差很大，
 * 390px 下算错 4px 就会出现「+N 被挤到第二行」——正是本轮要修的问题。
 * 改用「先按保守值渲染，挂载后拿真实 DOM 量一遍，放不下就减一个」：
 *   ① 首帧用保守下限（1 个）保证不折行；
 *   ② measureTagRowWidth() 事后校准到真实能放下的数量。
 * 这样即使字体/图标加载有延迟，也只会「先少显示一个」再恢复，不会闪出折行。
 */
function fitTagsInto(width:number){
 if(!width||width<=0)return 1
 // 一个 H5 中文双字标签 + 图标约 40px，加上 gap 5px；再预留「+N」的 26px
 const reserve=26+5
 return Math.min(3,Math.max(1,Math.floor((width-reserve)/(40+5))))
}
/**
 * 用真实 DOM 复核一行到底能放几个：
 * 把每个候选标签的实测宽度（offscreen 探针）加起来，加上「+N」的宽度与间距，
 * 直到超出可用宽度为止。判定用 `>` 而不是 `>`=，留 1px 亚像素余量。
 */
function recalibrateTagFit(){
 // #ifdef H5
 try{
  const cards=document.querySelectorAll('.voice-card2')
  if(!cards.length)return
  // 两轮：先求「至少要几个才不折行」的下限，再看「最多能放到几个」。
  // 只减不加会导致裁切过度（同一行里只要有一张卡标签特别长，所有卡都被压成 1 个），
  // 所以下限与上限分开算，最终取上限。
  let lower=3   // 所有卡都放得下的最大值（取最小）
  let upper=0   // 单张卡能放下的最大值（取最大）
  let sawOne=false
  let maxCandidates=0
  cards.forEach((card)=>{
   const main=card.querySelector('.voice-main') as HTMLElement|null
   const row=card.querySelector('.voice-tags') as HTMLElement|null
   if(!main||!row)return
   if(row.classList.contains('is-expanded'))return
   const avail=main.clientWidth
   if(avail<=0)return
   const pills=Array.from(row.querySelectorAll('.tag-pill')) as HTMLElement[]
   if(!pills.length)return
   sawOne=true
   const more=(row.querySelector('.voice-tags-more') as HTMLElement|null)
   const moreW=more?more.getBoundingClientRect().width:26
   const overflowCount=Number((more&&more.textContent||'').replace(/\D/g,''))||0
   let acc=0,fit=0
   for(const p of pills){
    const w=p.getBoundingClientRect().width
    if(acc+w>avail)break
    acc+=w+5
    fit++
   }
   if(overflowCount>0&&acc+moreW>avail&&fit>0)fit-=1
   // 候选总数 = 当前已渲染 + 仍被折叠的
   maxCandidates=Math.max(maxCandidates,fit+overflowCount)
   lower=Math.min(lower,fit)
   upper=Math.max(upper,fit)
  })
  if(!sawOne)return
  // 只有当「多放一个」在多数卡上仍然安全时才放宽：用上限但有天花板
  const next=Math.min(3,Math.max(1,upper||lower))
  measured=true
  if(next!==h5TagFit.value)h5TagFit.value=next
 }catch(e){/* 校准失败就用当前值，不影响渲染 */}
 // #endif
}
/** 音色简介色：后端已回落默认，这里再兜一层，防止老数据/异常值为空 */
function introColorOf(v:any){return (v&&v.introColor)||'#8A8578'}
/** 简介是否有内容：没有就整行不渲染（不留一行空白，把卡片高度撑起来） */
function hasIntro(v:any){return !!String((v&&v.description)||'').trim()}

// 作品搜索：标题与文案都参与，同样是本地过滤

// 标签被停用/删除后，刷新时把无效筛选退回「全部」，不留空白页
watch(()=>s.voiceTags,(list)=>{
 if(!catId.value)return
 if(!(list||[]).some((t:any)=>String(t.id)===catId.value)){catId.value='';stopSample()}
})
function pickCat(id:string){
 if(catId.value===id)return
 catId.value=id
 // 切分类只停止试听，保留已选音色，不自动选中结果里的第一个
 stopSample()
}
// 试听按钮文案与图标：播放/暂停/加载三种状态宽高一致
function sampleLabel(v:any){
 if(!v.sampleUrl)return '暂无试听'
 if(startingId.value===v.id)return '加载中'
 return playingId.value===v.id?'暂停':'试听'
}
const works=ref<Work[]>([]),worksLoading=ref(false),worksError=ref(''),grants=ref<GrantDetail|null>(null),grantsLoading=ref(false),grantsError=ref(''),settings=ref(false),generating=ref(false),generationError=ref(''),activeWork=ref<Work|null>(null)
// 作品搜索：标题与文案都参与，本地过滤，不发新请求。
// 放在 works 声明之后，避免依赖「computed 惰性求值」这种容易失效的时序假设。
// 作品状态筛选（v1.1 / Demo work-toolbar）。
// Demo 用 success / uncertain / failed 三个演示态；这里映射到真实服务端状态：
//   全部   = 不过滤
//   已完成 = succeeded（是否可播放另由 workPlayable 判断，过期作品仍算已完成）
//   处理中 = queued / running（对应 Demo「待确认」的位置——任务还没定论）
//   未完成 = failed（文案保留可继续编辑）
// 不硬造 Demo 的 uncertain：生产没有这个状态，造出来会是永远空的分组。
const workFilters=[{id:'all',name:'全部'},{id:'done',name:'已完成'},{id:'busy',name:'处理中'},{id:'failed',name:'未完成'}] as const
const workFilter=ref<'all'|'done'|'busy'|'failed'>('all')
function matchWorkFilter(w:any){
 if(workFilter.value==='all')return true
 if(workFilter.value==='done')return w.status==='succeeded'
 if(workFilter.value==='busy')return w.status==='queued'||w.status==='running'
 return w.status==='failed'
}
// 各状态数量：给筛选按钮显示真实条数，避免点了才发现是空的
const workCounts=computed(()=>{
 const c={all:0,done:0,busy:0,failed:0}
 for(const w of works.value){
  c.all++
  if(w.status==='succeeded')c.done++
  else if(w.status==='queued'||w.status==='running')c.busy++
  else c.failed++
 }
 return c
})
const workList=computed(()=>{
 const q=workQuery.value.trim().toLowerCase()
 let list=works.value.filter(matchWorkFilter)
 if(!q)return list
 return list.filter((w:any)=>String(w.title||'').toLowerCase().includes(q)||String(w.text||'').toLowerCase().includes(q))
})
let pollTimer:ReturnType<typeof setTimeout>|null=null,polls=0,generationKey='',pendingFingerprint='',pageVisible=true
// 首次进入做完整初始化；之后回到前台只轻量刷新配置，避免长期吃启动时的旧配置
let booted=false
const unconfirmed=ref(false)
const key=()=>Date.now().toString(36)+Math.random().toString(36).slice(2)
const DEFAULT_HOME={hero:{enabled:true,kicker:'',title:'把文字，变成好声音。',titleLines:['把文字，变成好声音。'],titlePlain:'把文字，变成',highlight:'好声音。',subtitle:'输入文案，选择音色，一键生成配音。',aside:'文字安心保留，表达从容开始'},image:{enabled:true,url:'/static/home/bear-half.png'},promo:null as any,input:{placeholder:'把想说的话放进来，让好声音替你表达。',sampleEnabled:true,sampleText:''}}
const home=computed(()=>{const h:any=s.config?.home;if(!h)return DEFAULT_HOME;return{
 hero:{...DEFAULT_HOME.hero,...(h.hero||{})},
 image:{...DEFAULT_HOME.image,...(h.image||{})},
 promo:h.promo||null,
 positions:(h.positions||{}) as Record<string,{image:string;clickTarget:string;slot:string;discountLabel?:string;priceText?:string;originalText?:string}>,
 input:{...DEFAULT_HOME.input,...(h.input||{})},
 // V5.2：H5 登录态编辑器黑卡。这里是白名单映射，漏掉的字段会被整体丢弃
 // ——之前没加这一行，接口明明下发了 enabled:true，页面上却始终不渲染。
 editorBanner:(h.editorBanner||{enabled:false,title:'',desc:'',bg:''}),
}})
/* V5.1 广告位（PC/H5 游客新人图、PC 登录常规广告）。
   后端只下发「当前可投放」的位置：未启用、无图、超期的位置拿不到，前端据此整块不渲染。
   前端不再自己判时间窗，避免两台机器时钟不同导致时有时无。 */
const posOf=(k:string)=>home.value.positions?.[k]||null
/* 设备声明：只用于广告位取图，不影响任何业务字段。
   config 接口的 terminal 参数已有 PC / H5 之分，这里给它一个明确的初值。
   必须定义在 guestTopBanner 之前——它被那个 computed 直接读取。 */
const CLIENT_DEVICE=(()=>{try{const w=uni.getSystemInfoSync().windowWidth||0;return w>=960?'pc':'h5'}catch(e){return 'pc'}})()
/* PC 游客顶部新人整图：只有「后端下发了可投放位置」才渲染。
   整图是 <image>，上面不叠加标题/图标/浮卡——这是运营图，文案已画在图里。
   后端不下发时（未启用/无图/超期/开关关闭），整块不渲染并回落到原来的文字标题，
   不会留一个空块，也不会出现「图 + 标题」双重营销。 */
const pcGuestBanner=computed(()=>posOf('pc_guest_newcomer'))
/* H5 游客新人整图：走 .guest-market 里的 hero 位，与 PC 是两张不同尺寸的图。
   它同样占掉「顶部营销」这个位置，所以 .page-intro 也要一并让位。 */
const h5GuestBanner=computed(()=>posOf('h5_guest_newcomer'))
/* 当前设备下真正会渲染的游客新人图。PC 取 pc 位、H5 取 h5 位，
   两者都没有（或未启用）时为 null，此时才回落到文字标题。
   这个 computed 是 .page-intro 是否让位的唯一依据——
   之前只看 pc 位，导致 H5 出现「文字标题 + 整图」两遍同一句话。 */
const guestTopBanner=computed(()=>CLIENT_DEVICE==='h5'?h5GuestBanner.value:pcGuestBanner.value)
/* PC 登录后的顶部常规广告：与游客位互斥，登录态只看这个 */
const loggedTopBanner=computed(()=>posOf('pc_logged_title_banner'))
/* PC 游客首购优惠位（V5.2）。
   后端只在「位置启用 + 有素材要求满足 + 线上确有运行中的首购活动」时才下发这个键，
   所以拿到它就等于活动真实有效；拿到时还带有服务端算好的折扣标签与到手价，
   前端直接展示、不自己乘折扣，避免页面与结算金额不一致。 */
const firstPurchasePos=computed(()=>posOf('pc_first_purchase_discount'))
/* 是否仍属「首购人群」：直接读后端 promo.firstPurchase。
   那是 Campaign::isFirstPaid() 的结论（已付过订单、或已是正式会员 → false），
   不是前端自己猜的。为 false 时首购承诺整块不渲染——
   不能让有效期到明年的会员再看到「首购 5 折」。 */
const isFirstPurchaseAudience=computed(()=>{
 const p:any=home.value.promo
 if(!p)return false
 // paid：已是正式会员，promo 展示的是会员状态而非首购价
 if(p.memberState==='paid')return false
 return p.firstPurchase===true
})
/* H5 登录态编辑器顶部黑栏（V5.3：会员信息栏）。
   后端只对登录用户下发 enabled=true，游客拿到的是空壳，
   所以这里不需要再判登录态——拿不到就渲染不出来。
   颜色/标题/说明全部来自配置，前端不写死任何一句文案。
   ⚠️ desc 仍保留在映射里（后端旧字段，库中照旧读写），
   但 V5.3 的布局是横向单行、高度 44px，**不再渲染第二行**；
   保留字段是为了兼容历史配置与旧接口调用，不是待办。 */
const editorBanner=computed(()=>{
 const b:any=(home.value as any).editorBanner||{}
 return {
  enabled:!!b.enabled,
  title:String(b.title||''),
  desc:String(b.desc||''),
  bg:String(b.bg||'#1e1f23')
 }
})
/* 广告图点击：只认后端白名单里的站内目标（member/login/help/redeem/invite/orders），
   后端已校验过，这里再兜一层，避免脏数据把用户带到不存在的地方。
   去登录时带上 redirect，登录完成后回到配音工作台而不是落在别处。 */
const BANNER_TARGETS=['member','login','help','redeem','invite','orders']
function openBannerTarget(t?:string){
 const k=String(t||'')
 if(!BANNER_TARGETS.includes(k))return
 if(k==='login'){uni.navigateTo({url:'/pages/login/index?redirect='+encodeURIComponent('/pages/index/index')});return}
 go(k)
}
/* —— H5 游客营销页（V5.1）——
   未登录时同一路由不渲染编辑器，改为：明黄顶部 → 新人整图 → 精选音色试听 → 登录开始创作 → 配音示例。
   判断依据统一用 homeBlock==='guest'：它已经把「有 token 但正在验身份」的窗口排除了，
   不会出现「游客页闪一下再变编辑器」的情况。

   为什么游客页的音色试听要复用 toggleSample()：
   试听走的是音色自己的 sampleUrl（公开可试听音源），与登录与否无关，
   服务端 /v1/voices 本来就对所有访客下发 sampleUrl。另造一套播放器会带来两套音量/互斥状态，
   迟早出现「游客页在响、编辑器也在响」。 */
const guestVoices=computed(()=>{
 // 只取有试听地址的音色：没有 sampleUrl 的条目点试听只会弹「暂无试听」，不该出现在营销页
 const list:any[]=(s.voices||[]).filter((v:any)=>!!v.sampleUrl)
 return list.slice(0,3)
})
/* 游客页配音示例：与编辑器共用同一份 sampleList，点击后引导登录（示例内容可以看，但要用得登录） */
const guestSamples=computed(()=>sampleList.value.slice(0,2))
function guestLogin(){uni.navigateTo({url:'/pages/login/index?redirect='+encodeURIComponent('/pages/index/index')})}
/* 游客点示例：不进编辑器、不改草稿，只提示登录后可用 */
function guestPickSample(){
 uni.showModal({title:'登录后即可使用',content:'示例文案会直接带进编辑器，登录后可直接生成配音。',confirmText:'去登录',cancelText:'再逛逛',success:(r)=>{if(r.confirm)guestLogin()}})
}
// 主视觉标题：普通段 + 高亮段都在后台配置，前端不再写死「好声音。」
// 旧后端只返回 titleLines（无 titlePlain/highlight）时，用 titleLines 拼成普通段兜底，高亮留空。
const heroTitlePlain=computed(()=>{
 const h:any=home.value.hero
 if(!h.enabled)return ''
 const plain=(h.titlePlain||'').trim()
 if(plain)return plain
 const legacy=Array.isArray(h.titleLines)?h.titleLines.join(''):(h.title||'')
 return h.highlight?'':legacy.trim()
})
const heroHighlight=computed(()=>{
 const h:any=home.value.hero
 if(!h.enabled)return ''
 return (h.highlight||'').trim()
})
// 副标题：后台留空时用默认一句；不给空行占位
//
// ★ 2026-11 第一版修复「已付费用户仍看到新客文案」，用的是前端关键词正则
//   （/新用户|新客|首购|免费体验/ 之类）。那是个临时办法，长期不可取：
//   运营每换一种说法（「限时新人礼」「首单立减」「0元尝鲜」）就得同步改前端正则，
//   漏改一次，付费会员就会再次看到新客专属优惠。
//
// ★ 2026-11 第六轮：改为**服务端声明文案类型**。
//   后端 HomePage::subtitleText() 按 home.hero_subtitle_kind（plain / newcomer）
//   与 Campaign 算出的真实资格，决定下发的 subtitle 是不是空串：
//     - plain    → 普通品牌说明，任何身份都展示，不受营销资格限制
//     - newcomer → 只在「仍享受首购」时下发，正式会员拿到的是空串
//   于是前端**不再需要判断资格，也不需要认识任何促销词**：
//   拿到什么就渲染什么，拿到空串就整块不渲染。
//
// 资格判定放在服务端的三个理由：
//   1) 资格（首购/折扣/会员到期）本来就只在服务端算得准，前端 promo 只是它的投影；
//   2) 运营改文案不需要动前端代码——类型是配置项，不是正则；
//   3) 侧栏营销卡与主视觉副标题从此共用同一个判断来源，不会再出现「侧栏说会员生效中、
//      主视觉说新用户免费」这种自相矛盾。
//
// kicker（小标题）保留一条**兜底**：它没有类型字段，仍按促销词做保守拦截。
// 这条兜底只在新客不适格时生效，且不会把普通文案误杀（见下面的说明）。
const NEWCOMER_RE=/新用户|新客|首购|首次购买|首单|新人|体验\s*\d+\s*天|免费体验/
// 新客资格：以服务端 promo 的判定为唯一来源（与侧栏会员卡同一份数据，不另算一套）。
// 仅用于 kicker 兜底；subtitle 已由服务端决定，前端不再过这一层。
const newcomerEligible=computed(()=>{
 const p:any=home.value.promo
 if(!p)return false
 // 身份还没落定（有 token、正在拉 /v1/me）时不下结论：这段窗口里宁可少显示一句促销，
 // 也不能先亮出来再消失——那正是用户抱怨的「闪一下就没了」。
 if(!s.user&&s.loading)return false
 if(p.memberState==='paid')return false
 if(s.user?.member?.level==='paid')return false
 return p.firstPurchase===true||p.discounted===true
})
const heroSubtitle=computed(()=>{
 const h:any=home.value.hero
 if(!h.enabled)return ''
 // 服务端已按类型+资格处理过：不适格时这里就是空串。
 // 前端直接信任它，不再用正则二次推断（否则等于把同一个规则写两遍，两边迟早不一致）。
 return (h.subtitle||'').trim()
})
// 小标题（kicker）：走服务端 kickerText() 开关。它没有类型字段，
// 所以当文案命中促销词时仍要过一遍资格，作为**保守兜底**——
// 宁可漏掉一句本该显示的小标题，也不要让付费会员看到新客优惠。
const heroKicker=computed(()=>{
 const h:any=home.value.hero
 if(!h.enabled)return ''
 if(h.kickerEnabled===false)return ''
 const t=(h.kicker||'').trim()
 if(!t)return ''
 if(NEWCOMER_RE.test(t)&&!newcomerEligible.value)return ''
 return t
})
// 辅助说明：后台关闭或文案为空时整块不渲染（渲染条件在模板里判断）
const heroAside=computed(()=>{
 const h:any=home.value.hero
 if(!h.enabled)return ''
 return (h.aside||'').trim()
})
// 小程序：品牌栏与右上角胶囊同行同高（用胶囊的真实位置算，避免左右不对称）
const headStyle=ref<Record<string,string>|''>('')
// #ifdef MP-WEIXIN
function syncCapsule(){
 try{
  const info:any=uni.getSystemInfoSync()
  const cap:any=uni.getMenuButtonBoundingClientRect()
  if(cap&&cap.top&&cap.height&&cap.left&&info.windowWidth){
   const right=Math.round(info.windowWidth-cap.left+8)
   headStyle.value={paddingTop:cap.top+'px',minHeight:(cap.top+cap.height)+'px',paddingRight:right+'px'}
  }
 }catch(e){}
}
// #endif
// 形象图：本轮按要求「取消配音主页的熊展示」，模板已不再渲染该图与占位。
// 后台素材与字段 home.image 继续保留（不删原图、不影响其他资源），此处仅停止取用，
// 因此不再解析地址、不再监听加载失败，也不再有回退图逻辑。
const expiryShort=computed(()=>{
 const raw=s.user?.expiresAt
 if(!raw)return ''
 const end=new Date(raw).getTime(),days=Math.ceil((end-Date.now())/86400000)
 return days>0?days+' 天':'已到期'
})
/* 旧的 fillSample() 已删除：它只做「把 home.sampleText 覆盖进编辑框」，
   既不确认也不可撤销。现在那条文案作为列表面板里的一条内置项参与统一的
   pickSample / confirmReplaceSample / undoSample 流程，
   因此不再需要第二个能直接覆盖草稿的入口。 */
/* —— 配音示例（后台可维护的示例列表）——
   交互契约（顺序不能变，每一条都是防误伤）：
   1) 输入框为空 → 直接填入，不弹确认（本来就没有可丢的东西）；
   2) 已有文案 → 先确认是否替换；取消则原文一字不动；
   3) 确认替换 → 保留一次撤销（记下原文字，给一条可点的「撤销」）；
   4) 用后仍可编辑：填进去只是普通文本，之后照常修改；
   5) 不调用合成、不扣字符：这一整段只有赋值，没有任何请求；
   6) 不被异步覆盖：示例列表只从 config 读，写入的是 s.text，
      而 refreshConfig 只替换 config，两者不碰同一个字段，谁先到都不影响草稿。 */
const samplePanel=ref(false)
const sampleCat=ref('')
/* 示例列表 = 后台「配音示例」列表 + 旧的单条示例（home.sampleText）。
   为什么把旧的那条并进来而不是再放一个按钮：
   需求要求统一叫「配音示例」、只保留一个轻量入口。若旧配置的那句还单独挂一个 chip，
   用户会看到「配音示例」「填入示例」两个长得很像的按钮，既分不清区别，
   也违背「不把大量示例铺在编辑器里」的初衷。
   并进来之后，它仅作为一条内置项出现在列表末尾，不写库、不改后台数据——
   运营哪天清空 home.sample_text，这条自然消失。 */
const sampleList=computed<VoiceSample[]>(()=>{
 const list:(VoiceSample[]|null|undefined)=(s.config as any)?.samples?.list
 const base:VoiceSample[]=Array.isArray(list)?list.slice():[]
 const legacy=(home.value.input.sampleText||'').trim()
 if(legacy){
  // 用 'legacy' 作 id：与后台条目 id（数字）不会撞，也不会被当成可编辑的后台数据
  base.push({id:'legacy',title:'默认示例',summary:'',content:legacy,category:'',iconKey:'file-text',chars:legacy.length})
 }
 return base
})
const sampleCats=computed<string[]>(()=>{
 const c=(s.config as any)?.samples?.categories
 return Array.isArray(c)?c:[]
})
// 入口是否出现：既要有已发布内容（或旧的单条示例），也不能在生成中/待确认时打断
const sampleAvailable=computed(()=>sampleList.value.length>0&&home.value.input.sampleEnabled!==false)
// 撤销：只保留一次（再点示例就换成新的旧文本），点「撤销」回填后清空
const sampleUndo=ref<string|null>(null)
const sampleUndoId=ref<string>('')
// 等确认的待填示例：非空时渲染确认条，不打开二级弹窗（少一层视觉跳动）
const samplePending=ref<VoiceSample|null>(null)
const visibleSamples=computed(()=>{
 const cat=sampleCat.value
 return cat?sampleList.value.filter(x=>x.category===cat):sampleList.value
})
function openSamples(){
 if(generating.value||unconfirmed.value)return
 sampleCat.value=''
 samplePending.value=null
 samplePanel.value=true
}
function closeSamples(){samplePanel.value=false;samplePending.value=null}
function pickSample(item:VoiceSample){
 if(generating.value||unconfirmed.value)return
 const current=(s.text||'').trim()
 if(current===''){
  // 空输入框：直接填，不需要确认，也不制造一次无意义的撤销
  s.text=item.content
  generationError.value=''
  sampleUndo.value=null
  sampleUndoId.value=''
  samplePanel.value=false
  return
 }
 if(current===item.content.trim()){
  // 已经是这段：不重复覆盖，也不弹确认
  samplePanel.value=false
  return
 }
 // 已有文案：留在面板里出确认条，用户能看见自己在替换什么
 samplePending.value=item
}
function cancelReplaceSample(){samplePending.value=null}
function confirmReplaceSample(){
 const item=samplePending.value
 if(!item)return
 sampleUndo.value=s.text||''
 sampleUndoId.value=item.id
 s.text=item.content
 generationError.value=''
 samplePending.value=null
 samplePanel.value=false
}
function undoSample(){
 if(sampleUndo.value===null)return
 s.text=sampleUndo.value
 sampleUndo.value=null
 sampleUndoId.value=''
 generationError.value=''
}
/* 作品保存提示：后台配置，服务端已把 {retention_days} 换成真实天数。
   旧后端不返回 worksNotice 时回落到本地拼一句（天数仍取 config.retentionDays，
   与真实期限同源），保证升级过程中页面不会突然少一条用户依赖的信息。
   关闭提示时后端返回 null —— 这里据此整块不渲染，不用空字符串占位。
   注意：只用纯文本插值渲染（<text>），不拼 HTML，超长内容由服务端限长 + 这里允许换行。 */
const worksNotice=computed<{text:string;icon:string}|null>(()=>{
 const w:any=(s.config as any)?.worksNotice
 if(w===null)return null
 if(w&&typeof w.text==='string'&&w.text.trim()!=='')return {text:w.text,icon:w.icon||'clock-3'}
 return {text:`作品保存 ${(s.config as any)?.retentionDays ?? 7} 天，请及时下载；播放、下载不消耗字符。`,icon:'clock-3'}
})
function openPromo(){
 const target=home.value.promo?.target||'member'
 const map:Record<string,string>={member:'member',login:'login',help:'help',redeem:'redeem',invite:'invite',orders:'orders'}
 const page=map[target]||'member'
 if(page==='login'){go('login');return}
 if(page!=='help'&&!store.requireLogin())return
 uni.navigateTo({url:'/pages/'+page+'/index'})
}
const member=computed(()=>s.user?.member||null)
const membershipLabel=computed(()=>!s.user?'登录领取体验':member.value?.level==='paid'?'正式会员':member.value?.level==='trial'?'体验会员':'会员已到期')
// 首页只展示「当前会员身份 + 本期剩余额度」，有效期等细节放在会员详情页
const benefitLabel=computed(()=>{
 if(!s.user)return '体验会员'
 const m=member.value
 if(m?.level==='paid')return m.planName||'正式会员'
 if(m?.level==='trial')return '体验会员'
 return '会员已到期'
})
const periodAvailable=computed(()=>{
 const m=member.value
 if(m?.period)return m.period.available
 return s.user?.remainingCharacters||0
})
const memberEndsAt=computed(()=>member.value?.endsAt||s.user?.expiresAt||'')
/* ================= V5.3 黑栏两段文案（左权益 / 右价格）=================
 * 这一条是「会员信息栏」而不是「第二块营销横幅」，所以两段文字都必须**可追溯到真实状态**：
 *   左：运营配置优先（home.editor_banner_title），留空则回落到真实会员身份。
 *       绝不硬编码「免费体验 1 天」——旧截图里那句只是**样式参考**，
 *       无条件写给所有登录用户就是在向非新客承诺他们拿不到的权益。
 *   右：只认后端下发的 home.promo（Campaign::price 算好的真实到手价 / 有效期）。
 *       前端不自己乘折扣、不自己拼价格，避免「页面写 5 折、结算却是原价」。
 * 任一段拿不到就整段不渲染，宁可留白也不编造。
 */
const barLeftText=computed(()=>{
 // ① 运营显式配置的标题优先（后台「H5 编辑器顶部信息条 - 标题」）
 if(editorBanner.value.title)return editorBanner.value.title
 // ② 否则复用 home.promo.label —— 它由服务端按**真实会员状态**算好：
 //    paid → 「月度会员生效中」；可转化人群 → 后台配的活动词；无优惠 → 「查看会员套餐」。
 //    这正是「会员权益信息」，且天然满足「依真实状态、不硬编码」。
 const p:any=home.value.promo
 if(p?.label)return String(p.label)
 // ③ 连 promo 都没有（promo_enabled=0）时，才回落到前端已知的会员身份文案
 return s.user?(benefitLabel.value||''):''
})
const barRightText=computed(()=>{
 const p:any=home.value.promo
 if(!p)return ''
 // paid：cta 已是「有效期至 YYYY-MM-DD」；其余人群是「月会员 ¥X」（真实到手价）
 return String(p.cta||'')
})
const grantStateText=(g:any)=>{
 if(g.status==='superseded')return '已被正式会员替代，剩余额度不结转'
 if(g.expired)return '已于 '+grantDate(g.expiresAt)+' 到期'
 if(g.notStarted)return '自 '+grantDate(g.startsAt)+' 起生效'
 return '到期 '+grantDate(g.expiresAt)
}
const periodUsedUp=computed(()=>{
 const m=member.value
 if(!m||m.level!=='paid')return false
 return !!m.period&&m.period.available<=0
})
/*
 * 会员额度「全部预占」：available 已归零，但还有在途任务占用（reserved>0）。
 * 与「真正用尽」（reserved 也归零）区分开：前者是「有任务正在生成、额度被占住」，
 * 任务失败会返还，所以不能对用户说「可用 0 字」，而要说「生成中，暂无可用字符」。
 */
const memberAllReserved=computed(()=>{
 const m=member.value
 const p=m?.period
 return !!p&&p.available<=0&&(Number(p.reserved)||0)>0
})
/* —— 草稿保存状态（纠偏指令：保存状态只能反映保存结果）——
   旧写法是 `s.user?'草稿已保存':'未登录'`，把「登录态」塞进了「保存态」的位置：
   游客明明是本地存下来了，却显示「未登录」，既不是保存结果，也不是错误。
   这里改为三态：保存中 / 草稿已保存 / 草稿保存失败，游客同样显示「本机草稿已保存」，
   与 store 持久化的实际行为一致（游客草稿落本地，不落账号）。 */
const draftState=ref<'saved'|'saving'|'failed'>('saved')
let draftTimer:any=null
watch(()=>[s.text,s.voiceId],()=>{
 draftState.value='saving'
 if(draftTimer)clearTimeout(draftTimer)
 draftTimer=setTimeout(()=>{draftState.value=store.state.text===undefined?'failed':'saved'},450)
})
const draftStateText=computed(()=>draftState.value==='saving'
 ?'保存中'
 :draftState.value==='failed'?'草稿保存失败'
 :(s.user?'草稿已保存':'本机草稿已保存'))
/* —— 额度是否已知 ——
   未登录时 s.user 为空，periodAvailable 落到兜底值 0，直接渲染会显示
   「本期剩余 0 字符」——那是把「没读到」当成了「没有」。额度只有在
   拿到用户（或会员当期摘要）之后才算已知，否则给引导语。 */
const quotaKnown=computed(()=>!!s.user&&(!!member.value?.period||typeof s.user.remainingCharacters==='number'))
const quotaText=computed(()=>quotaKnown.value?(periodUsedUp.value?'0':periodAvailable.value.toLocaleString()):'')
/* —— 生成区统一文案（PC 与 H5 共用同一份口径，不在两处各写一套）——
   1) 本次预计消耗：按输入字数算，未超上限就是字数本身（不做任何「虚高」换算）；
      超上限时不可生成，此处仍给实际字数，由 maxTextLength 的计数器负责提示超额。
   2) 可用额度：服务端下发多少就显示多少；未登录或没读到额度时给一句引导语，
      绝不显示「本期剩余 0 字符」这类把「没读到」当成「没有」的假额度。
   3) 不用「本期剩余」：季/年会员与按月刷新的口径会让用户误解为「这个月用不完就没了」。
   4) 失败说明只描述真实的系统行为（服务端失败会返还已扣字数），不改计费规则。 */
const consumeText=computed(()=>`本次预计消耗 ${count.value.toLocaleString()} 字`)
/** 可用额度文案：跟随当前来源。默认会员额度；切到礼包后显示礼包可用量与「礼包」标记。
 *  「全部预占」时（available=0 但 reserved>0，有任务正在生成占用额度）改提示
 *  「生成中，暂无可用字符」，而非误导性的「可用 0 字」——额度只是被在途任务占住，
 *  失败会返还，不是真的用尽。 */
const quotaLineText=computed(()=>{
  if(quotaSource.value==='package'){
    if(packageAllReserved.value)return '生成中，暂无可用字符'
    const d=packageAvailable.value.toLocaleString()
    return selectedPackage.value?.state==='active'?`邀请礼包可用 ${d} 字`:`邀请礼包 ${d} 字（首次使用后计时）`
  }
  if(memberAllReserved.value)return '生成中，暂无可用字符'
  return quotaKnown.value?`可用 ${quotaText.value} 字`:'登录后查看可用字符'
})
const failNoteText='生成失败，已扣字符自动返还'
/* 输入超额时禁用生成：这是既有规则（maxlength 之外再兜一层），文案与计数保持一致 */
const overLimit=computed(()=>count.value>((s.config as any)?.maxTextLength ?? 1000))
// 帮助入口：接现有帮助页，不用 toast 冒充
function openHelpPage(){uni.navigateTo({url:'/pages/help/index'})}

/* ================= 额度来源选择（V1.1 邀请礼包） =================
 * 默认消耗「普通会员额度」（member 当期批次）。拥有邀请体验礼包的用户，
 * 可以在生成前主动把消耗来源切到「邀请体验礼包」。核心约束（来自任务书）：
 *   1. 默认会员额度，不自动启用礼包；
 *   2. 有礼包才显示选项，无礼包不显示多余 UI；
 *   3. 会员额度不足时，明确提示可切换礼包；
 *   4. 首次选择「待启用」礼包并提交前，弹确认：X 取自当前礼包快照 days；
 *   5. 前端只传 quotaSource=package，不传 grant_id（服务端自行挑选最早可用礼包，
 *      防止前端伪造 / 越权指定某一份）；服务端预占成功才真正激活计时。
 * ================================================================ */

/** 当前选择的消耗来源：'member'（默认）| 'package'（邀请礼包） */
const quotaSource=ref<'member'|'package'>('member')
/** 用户手里的邀请礼包（来自 member.extras，source==='invite'），只认待启用/使用中 */
const invitePackages=computed(()=>{
  const ex=member.value?.extras||[]
  return ex.filter((g:any)=>g.source==='invite'&&(g.state==='pending'||g.state==='active'))
})
/** 是否有「使用中」的礼包（已经激活计时的） */
const hasActivePackage=computed(()=>invitePackages.value.some((g:any)=>g.state==='active'))
/** 是否有「待启用」的礼包（首次使用会触发确认弹窗） */
const hasPendingPackage=computed(()=>invitePackages.value.some((g:any)=>g.state==='pending'))
/** 当前可选的礼包：使用中优先（已激活，无需再确认），否则取待启用里最早发放的 */
const selectedPackage=computed(()=>{
  const list=invitePackages.value
  const active=list.find((g:any)=>g.state==='active')
  if(active)return active
  return list.find((g:any)=>g.state==='pending')||null
})
/** 下一份待启用礼包（换包候选）：当前使用中的礼包之外，最早发放的待启用礼包 */
const nextPackage=computed(()=>{
  const active=selectedPackage.value
  if(!active||active.state!=='active')return null
  return invitePackages.value.find((g:any)=>g.state==='pending'&&g.grantId!==active.grantId)||null
})
/** 是否具备换包资格：当前礼包使用中、字符不足本次需求、且存在下一份待启用礼包 */
const canSwitchPackage=computed(()=>{
  if(quotaSource.value!=='package')return false
  const p=selectedPackage.value
  if(!p||p.state!=='active')return false
  if(packageAvailable.value>=count.value)return false
  return !!nextPackage.value
})
/** 选中礼包的可消耗字符（使用中=remaining；待启用=characters 全量，因尚未扣减） */
const packageAvailable=computed(()=>{
  const p=selectedPackage.value
  if(!p)return 0
  if(p.state==='active')return Math.max(0,Number(p.available)||0)
  // 待启用：尚未激活，可用 = 全额字符（服务端激活后才会写入扣减）
  return Math.max(0,Number(p.characters)||0)
})
/** 当前生效的可用额度：默认会员额度，切到礼包后用礼包可用量 */
const effectiveAvailable=computed(()=>{
  if(quotaSource.value==='package')return packageAvailable.value
  return periodAvailable.value
})
/** 礼包「全部预占」：使用中礼包 available 已归零但仍有在途预占（reserved>0） */
const packageAllReserved=computed(()=>{
  const p=selectedPackage.value
  return !!p&&p.state==='active'&&packageAvailable.value<=0&&(Number(p.reserved)||0)>0
})
/** 会员额度是否不足本次消耗（用于提示切换礼包） */
const memberInsufficient=computed(()=>count.value>periodAvailable.value)
/** 是否有资格提示「切礼包」：会员额度不足，且手里有可用礼包 */
const canSuggestPackage=computed(()=>memberInsufficient.value&&invitePackages.value.length>0&&quotaSource.value==='member')
/** 已选礼包但额度也不足 */
const packageInsufficient=computed(()=>quotaSource.value==='package'&&count.value>packageAvailable.value)
/** 是否需要在提交前确认「首次启用礼包」：切到礼包且当前选中的是待启用 */
const needConfirmPackage=computed(()=>quotaSource.value==='package'&&selectedPackage.value?.state==='pending')
/** 首用确认弹窗里的 X（取自当前礼包快照 days），缺省时退回通用文案 */
const confirmPackageDays=computed(()=>{
  const p=selectedPackage.value
  return (p&&Number(p.days)>0)?Number(p.days):0
})

/* ================= 换包机制（V1.1 第七节 P1） =================
 * 当前礼包 A 剩余不足本次需求、但存在下一份待启用礼包 B 时，
 * 允许用户主动「结束当前礼包，使用下一份」。核心约束：
 *   1. 用户主动选择，不自动放弃；2. 二次确认；3. 放弃的剩余字符不可恢复；
 *   4. 换包后只从新礼包 B 预占，不跨礼包混扣。
 * 确认文案固定（第七节给定），数字取自当前礼包剩余 + 下一份礼包快照。 */
const switchPackageConfirm=ref(false)
/** 换包确认文案（数字全部来自快照，不写死）。含本次预计消耗，让用户明确「确认即生成」。 */
const switchPackageText=computed(()=>{
  const cur=selectedPackage.value
  const nxt=nextPackage.value
  if(!cur||!nxt)return ''
  const remain=Math.max(0,Number(cur.available)||0)
  const days=Number(nxt.days)||0
  const chars=(Number(nxt.characters)||0).toLocaleString('en-US')
  const need=count.value
  return `当前礼包还剩 ${remain} 字，本次配音预计消耗 ${need} 字。切换后这 ${remain} 字将失效，改用下一份礼包（${days} 天、${chars} 字）生成，提交生成并成功预占后开始计时。确认切换吗？`
})
/** 换包确认按钮文案：明确「确认即立即生成配音」，不让人误以为只是切来源 */
const switchPackageButtonText=computed(()=>{
  const cur=selectedPackage.value
  const remain=Math.max(0,Number(cur?.available)||0)
  return `放弃 ${remain} 字并生成配音`
})

/* ---- 礼包差额提前提示（P1 #127） ----
 * 旧交互：要等点了「生成配音」才在报错里告诉用户礼包不够；
 * 新交互：选礼包来源且剩余 < 本次字数时，编辑区直接显示
 * 「当前礼包剩余 80 字，本次还差 31 字」，并给两条出路：
 *   a) 缩短文案——一键把文案截到礼包可用量以内（可继续手动调整）；
 *   b) 换用下一份有效礼包——打开换包确认（用户主动选择，不自动放弃旧礼包）。 */
const packageShortText=computed(()=>{
  if(!packageInsufficient.value)return ''
  const remain=packageAvailable.value.toLocaleString()
  const short=(count.value-packageAvailable.value).toLocaleString()
  return `当前礼包剩余 ${remain} 字，本次还差 ${short} 字`
})
/** 「换用下一份」入口可见性：礼包来源 + 使用中 + 不足 + 确实存在下一份待启用 */
const canOpenSwitchPackage=computed(()=>{
  const p=selectedPackage.value
  return quotaSource.value==='package'&&p?.state==='active'&&packageAvailable.value<count.value&&!!nextPackage.value
})
function openSwitchPackage(){switchPackageConfirm.value=true}
/** 缩短文案：把文案截断到礼包可用量以内（保留前 N 字），用户可继续编辑 */
function shortenTextToPackage(){
  const avail=packageAvailable.value
  if(avail<=0){toast('礼包已无可用字符');return}
  if(count.value<=avail)return
  s.text=s.text.slice(0,avail)
  generationError.value=''
  toast(`已缩短文案至 ${avail.toLocaleString()} 字，可继续调整`)
}

/** 切换额度来源。切到礼包但礼包额度也不够时，给出明确提示，不静默回退。 */
function toggleQuotaSource(){
  if(!invitePackages.value.length)return
  if(quotaSource.value==='member'){
    if(packageAvailable.value<=0){
      toast('暂无可用邀请礼包')
      return
    }
    quotaSource.value='package'
  }else{
    quotaSource.value='member'
  }
}
/** 确认弹窗状态 */
const packageConfirm=ref(false)
/** 用户已确认首用礼包（本会话内不再重复弹） */
let packageConfirmed=false
/** 用户已确认换包（本次生成带 switchPackage 标记，提交后重置） */
let packageSwitch=false

/** 提交生成前的统一校验 + 首用确认 + 换包确认。返回 true 表示可以继续提交。 */
function beforeGenerate():boolean{
  // 会员额度不足时优先引导切礼包，而不是直接报「不足」
  if(canSuggestPackage.value){
    generationError.value='会员额度不足，可切换使用邀请体验礼包'
    return false
  }
  // 当前礼包字符不足、但有下一份待启用礼包 → 引导换包（用户主动选择，不自动放弃）
  if(canSwitchPackage.value){
    switchPackageConfirm.value=true
    return false
  }
  if(packageInsufficient.value){
    generationError.value='邀请礼包字符不足，请切换会员额度或等待补充'
    return false
  }
  // 首次启用待启用礼包：弹确认（X 取自快照 days），确认后才真正提交
  if(needConfirmPackage.value&&!packageConfirmed){
    packageConfirm.value=true
    return false
  }
  return true
}
/** 用户在确认弹窗点了「确认使用」 */
function confirmPackageUse(){
  packageConfirm.value=false
  packageConfirmed=true
  generate()
}
/** 用户在确认弹窗点了「取消」：回到会员额度，不启用礼包 */
function cancelPackageUse(){
  packageConfirm.value=false
  quotaSource.value='member'
}
/** 用户确认换包：带上 switchPackage 标记提交，服务端在同一事务放弃旧+激活新 */
function confirmSwitchPackage(){
  switchPackageConfirm.value=false
  packageSwitch=true
  generate()
}
/** 用户取消换包：回到会员额度（或提示等待），不放弃当前礼包 */
function cancelSwitchPackage(){
  switchPackageConfirm.value=false
  quotaSource.value='member'
}


/* 卡片首次入场动效（Demo .enter-once）：只在本次会话第一次进入时挂类，播完即撤。
   不挂在 <view> 上直接写 animation，是因为切 Tab 回来会重播，看起来很吵；
   Demo 也是用一次性的 .enter-once 包裹实现。 */
const enterOnce=ref(false)
let enterTimer:any=null
onMounted(()=>{
 if(enterOnce.value)return
 enterOnce.value=true
 enterTimer=setTimeout(()=>{enterOnce.value=false},900)
})
onUnload(()=>{if(enterTimer)clearTimeout(enterTimer)})

/* —— 软键盘避让 ——
   固定栏与底部导航是 position:fixed，贴的是布局视口底边；
   软键盘弹出时收缩的是 visualViewport，布局视口不动，固定栏因此会被键盘压住。
   这里把「被键盘吃掉的高度」写进 --kb-inset，让 .generate-dock 抬到键盘上沿。
   只在 H5 生效（小程序与 App 没有 visualViewport，键盘由平台自身处理）；
   键盘收起时 --kb-inset=0、keyboard-open 移除，布局与未改动前完全一致。 */
const kbOpen=ref(false)
function applyKeyboardInset(){
 const vv=(typeof window!=='undefined'?(window as any).visualViewport:null) as any
 if(!vv){return}
 // 键盘高度 ≈ 布局视口高 - 视觉视口高 - 视觉视口相对布局视口的上偏移
 const inset=Math.max(0,Math.round((window.innerHeight-vv.height-vv.offsetTop)))
 const open=inset>80 // 小于 80px 的多半是地址栏收起，不当键盘处理
 kbOpen.value=open
 // 变量必须写在 .home-screen 上：.generate-dock 是它的后代，靠继承取值；
 // 写到 documentElement 上也能继承，但根节点的行内自定义属性在某些
 // uni-app H5 场景会被平台样式重写，落到最近的布局容器最稳。
 const host=(typeof document!=='undefined'?document.querySelector('.home-screen'):null) as any
 if(host){host.style.setProperty('--kb-inset',(open?inset:0)+'px')}
}
onMounted(()=>{
 // 标签折叠数量随窗口宽度变化（PC 3 个 / H5 按真实可用宽度算），
 // 所以必须在挂载时取一次，并在窗口尺寸变化时重算——
 // 否则从宽屏切到窄屏后仍按 3 个渲染，H5 上会把卡片挤爆。
 syncNarrow()
 try{uni.onWindowResize(syncNarrow)}catch(e){/* 小程序不支持时忽略，用初始值 */}
 // 窗口尺寸变化后重算「一行能放几个」：横竖屏切换、浏览器缩放都会走到这里。
 // #ifdef H5
 try{
  uni.onWindowResize(()=>{
   requestAnimationFrame(()=>{
    if(!pendingRecalibrate)return
    pendingRecalibrate=false
    measureTagRowWidth();recalibrateTagFit()
   })
  })
 }catch(e){/* 同上 */}
 // #endif
 // 宽度校准依赖真实 DOM（卡片渲染完成、字体就位）。
 // 用 requestAnimationFrame + 一次延时兜底，覆盖「数据晚到」和「字体后加载」两种时序。
 // #ifdef H5
 const raf=(cb:()=>void)=>requestAnimationFrame(()=>requestAnimationFrame(cb))
 raf(()=>{measureTagRowWidth();recalibrateTagFit()})
 setTimeout(()=>{measureTagRowWidth();recalibrateTagFit()},300)
 // #endif
 const vv=(typeof window!=='undefined'?(window as any).visualViewport:null) as any
 if(!vv)return
 vv.addEventListener('resize',applyKeyboardInset)
 vv.addEventListener('scroll',applyKeyboardInset)
 applyKeyboardInset()
})
// 音色列表 / 筛选结果变化后要重新校准：
// 换一批卡片，标签名的长短就变了，「能放几个」的答案也会变。
watch(()=>voiceList.value.length,()=>{
 // #ifdef H5
 requestAnimationFrame(()=>{measureTagRowWidth();recalibrateTagFit()})
 // #endif
})
onUnload(()=>{
 try{uni.offWindowResize(syncNarrow)}catch(e){/* 同上 */}
 const vv=(typeof window!=='undefined'?(window as any).visualViewport:null) as any
 if(!vv)return
 vv.removeEventListener('resize',applyKeyboardInset)
 vv.removeEventListener('scroll',applyKeyboardInset)
 const host=(typeof document!=='undefined'?document.querySelector('.home-screen'):null) as any
 if(host){host.style.removeProperty('--kb-inset')}
})
// —— 「我的」页展示口径（只影响展示，不改任何计算与发放规则）——
const endedOpen=ref(false)
const memberExpired=computed(()=>!!s.user&&member.value?.level!=='paid'&&member.value?.level!=='trial')
const cardTitle=computed(()=>{
 if(!s.user)return '未登录'
 const m=member.value
 if(m?.level==='paid')return m.planName||'正式会员'
 if(m?.level==='trial')return '体验会员'
 return s.user.membership==='expired'?'会员已到期':'暂无会员'
})
// 当前这一期（正式会员的本月字数，或注册体验）——取服务端摘要里的当期批次，避免多批次重复计入
const periodRow=computed(()=>{
 const m=member.value
 if(!m?.period)return null
 return {
  id:'p'+m.period.grantId,
  title:m.period.source==='trial'?'体验字数':'会员每月字数',
  remaining:Math.max(0,m.period.available),
  characters:m.period.characters,
  dateText:m.period.source==='trial'
   ?`体验有效至 ${m.period.endsAt?grantDate(m.period.endsAt):'—'}`
   :`本期有效至 ${m.period.endsAt?grantDate(m.period.endsAt):'—'}`,
 }
})
const grantLive=(g:any)=>g.status==='active'&&!g.expired&&!g.notStarted
// 仍在有效期内的赠送字数（人工补偿 / 兑换 / 开发夹具），与当期批次分开列
const extraRows=computed(()=>{
 const periodId=member.value?.period?.grantId
 return (grants.value?.items||[])
  .filter((g:any)=>g.source!=='plan'&&g.source!=='trial'&&grantLive(g)&&Number(g.id)!==Number(periodId))
  .map((g:any)=>({
   id:'x'+g.id,
   title:'赠送字数',
   remaining:Math.max(0,Number(g.remaining)||0),
   characters:Number(g.characters)||0,
   dateText:`有效至 ${grantDate(g.expiresAt)}`,
  }))
})
const activeRows=computed(()=>{
 const rows:any[]=[]
 if(periodRow.value)rows.push(periodRow.value)
 return rows.concat(extraRows.value)
})
// 卡片数字 = 明细分项之和，口径永远是「字」，不是自然月
const cardTotal=computed(()=>activeRows.value.reduce((n:number,r:any)=>n+r.remaining,0))
const cardUnit=computed(()=>member.value?.level==='trial'?'字':'字可用')
// 卡片配色：正式=暖金，体验=更淡奶油，到期=低饱和
const cardTone=computed(()=>member.value?.level==='trial'?'tone-trial':memberExpired.value?'tone-expired':'')
const cardPrefix=computed(()=>member.value?.level==='trial'?'还可配音':'')
const cardDateLabel=computed(()=>{
 const m=member.value
 if(!m)return ''
 if(m.level==='trial')return m.endsAt?`体验至 ${grantDate(m.endsAt)}`:''
 if(m.level==='paid')return m.endsAt?`有效期至 ${grantDate(m.endsAt)}`:''
 return ''
})
const usedUpNow=computed(()=>member.value?.level==='paid'&&!!member.value?.period&&member.value.period.available<=0)
const cardNotes=computed(()=>{
 const out:string[]=[]
 if(usedUpNow.value)out.push('本期字数已用完')
 const next=member.value?.nextRefreshAt
 if(member.value?.level==='paid'&&next)out.push(`下次字数到账：${grantDate(next)}`)
 return out
})
const cardAction=computed(()=>!s.user?'登录查看会员':memberExpired.value?'重新开通会员':'查看会员详情')
// 已结束记录：到期、被替代、未开始，全部收起来，默认折叠
const grantTitle=(g:any)=>g.source==='plan'?'会员每月字数':g.source==='trial'?'注册体验':'赠送字数'
// 已安排但还没生效：单独一组，注明生效时间，**不计入可用字数**
const pendingRows=computed(()=>{
 return (grants.value?.items||[]).filter((g:any)=>g.status==='active'&&!g.expired&&g.notStarted).map((g:any)=>({
  id:'w'+g.id,
  title:grantTitle(g),
  characters:Number(g.characters)||0,
  state:`${grantDate(g.startsAt)} 起生效`,
 }))
})
// 已结束：到期 / 被替代 / 撤销，原因分开写
const endedRows=computed(()=>{
 return (grants.value?.items||[])
  .filter((g:any)=>g.expired||(g.status&&g.status!=='active'))
  .map((g:any)=>{
   let reason=''
   if(g.status==='superseded')reason=g.source==='trial'?'已替代 · 已开通正式会员':'已替代'
   else if(g.status&&g.status!=='active')reason='已撤销'
   else reason=`已过期 · ${grantDate(g.expiresAt)}`
   return {id:'e'+g.id,title:grantTitle(g),reason}
  })
})

const expiry=computed(()=>s.user?.expiresAt?formatDate(s.user.expiresAt):'')
function formatDate(iso:string){const d=new Date(iso);return `${d.getFullYear()}.${String(d.getMonth()+1).padStart(2,'0')}.${String(d.getDate()).padStart(2,'0')}`}
function toast(title:string){uni.showToast({title,icon:'none'})}
function openWork(id:string){uni.navigateTo({url:'/pages/work/index?id='+id})}
// —— 作品列表的快速操作 ——
// 播放/下载都复用详情页已有的真实能力（playAudioDetailed 内含全局互斥与 iOS 修复；
// api.download 返回签名 URL，由 downloadAudio 交给各端适配器）。
// 不在列表里另造音频或伪造下载，也不因为点击列表操作而扣减字数。
const workPlayingId=ref(''),workStartingId=ref(''),workBusyId=ref('')
function workPlayable(w:any){return w.status==='succeeded'&&!w.demo&&!!w.audioUrl&&!isExpired(w.expiresAt)}
async function toggleWorkPlay(w:any){
 if(!workPlayable(w))return
 if(workPlayingId.value===w.id){stopAudio();workPlayingId.value='';return}
 workStartingId.value=w.id
 try{
  // 与音色试听、音乐试听互斥：同一时刻只响一路
  stopSample();stopMusicPreview()
  workPlayingId.value=w.id
  await playAudioDetailed(w.audioUrl)
 }catch(e){workPlayingId.value='';toast(store.message(e))}
 finally{workStartingId.value=''}
}
async function workDownload(w:any){
 if(!workPlayable(w)||workBusyId.value)return
 workBusyId.value=w.id
 try{const r=await api.download(w.id);await downloadAudio(r.url,r.filename);toast('已开始下载')}
 catch(e){toast(store.message(e))}
 finally{workBusyId.value=''}
}
function workReuse(w:any){
 if(generating.value||unconfirmed.value){toast('生成中不能复用作品');return}
 const apply=()=>{
  // 只回填文案与音色参数，不发起生成、不扣额度
  s.text=w.text||''
  if(w.voiceId&&s.voices.some((v:Voice)=>v.id===w.voiceId))s.voiceId=w.voiceId
  s.tab='create'
  toast('已带回原文案，可编辑后重新生成')
 }
 if(s.text.trim()&&s.text!==(w.text||''))uni.showModal({title:'将作品带回编辑器？',content:'当前草稿会被替换，不会立即发起生成。',confirmText:'带回编辑器',success:(r)=>{if(r.confirm)apply()}})
 else apply()
}
function go(path:string){uni.navigateTo({url:'/pages/'+path+'/index'})}
// 作品页「新建配音」：回到配音页并进入空白编辑态。
// 不直接清空现有草稿——用户可能正在写；有草稿时先确认，确认后才清。
// 与 workReuse 的区别：复用是「带回某篇文案」，新建是「要一张白纸」。
function startNew(){
 if(generating.value||unconfirmed.value){toast('当前有任务在生成，完成后再新建');return}
 const clear=()=>{s.text='';s.tab='create';toast('已新建空白配音')}
 if(s.text.trim())uni.showModal({title:'新建空白配音？',content:'当前草稿会被清空，不会立即发起生成，也不扣字数。',confirmText:'新建',cancelText:'留在草稿',success:(r)=>{if(r.confirm)clear()}})
 else clear()
}
async function changeTab(next:Tab){s.tab=next;stopSample();stopMusicPreview();stopAudio();if(next==='works'&&s.user)await loadWorks();if(next==='account'&&s.user)await loadGrants()}
async function loadWorks(){worksLoading.value=true;worksError.value='';try{works.value=await api.works()}catch(e){worksError.value=store.message(e)}finally{worksLoading.value=false}}
/* —— PC 首页下方模块（最近作品 / 快速体验 / 首次创作引导）——
   数据来自真实作品接口（与作品页同一个 api.works()），只取可播放成品的前 2 条，
   不复制 Demo 假数据、不展示他人作品；游客不请求该接口。
   加载失败只降级成一句话 + 重试，不打断创作区，也不把作品页的 worksError 搅在一起。 */
const recentWorks=ref<Work[]>([]),recentLoading=ref(false),recentError=ref('')
// 是否已完成过一次成功加载：用来区分「确认没有作品」与「还没读到」。
// 只用 recentWorks.length===0 判断会把「加载中」「加载失败」「真的没有」三种情况混成一种，
// 于是失败时也会显示「开始你的第一段配音」，等于把读不到当成了没作品。
const recentLoaded=ref(false)
async function loadRecentWorks(){
 if(!s.user){recentWorks.value=[];recentError.value='';recentLoaded.value=false;return}
 recentLoading.value=true;recentError.value=''
 try{
  const list=await api.works()
  // 只有「可播放」的成品适合放在首页；进行中/失败的留在作品页看进度
  recentWorks.value=list.filter((w:any)=>w.status==='succeeded'&&!w.demo&&!!w.audioUrl&&!isExpired(w.expiresAt)).slice(0,2)
  recentLoaded.value=true
 }catch(e){recentWorks.value=[];recentError.value=store.message(e);recentLoaded.value=false}
 finally{recentLoading.value=false}
}
/* 首页下方模块的五态判定（单一来源，模板只消费这一个 computed，避免各处条件写歪）：
   loading  —— 有 token、正在等 /v1/me。不得渲染游客模块，否则登录用户会先看到「快速体验」再闪成「最近作品」。
   guest    —— 确认未登录。展示快速体验。
   first    —— 已登录、成功读到、可播放作品为 0。展示首次创作引导（不是快速体验的复刻，文案要指向「完成第一份作品」）。
   works    —— 已登录、有可播放作品。展示最近作品。
   failed   —— 已登录、接口失败。展示重试，不当成「没有作品」。
   注意 loading 只在「有本地 token」时成立：无 token 时 refreshUser 立即返回 null，state.loading 也会很快结束，
   那一瞬间不算加载中，避免游客首屏多等一帧。 */
const homeBlock=computed<'loading'|'guest'|'first'|'works'|'failed'>(()=>{
 if(!s.user){
  // 有 token 但 user 还没落定 = 正在验身份
  if(session.get()&&s.loading)return 'loading'
  return 'guest'
 }
 if(recentLoading.value&&!recentLoaded.value)return 'loading'
 if(recentError.value)return 'failed'
 if(!recentLoaded.value)return 'loading'
 return recentWorks.value.length?'works':'first'
})

/* 「顶部已经有横幅占位」的唯一判据，供 .page-intro 决定是否让位。
   两种横幅都要算进来：
     · PC 游客  → pcGuestBanner（仅 PC）
     · PC 登录  → loggedTopBanner
     · H5 游客  → h5GuestBanner（走营销页 hero，不在这里，故排除）
   为什么单独抽一个 computed 而不是在模板里堆条件：
   模板里同时判三件事（homeBlock / CLIENT_DEVICE / 两个位置）极易漏一种组合，
   上次就是漏了登录态，导致横幅与文字标题同时出现。收敛成一个布尔量，只有一处口径。 */
const topBannerShown=computed(()=>{
 if(CLIENT_DEVICE==='pc'){
  if(homeBlock.value==='guest')return !!pcGuestBanner.value
  return !!loggedTopBanner.value
 }
 return false
})
// 快速体验卡片的两个动作都复用现有能力，不另开一套示例系统：
// 「选择示例」直接调 openSamples()（含已有文案时的替换确认与撤销），「浏览音色」走现有 tab 切换。
// 音色库本身就支持试听，选音色返回编辑器时 s.text 不动，所以文案天然保留。
function quickPickSample(){openSamples()}
function quickBrowseVoices(){changeTab('voices')}
function openWorksPage(){changeTab('works')}
// 时长：作品接口暂不返回秒数，这里用真实字符数 + 音色名作为元信息，不编造时长
function recentMeta(w:Work){return `${w.voiceName} · ${w.characters.toLocaleString()} 字 · MP3`}
// 失败必须与「真的没有额度」分开表达：
// 之前 catch 里把 grants 置 null 就完事，用户只看到「暂无字数额度」，
// 会误以为自己额度丢了。现在记下错误，界面给可重试的提示，
// 卡片数字仍用服务端摘要（member.period / member.available），不被失败拖成 0。
async function loadGrants(){grantsLoading.value=true;grantsError.value='';try{grants.value=await api.grants()}catch(e){grants.value=null;grantsError.value=store.message(e)}finally{grantsLoading.value=false}}
function grantDate(iso:string){const d=new Date(iso),p=(n:number)=>String(n).padStart(2,'0');return `${d.getFullYear()}.${p(d.getMonth()+1)}.${p(d.getDate())}`}
function selectVoice(v:Voice){if(unconfirmed.value){toast('请先确认上次提交结果');return false}s.voiceId=v.id;return true}
function choose(v:Voice){if(!selectVoice(v))return;s.tab='create';toast('已选择'+v.name)}
const playingId=ref(''),startingId=ref('')
let track:AudioHandle|null=null,sampleSeq=0
function stopSample(){sampleSeq++;if(track){track.stop();track=null}playingId.value='';startingId.value=''}
// 试听只播放，**不改变当前音色**。v1.1 合同明确「试听绝不修改应用到编辑器的 voiceId」。
// 换声音只发生在：音色库里点卡片（selectVoice）或点「选用」（choose）。
// 旧实现在这里先调 selectVoice，等于试听一下就把编辑器的音色换掉了，属于隐式副作用。
// 状态只由播放器事件推进：点击后是「连接中」，真正 onPlay 才是「播放中」；
// 每次点击带序号，快速切换时旧请求的回调不会覆盖新选择。
function toggleSample(v:Voice){
 if(!v.sampleUrl){toast('该音色暂无试听');return}
 if(playingId.value===v.id){if(track)track.pause();playingId.value='';return}
 stopSample()
 const seq=sampleSeq
 startingId.value=v.id
 track=playAudioTrack(v.sampleUrl,{
  onPlaying:()=>{if(seq!==sampleSeq)return;playingId.value=v.id;startingId.value=''},
  onPaused:()=>{if(seq!==sampleSeq)return;playingId.value=''},
  onEnded:()=>{if(seq!==sampleSeq)return;stopSample()},
  onError:(m:string)=>{if(seq!==sampleSeq)return;stopSample();toast(m)},
 })
}
// 当前音色卡上的试听：播的就是已选音色，同样不改选择
function previewCurrent(){if(voice.value)toggleSample(voice.value)}
function clearText(){if(generating.value||unconfirmed.value)return;s.text='';generationError.value=''}

/* ==================== 背景音乐 ====================
   规则要点：
   - 未选 = 不使用（独立关闭状态），不是「音乐音量 0 级」；
   - 「音乐音量」只作用于背景音乐，与人声音量 s.volume 完全独立、不互相换算；
   - 面板内试听**只播放音乐本体**，不叫「最终混音试听」——混音只在服务端生成时发生；
   - 试听复用 playAudioTrack（内含全局互斥 + iOS 修复），不另建播放器。 */
const musicLib=ref<MusicLibrary|null>(null),musicLoading=ref(false)
const musicPanel=ref(false),musicCatId=ref(''),musicUploading=ref(false),musicUploadPct=ref(0)
const musicPreviewId=ref(''),musicPreviewStarting=ref(false),musicStartingId=ref('')
// 面板打开时的「草稿选择」：取消面板不改变原选择，点「完成」才写回 store
const draft=ref<{source:'library'|'upload';id:string}|null>(null)
/* 声音调节（音量/音调）也走同一套草稿语义：
   打开时快照当前参数，滑杆只改草稿；取消、遮罩、返回键、关闭 X 均丢弃草稿，不写回。
   之前这里直接写 s.volume / s.pitch，拖一下就改了草稿参数且无法撤销，违反
   「取消、遮罩关闭、返回均不生效」。（音量档位映射与 mix-v4 未改动。） */
const settingsDraft=ref<{volume:number;pitch:number}|null>(null)
function openSettings(){if(generating.value||unconfirmed.value)return;settingsDraft.value={volume:s.volume,pitch:s.pitch};settings.value=true}
function closeSettings(){settings.value=false;settingsDraft.value=null}
function confirmSettings(){const d=settingsDraft.value;if(d){s.volume=d.volume;s.pitch=d.pitch;generationError.value=''}settings.value=false;settingsDraft.value=null}
// 返回键：面板开着时先收起面板（等同取消），不离开页面
onBackPress(()=>{if(samplePanel.value){closeSamples();return true}if(settings.value){closeSettings();return true}if(musicPanel.value){closeMusicPanel();return true}return false})
let musicTrack:AudioHandle|null=null,musicSeq=0
const MUSIC_LEVELS=[1,2,3,4,5] as const
const MUSIC_LEVEL_TEXT:Record<number,string>={1:'很轻',2:'较轻',3:'适中',4:'偏响',5:'较响'}
const musicOpen=computed(()=>!!musicLib.value?.enabled)
const musicUploadEnabled=computed(()=>!!musicLib.value?.enabled&&!!musicLib.value?.uploadEnabled)
const musicDefaultLevel=computed(()=>musicLib.value?.defaultLevel||2)
const musicLevel=computed(()=>s.music?.volume||musicDefaultLevel.value)
const musicLevelText=computed(()=>MUSIC_LEVEL_TEXT[musicLevel.value]||'较轻')
// 公共库 + 本人上传合成一个可选列表；本人素材打上 mine 标记，服务端只把归属信息回给自己
const allMusic=computed<MusicItem[]>(()=>{
 const lib=musicLib.value
 if(!lib)return []
 const mine=(lib.mine||[]).map(i=>({...i,mine:true}))
 return [...mine,...(lib.music||[])]
})
// 当前选中音乐：从列表回查，服务端只下发 previewUrl，不暴露文件路径
const musicPick=computed<MusicItem|null>(()=>{
 const m=s.music
 if(!m)return null
 const id=m.source==='library'?m.musicId:m.uploadId
 return allMusic.value.find(i=>String(i.id)===String(id))||null
})
const musicName=computed(()=>musicPick.value?.name||'已选音乐')
const musicItems=computed(()=>{
 if(!musicCatId.value)return allMusic.value
 // 本人上传素材没有分类归属，只在「全部」里出现，不塞进任何后台分类
 return allMusic.value.filter(i=>!i.mine&&String(i.categoryId)===String(musicCatId.value))
})
async function loadMusic(){
 if(musicLoading.value)return
 musicLoading.value=true
 try{
  musicLib.value=await api.musicLibrary()
 }catch(e){
  // 音乐库拉取失败不阻断配音主流程：按「未开放」处理，隐藏入口
  musicLib.value={enabled:false,reason:'',uploadEnabled:false,categories:[],music:[],mine:[],levels:[],maxMb:10,maxMinutes:10,defaultLevel:2}
 }finally{musicLoading.value=false}
}
// 播放状态一律由播放器事件推进，点击不动状态（与音色试听同一套约定）
function stopMusicPreview(){musicSeq++;if(musicTrack){musicTrack.stop();musicTrack=null}musicPreviewId.value='';musicPreviewStarting.value=false;musicStartingId.value=''}
function toggleMusicPreview(item:MusicItem){
 if(musicPreviewId.value===item.id){stopMusicPreview();return}
 stopSample()  // 与音色试听互斥：同一时刻只响一路
 stopMusicPreview()
 if(!item.previewUrl){toast('该音乐暂不可试听');return}
 const seq=musicSeq
 musicPreviewStarting.value=true;musicStartingId.value=item.id
 musicTrack=playAudioTrack(item.previewUrl,{
  onPlaying:()=>{if(seq!==musicSeq)return;musicPreviewId.value=item.id;musicPreviewStarting.value=false;musicStartingId.value=''},
  onPaused:()=>{if(seq!==musicSeq)return;musicPreviewId.value=''},
  onEnded:()=>{if(seq!==musicSeq)return;stopMusicPreview()},
  onError:(m:string)=>{if(seq!==musicSeq)return;stopMusicPreview();toast(m)},
 })
}
// 已选状态下的小试听：用同一个 toggle，指向已选条目
function toggleChosenPreview(){
 if(musicPick.value)toggleMusicPreview(musicPick.value)
 else openMusicPanel()
}
function openMusicPanel(){
 if(!musicOpen.value){toast(musicLib.value?.reason||'背景音乐暂未开放');return}
 if(generating.value||unconfirmed.value){toast('生成中不能更换背景音乐');return}
 stopMusicPreview()
 musicCatId.value=''
 const m=s.music
 draft.value=m?{source:m.source,id:String(m.source==='library'?m.musicId:m.uploadId)}:null
 musicPanel.value=true
 void loadMusic()
}
// 取消：只关面板，原选择原样保留（不出现「取消后变成未选」）
function closeMusicPanel(){musicPanel.value=false;draft.value=null;stopMusicPreview()}
function pickMusicDraft(source:'library'|'upload',id:string){draft.value={source,id}}
function draftActive(source:'library'|'upload',id:string){return draft.value?.source===source&&String(draft.value.id)===String(id)}
// 完成：更换失败时保留上一份有效选择（草稿指向的条目不存在就不写回）
function confirmMusic(){
 const d=draft.value
 if(!d){removeMusic();musicPanel.value=false;return}
 const item=allMusic.value.find(i=>String(i.id)===String(d.id))
 if(!item){toast('该音乐已不可用，请重新选择');return}
 const id=Number(item.id)||0
 s.music={source:d.source,...(d.source==='library'?{musicId:id}:{uploadId:id}),volume:s.music?.volume||musicDefaultLevel.value}
 musicPanel.value=false;draft.value=null;stopMusicPreview();generationError.value=''
}
// 移除 = 回到「不使用背景音乐」的独立关闭状态，不是把音量调到 0
function removeMusic(){s.music=null;stopMusicPreview();generationError.value=''}
function setMusicLevel(n:number){if(!s.music)return;s.music={...s.music,volume:n}}
// 提交用扁平字段：服务端按 musicSource/musicId/uploadId/musicVolume 解析
function musicPayload(){
 const m=s.music
 if(!m)return {musicSource:'none' as const}
 return {musicSource:m.source,musicId:m.musicId||0,uploadId:m.uploadId||0,musicVolume:m.volume}
}

/* ---------- 上传 MP3 ---------- */
// H5 用本地文件选择；小程序用聊天文件选择（chooseMessageFile），不承诺能任意读文件系统
function pickLocalFile():Promise<string>{
 return new Promise((resolve,reject)=>{
  // #ifdef H5
  uni.chooseFile({count:1,type:'all',extension:['.mp3','.MP3'],
   success:(r:any)=>{const f=r?.tempFiles?.[0]||r?.tempFilePaths?.[0];const p=typeof f==='string'?f:f?.path;if(p)resolve(p);else reject(new Error('未能读取所选文件'))},
   fail:(e:any)=>{reject(e)}})
  // #endif
  // #ifndef H5
  uni.chooseMessageFile({count:1,type:'file',extension:['mp3'],
   success:(r:any)=>{const f=r?.tempFiles?.[0];if(f?.path)resolve(f.path);else reject(new Error('未能读取所选文件'))},
   fail:(e:any)=>{reject(e)}})
  // #endif
 })
}
async function uploadMusicFile(){
 if(musicUploading.value||!musicLib.value)return
 if(!musicUploadEnabled.value){toast('当前未开放上传音乐');return}
 if(!store.requireLogin())return
 try{
  const path=await pickLocalFile()
  musicUploading.value=true;musicUploadPct.value=0
  const res=await api.uploadMusic(path,p=>{musicUploadPct.value=p})
  // 上传成功后重新拉库，把这份素材并入本人列表并直接预选（仍需用户点「完成」确认）
  await loadMusic()
  draft.value={source:'upload',id:String(res.id)}
  toast('已上传，可选用')
 }catch(e:any){
  // chooseFile 的失败多半是用户主动取消，不弹错误
  const msg=String(e?.errMsg||e?.message||'')
  if(/cancel/i.test(msg))return
  const code=(e as any)?.code||''
  // 服务端校验失败的三种情况分别提示（大小 / 格式 / 时长），其余走通用文案
  if(code==='MUSIC_TOO_LARGE')toast('文件超过大小上限')
  else if(code==='MUSIC_TOO_LONG')toast('音乐超过时长上限')
  else if(code==='MUSIC_FORMAT_INVALID'||code==='MUSIC_NOT_DECODABLE')toast('不是可用的 MP3 文件')
  else toast(store.message(e)||'上传失败，请重试')
 }finally{musicUploading.value=false;musicUploadPct.value=0}
}
function musicDuration(ms:number){const t=Math.max(0,Math.round(ms/1000));return Math.floor(t/60)+':'+String(t%60).padStart(2,'0')}

async function generate(){
 if(generating.value)return;if(activeWork.value&&['queued','running'].includes(activeWork.value.status)){openWork(activeWork.value.id);return}if(!s.text.trim()){generationError.value='先输入一段文案，再生成配音';return}if(!store.requireLogin())return
 if(count.value>(s.config?.maxTextLength||2000)){generationError.value='文案超过单次长度限制';return}
 // V1.1：额度校验改为「按当前选择的来源」，并在此统一走首用确认。
 // 默认会员额度；切到礼包后按礼包可用量判定；会员不足且可用礼包时引导切换。
 if(!beforeGenerate())return
 const fingerprint=JSON.stringify([s.text,s.voiceId,s.speed,s.volume,s.pitch,s.music?.source||'none',s.music?.musicId||s.music?.uploadId||0,s.music?.volume||0,quotaSource.value,packageSwitch]);if(unconfirmed.value&&pendingFingerprint!==fingerprint){generationError.value='上次提交结果尚未确认，请恢复原参数重试或到作品中核查';return}
 generating.value=true;generationError.value='';if(!unconfirmed.value){generationKey=key();pendingFingerprint=fingerprint}unconfirmed.value=true
 const doSwitch=packageSwitch;packageSwitch=false
 try{activeWork.value=await api.generate({text:s.text,voiceId:s.voiceId,speed:s.speed,volume:s.volume,pitch:s.pitch,...(quotaSource.value==='package'?{quotaSource:'package'}:{}),...(doSwitch?{switchPackage:true}:{}),...musicPayload()},generationKey);unconfirmed.value=false;polls=0;
  // 拿到任务立即落盘「同一次操作标识」，刷新/杀进程后还能找回这个任务
  activeTask.write(activeWork.value.id,s.user?.id||'');await pollTask()}catch(e){unconfirmed.value=e instanceof ApiError&&e.uncertain;generationError.value=store.message(e)+(unconfirmed.value?'；重试将复用原请求编号，也可先去作品核查':'');generating.value=false}
}
async function pollTask(){if(!activeWork.value||!pageVisible)return;if(pollTimer)clearTimeout(pollTimer);try{const w=await api.work(activeWork.value.id);activeWork.value=w;if(w.status==='succeeded'||w.status==='failed'){generating.value=false;activeTask.clear();if(w.status==='failed')generationError.value=w.error||'生成失败，请重试';await store.refreshUser();
 // 生成成功后把首页「最近作品」也刷新，避免新作品要等重新进页面才出现
 if(w.status==='succeeded')void loadRecentWorks();return}if(++polls>=60){generating.value=false;generationError.value='任务仍在处理，可前往作品查看。请勿重复提交。';activeTask.write(w.id,s.user?.id||'');return}if(pageVisible)pollTimer=setTimeout(pollTask,1500)}catch(e){generating.value=false;generationError.value=store.message(e)+'；可在作品中查看任务，避免重复提交'}}
/* 任务恢复：刷新 H5、或小程序被杀掉重开后，凭本地保存的同一次操作标识
   向服务端查这个任务的真实状态，而不是假装成功、也不是直接判失败。
   - 仍在排队/进行 → 继续轮询，主界面显示进度入口
   - 已成功/已失败 → 按真实结果收尾，不自动再次生成
   - 查不到（换了账号/任务被清理）→ 安静丢弃本地记录，不弹错误 */
const activeWorkRunning=computed(()=>!!activeWork.value&&(activeWork.value.status==='queued'||activeWork.value.status==='running'))
const activeWorkHint=computed(()=>{
 const w=activeWork.value
 if(!w)return ''
 if(w.status==='queued')return '任务排队中，开始后会显示进度；离开页面也会继续，回来后仍可在这里查看。'
 if(w.status==='running')return '正在生成中，离开页面也会继续，回来后仍可在这里查看。'
 if(w.status==='failed')return w.error||'本次未生成成功，文案已保留，可直接修改后再生成。'
 return ''
})
async function restoreTask(){
 if(!s.user)return
 const rec=activeTask.read(s.user.id)
 if(!rec)return
 try{
  const w=await api.work(rec.taskId)
  activeWork.value=w
  if(w.status==='queued'||w.status==='running'){generating.value=true;polls=0;await pollTask()}
  else{activeTask.clear();if(w.status==='failed')generationError.value=w.error||'上次生成失败，可带回文案继续编辑'}
 }catch{activeTask.clear()}
}
function pausePage(){pageVisible=false;if(pollTimer)clearTimeout(pollTimer);pollTimer=null;stopSample();stopMusicPreview();stopAudio()}
onShow(async()=>{pageVisible=true;
// #ifdef MP-WEIXIN
syncCapsule();
// #endif
// 首次进入（或上次初始化失败）走完整初始化；之后每次回到前台只轻量刷新，
// 不清空正在编辑的文案、不重置已选音色、不打断正在播放的试听
if(!booted||s.error){booted=true;await store.initialize();void loadMusic()}else{await store.refreshConfig();if(session.get())await store.refreshUser();void loadMusic()}
if(s.tab==='works'&&s.user)await loadWorks();if(s.user)void loadRecentWorks();if(activeWork.value&&['queued','running'].includes(activeWork.value.status)){generating.value=true;polls=0;await pollTask()}else if(s.user&&!activeWork.value){await restoreTask()}})
onHide(pausePage);onUnload(pausePage)
</script>
<template>
 <view class="screen home-screen diffuse-home" :class="{'keyboard-open':kbOpen}">
  <!-- 移动端顶栏（Demo .topbar/.mobile-brand）：PC 由左侧全高侧栏承接，此条在 ≥960px 隐藏 -->
  <view class="app-head mobile-only" :style="headStyle"><view class="brand"><view class="brand-mark"><BoxIcon name="audio-lines" light /></view><text>{{productName}}</text></view></view>
  <PageState :loading="s.loading&&!s.config" :error="s.error" @retry="store.initialize" />
  <template v-if="s.config&&!s.error">
   <!-- PC 应用外壳：一个真实的居中圆角容器，包住「侧栏 + 工作区」两列。
        为什么需要这层真实 DOM 而不是给 .home-screen 加圆角/阴影：
        手机端 .home-screen 必须保持全宽铺满（否则底部导航与 H5 卡片会被裁），
        而桌面需要「壳居中 + 壳内两列 + 壳外灰底」。
        新增一层 div 是最干净的隔离方式——手机端这层用 display:contents
        从布局中"消失"（见基础层 .app-shell 注释），
        桌面媒体查询里才把它变成真实的 flex 卡片。 -->
   <view class="app-shell">
   <!-- Desktop 全高侧栏（Demo .sidebar）：白色、Logo 在顶部、活动入口在底部会员区。
        移动端不渲染（Demo 同为 display:none），手机仍走底部 tab。 -->
   <view class="app-sidebar desktop-only">
    <view class="brand sidebar-brand"><view class="brand-mark"><BoxIcon name="audio-lines" light/></view><text>{{productName}}</text></view>
    <view class="sidebar-nav">
     <!-- ★ tabindex="0" 必须显式写：uni-app 把 <button> 编译成 <uni-button> 时会带上
          tabindex="-1"，键盘 Tab 序列直接跳过整条侧栏（实测 Tab 60 次只在 work 区
          textarea 与 body 之间循环）。这会让下面 :focus-visible 的焦点环彻底空转——
          规则在、但元素永远拿不到焦点。
          用 <button> + aria-current 本来就是为了可访问性（原生语义 + 回车/空格触发），
          补回 0 才是原本的设计意图。 -->
     <button v-for="item in tabs" :key="item.id" class="side-nav-item" :class="{active:tab===item.id}" tabindex="0" hover-class="none" :aria-current="tab===item.id?'page':undefined" @tap="changeTab(item.id)"><BoxIcon :name="item.icon" :size="21"/><text>{{item.name}}</text></button>
    </view>
    <view class="sidebar-bottom">
     <!-- V5.2 PC 游客首购宣传位：卖的是「真实活动的折扣」，不是一句写死的文案。
          三个前提同时成立才渲染，任一不满足整块消失：
            ① 后台打开了 pc_first_purchase_discount 且未过期
            ② 后端确认线上确有 audience=first_paid 且正在运行的活动，并算好了折扣价
            ③ 当前用户仍是首购人群（home.promo.firstPurchase）——已付费会员不会看到承诺
          价格文字全部来自服务端（priceText/originalText），前端不自己乘折扣，
          避免页面写 5 折而结算按原价。点击跳会员页，金额仍由服务端下单时重算。 -->
     <view v-if="firstPurchasePos&&isFirstPurchaseAudience" class="rail-firstbuy" hover-class="none" @tap="openBannerTarget(firstPurchasePos.clickTarget)">
      <view class="fb-tag"><BoxIcon name="ticket-percent" :size="14"/><text>首购专享</text></view>
      <!-- 折扣标签由服务端下发（如「5 折」），它本身是给「独立成块展示」用的，
           直接嵌进句子会变成「首购会员享5 折优惠」，数字与「折」之间多一个空格。
           这里的 inlineLabel 只做展示层的空白压缩，不改服务端值：
           服务端那份仍按原样用于价格区/后台，二者职责不同。 -->
      <view class="fb-title">{{firstPurchasePos.discountLabel?('首购会员享'+firstPurchasePos.discountLabel.replace(/\s+/g,'')+'优惠'):'首购会员享优惠'}}</view>
      <view class="fb-price">
       <text v-if="firstPurchasePos.originalText" class="fb-orig">{{firstPurchasePos.originalText}}</text>
       <text class="fb-now">{{firstPurchasePos.priceText}}</text>
       <text class="fb-unit">起</text>
      </view>
      <view class="fb-hint">登录后确认首购资格</view>
      <view class="fb-cta"><text>去看看</text><BoxIcon name="arrow-up-right" :size="12"/></view>
     </view>
     <!-- 活动入口下沉到侧栏底部会员区：沿用后台真实 promo 文案/价格/跳转，不硬编码优惠。
          Demo .rail-member 结构是「图标 + 标题」「说明」「整宽按钮」三行，
          旧实现只有两行纯文字，缺图标与标题层级，看起来像一段灰底说明。 -->
     <view v-if="home.promo" class="rail-member" :class="{'is-member':home.promo.memberState==='paid'}" hover-class="none" @tap="openPromo">
      <view class="member-top"><BoxIcon :name="home.promo.memberState==='paid'?'ticket-percent':'audio-lines'" :size="15"/><text>{{home.promo.label}}</text></view>
      <text class="member-sub">{{home.promo.cta}}</text>
      <view class="member-cta"><text>{{home.promo.button||'查看会员权益'}}</text><BoxIcon name="arrow-up-right" :size="13"/></view>
     </view>
     <!-- 侧栏底部帮助入口（Demo .sidebar-footer）：走现有帮助页，不是假 toast -->
     <button class="sidebar-footer" hover-class="none" @tap="openHelpPage"><view class="online-dot"/><text>帮助与使用说明</text><BoxIcon name="arrow-up-right" :size="13"/></button>
    </view>
   </view>
   <view class="app-main">
    <!-- 产品顶栏（Demo header.topbar）：工作空间面包屑 + 可用字数 + 帮助 + 账号。
         注意：Demo 顶部那条 28px「交互原型」提示条是演示外壳，已按纠偏指令删除；
         这一条是正常产品 UI，之前连同演示条一起被误删，现在按 Demo 结构恢复，
         数据全部走真实业务字段（额度用 quotaText，游客不给假数字）。 -->
    <view class="topbar desktop-only">
     <view class="crumb">工作空间<text class="crumb-sep">/</text><text class="crumb-cur">{{crumbName}}</text></view>
     <view class="top-actions">
      <button class="balance-chip" hover-class="none" @tap="go('member')"><BoxIcon name="receipt-text" :size="15"/><text>{{memberAllReserved?'生成中，暂无可用字符':(quotaKnown?'可用 '+quotaText+' 字':'登录后确认可用字数')}}</text></button>
      <button class="icon-btn" hover-class="none" aria-label="帮助与说明" @tap="openHelpPage"><BoxIcon name="file-text" :size="19"/></button>
      <button class="profile-icon" hover-class="none" aria-label="查看我的账户" @tap="go('account')"><BoxIcon name="user-round" :size="18"/></button>
     </view>
    </view>
    <view v-if="tab==='create'">
     <!-- V5.1：PC 游客顶部只放一张完整新人图，替换 .page-intro（不是叠加）。
          图里已含全部文案，所以这里不再渲染标题/副标题/kicker，避免同一屏出现两遍营销。
          mode 用 scaleToFill：高度与 object-fit 全部交给 CSS。
          widthFix 会让 uni 行内写死 height:auto 把 object-fit 顶掉；
          aspectFill 编译成 cover，在偏宽的容器里会把猫头裁掉。 -->
     <view v-if="homeBlock==='guest'&&pcGuestBanner&&CLIENT_DEVICE==='pc'" class="guest-banner is-pc">
      <image class="guest-banner-img" :src="resolveMediaUrl(pcGuestBanner.image)" mode="scaleToFill" :aria-label="'新人专享体验'" @tap="openBannerTarget(pcGuestBanner.clickTarget)"/>
     </view>
     <!-- PC 登录后的常规广告：同一位置只出现一次，登录态不再显示游客新人图。
          ★ V5.3 修复（图1 根因）：这里必须带 CLIENT_DEVICE==='pc'，与上面游客位同一条件。
          之前漏了这个守卫，于是「桌面 UA + 窄视口」这种组合（含浏览器把窗口拖窄、
          窄屏 Windows 平板）会出现：detectTerminal() 按 UA 判成 'pc'，
          后端因此下发 pc_logged_title_banner（7:1 的 PC 横图 1200×170），
          而 CLIENT_DEVICE 按视口宽度 500<960 判成 'h5'，页面走手机布局——
          PC 横图落进手机宽度后用 .guest-banner.logged 的 height:140px + object-fit:cover
          被裁到只剩左侧 45%，放大成一条「形态不正确的新人横幅」。
          设备判定必须与布局判定同源：CLIENT_DEVICE 说这是手机布局，就不该塞 PC 位的图。 -->
     <view v-else-if="homeBlock!=='guest'&&CLIENT_DEVICE==='pc'&&loggedTopBanner" class="guest-banner logged">
      <image class="guest-banner-img" :src="resolveMediaUrl(loggedTopBanner.image)" mode="scaleToFill" @tap="openBannerTarget(loggedTopBanner.clickTarget)"/>
     </view>
     <!-- 紧凑页面标题（Demo .page-intro）：仅标题 + 副标题 + 右侧说明，不再有旧两行宣传 Hero 与图片占位。
          「好声音」是真实 DOM 节点（.highlight），荧光下划线由它的伪元素绘制；
          旧实现只在 CSS 里写伪元素、DOM 里没有该节点，所以从未显示过。
          让位条件要同时覆盖两种横幅：游客位（guestTopBanner）与登录态位（loggedTopBanner）。
          之前只判游客位，结果登录态出现「横幅 + 文字标题」两段营销叠在同一屏。 -->
     <view v-if="!topBannerShown" class="page-intro">
      <view class="intro-text">
       <!-- 小标题（kicker）：后台 home.hero_kicker + 开关 + 新客资格三重判断，任一不满足整行不渲染。
            它放在标题上方，因此必须在 v-if 里判空——留一个空 flex 行会让标题整体下移，
            出现「有时高 20px、有时不高」的跳动。 -->
       <text v-if="heroKicker" class="intro-kicker">{{heroKicker}}</text>
       <text v-if="heroTitlePlain||heroHighlight" class="intro-title"><text v-if="heroTitlePlain" class="intro-plain">{{heroTitlePlain}}</text><text v-if="heroHighlight" class="highlight">{{heroHighlight}}</text></text>
       <text v-if="heroSubtitle" class="intro-sub">{{heroSubtitle}}</text>
      </view>
      <view v-if="heroAside" class="intro-aside"><BoxIcon name="shield-check" :size="14"/><text>{{heroAside}}</text></view>
     </view>

     <view class="create-body" :class="{'enter-once':enterOnce}">

      <!-- v1.1 双栏：左「配音文案」编辑卡、右「当前音色/声音调节/背景音乐」设置卡。
           两卡各自一张完整白卡（独立圆角、顶边对齐、间距 20px），不做活动条下的拼接大板。
           手机单列，阅读顺序仍为 文案 → 音色 → 调节 → 音乐。 -->
      <!-- V5.1 H5 游客营销页：同一路由，未登录不渲染编辑器。
           结构固定为 新人整图 → 精选音色试听 → 登录开始创作 → 配音示例，
           顶部品牌条沿用 .app-head（明黄底已在样式里），不另做欢迎页。
           只在 H5 生效（desktop-only 反向：mobile-only），PC 游客仍有编辑器。 -->
      <view v-if="homeBlock==='guest'" class="guest-market mobile-only">
       <!-- ① 新人整图：后端下发才渲染；整张 <image>，不叠文案/图标 -->
       <view v-if="h5GuestBanner" class="guest-market-hero">
        <image class="guest-banner-img" :src="resolveMediaUrl(h5GuestBanner.image)" mode="widthFix" @tap="openBannerTarget(h5GuestBanner.clickTarget)"/>
       </view>
       <!-- ② 精选音色：每条都能真实试听（sampleUrl 由服务端下发，与登录无关） -->
       <view class="guest-market-card panel">
        <view class="gm-head">
         <text class="gm-title">精选音色</text>
         <button class="gm-more" hover-class="none" @tap="changeTab('voices')"><text>更多音色</text><BoxIcon name="chevron-right" :size="13"/></button>
        </view>
        <text class="gm-lead">听到满意的声音，再开始制作</text>
        <view v-for="v in guestVoices" :key="v.id" class="gm-voice">
         <view class="gm-voice-avatar">
          <image v-if="v.cover" class="gm-cover" :src="resolveMediaUrl(v.cover)" mode="aspectFill"/>
          <BoxIcon v-else :name="v.icon||'mic'" :size="18"/>
         </view>
         <view class="gm-voice-main">
          <text class="gm-voice-name">{{v.name}}</text>
          <text class="gm-voice-desc">{{v.description}}</text>
         </view>
         <button class="gm-try" hover-class="none" :aria-label="'试听 '+v.name" @tap="toggleSample(v)">
          <BoxIcon :name="startingId===v.id?'loader-circle':(playingId===v.id?'pause':'play')" :size="13"/><text>{{playingId===v.id?'暂停':'试听'}}</text>
         </button>
        </view>
       </view>
       <!-- ③ 登录开始创作：唯一主 CTA，按钮用品牌明黄 #FFE500 -->
       <button class="gm-cta" hover-class="none" @tap="guestLogin"><text>登录后开始创作</text><BoxIcon name="arrow-right" :size="16"/></button>
       <!-- ④ 配音示例：与编辑器同一个示例库，游客点击引导登录 -->
       <view v-if="guestSamples.length" class="guest-market-card panel">
        <view class="gm-head">
         <text class="gm-title">配音示例</text>
         <text class="gm-hint">试听实际作品效果</text>
        </view>
        <view v-for="(sp,i) in guestSamples" :key="sp.id||i" class="gm-sample" @tap="guestPickSample">
         <view class="gm-sample-icon"><BoxIcon name="file-text" :size="16"/></view>
         <view class="gm-sample-main">
          <text class="gm-sample-title">{{sp.title||sp.text}}</text>
          <text class="gm-sample-meta">{{sp.category||'示例'}}</text>
         </view>
         <view class="gm-sample-go"><BoxIcon name="chevron-right" :size="14"/></view>
        </view>
       </view>
      </view>

      <!-- 编辑器：H5 游客由上面的 .guest-market 营销页替代，不渲染；PC 游客仍要能用。
           所以这里只排除「移动端 + 游客」这一种组合——PC 游客保留完整编辑器，
           否则顶部换完整图之后下面会是一大片空白，游客连试用的入口都没有。
           设备判定沿用 CLIENT_DEVICE（与顶部整图的 is-pc / is-h5 同一来源）。 -->
      <view v-if="!(homeBlock==='guest'&&CLIENT_DEVICE==='h5')" class="creation-grid">
       <!-- ★ V5.3 改造：H5 登录态「黑色信息栏」，不再是独立大黑卡。
            参考旧版 H5：黑色信息条在上、白色文案输入区在下，两者属于**同一个连续卡片**，
            之间没有缝；黑栏只有顶部圆角，白卡承担底部圆角。
            横向单行、垂直居中：左「会员权益信息」、右「真实价格 / 查看权益入口」。
            为什么连体：旧版把黑卡与白卡做成两张独立卡片（中间 12px 缝、黑卡四角全圆），
            视觉上像「一块介绍横幅 + 下面一块编辑器」，与参考图不符；
            黑栏的职责是给文案编辑器分区，应当与输入区是一个整体。
            ⚠️ 桌面端不需要任何特殊处理：.editor-card 自己就是 .creation-grid 的网格子项
            （占左列、stretch 到行高），内部 flex 列让 .editor-panel 用 flex:1 铺满；
            PC 下黑栏根本不渲染，所以「连体圆角」规则不会命中，白卡仍是完整 20px 圆角。 -->
       <view class="editor-card">
        <view v-if="CLIENT_DEVICE==='h5'&&editorBanner.enabled" class="editor-hero" :style="{background:editorBanner.bg}">
         <!-- 左：会员权益信息。运营配置优先（home editor_banner_title）；
              运营留空时回落到**真实会员身份**——不让任何一句「免费体验 N 天」被写死在代码里。 -->
         <view class="eh-main"><BoxIcon name="audio-lines" light/><text class="eh-title">{{barLeftText}}</text></view>
         <!-- 右：真实会员价格 / 查看权益入口，取自后端下发的 home.promo。
              正式会员是「有效期至 YYYY-MM-DD」，其余人群是「月会员 ¥X」（X 为服务端到手价）。
              拿不到 promo 时整块不渲染 —— 宁可右侧留白，也不给一个编造的价格。 -->
         <button v-if="barRightText" class="eh-entry" hover-class="none" :aria-label="'查看会员权益'" @tap="openPromo">
          <text class="eh-price">{{barRightText}}</text><BoxIcon name="chevron-right" :size="13"/>
         </button>
        </view>
        <view class="panel editor-panel">
        <view class="panel-title"><text class="panel-h2">配音文案</text><text class="saved" :class="'saved-'+draftState"><BoxIcon :name="draftState==='saving'?'loader-circle':'check'" :size="13"/><text>{{draftStateText}}</text></text></view>
        <view class="editor-tools">
         <!-- 「配音示例」是唯一入口：点开才是列表，不把示例卡片铺在编辑器里。
              旧的「试试示例 / 填入示例」那条单文案已并入列表面板（见 sampleList 注释），
              所以这里不再有第二个 chip —— 一个入口，一个名字。 -->
         <button v-if="sampleAvailable" class="template-chip" hover-class="none" :disabled="generating||unconfirmed" @tap="openSamples"><BoxIcon name="layers" :size="13"/><text>配音示例</text></button>
         <button v-if="s.text" class="template-chip" hover-class="none" @tap="s.text=''"><BoxIcon name="trash-2" :size="13"/><text>清空</text></button>
         <!-- 撤销只出现一次，用后即消失：保留一次撤销，不做无限历史（无限历史会让人不敢点示例） -->
         <button v-if="sampleUndo!==null" class="template-chip undo-chip" hover-class="none" @tap="undoSample"><BoxIcon name="undo-2" :size="13"/><text>撤销替换</text></button>
        </view>
        <view class="text-wrap">
         <textarea v-model="s.text" class="editor-text" :maxlength="s.config.maxTextLength" :placeholder="home.input.placeholder" :disabled="generating||unconfirmed" :aria-invalid="!!generationError" @input="generationError=''"/>
         <text class="editor-count" :class="{over:count>s.config.maxTextLength}">{{count}} / {{s.config.maxTextLength.toLocaleString()}}</text>
        </view>
        <!-- 卡内底部：消耗摘要 + 生成操作（Demo .generate-line），按钮在卡内右下 190×48。
             手机上这一整块由 CSS 隐藏（.editor-bottom），生成操作只在底部固定栏出现一次，
             两端共用同一个 generate()，不存在两个按钮各自发请求的路径。 -->
        <view class="editor-bottom">
         <!-- 额度来源选择（V1.1）：有邀请礼包才显示；默认会员额度，可主动切礼包 -->
         <view v-if="invitePackages.length" class="quota-source-row">
          <view class="quota-source-tabs">
           <button class="quota-source-tab" :class="{active:quotaSource==='member'}" hover-class="none" @tap="quotaSource='member'">
            <BoxIcon name="receipt-text" :size="13"/><text>会员额度</text>
           </button>
           <button class="quota-source-tab" :class="{active:quotaSource==='package'}" hover-class="none" @tap="toggleQuotaSource">
            <BoxIcon name="gift" :size="13"/><text>邀请体验礼包</text>
           </button>
          </view>
          <text v-if="quotaSource==='package'" class="quota-source-meta">
           {{selectedPackage?.days}} 天 · {{selectedPackage?.state==='active'?'使用中':'待启用'}}
          </text>
         </view>
         <!-- 额度行：本次预计消耗 + 可用额度，两条业务含义不同但都是「字数」，
              统一用同一字号与数值强调，方便一眼对上，不在多处重复同一句话。 -->
         <view class="usage-line">
          <text class="usage-item">本次预计消耗 <text class="usage-strong">{{count.toLocaleString()}}</text><text> 字</text></text>
          <text class="usage-dot" aria-hidden="true">·</text>
          <text class="usage-item">{{quotaLineText}}</text>
          <text v-if="!quotaKnown" class="usage-login" @tap="go('login')">去登录</text>
         </view>
         <!-- 礼包差额提前提示（P1 #127）：不等点生成才报错，编辑时就给出缺口与两条出路 -->
         <view v-if="packageShortText" class="quota-short-hint" role="alert">
          <BoxIcon name="circle-alert" :size="13"/>
          <text class="quota-short-text">{{packageShortText}}</text>
          <button class="quota-short-act" hover-class="none" :disabled="generating||unconfirmed" @tap="shortenTextToPackage"><text>缩短文案</text></button>
          <button v-if="canOpenSwitchPackage" class="quota-short-act is-primary" hover-class="none" :disabled="generating||unconfirmed" @tap="openSwitchPackage"><text>换用下一份礼包</text></button>
         </view>
         <view class="generate-line">
          <text class="generate-note"><BoxIcon name="shield-check" :size="13"/><text>{{failNoteText}}</text></text>
          <button class="primary generate-btn" hover-class="none" :disabled="generating||!voice||overLimit" :loading="generating" @tap="generate"><BoxIcon v-if="!generating" name="audio-lines" :size="18"/><text class="generate-label">{{generating?'正在生成…':unconfirmed?'重试确认任务':'生成配音'}}</text><BoxIcon v-if="!generating" name="arrow-right" :size="15"/></button>
         </view>
         <view v-if="generationError" class="form-error" role="alert">{{generationError}}</view>
        </view>
       </view>
       </view>

       <view class="panel settings-panel">
        <!-- ① 当前音色：真实封面 + 名称 + 简介 + 试听 / 换音色
             ⚠️ 推荐标识上提到名称行（.voice-name-row），不再占右上角的标签位，
             也不再在下方标签行重复一次——同一张卡里「推荐」只出现一次。 -->
        <view class="section-label"><text class="section-h2">当前音色</text></view>
        <view v-if="voice" class="voice-current">
         <view class="voice-cover-avatar">
          <image v-if="voice.cover&&!coverBroken[voice.id]" class="cover-img" :src="resolveMediaUrl(voice.cover)" mode="aspectFill" @error="onCoverError(voice.id)"/>
          <BoxIcon v-else :name="voice.icon||'mic'" :size="22"/>
         </view>
         <view class="voice-main">
          <view class="voice-name-row">
           <text class="voice-name">{{voice.name}}</text>
           <VoiceTagPill v-if="recommendTagOf(voice)" :name="recommendTagOf(voice).name" :icon-key="recommendTagOf(voice).iconKey" :bg-color="recommendTagOf(voice).bgColor" :text-color="recommendTagOf(voice).textColor" size="mini" :max-text-width="54"/>
          </view>
          <!-- 简介色来自该音色专属配置，仅影响这段文字，不改卡片底色/名称/标签。
               没有简介时整行不渲染，不留空白把调音区往下推。 -->
          <text v-if="hasIntro(voice)" class="voice-desc" :style="{color:introColorOf(voice)}">{{voice.description}}</text>
          <!-- 下方标签行：推荐标识已上提到名称行，这里只放属性/场景类标签 -->
          <view v-if="cardTagPool(voice).length" class="current-tags">
           <VoiceTagPill v-for="t in cardTagPool(voice).slice(0,2)" :key="t.id" :name="t.name" :icon-key="t.iconKey" :bg-color="t.bgColor" :text-color="t.textColor" size="h5" :max-text-width="62"/>
           <text v-if="cardTagPool(voice).length>2" class="current-tags-more">+{{cardTagPool(voice).length-2}}</text>
          </view>
         </view>
         <view class="preview-row">
          <button class="preview-btn" hover-class="none" :aria-label="sampleLabel(voice)" :disabled="!voice.sampleUrl" @tap="previewCurrent"><BoxIcon :name="startingId===voice.id?'loader-circle':'play'" :size="13"/><text>{{sampleLabel(voice)}}</text></button>
          <button class="voice-change" hover-class="none" aria-label="更换音色" @tap="changeTab('voices')"><text>换音色</text></button>
         </view>
        </view>
        <view v-else class="voice-empty"><BoxIcon name="mic" :size="18"/><text>暂无可用音色，暂不能生成配音</text></view>

        <view class="settings-divider"/>
        <!-- ② 声音调节：三个摘要项 + 统一调节入口（参数范围与提交契约不变） -->
        <view class="section-label"><text class="section-h2">声音调节</text><button class="setting-edit" hover-class="none" :disabled="generating||unconfirmed" @tap="openSettings"><BoxIcon name="sliders-horizontal" :size="13"/><text>调节</text></button></view>
        <!-- 手机端：三参数紧凑状态栏（图标 + 名称 + 实时数值），替代原来的一行纯文本摘要。
             为什么换成带图标的网格：纯文本 "语速 1.0× · 音量 100% · 音调 标准" 三项权重相同、
             没有视觉锚点，扫读时要逐字读完才知道哪个是哪个；加图标后可以靠形状直接定位。
             仍是三等分单行、仍读同一份 s.speed / s.volume / s.pitch，没有第二套状态，
             点右上角「调节」打开的仍是原来那个弹层，应用/取消语义完全不变。
             状态栏本身刻意不加编辑按钮——右上角「调节」已是唯一入口，两个入口只会让人犹豫。
             桌面（>=960px）仍用三卡 .setting-summary，靠 CSS 断点切换，模板只有一处数据源。 -->
        <view class="setting-line">
         <view class="setting-param">
          <SoundParamIcon name="gauge" :size="15" />
          <text class="setting-param-name">语速</text>
          <text class="setting-param-val">{{s.speed.toFixed(1)}}<text class="setting-param-unit">×</text></text>
         </view>
         <view class="setting-param">
          <SoundParamIcon name="speaker-wave" :size="15" />
          <text class="setting-param-name">音量</text>
          <text class="setting-param-val">{{Math.round((s.volume??1)*100)}}<text class="setting-param-unit">%</text></text>
         </view>
         <view class="setting-param">
          <SoundParamIcon name="pitch-wave" :size="15" />
          <text class="setting-param-name">音调</text>
          <text class="setting-param-val">{{!s.pitch?'标准':(s.pitch>0?'+':'')+(s.pitch|0)}}</text>
         </view>
        </view>
        <view class="setting-summary">
         <view class="setting-cell"><text class="setting-strong">{{s.speed.toFixed(1)}}<text class="setting-unit">×</text></text><text class="setting-key">语速</text></view>
         <view class="setting-cell"><text class="setting-strong">{{Math.round((s.volume??1)*100)}}<text class="setting-unit">%</text></text><text class="setting-key">人声音量</text></view>
         <view class="setting-cell"><text class="setting-strong">{{!s.pitch?'标准':(s.pitch>0?'+':'')+s.pitch}}</text><text class="setting-key">音调</text></view>
        </view>

        <view class="settings-divider"/>
        <!-- ③ 背景音乐：当前选择 + 音量摘要 + 添加/更换入口 -->
        <view class="section-label"><text class="section-h2">背景音乐</text><text class="section-hint">可选</text></view>
        <view v-if="musicOpen" class="music-row">
         <view class="music-symbol"><BoxIcon name="music" :size="17"/></view>
         <view class="music-copy"><text class="music-title">{{s.music?musicName:'未添加音乐'}}</text><text class="music-sub">{{s.music?'音量 '+musicLevel+' 档 · '+musicLevelText:'一点旋律，让表达更动人'}}</text></view>
         <button class="music-add" :class="{'has-music':!!s.music}" hover-class="none" :disabled="generating||unconfirmed" @tap="openMusicPanel">{{s.music?'更换':'添加音乐'}}</button>
        </view>
       </view>
      </view>

      <view v-if="activeWork&&homeBlock!=='guest'" class="panel stack active-work">
       <view class="row"><text class="heading">{{activeWork.status==='succeeded'?(activeWork.audioUrl&&!activeWork.demo?'配音已生成':'音频暂不可用'):activeWork.status==='failed'?'上次任务未成功':'配音任务'}}</text><BoxIcon name="file-audio"/></view>
       <text class="description">{{activeWork.title}}</text>
       <!-- 进行中：明确说的是「同一个任务」，并给出单一路径，避免用户重复提交 -->
       <text v-if="activeWorkRunning" class="fine">{{activeWorkHint}}</text>
       <text v-else-if="activeWork.status==='failed'" class="fine">{{activeWorkHint}}</text>
       <button class="secondary" hover-class="none" @tap="activeWork&&openWork(activeWork.id)">查看作品详情<BoxIcon name="arrow-right" :size="16"/></button>
      </view>

      <!-- PC「最近作品」（Demo .recent-section）：主卡片下方两列卡片。
           只在桌面渲染（desktop-only），H5 本轮不要求；游客整块不出现，也不给 Demo 假数据。
           数据是真实作品接口的前 2 条成品，播放复用作品页同一个 toggleWorkPlay。 -->
      <!-- PC 首页下方模块：五态由 homeBlock 单一判定（见 script 注释）。
           位置与占据高度与「最近作品」一致，不另做大型 Banner。
           只有 desktop-only：手机端首页保持紧凑，本轮不追加内容区。 -->
      <section v-if="homeBlock!=='loading'&&homeBlock!=='guest'" class="recent-section desktop-only">
       <!-- V5.1：游客不再有「快速体验」两卡。
            游客顶部已经是一整张新人图，下面再铺两张引导卡会形成同一屏两遍营销，
            也与「一张图替代标题」的意图冲突。游客留着顶图 + 编辑器即可。
            已登录但无作品的用户仍保留「开始你的第一段配音」，
            他们的目标是「完成第一份」而不是「先体验一下」。 -->
       <template v-if="homeBlock==='first'">
        <view class="section-heading">
         <text class="section-h2">开始你的第一段配音</text>
        </view>
        <text class="quick-lead">选择文案示例，找到喜欢的声音，完成第一份作品。</text>
        <view class="quick-grid">
         <view class="quick-card">
          <view class="quick-icon"><BoxIcon name="file-text" :size="19"/></view>
          <view class="quick-text">
           <text class="quick-title">从配音示例开始</text>
           <text class="quick-desc">选择一段文案，马上体验</text>
          </view>
          <button class="quick-cta" hover-class="none" @tap="quickPickSample"><text>选择示例</text><BoxIcon name="chevron-right" :size="13"/></button>
         </view>
         <view class="quick-card">
          <view class="quick-icon"><BoxIcon name="headphones" :size="19"/></view>
          <view class="quick-text">
           <text class="quick-title">探索精品音色</text>
           <text class="quick-desc">先试听，找到适合的声音</text>
          </view>
          <button class="quick-cta" hover-class="none" @tap="quickBrowseVoices"><text>浏览音色</text><BoxIcon name="chevron-right" :size="13"/></button>
         </view>
        </view>
       </template>

       <!-- 状态 B：已登录且有可播放作品 —— 保留原有最近作品（真实接口前 2 条，真实播放与跳转） -->
       <template v-else-if="homeBlock==='works'">
        <view class="section-heading">
         <text class="section-h2">最近作品</text>
         <button class="recent-link" hover-class="none" @tap="openWorksPage"><text>全部作品</text><BoxIcon name="chevron-right" :size="13"/></button>
        </view>
        <view class="recent-grid">
         <view v-for="w in recentWorks" :key="w.id" class="recent-item">
          <view class="recent-icon"><BoxIcon name="file-audio" :size="18"/></view>
          <button class="recent-text" hover-class="none" :aria-label="'打开作品 '+w.title" @tap="openWork(w.id)">
           <text class="recent-title">{{w.title}}</text>
           <text class="recent-meta">{{recentMeta(w)}}</text>
          </button>
          <button class="recent-play" hover-class="none" :aria-label="workPlayingId===w.id?'暂停播放':'播放作品'" @tap="toggleWorkPlay(w)">
           <BoxIcon :name="workStartingId===w.id?'loader-circle':(workPlayingId===w.id?'pause':'play')" :size="15"/>
          </button>
         </view>
        </view>
       </template>

       <!-- 接口失败：明确是「读不到」而不是「没有作品」，并给重试 -->
       <template v-else-if="homeBlock==='failed'">
        <view class="section-heading"><text class="section-h2">最近作品</text></view>
        <view class="recent-state recent-state-error"><BoxIcon name="circle-alert" :size="15"/><text>最近作品暂时读不到</text><button class="recent-retry" hover-class="none" @tap="loadRecentWorks"><text>重试</text></button></view>
       </template>
      </section>

      <!-- 手机固定生成操作区（Demo .mobile-generate）：这是手机端唯一的一处生成入口。
           左「本次输入字数 / 可用字符」、右 158×44 生成按钮；卡内的 .editor-bottom 在手机上
           整块隐藏（含它自己的生成按钮与额度说明），所以不会出现两个按钮或两套额度文案。
           按钮与 PC 调用同一个 generate()，业务校验、防重复提交都在函数里，与设备无关。
           V5.1：H5 游客不渲染——游客页没有编辑器和文案，留着这条 dock 会变成一个
           永远 0 字、点了只能去登录的假入口，反而挡住营销内容。
           条件与 .creation-grid 一致：只排除「移动端 + 游客」，PC 游客不受影响。 -->
      <view v-if="!(homeBlock==='guest'&&CLIENT_DEVICE==='h5')" class="generate-dock mobile-only">
       <view v-if="generationError" class="form-error" role="alert">{{generationError}}</view>
       <!-- 手机端额度来源切换：有礼包时给一个轻量切换条，点「礼包」切来源 -->
       <view v-if="invitePackages.length" class="dock-source">
        <text class="dock-source-label">{{quotaSource==='package'?'邀请体验礼包':'会员额度'}}</text>
        <button class="dock-source-switch" hover-class="none" @tap="toggleQuotaSource">
         {{quotaSource==='package'?'切换会员额度':'切换礼包'}}
        </button>
       </view>
       <view class="dock-row">
        <view class="dock-usage">
         <text class="dock-count"><text class="dock-strong">{{count.toLocaleString()}}</text><text> / {{s.config.maxTextLength.toLocaleString()}} 字</text></text>
         <text class="dock-quota">{{quotaLineText}}</text>
        </view>
        <button class="primary generate-btn" hover-class="none" :disabled="generating||!voice||overLimit" :loading="generating" @tap="generate"><BoxIcon v-if="!generating" name="audio-lines" :size="17"/><text class="generate-label">{{generating?'正在生成…':unconfirmed?'重试确认':'生成配音'}}</text></button>
       </view>
       <!-- 礼包差额提前提示（P1 #127）：手机端与 PC 共用同一文案与操作，紧跟在额度行后 -->
       <view v-if="packageShortText" class="quota-short-hint" role="alert">
        <BoxIcon name="circle-alert" :size="13"/>
        <text class="quota-short-text">{{packageShortText}}</text>
        <button class="quota-short-act" hover-class="none" :disabled="generating||unconfirmed" @tap="shortenTextToPackage"><text>缩短文案</text></button>
        <button v-if="canOpenSwitchPackage" class="quota-short-act is-primary" hover-class="none" :disabled="generating||unconfirmed" @tap="openSwitchPackage"><text>换用下一份礼包</text></button>
       </view>
      </view>
     </view>
    </view>
    <view v-else-if="tab==='voices'">
     <view class="voice-top">
      <!-- 与「我的作品」共用 .lib-head 结构：标题 + 副标题在左。
           标题区不放音色总数：总数是浏览结果，不是页面身份信息，放在标题右侧会让
           「7 个音色」抢掉副标题的位置，也让人误以为它可点。改为仅在用户主动筛选
           （选了分类或输入关键词）时，在列表上方右侧显示「找到 N 款音色」。 -->
      <view class="lib-head">
       <view class="lib-head-text">
        <text class="lib-title">音色库</text>
        <text class="lib-sub">先试听，再选择适合的声音。</text>
       </view>
      </view>
      <!-- 工具栏：H5 是「搜索 → 分类」上下两行；PC 由 .lib-toolbar 桌面规则改成「左分类 / 右搜索」同排。
           DOM 顺序固定为搜索在前，两页一致，不再各自相反。
           搜索只过滤已下发的音色列表，不发新请求、不改已选音色。 -->
      <view class="lib-toolbar">
      <view class="searchbox">
       <BoxIcon name="search" :size="17"/>
       <input v-model="voiceQuery" class="search-input" type="text" placeholder="搜索音色" aria-label="搜索音色" confirm-type="search"/>
       <button v-if="voiceQuery" class="search-clear" hover-class="none" aria-label="清空搜索" @tap="voiceQuery=''"><BoxIcon name="x" :size="14"/></button>
      </view>
      <scroll-view class="cat-scroll" scroll-x :show-scrollbar="false">
       <view class="cat-row">
        <button class="cat-pill" :class="{active:catId===''}" hover-class="none" :aria-pressed="catId===''" @tap="pickCat('')">全部</button>
        <button v-for="t in s.voiceTags" :key="t.id" class="cat-pill" :class="{active:catId===t.id}" hover-class="none" :aria-pressed="catId===t.id" @tap="pickCat(t.id)">{{t.name}}</button>
       </view>
      </scroll-view>
      </view>
     </view>

     <view class="voice-body">
      <!-- 结果计数条：只在「用户主动筛选过」且「确实有结果」时出现。
           - 默认进入（无分类、无关键词）不显示：总数不是页面身份，无需常驻
           - 无结果不显示：空状态本身已经说明「没有找到」，再叠一句「找到 0 款」是重复噪音
           - 用了 .list-meta 而非 .lib-meta：后者属于标题区，这里属于列表区，两者视觉职责不同 -->
      <view v-if="voiceFiltered&&voiceList.length" class="list-meta">
       <text class="list-meta-text">找到 {{voiceList.length}} 款音色</text>
      </view>
      <!-- 空结果分三种：有关键词 / 有分类 / 两者都没有。
           有词时给「清空搜索」，有分类时给「看全部」，两者都有则两个都给——
           否则用户点进空列表后无处可退，只能自己猜要先取消哪个筛选。 -->
      <PageState v-if="!voiceList.length" empty :title="voiceQuery?'没有找到相关音色':catId?'该标签下暂无音色':'暂无可用音色'" :description="voiceQuery?(catId?'换个关键词，或切换到「全部」查看。':'换个关键词试试，或清空搜索查看全部音色。'):catId?'可以切换其他标签，或到「全部」看看。':'音色正在接入中，暂时无法生成配音。'">
       <view v-if="voiceQuery" class="state-actions"><button class="secondary" @tap="voiceQuery=''">清空搜索</button></view>
       <view v-else-if="catId" class="state-actions"><button class="secondary" @tap="pickCat('')">查看全部音色</button></view>
      </PageState>
      <view v-for="v in voiceList" :key="v.id" class="voice-card2" role="button" :aria-pressed="v.id===s.voiceId" :aria-label="v.name" @tap="selectVoice(v)">
       <view class="voice-cover" :aria-hidden="true">
        <!-- 后台真实封面；无封面或加载失败时用同尺寸占位，不显示破图、不反复重试 -->
        <image v-if="v.cover&&!coverBroken[v.id]" class="cover-img" :src="resolveMediaUrl(v.cover)" mode="aspectFill" @error="onCoverError(v.id)"/>
        <BoxIcon v-else :name="v.icon||'mic'" :size="20"/>
       </view>
       <view class="voice-main">
        <!-- 名称行：推荐这类运营标识上提到名称右侧做小标记，
             不再占用标签行——标签行要留给「男声 / 故事旁白」这类有信息量的属性。
             标识读的是同一个标签对象，点击它仍按该标签筛选（语义与原先完全一致）。 -->
        <view class="voice-name-row">
         <text class="voice-name">{{v.name}}</text>
         <!-- 11px 字号下「推荐」两字约 22px，"知识解说"约 44px；
              截断宽度同步放到 54px，避免字号放大后反而先被截成「知识解…」 -->
         <VoiceTagPill v-if="recommendTagOf(v)" :name="recommendTagOf(v).name" :icon-key="recommendTagOf(v).iconKey" :bg-color="recommendTagOf(v).bgColor" :text-color="recommendTagOf(v).textColor" size="mini" :max-text-width="54"/>
        </view>
        <!-- 简介色逐音色可配，仅影响这段文字；空/异常时回落到默认次级文字色。
             没有简介就整行不渲染——线上 10 个音色里有 9 个 intro 为空，
             渲染一个空 <text> 会白占一行高度，让本来紧凑的卡片变松。 -->
        <text v-if="hasIntro(v)" class="voice-desc" :style="{color:introColorOf(v)}">{{v.description}}</text>
        <!-- 标签：图标与配色全部来自后台配置，前端不硬编码任何标签样式。
             PC 最多 3 个；H5 按真实可用宽度决定放几个，保证「+N」不单独折行。
             展开按钮用 @tap.stop 拦住冒泡，否则点「+N」会顺带选中音色。 -->
        <view v-if="v.tags&&v.tags.length" class="voice-tags" :class="{'is-expanded':tagExpand[v.id]}">
         <VoiceTagPill v-for="t in visibleTags(v)" :key="t.id" :name="t.name" :icon-key="t.iconKey" :bg-color="t.bgColor" :text-color="t.textColor" :size="isNarrow?'h5':'pc'" :max-text-width="isNarrow?62:84"/>
         <text v-if="hiddenTagCount(v)>0" class="voice-tags-more" @tap.stop="toggleTagExpand(v.id)" :aria-label="'展开'+v.name+'的全部标签'">+{{hiddenTagCount(v)}}</text>
         <text v-else-if="tagExpand[v.id]" class="voice-tags-more" @tap.stop="toggleTagExpand(v.id)" :aria-label="'收起'+v.name+'的标签'">收起</text>
        </view>
       </view>
       <view class="voice-ops">
        <view class="sample-wrap" :aria-label="sampleLabel(v)" @tap.stop="toggleSample(v)">
         <view class="sample-btn2" :class="{busy:startingId===v.id,muted:!v.sampleUrl}">
          <view class="sample-glyph" :class="{spin:startingId===v.id}">
           <BoxIcon v-if="startingId===v.id" name="loader-circle" :size="13"/>
           <view v-else-if="playingId===v.id" class="pause-bars"><view class="bar"/><view class="bar"/></view>
           <!-- 无试听音频时不放播放三角：三角是「可播放」的强暗示，
                点下去只能弹「该音色暂无试听」，属于误导性可操作外观。
                用减号形「不可播放」标记，与文案「暂无试听」同时出现。
                不改 toggleSample 的业务判断（L455 仍拦截无效请求），只改视觉表达。 -->
           <view v-else-if="!v.sampleUrl" class="no-sample"/>
           <BoxIcon v-else name="play" :size="13"/>
          </view>
          <text>{{sampleLabel(v)}}</text>
         </view>
        </view>
        <view class="use-wrap" :aria-label="'选用'+v.name+'并返回配音页'" @tap.stop="choose(v)">
         <view class="voice-use-btn">选用</view>
        </view>
       </view>
      </view>
     </view>
    </view>
    <view v-else-if="tab==='works'">
     <!-- Header 与音色库共用 .lib-head：同字号、同字重、同副标题、同左基线。
          右侧在已登录时是操作按钮（新建配音），游客时整块不出现（没有作品可新建）。
          ⚠️ 游客也保留完整 Header——「我的作品」这个页面身份必须始终成立，
          否则游客点进来只看到一句登录提示，会以为页面坏了。 -->
     <view class="lib-head works-head">
      <view class="lib-head-text">
       <text class="lib-title">我的作品</text>
       <text class="lib-sub">好声音，值得随时回听。</text>
      </view>
      <button v-if="s.user" class="lib-action" hover-class="none" @tap="startNew"><BoxIcon name="plus" :size="15"/><text>新建配音</text></button>
     </view>
     <view class="section-body stack"><!-- 保存提示：后台可配文案 + 图标，关闭时整块不渲染（不留白条）。
     文案里的天数由**服务端**用真实 retentionDays 替换好后下发，前端不做第二次替换——
     否则一旦前端自己算天数，后台改了系统配置而前端缓存了旧 config，就会显示过期数字。 -->
      <view v-if="worksNotice" class="notice work-notice"><BoxIcon :name="worksNotice.icon||'clock-3'" :size="16"/><text class="notice-text">{{worksNotice.text}}</text></view>
     <!-- 工具栏：与音色库共用 .lib-toolbar。
          H5 顺序统一为「搜索 → 分类」（音色库同此顺序，此前作品页是反的）。
          PC 由桌面规则改成「左分类 / 右搜索」同一行。
          ⚠️ 只在「已登录且有作品」时出现：游客没有作品可筛，摆一排空筛选器
          既无意义又会被误读成「我好像有 0 个作品」。 -->
     <view v-if="s.user&&works.length" class="lib-toolbar">
      <view class="searchbox"><BoxIcon name="search" :size="17"/><input v-model="workQuery" class="search-input" type="text" placeholder="搜索作品" aria-label="搜索作品" confirm-type="search"/><button v-if="workQuery" class="search-clear" hover-class="none" aria-label="清空搜索" @tap="workQuery=''"><BoxIcon name="x" :size="14"/></button></view>
      <scroll-view class="cat-scroll" scroll-x :show-scrollbar="false">
       <view class="cat-row" role="group" aria-label="作品状态筛选">
        <button v-for="f in workFilters" :key="f.id" class="filter-btn" :class="{active:workFilter===f.id}" hover-class="none" :aria-pressed="workFilter===f.id" @tap="workFilter=f.id"><text>{{f.name}}</text><text class="filter-count">{{workCounts[f.id]}}</text></button>
       </view>
      </scroll-view>
     </view>
     <!-- 游客：保留 Header + 明确登录引导，不渲染搜索/分类/假作品。
          「开始配音」是次级出口，方便只想先试用的新用户直接回创作页。 -->
     <PageState v-if="!s.user" empty title="登录后查看你的作品" description="保存期内的作品，会员到期后也能下载。">
      <view class="state-actions"><button class="primary" @tap="go('login')">登录查看作品</button><button class="secondary" @tap="changeTab('create')">开始配音</button></view>
     </PageState>
     <template v-else>
      <!-- 三种状态互斥且语义不同，不能合并成一个 PageState：
           · 接口失败 → 有错误的「重新加载」，绝不能说成「还没有作品」
           · 真的没有作品 → 「还没有作品」+ 新建配音
           · 有作品但筛选后为空 → 「没有符合条件的作品」+ 清除筛选 -->
      <PageState v-if="worksError" :error="worksError" @retry="loadWorks"/>
      <PageState v-else-if="worksLoading&&!works.length" :loading="true"/>
      <PageState v-else-if="!works.length" empty title="还没有作品" description="生成的配音将保存在这里，第一条马上就能有。">
       <view class="state-actions"><button class="primary" @tap="changeTab('create')">去配音</button></view>
      </PageState>
      <PageState v-else-if="!workList.length" empty title="没有符合条件的作品" :description="workQuery?(workFilter!=='all'?'换个关键词，或把状态切回「全部」。':'换个关键词试试，或清空搜索查看全部作品。'):'当前状态下还没有作品，切回「全部」看看。'">
       <view class="state-actions">
        <button v-if="workQuery" class="secondary" @tap="workQuery=''">清空搜索</button>
        <button v-if="workFilter!=='all'" class="secondary" @tap="workFilter='all'">查看全部状态</button>
       </view>
      </PageState>
      <view v-for="w in workList" :key="w.id" class="panel work-card">
       <!-- 内容行：图标 / 标题与元信息 / 圆形播放（仅可播放作品） -->
       <view class="work-main">
        <view class="work-icon"><BoxIcon :name="w.status==='succeeded'?'file-audio':w.status==='failed'?'circle-alert':'clock-3'"/></view>
        <view class="work-text">
         <text class="work-name" @tap="openWork(w.id)">{{w.title}}</text>
         <view class="work-meta"><text class="work-info">{{w.voiceName}} · {{w.characters}} 字符 · MP3</text><text class="pill work-status" :class="{'status-bad':w.status==='failed'}">{{isExpired(w.expiresAt)?'已过期':w.status==='succeeded'?(w.demo||!w.audioUrl?'音频暂不可用':'已完成'):w.status==='failed'?'生成失败':'处理中'}}</text></view>
        </view>
        <button v-if="workPlayable(w)" class="work-play" hover-class="none" :aria-label="workPlayingId===w.id?'暂停播放':'播放作品'" @tap="toggleWorkPlay(w)"><view class="work-play-disc"><BoxIcon :name="workStartingId===w.id?'loader-circle':(workPlayingId===w.id?'pause':'play')" :size="16"/></view></button>
       </view>
       <!-- 轻量底行：左侧保存期限，右侧下载/复用；左基线与标题对齐 -->
       <view class="work-foot">
        <text class="work-foot-date">{{isExpired(w.expiresAt)?'已过保存期':(w.status==='failed'?'文案已保留，可继续编辑':'保存至 '+formatDate(w.expiresAt))}}</text>
        <view class="work-acts"><template v-if="workPlayable(w)"><button class="work-act" hover-class="none" :disabled="workBusyId===w.id" @tap="workDownload(w)"><BoxIcon name="download" :size="13"/><text>下载</text></button><button class="work-act" hover-class="none" @tap="workReuse(w)"><BoxIcon name="copy" :size="13"/><text>复用</text></button></template><template v-else-if="w.status==='failed'"><button class="work-act" hover-class="none" @tap="openWork(w.id)"><text>看原因</text></button><button class="work-act" hover-class="none" @tap="workReuse(w)"><text>继续创作</text></button></template><template v-else><button class="work-act" hover-class="none" @tap="openWork(w.id)"><text>查看进度</text></button></template></view>
       </view>
      </view></template></view>
    </view>
    <view v-else>
 <view class="profile-head">
  <view class="user-avatar"><BoxIcon name="user-round" :size="28"/></view>
  <view class="item-body">
   <text class="heading">{{s.user?s.user.phoneMasked:'未登录'}}</text>
   <text class="muted">{{s.user?'查看会员与账户信息':'登录后查看会员与作品'}}</text>
  </view>
  <button v-if="!s.user" class="secondary small-action" @tap="go('login')">登录</button>
 </view>
 <view class="account-stack section-body">
  <!-- 主次双列（v1.1 / Demo account-grid：1.05fr 1fr）。
       手机仍是单列，阅读顺序 = 会员卡片 → 字数 → 菜单；
       ≥960px 分两栏：左「主」会员与字数，右「次」菜单入口。
       数据全部沿用服务端：卡面数字来自 member 摘要，明细来自 grants。 -->
  <view class="account-main">
  <!-- 会员卡片：名称 / 到期日 / 字可用 / 查看详情 -->
  <view class="member-card" :class="cardTone">
   <view class="row">
    <text class="heading">{{cardTitle}}</text>
    <text v-if="cardDateLabel" class="muted">{{cardDateLabel}}</text>
   </view>

   <view v-if="s.user&&cardTotal>0" class="member-amount-row">
    <text v-if="cardPrefix" class="member-prefix">{{cardPrefix}}</text>
    <text class="member-amount">{{cardTotal.toLocaleString()}}</text>
    <text class="member-unit">{{cardUnit}}</text>
   </view>

   <text v-for="note in cardNotes" :key="note" class="fine">{{note}}</text>
   <button class="member-link" hover-class="none" @tap="s.user?go('member'):go('login')">{{cardAction}}<BoxIcon name="chevron-right" :size="14"/></button>
  </view>

  <!-- 配音字数：当期 + 赠送，分项之和 = 卡片数字 -->
  <view class="panel stack">
   <text class="heading">配音字数</text>
   <view v-if="!s.user" class="fine">登录后查看字数来源与各自有效期</view>
   <view v-else-if="grantsLoading" class="fine">加载中…</view>
   <!-- 读取失败 ≠ 「没有额度」：给原因 + 重试，不把失败伪装成 0 条 -->
   <view v-else-if="grantsError" class="grant-error" role="alert">
    <text class="fine">字数明细读取失败：{{grantsError}}</text>
    <text class="fine">上方会员卡片的数字来自会员摘要，仍然可用；明细稍后重试即可。</text>
    <button class="secondary small-action" hover-class="none" @tap="loadGrants"><text>重新加载</text></button>
   </view>
   <view v-else-if="!activeRows.length&&!pendingRows.length&&!endedRows.length" class="fine">暂无字数额度</view>

   <!-- 读取失败时不展示明细行：同一块里既说「读取失败」又列当期数字，会自相矛盾。
        会员卡片的数字仍来自 member 摘要，不受影响。 -->
   <template v-if="!grantsError">
   <view v-for="row in activeRows" :key="row.id" class="grant-row">
    <view class="item-body">
     <text class="item-title">{{row.title}}</text>
     <text class="fine">{{row.dateText}}</text>
    </view>
    <text class="grant-amount">剩余 {{row.remaining.toLocaleString()}} / {{row.characters.toLocaleString()}} 字</text>
   </view>
   </template>

   <view v-if="!grantsError&&pendingRows.length" class="pending">
    <text class="fine">待生效</text>
    <view v-for="row in pendingRows" :key="row.id" class="grant-row muted">
     <view class="item-body">
      <text class="item-title">{{row.title}}</text>
      <text class="fine">{{row.state}}</text>
     </view>
     <text class="grant-amount">{{row.characters.toLocaleString()}} 字</text>
    </view>
   </view>

   <view v-if="!grantsError&&endedRows.length" class="ended" :class="{solo:!activeRows.length&&!pendingRows.length}">
    <button class="ended-toggle" :class="{open:endedOpen}" hover-class="none" :aria-expanded="endedOpen" @tap="endedOpen=!endedOpen">
     <text class="fine">已结束记录（{{endedRows.length}}）</text>
     <BoxIcon name="chevron-right" :size="14"/>
    </button>
    <view v-if="endedOpen" class="stack">
     <view v-for="row in endedRows" :key="row.id" class="grant-row muted">
      <view class="item-body">
       <text class="item-title">{{row.title}}｜已结束</text>
       <text class="fine">{{row.reason}}</text>
      </view>
     </view>
    </view>
   </view>
  </view>
  </view>
  <view class="account-side">
  <view class="panel menu"><button class="menu-row" @tap="changeTab('works')"><BoxIcon name="folder-open"/><text class="menu-label">我的作品</text><BoxIcon name="chevron-right" :size="16"/></button><button class="menu-row" @tap="store.requireLogin()&&go('redeem')"><BoxIcon name="scan-line"/><text class="menu-label">兑换会员</text><BoxIcon name="chevron-right" :size="16"/></button><button class="menu-row" @tap="store.requireLogin()&&go('invite')"><BoxIcon name="gift"/><text class="menu-label">邀请中心</text><BoxIcon name="chevron-right" :size="16"/></button><button class="menu-row" @tap="store.requireLogin()&&go('orders')"><BoxIcon name="receipt-text"/><text class="menu-label">订单记录</text><BoxIcon name="chevron-right" :size="16"/></button><button class="menu-row" @tap="go('help')"><BoxIcon name="headphones"/><text class="menu-label">帮助与说明</text><BoxIcon name="chevron-right" :size="16"/></button><button v-if="s.user" class="menu-row" @tap="go('settings')"><BoxIcon name="user-round"/><text class="menu-label">账号设置</text><BoxIcon name="chevron-right" :size="16"/></button></view>
  </view>
 </view>
</view>
   </view>
   <!-- /app-main -->
   </view>
   <!-- /app-shell -->
   <view class="bottom-nav" role="navigation" aria-label="主导航"><button v-for="item in tabs" :key="item.id" class="nav-item" :class="{selected:tab===item.id}" hover-class="none" :aria-current="tab===item.id?'page':undefined" @tap="changeTab(item.id)"><view class="nav-icon"><BoxIcon :name="item.icon"/></view><text>{{item.name}}</text></button></view>
  </template>
  <view v-if="settings" class="overlay" @tap="closeSettings"><view class="sheet stack" role="dialog" aria-modal="true" aria-label="声音调节" @tap.stop><view class="row"><text class="heading">声音调节</text><button class="text-button" aria-label="关闭" @tap="closeSettings"><BoxIcon name="x"/></button></view><text class="fine">拖动只改本面板的预览值，点「完成」才作用到草稿。</text><view v-if="voice?.capabilities.volume"><view class="row"><text>音量</text><text>{{Math.round((settingsDraft?.volume??s.volume)*100)}}%</text></view><slider :min="5" :max="20" :value="(settingsDraft?.volume??s.volume)*10" activeColor="#24251d" backgroundColor="#e6e7df" block-color="#24251d" :block-size="20" @change="settingsDraft&&(settingsDraft.volume=Math.round($event.detail.value)/10)"/></view><view v-if="voice?.capabilities.pitch"><view class="row"><text>音调</text><text>{{(settingsDraft?.pitch??s.pitch)>0?'+':''}}{{settingsDraft?.pitch??s.pitch}}</text></view><slider :min="-12" :max="12" :step="1" :value="settingsDraft?.pitch??s.pitch" activeColor="#24251d" backgroundColor="#e6e7df" block-color="#24251d" :block-size="20" @change="settingsDraft&&(settingsDraft.pitch=Math.round($event.detail.value))"/></view><view class="sheet-actions"><button class="secondary" hover-class="none" @tap="closeSettings"><text>取消</text></button><button class="primary" hover-class="none" @tap="confirmSettings"><text>完成</text></button></view></view></view>

  <!-- 配音示例（三者同一份数据：PC 弹层 / H5 底部抽屉 / 小程序弹层，
       差别只在 CSS 的最大宽度与圆角位置，逻辑完全共用一套）。
       为什么不做成独立页面：选一段示例只是「填字」这个动作的一部分，
       跳走再跳回会丢掉用户已输入的文案，也会打断正在进行的排版心流。 -->
  <view v-if="samplePanel" class="overlay" @tap="closeSamples">
   <view class="sheet stack sample-sheet" role="dialog" aria-modal="true" aria-label="配音示例" @tap.stop>
    <view class="row">
     <text class="heading">配音示例</text>
     <button class="text-button" aria-label="关闭" @tap="closeSamples"><BoxIcon name="x"/></button>
    </view>
    <text class="fine sample-tip">选一段直接填入编辑框，之后仍可自由修改；不会消耗字符。</text>

    <!-- 分类筛选：只对已下发的列表做本地过滤，不发新请求 -->
    <scroll-view v-if="sampleCats.length>1" scroll-x class="sample-cats" :show-scrollbar="false">
     <button class="sample-cat" :class="{on:sampleCat===''}" hover-class="none" @tap="sampleCat=''"><text>全部</text></button>
     <button v-for="c in sampleCats" :key="c" class="sample-cat" :class="{on:sampleCat===c}" hover-class="none" @tap="sampleCat=c"><text>{{c}}</text></button>
    </scroll-view>

    <!-- 替换确认：留在面板里出确认条，不叠第二层弹窗。
         文案明确写出「原文会被替换」，因为用户此刻可能已经写了一半。 -->
    <view v-if="samplePending" class="sample-confirm" role="alert">
     <text class="sample-confirm-text">编辑框里已有文案，用「{{samplePending.title}}」替换？原文会被覆盖，可用撤销找回。</text>
     <view class="sample-confirm-actions">
      <button class="secondary" hover-class="none" @tap="cancelReplaceSample"><text>取消</text></button>
      <button class="primary" hover-class="none" @tap="confirmReplaceSample"><text>替换</text></button>
     </view>
    </view>

    <scroll-view scroll-y class="sample-list" :show-scrollbar="false">
     <button v-for="item in visibleSamples" :key="item.id" class="sample-item" :class="{on:samplePending&&samplePending.id===item.id}" hover-class="none" :disabled="!!samplePending" @tap="pickSample(item)">
      <view class="sample-icon"><BoxIcon :name="item.iconKey||'file-text'" :size="17"/></view>
      <view class="sample-body">
       <view class="sample-head"><text class="sample-title">{{item.title}}</text><text class="sample-chars">{{item.chars}} 字</text></view>
       <text v-if="item.summary" class="sample-summary">{{item.summary}}</text>
       <text class="sample-preview">{{item.content}}</text>
      </view>
     </button>
     <text v-if="!visibleSamples.length" class="fine sample-empty">这个分类下暂时没有示例。</text>
    </scroll-view>
   </view>
  </view>
  <!-- 背景音乐选择面板：横向「全部」+后台启用分类、紧凑列表、上传入口、「不使用背景音乐」。
       面板内试听只播放音乐本体，不冒充最终混音效果。取消不改变原选择。 -->
  <view v-if="musicPanel" class="overlay" @tap="closeMusicPanel"><view class="sheet stack music-sheet" role="dialog" aria-modal="true" aria-label="选择背景音乐" @tap.stop>
   <view class="row"><text class="heading">背景音乐</text><button class="text-button" aria-label="关闭" @tap="closeMusicPanel"><BoxIcon name="x"/></button></view>
   <text class="fine">试听只播放音乐本身，添加后由服务端与人声混音。</text>

   <scroll-view class="cat-scroll music-cats" scroll-x :show-scrollbar="false">
    <view class="cat-row">
     <button class="cat-pill" :class="{active:musicCatId===''}" hover-class="none" @tap="musicCatId=''">全部</button>
     <button v-for="c in (musicLib?.categories||[])" :key="c.id" class="cat-pill" :class="{active:musicCatId===c.id}" hover-class="none" @tap="musicCatId=c.id">{{c.name}}</button>
    </view>
   </scroll-view>

   <view class="music-list">
    <view v-if="musicLoading" class="fine music-empty">加载中…</view>
    <view v-else-if="!musicItems.length" class="fine music-empty">这里还没有音乐，可以先上传你自己的 MP3。</view>
    <view v-for="item in musicItems" :key="item.id" class="music-item" :class="{picked:draftActive(item.mine?'upload':'library',item.id)}" @tap="pickMusicDraft(item.mine?'upload':'library',item.id)">
     <view class="music-item-main">
      <text class="music-item-name">{{item.name}}<text v-if="item.mine" class="music-mine">我上传的</text></text>
      <text class="fine">{{musicDuration(item.durationMs)}}</text>
     </view>
     <button class="text-button music-op" hover-class="none" @tap.stop="toggleMusicPreview(item)">{{musicPreviewId===item.id?'暂停':musicStartingId===item.id?'加载中':'试听'}}</button>
     <view class="music-tick" :class="{on:draftActive(item.mine?'upload':'library',item.id)}" aria-hidden="true"><BoxIcon v-if="draftActive(item.mine?'upload':'library',item.id)" name="check" :size="12"/></view>
    </view>
   </view>

   <view class="music-upload" v-if="musicUploadEnabled">
    <button class="secondary music-upload-btn" hover-class="none" :disabled="musicUploading" @tap="uploadMusicFile"><BoxIcon name="plus" :size="15"/><text>{{musicUploading?'上传中 '+musicUploadPct+'%':'上传我的 MP3'}}</text></button>
    <text class="fine">请上传你有权使用的音乐。</text>
    <text class="fine">MP3 格式，≤{{musicLib?.maxMb||10}}MB、≤{{musicLib?.maxMinutes||10}}分钟；仅本人可见。</text>
   </view>

   <view class="sheet-foot">
    <button class="secondary music-off" hover-class="none" @tap="draft=null"><text>{{draft?'不使用背景音乐':'当前未使用背景音乐'}}</text></button>
    <button class="primary" hover-class="none" @tap="confirmMusic">完成</button>
   </view>
  </view></view>
 </view>

 <!-- 首次启用邀请礼包确认弹窗（V1.1）：
      X 天取自当前礼包快照 days，绝不写死；确认后才真正提交生成。
      取消则回到会员额度，不激活礼包。 -->
 <view v-if="packageConfirm" class="overlay" @tap="cancelPackageUse">
  <view class="sheet stack confirm-sheet" role="dialog" aria-modal="true" aria-label="确认使用邀请礼包" @tap.stop>
   <view class="confirm-icon"><BoxIcon name="gift" :size="22"/></view>
   <text class="confirm-title">确认使用邀请体验礼包？</text>
   <text class="confirm-desc">{{confirmPackageDays>0?`启用后开始计算 ${confirmPackageDays} 天使用期限，字符用完将提前结束。`:'启用后开始计算使用期限，字符用完将提前结束。'}}</text>
   <view class="confirm-actions">
    <button class="secondary" hover-class="none" @tap="cancelPackageUse">取消</button>
    <button class="primary" hover-class="none" @tap="confirmPackageUse">确认使用</button>
   </view>
  </view>
 </view>

 <!-- 换包确认弹窗（V1.1 第七节 + 纠偏 P0）：当前礼包不足但存在下一份，主动选择是否结束当前礼包。
      确认文案数字全部来自快照（剩余字符 / 本次消耗 / 下一份天数与字符）。
      ⚠️ 确认 = 立即生成配音：按钮明确写「放弃 X 字并生成配音」，不让人误以为只是切来源。 -->
 <view v-if="switchPackageConfirm" class="overlay" @tap="cancelSwitchPackage">
  <view class="sheet stack confirm-sheet" role="dialog" aria-modal="true" aria-label="切换邀请礼包并生成" @tap.stop>
   <view class="confirm-icon"><BoxIcon name="gift" :size="22"/></view>
   <text class="confirm-title">放弃当前礼包并生成？</text>
   <text class="confirm-desc">{{switchPackageText}}</text>
   <view class="confirm-actions">
    <button class="secondary" hover-class="none" @tap="cancelSwitchPackage">取消</button>
    <button class="primary" hover-class="none" @tap="confirmSwitchPackage">{{switchPackageButtonText}}</button>
   </view>
  </view>
 </view>
</template>
<style scoped lang="scss">
.home-screen{padding-bottom:calc(84px + env(safe-area-inset-bottom))}.app-head{display:flex;align-items:center;justify-content:space-between;background:transparent;padding:20px 16px 12px 16px;min-height:64px}.brand{display:flex;align-items:center;gap:8px;font-size:19px;font-weight:700}.brand-mark{width:32px;height:32px;border-radius:10px;background:var(--box-ink);display:flex;align-items:center;justify-content:center}.create-body{padding:0 16px 24px;background:transparent}.creation-grid{display:flex;flex-direction:column;gap:12px}
/* 当前音色：正常 flex 流排布（不用绝对定位叠放）。
   头像固定 → 文字 flex:1;min-width:0 可伸缩 → 右侧操作固定不压缩。
   试听 58px / 换音色 60px，视觉高 32px、触摸高 44px，文字 nowrap 不折行。 */
.voice-current{display:flex;align-items:center;gap:10px;flex-wrap:nowrap;width:100%}
.voice-current .voice-badge{flex-shrink:0}
.voice-current .voice-text{flex:1;min-width:0}
.voice-current .voice-name,.voice-current .voice-desc{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
/* 名称行：推荐标识上提后，名称和标识在同一条基线上，名称仍可省略 */
.voice-current .voice-name-row{display:flex;align-items:center;gap:5px;min-width:0}
.voice-current .voice-name-row .voice-name{flex:0 1 auto;min-width:0;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.voice-current .voice-name-row .tag-pill{flex:0 0 auto}
/* 当前音色卡下方的标签行：只放属性/场景类标签（推荐已在名称行）。
   行高固定 20px、与简介保持 4px 间距——目标是"信息更全"但不把下方的
   声音调节 / 背景音乐整体下推太多（任务书要求不能因标签导致大幅下移）。
   nowrap + overflow:hidden：这一行永不换行，宁可少显示一个也不新增行高。 */
.current-tags{display:flex;flex-wrap:nowrap;align-items:center;gap:4px;margin-top:4px;min-width:0;overflow:hidden}
.current-tags-more{flex-shrink:0;font-size:10px;line-height:16px;height:18px;padding:0 5px;border-radius:999px;color:#6b6a60;background:#f0f1ea;font-variant-numeric:tabular-nums}
/* 当前音色卡的按钮组，类和样式都必须独立。
   音色库卡片（模板 582 行）已有一个 .voice-ops（gap:8px; flex-shrink:0），
   两处共用同名类会互相覆盖——最初照字面写 .voice-ops 就把音色库的 8px 间距
   改成了 6px，等于顺手改了不在本次范围内的音色库列表。
   所以这里用 .voice-current-ops，只管当前音色卡。 */
.voice-current-ops{display:flex;align-items:center;gap:6px;flex:0 0 auto}
.voice-preview,.voice-change{height:44px;min-height:44px;display:flex;align-items:center;justify-content:center;flex-shrink:0;padding:0;border-radius:999px;font-size:12px;line-height:1;white-space:nowrap}
/* 58px 是按「试听/暂停/加载中」这两个字的标准宽度定的。
   实测「暂无试听」是 4 个汉字 = 48px，加图标 13px 和 3px 间距就要 64px，
   58px 装不下会被截断成「暂无试听」显示不全。所以给到 78px——
   正好是音色库里 .sample-wrap 的 76px 一档，视觉上也对得上。
   改名 .voice-change 的 60px 不动：它只有「换音色」三个字，够用。 */
.voice-preview{width:78px;background:var(--box-soft);color:#49351f;gap:3px}
.voice-preview[disabled]{opacity:.6}
.voice-change{width:60px;background:var(--box-primary);color:var(--box-ink);font-weight:600}
.voice-preview text,.voice-change text{white-space:nowrap}
/* ============ 搜索框（音色库 / 作品）============
   v1.1 视觉合同：搜索框全宽独立一行，39–44px 高；标签在下一行、间距约 8px。
   这里高度取 40px（落在 39–44 区间中段，比 44 更紧凑，不抢分类行的视觉重量）。
   flex-shrink:0 —— 搜索框永远不参与压缩，分类行才可以横滑。 */
.searchbox{display:flex;align-items:center;gap:9px;width:100%;height:40px;margin-top:10px;padding:0 13px;border-radius:11px;background:var(--box-surface);box-sizing:border-box;flex-shrink:0}
.searchbox .search-input{flex:1;min-width:0;height:100%;border:0;background:transparent;font-size:13px;line-height:1;color:var(--box-ink);padding:0}
.searchbox .search-input::placeholder{color:var(--box-muted)}
.search-clear{width:24px;height:24px;min-height:24px;display:flex;align-items:center;justify-content:center;flex-shrink:0;padding:0;border:0;border-radius:999px;background:transparent;color:var(--box-muted)}
.work-search{margin-top:0}
.page-hero{background:transparent;padding:10px 16px 8px}.section-body{padding:20px 16px}

/* ===== 列表页统一头部（音色库 / 我的作品共用）=====
   两页原本各写一套：音色库 .voice-head（page-title + 计数），作品页 .page-hero
   （page-title 塞进 view 里 + .fine 副标题 + 主按钮）。字号、字重、间距、副标题颜色
   处处不同，切换两个 Tab 时会明显看到标题「跳一下」。
   这里抽出唯一的语义结构，两页只换文案与右侧内容：
     .lib-head   → 标题 + 副标题（左侧纵向）/ 右侧信息或操作（横向，垂直居中于副标题行）
     .lib-title  → 页面标题
     .lib-sub    → 副标题
     .lib-meta   → 右侧只读信息（如「12 个音色」），**不是按钮**，不加按压反馈
     .lib-action → 右侧操作按钮（如「新建配音」）
   移动端与桌面端都用同一套结构，只在桌面块里调字号与间距，不再出现两套模板。
   ⚠️ 水平内距是本类自己承担的（手机 16px），不能指望外层容器：
   音色库外层是 .voice-top（自带 16px），作品页外层原本是 .page-hero（也带 16px），
   去掉 .page-hero 之后作品页标题就贴到了 x=0，而搜索框仍在 .section-body 的 16px 里，
   实测标题 x=0、搜索 x=16，错位 16px。所以内距必须挂在本类上，
   两种外层容器里都能对齐；桌面块再把内距归零交给 .app-main 统一提供。 */
.lib-head{display:flex;align-items:flex-end;justify-content:space-between;gap:12px;padding:10px 16px 0}
.lib-head-text{display:flex;flex-direction:column;gap:4px;min-width:0}
.lib-title{font-size:var(--fs-page-title);line-height:var(--lh-page-title);font-weight:var(--fw-page-title);
 color:var(--box-ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.lib-sub{font-size:12px;line-height:18px;color:var(--box-muted);
 white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
/* 右侧只读信息：tabular-nums 让数量变化时宽度稳定，避免 9→10 个音色时标题行抖动 */
.lib-meta{flex:0 0 auto;font-size:12px;line-height:18px;color:var(--box-muted);font-variant-numeric:tabular-nums}
/* 右侧操作：与生成按钮同一套主按钮观感，但在标题行里更紧凑 */
.lib-action{display:inline-flex;align-items:center;gap:5px;flex:0 0 auto;min-height:36px;padding:0 14px;
 border-radius:999px;background:var(--box-primary);color:var(--box-ink);
 font-size:13px;font-weight:600;box-shadow:0 1px 2px rgba(120,102,0,.14)}
.lib-action:focus-visible{outline:2px solid var(--box-ink);outline-offset:3px}
/* 空状态里的动作组：主操作在前、次操作在后，横排居中，窄屏自动折行。
   PageState 默认把 slot 内容纵向堆叠，这里用 grid 让两个按钮并排，
   避免「登录查看作品 / 开始配音」上下各占满一行、把空状态撑得过高。 */
.state-actions{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:10px;margin-top:4px}
.state-actions>button{min-height:42px;padding:0 18px;font-size:13px}

/* ===== 列表页统一工具栏（分类 + 搜索）=====
   ★ H5 顺序统一为「标题 → 副标题/操作 → (保存提醒) → 搜索 → 分类 → 列表」，
     所以这里用 order 把结构固定成「搜索在前、分类在后」，而 DOM 里搜索写在分类之前。
     之前作品页是先分类后搜索、音色库是先搜索后分类，同一台手机上切 Tab，
     眼睛要重新找一遍搜索框——统一后两页手指记忆一致。
   桌面端反过来排成「左分类 / 右搜索」同一行，由 .lib-toolbar 的桌面规则改 flex 方向，
   不改 DOM 顺序，所以不存在两套模板。
   水平内距与 .lib-head 同源（手机 16px / 桌面 0），保证标题、搜索框、分类三者左基线相同。 */
.lib-toolbar{display:flex;flex-direction:column;gap:0;padding:10px 16px 0}
/* 作品页容器 .section-body 已自带 16px，工具栏在它内部时自身内距必须归零，
   否则叠加成 32px、比标题多一倍（实测标题 x=16、搜索框 x=32 的错位就是这样来的）。 */
.section-body>.lib-toolbar{padding-left:0;padding-right:0;padding-top:6px}
.section-body>.lib-toolbar .searchbox{width:100%}
.lib-toolbar .searchbox{margin-top:0}
.lib-toolbar .cat-scroll{margin-top:8px}
/* 分类胶囊：两页统一 32px 高（原作品页 36px、音色库 32px），
   靠 .lib-toolbar 作用域限定，不影响弹窗里的音乐分类。 */
.lib-toolbar .cat-pill,.lib-toolbar .filter-btn{height:32px;min-height:32px;line-height:32px;
 font-size:13px;padding:0 13px;border-radius:999px}
/* 作品的状态筛选带计数，用 inline-flex 才能纵向居中；音色分类没有计数，两者高度一致即可 */
.lib-toolbar .filter-btn{gap:5px;line-height:1}
.lib-toolbar .filter-count{font-size:11px;opacity:.62;font-variant-numeric:tabular-nums}

/* 音色库顶部（Demo .view-head + .library-toolbar）：
   Demo 里标题直接落在页面浅灰底上，顶部的黄色只来自 .shell:before 的弥散渐变，
   没有任何独立面板。旧实现给 .voice-top 上了 rgba(246,247,243,.94) + sticky，
   于是页面顶部出现一块与底色不一致的灰白矩形，还把弥散渐变从中间切断。
   这里去掉背景与 sticky：容器只负责排版和内距，不承担「面板」角色。 */
/* 水平内距归零：内距改由 .lib-head / .lib-toolbar 各自承担（手机 16px）。
   若这里再保留 16px，标题会变成 32px，比搜索框多一倍——两页就又不一致了。 */
.voice-top{padding:0}
/* 旧的 .voice-head / .voice-count 已随两页统一改为 .lib-head 而废弃，模板中不再有这两个类，
   一并删除，避免后来者以为标题区还有一套独立结构。 */
.cat-scroll{white-space:nowrap;margin-top:8px;width:100%;margin-right:0}
/* 横滑区右侧留 16px：scroll-view 横滑到底时最后一项不要贴死在屏幕边缘，
   与上方搜索框的右边界视觉对齐。 */
/* inline-flex + gap:8px 是 v1.1 合同要求的标签间距；
   右侧 16px 让横滑到底时最后一项不贴死屏幕边缘，与上方搜索框右边界齐。 */
.cat-row{display:inline-flex;gap:8px;padding:2px 16px 2px 0}
/* 分类标签配色按 Demo .filter-btn：
   未选中白底，hover 浅黄，选中品牌明黄。旧实现给全部标签都上了浅黄底，
   于是「当前是哪一类」失去对比，所有标签看起来都像被选中。 */
.cat-pill{background:#fff;color:#6f7468;font-size:13px;padding:0 14px;height:32px;min-height:32px;line-height:32px;border-radius:999px;flex-shrink:0}
.cat-pill.active{background:var(--box-primary);color:#24251d;font-weight:600}
@media(hover:hover){
 .cat-pill:hover{background:#fffbdc}
 .cat-pill.active:hover{background:var(--box-primary)}
}
/* 音色列表：手机单列；桌面媒体查询里改为双列网格（Demo .voice-library-grid）。
   这里用 grid + gap 承担卡片间距，不再靠每张卡的 margin-bottom ——
   margin 在网格里会让第二列错位，也是旧实现「只能单列」的原因之一。 */
.voice-body{display:grid;grid-template-columns:minmax(0,1fr);gap:10px;padding:12px 16px 24px}
/* 结果计数条：列表区自己的信息，不是标题区的一部分。
   grid-column:1/-1 让它横跨全部列（桌面是两列音色卡），内部靠右对齐。
   高度固定 18px 并预留 margin，避免「出现/消失」时把下方卡片整体推移。 */
.list-meta{grid-column:1/-1;display:flex;justify-content:flex-end;align-items:center;min-height:18px;margin:-2px 0 0}
.list-meta-text{font-size:12px;line-height:18px;color:var(--box-muted);font-variant-numeric:tabular-nums}.voice-card2:focus-visible{outline:2px solid var(--box-ink);outline-offset:2px}.voice-card2{display:flex;align-items:center;gap:12px;background:var(--box-surface);border:0;border-radius:16px;padding:12px;margin:0;min-height:92px;min-width:0}.voice-cover{width:54px;height:64px;border-radius:11px;background:#fffbdc;display:flex;align-items:center;justify-content:center;flex-shrink:0;overflow:hidden}.cover-img{width:54px;height:64px;display:block}.voice-main{flex:1;min-width:0;display:flex;flex-direction:column;justify-content:center;gap:2px}.voice-card2 .voice-name{font-size:16px;line-height:23px;font-weight:600;color:#2b2a24;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.voice-card2 .voice-desc{font-size:13px;line-height:18px;color:#8a8578;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
/* 标签行：换了 VoiceTagPill 组件后，颜色由后台配置经内联 style 注入，
   这里只负责布局。⚠️ 不再定义任何标签配色——上一版把 `color:#746047;background:#fffbdc`
   写死在这里，导致每加一个语义标签都得改前端；本轮已彻底移除。
   flex-wrap:wrap 而非 nowrap：标签较多（或展开）时换行显示，
   宁可标签行变高，也不能让标签把右侧「试听/选用」按钮挤出卡片。 */
/* 名称行：名称 + 可选的推荐小标识。名称可省略，标识不换行也不被压扁。 */
.voice-name-row{display:flex;align-items:center;gap:5px;min-width:0}
.voice-name-row .voice-name{flex:0 1 auto;min-width:0}
.voice-name-row .tag-pill{flex:0 0 auto}
.voice-tags{display:flex;flex-wrap:nowrap;align-items:center;gap:5px;margin-top:3px;min-width:0;overflow:hidden}
/* 展开态才允许换行：用户明确要看全部标签，此时「一行装不下」是可接受的，
   且卡片会自适应变高，不会遮挡下方的试听/选用（按钮在卡片右侧，不在标签下方）。 */
.voice-tags.is-expanded{flex-wrap:wrap;overflow:visible}
/* 「+N」展开按钮：与标签同高的小按钮，中性灰底，不抢标签视觉。
   触摸热区：视觉仍是 20px 高的小胶囊，但用 ::after 把可点区域铺到 44×44
   （iOS HIG / Material 都要求 ≥44px）。不直接放大元素，是因为标签行必须单行，
   元素一变大就会把 +N 顶到第二行——这正是第七轮花大力气修掉的问题。
   ::after 绝对定位不占布局，所以视觉尺寸、单行约束、点击热区三者互不干扰。 */
.voice-tags-more{flex-shrink:0;position:relative;font-size:10px;line-height:16px;height:20px;padding:0 6px;border-radius:999px;color:#6b6a60;background:#f0f1ea;font-variant-numeric:tabular-nums;transition:background .15s,color .15s;cursor:pointer}
.voice-tags-more::after{content:'';position:absolute;left:50%;top:50%;width:44px;height:44px;transform:translate(-50%,-50%);border-radius:50%}
/* 点击反馈：按下时加深背景，让「这一下点到了」有明确视觉回执。
   ::after 是伪元素，本身不接收事件，反馈仍挂在父级上。 */
.voice-tags-more:active{background:#e2e4da;color:#3f3e37}
.voice-tags-more:focus-visible{outline:2px solid var(--box-ink);outline-offset:2px}.voice-ops{display:flex;align-items:center;gap:8px;flex-shrink:0}.sample-wrap{height:44px;width:76px;display:flex;align-items:center;justify-content:center;flex-shrink:0}.sample-btn2{width:76px;height:32px;border-radius:999px;background:#fffbdc;color:#49351f;font-size:12px;display:flex;align-items:center;justify-content:center;gap:4px}.sample-btn2.busy{opacity:.72}.sample-btn2.muted{color:#a59e8c}.sample-glyph{width:14px;height:14px;display:flex;align-items:center;justify-content:center;flex-shrink:0}.sample-glyph.spin{animation:voiceSpin 1s linear infinite}.no-sample{width:9px;height:2px;border-radius:1px;background:#a59e8c}.pause-bars{display:flex;gap:2px} .pause-bars .bar{width:3px;height:11px;background:#49351f;border-radius:1px}.use-wrap{height:44px;width:46px;display:flex;align-items:center;justify-content:center;flex-shrink:0}.voice-use-btn{width:46px;height:32px;border-radius:999px;display:flex;align-items:center;justify-content:center;flex-shrink:0;background:var(--box-primary);color:#24251d;font-size:12px;font-weight:600}@keyframes voiceSpin{from{transform:rotate(0)}to{transform:rotate(360deg)}}.voice-empty{display:flex;align-items:center;gap:8px;color:var(--box-muted);font-size:13px;line-height:1.6}.work-card{text-align:left;width:100%;padding:16px}
/* 内容行：图标 / 可伸缩文本 / 圆形播放。min-width:0 是关键，
   否则内层长标题会把 flex 撑开，nowrap 省略就失效。 */
.work-main{display:flex;align-items:center;gap:11px;min-width:0}
.work-icon{width:38px;height:44px;border-radius:11px;background:var(--box-soft);display:flex;align-items:center;justify-content:center;flex-shrink:0;color:#6b5a12}
/* overflow:hidden 是第二道闸：即便子项将来又变回行内元素，
   也不可能把内容推到卡片外面去。 */
.work-text{flex:1;min-width:0;overflow:hidden}
.work-meta{display:flex;align-items:center;gap:7px;margin-top:6px;min-width:0}
.work-meta .work-info{flex:0 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.work-meta .pill{flex-shrink:0;font-size:11px;padding:3px 8px}
/* 播放：外层 44px 触摸区，内视觉 35px 圆 */
/* 44px 外层 = 合同要求的触摸尺寸；35px 黄圆是视觉尺寸。
   黄圆必须是独立的 <view>：BoxIcon 渲染出来的是 <image>，
   给 <image> 加 background 会被图片内容盖住，加 padding 又会把
   16px 的图标压成一个点（此前截图上只剩黄点、看不见三角）。 */
.work-play{width:44px;height:44px;border-radius:999px;display:flex;align-items:center;justify-content:center;flex-shrink:0;background:transparent;padding:0;border:0}
.work-play-disc{width:35px;height:35px;border-radius:999px;display:flex;align-items:center;justify-content:center;background:var(--box-primary);box-sizing:border-box}
/* 轻量底行：无横线、无整排浅色胶囊；左缩进与标题起点对齐（图标 38 + 间距 11） */
.work-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;margin:8px 0 0 49px;min-height:28px}
.work-foot-date{font-size:12px;line-height:18px;color:var(--box-muted);flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.work-acts{display:flex;align-items:center;gap:4px;flex-shrink:0}
.work-act{display:inline-flex;align-items:center;gap:3px;min-height:28px;padding:0 6px;font-size:12px;line-height:18px;color:var(--box-text);white-space:nowrap;flex-shrink:0}
.work-act text{white-space:nowrap}
.work-date{font-size:var(--fs-sub);line-height:var(--lh-sub);font-weight:400;color:var(--box-muted)}.profile-head{display:flex;align-items:center;gap:12px;background:transparent;padding:20px 24px 8px}.user-avatar{width:56px;height:56px;border-radius:99px;background:var(--box-surface);display:flex;align-items:center;justify-content:center}.member-summary{background:var(--box-soft);border-radius:18px;padding:20px}.member-summary .amount{margin:12px 0 0}.member-summary .dark-button{margin-top:20px}.member-card{background:linear-gradient(120deg,#fffbdc 0%,#fff1b8 58%,#ffe78b 100%);border:0;border-radius:18px;padding:20px;display:flex;flex-direction:column;gap:8px;color:#24251d}.member-card .heading{color:#24251d}.member-card .muted{color:#6b6552}.member-card .fine{color:#6b6552}.member-card .member-amount{color:#24251d}.member-card .member-unit{color:#6b6552}.member-card .member-prefix{color:#6b6552}.member-card .member-link{display:flex;align-items:center;gap:2px;align-self:flex-start;min-height:32px;padding:0;background:transparent;color:#24251d;font-size:13px;font-weight:600}.member-card.tone-trial{background:linear-gradient(120deg,#fffdf2 0%,#fff8dc 60%,#fff1b8 100%)}.member-card.tone-expired{background:linear-gradient(120deg,#f8f8f4 0%,#f2f1ea 60%,#eae8de 100%)}.member-card .dark-button{margin-top:12px}.member-amount-row{display:flex;align-items:baseline;gap:6px;margin-top:4px}.member-prefix{font-size:13px;color:var(--box-text)}.member-amount{font-size:40px;font-weight:700;letter-spacing:-1.5px;line-height:1.1}.member-unit{font-size:13px;color:var(--box-text)}.grant-amount{font-size:12px;color:var(--box-text);white-space:nowrap;flex-shrink:0}.pending{margin-top:4px;border-top:1px solid var(--box-border);padding-top:8px;display:flex;flex-direction:column;gap:8px}.ended{margin-top:4px;border-top:1px solid var(--box-border);padding-top:8px}.ended.solo{border-top:0;margin-top:0;padding-top:0}.ended-toggle{display:flex;align-items:center;justify-content:space-between;width:100%;min-height:40px;text-align:left}.ended-toggle .box-icon{transition:transform .15s}.ended-toggle.open .box-icon{transform:rotate(90deg)}.menu{padding:8px 16px}.menu-row{display:flex;align-items:center;gap:12px;width:100%;min-height:56px;text-align:left}.menu-label{flex:1}.bottom-nav{position:fixed;z-index:5;bottom:0;left:0;right:0;background:var(--box-surface);border-top:1px solid var(--box-border);display:flex;justify-content:space-around;padding:8px 8px calc(8px + env(safe-area-inset-bottom))}.nav-item{display:flex;align-items:center;flex-direction:column;gap:4px;min-width:60px;min-height:48px;font-size:11px;color:var(--box-text)}.nav-icon{width:40px;height:30px;border-radius:999px;display:flex;align-items:center;justify-content:center}.bottom-nav .selected{color:var(--box-ink);font-weight:600}.selected .nav-icon{background:var(--box-primary)}.desktop-rail{display:none}.overlay{position:fixed;inset:0;z-index:20;background:rgba(30,32,20,.36);display:flex;align-items:flex-end;justify-content:center}.sheet{width:100%;max-width:520px;background:var(--box-surface);border-radius:24px 24px 0 0;padding:20px 20px calc(24px + env(safe-area-inset-bottom))}
.grant-row{display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--box-border)}.grant-row:first-of-type{border-top:0;padding-top:2px}.grant-row.muted{opacity:.55}
/* 字数明细读取失败：用中性提示块表达「读不到」，与「确实没有」区分开。
   不用红色告警——这是可用性提示，不是用户操作错误。 */
.grant-error{display:flex;flex-direction:column;gap:6px;padding:12px;border-radius:12px;background:var(--box-soft)}
.grant-error .small-action{align-self:flex-start;margin-top:2px}
/* #ifdef MP-WEIXIN */
.app-head{padding-top:calc(var(--status-bar-height) + 12px);padding-right:100px}
/* #endif */

/* ================= 首页结构样式（共享层）=================
   本轮重构原则（纠偏指令十二）：共享结构写在这里，对所有宽度生效；
   媒体查询只放字号、间距与特定排列，不再把 display/flex 结构限制在 min-width 里。
   断点全项目统一为 960px（PC）一处，避免 768–959 处于半桌面半手机状态。
   文件末尾不再追加任何高优先级覆盖。 */

/* ---------- 设备显隐（唯一来源）----------
   ⚠️ 之前 .desktop-only 一直没有定义：只有 .topbar 自己写了 display:none，
   所以任何新加的 .desktop-only 元素（如最近作品）在手机上都会照常显示。
   这里在基础层统一给 .desktop-only 关掉，桌面媒体查询里按各自组件重新打开；
   .mobile-only 反过来，基础层显示、桌面关闭（用 !important 是因为
   uni-app 的 <view> 常带有内联/组件级 display，需要压住）。
   两个类的含义只有一条：按设备决定「是否参与布局」，不表达任何尺寸。 */
.desktop-only{display:none}
.mobile-only{display:block}
/* ⚠️ .app-shell 是**纯布局包装层**，它包着侧栏与主内容两列。
   手机端它必须继续参与布局（否则整页内容会被一起隐藏），但**不能**贡献任何
   自己的盒模型——所以手机端用 display:contents：
   让这层 div 在渲染树上"透明"，子元素直接落到 .home-screen 的普通块流里，
   与加壳之前的表现一模一样（无底色、无圆角、无内距、不影响吸底导航定位）。

   ★ 曾用 display:none 试图"手机上不渲染"：结果 H5 390/414/768/959 四档整页
   只剩页头与底部导航，所有内容消失（实测 bodyHTML 25094 但 .app-main 高度 0）。
   原因就是这个 div 同时包住了业务内容，藏壳 = 藏内容。
   display:contents 才是"不参与布局"的正确语义。

   ⚠️ 微信小程序的 wxss 不支持 display:contents（该值被忽略，退回元素默认的 block）。
   这不需要额外 fallback、也**不能**在同一行写 display:block 兜底——
   同一条规则里后来的声明会覆盖前者，H5 也会退回 block，等于没写。
   block 包裹 block 子元素本身不引入任何盒模型（无背景/无内距/无圆角），
   手机端本来就是单列纵向流，因此小程序端表现与加壳之前一致。 */
.app-shell{display:contents}

/* ---------- 产品顶栏（Demo header.topbar）----------
   只在 ≥960 出现。⚠️ 这里的 display:flex 必须写在媒体查询里而不是基础层：
   基础层写 flex 会让 .desktop-only 的 display:none 失效（同一元素两条规则打架），
   实测手机 360–430 顶部会凭空多出一条 74px 的桌面顶栏。
   这里只写「出现时」的尺寸与内距，不写 display。
   Demo：height:74px、padding:0 34px、右侧 gap:20px、面包屑 12px。 */
/* ⚠️ 这里是本轮第三轮审计的核心缺陷之一，也是上一轮「以为对齐了」的漏点：
   Demo 的 header.topbar 是 <body> 的直接子级，所以它的 34px 是页面唯一一级内距。
   本项目的 .topbar 是 .app-main 的子级，而 .app-main 自己有 padding:40px 34px，
   两层 34px 叠加成 68px → 面包屑 x=216+34+34=284，内容 x=216+34=250，差 34px。
   修法：.topbar 的左右内距归零，把水平内距的唯一来源交回 .app-main。
   这是消除重复内距，不是给面包屑补负边距，也没有引入新的容器或定位补偿。 */
.topbar{display:none;align-items:center;justify-content:space-between;gap:16px;
 height:74px;margin:0;padding:0;box-sizing:border-box}
/* 面包屑：与主视觉标题、主卡片共用同一条左基线（都由 .app-main 的 34px 内距提供）。
   这里不加任何负边距或额外左内距——左基线只有一个来源，改一处就一致。
   uni-app 会把 <text> 编译成 display:inline 的 <uni-text>，块级 <view> 里的文本节点
   默认按行盒排版，行高不一致会让首字符左边多出字形的左侧留白；
   固定 line-height 并用 align-items:baseline 让三段文字落在同一条基线上。 */
.crumb{font-size:12px;line-height:20px;color:#8a8d85;display:flex;align-items:baseline;min-width:0}
.crumb-sep{margin:0 8px;color:#b6b9b1}
.crumb-cur{color:var(--box-ink)}
.top-actions{display:flex;align-items:center;gap:20px}
.balance-chip{display:inline-flex;align-items:center;gap:7px;min-height:32px;padding:0;background:transparent;
 font-size:12px;color:#5f625b;white-space:nowrap}
.balance-chip .chip-strong{font-weight:600;color:var(--box-ink);font-variant-numeric:tabular-nums}
.icon-btn{width:40px;height:40px;min-height:40px;display:inline-flex;align-items:center;justify-content:center;
 border-radius:12px;background:transparent;color:#64665d;padding:0}
.profile-icon{width:32px;height:32px;min-height:32px;padding:0;border-radius:50%;background:#e9ebe5;color:#64665d;
 display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto}

/* ---------- 页面标题（Demo .page-intro）----------
   手机：竖排、右侧说明隐藏；PC：横排两栏（只在媒体查询里改排列与字号）。
   左右安全间距：标题不在 .create-body 内（它是 .app-main 的直接子级），
   所以必须自己带与卡片一致的 16px 内距，否则标题贴边、卡片内缩 16px，
   两者左基线差 16px —— 这就是 360~390px 下「标题左侧被切/贴边」的根因。
   下沿用 margin-bottom 承担，不用负边距去补。 */
.page-intro{display:flex;flex-direction:column;align-items:flex-start;gap:0;
 margin:0 0 19px;padding:0 16px;box-sizing:border-box;min-width:0;max-width:100%}
/* V5.1 运营图位（PC 游客新人整图 / H5 游客整图 / PC 登录常规广告）。
   整张 <image> 呈现：不加边框、不加内阴影、不叠文案或图标——文案已画在图里。
   mode="widthFix" 让高度按图片原始比例走，避免固定高把图压变形。
   圆角与卡片一致（17px H5 / 20px PC），但**不加描边**，符合「去除装饰性描边」的约束。 */
.guest-banner{margin:0 0 18px;padding:0 16px;box-sizing:border-box;min-width:0;max-width:100%}
.guest-banner-img{display:block;width:100%;height:auto;border-radius:17px}
/* H5 游客整图：贴边到卡片安全区，圆角与下方卡片一致 */
.guest-banner.is-h5{margin:0 0 14px}
.guest-banner.is-h5 .guest-banner-img{border-radius:16px}
/* PC 顶部横幅：固定可视高度 140px，而不是让素材按 widthFix 撑满整行。
   为什么固定高度：PC 工作区 900-1200px 宽，若用 widthFix，7:1 的图约 130-170 高，
   换成 16:9 素材会瞬间变成 500+ 高，把编辑器挤出首屏。
   为什么 cover 可以接受：素材已按 7:1 出图（1200×171），容器 1280 下 916×140（6.54:1）、
   1440 下 1076×140（7.69:1），与素材比例接近，等比裁切每边只吃掉 3-4%，
   内容按安全区（横 3.4%~96.6%、纵 4.4%~95.7%）排布即不会伤到文字与角色。

   ★ V5.3 关键修复（DEV-15）：**object-fit 在这一层根本不生效**。
   uni-app H5 的 <image> 编译成 <uni-image>，内部真实绘制层是一个
   <div style="background-size:100% 100%">（POSTCSS 处理不了的内联样式），
   于是 7:1 素材被硬拉到容器比例 —— 实测 1440 下中心方块被拉成 1.43:1，
   1280 下压成 0.94:1，这就是「图片拉伸变形」的直接来源。
   外层写的 object-fit:cover 只作用于那个 opacity:0 的占位 <img>，
   对可见的背景 div 毫无影响。
   修法：用 ::v-deep 直接覆盖内部 div 的 background-size 为 cover，
   让等比缩放 + 居中裁切真正生效（实测修复后两种宽度下比例均回到 1.01）。 */
.guest-banner.is-pc{padding:0 24px}
.guest-banner.is-pc .guest-banner-img,
.guest-banner.logged .guest-banner-img{width:100%;height:140px;object-fit:cover;object-position:center;
 border-radius:16px;background:#FFE500}
.guest-banner.logged{padding:0 24px}
/* 真正让「等比裁切」生效的一层（必须用 :deep —— 内部 div 是 uni 组件生成的，
   不带 scoped 的 data-v 属性，普通后代选择器压根匹配不到它）：
   内部 div 默认内联 background-size:100% 100%（= 拉伸 fill），
   覆盖为 cover + center，等价于 object-fit:cover；
   background-color 兜底与品牌明黄一致，防止素材加载瞬间露白。
   只作用于 PC 横幅 —— H5 游客营销页当前表现正确，不动。 */
.guest-banner.is-pc :deep(.guest-banner-img>div),
.guest-banner.logged :deep(.guest-banner-img>div){
 background-size:cover!important;background-position:center center!important;background-color:#FFE500
}

/* ---------- PC 游客首购优惠位（V5.2）----------
   放在侧栏底部会员卡之上：先看到「首购能省多少」，再看到会员入口，顺序合理。
   视觉上比会员卡更轻（白底 + 明黄描边强调），不抢会员卡作为主入口的地位。 */
.rail-firstbuy{position:relative;background:var(--box-surface);border:1px solid var(--box-primary);
 border-radius:15px;padding:14px 15px;margin-bottom:12px;display:flex;flex-direction:column;gap:0}
.fb-tag{display:inline-flex;align-items:center;gap:5px;align-self:flex-start;font-size:11px;font-weight:700;
 color:#7a6410;background:var(--box-primary);border-radius:99px;padding:3px 9px;line-height:1.4}
.fb-title{margin-top:8px;font-size:14px;font-weight:700;color:var(--box-ink);line-height:1.35}
.fb-price{margin-top:6px;display:flex;align-items:baseline;gap:6px;flex-wrap:wrap}
.fb-orig{font-size:11px;color:var(--box-muted);text-decoration:line-through}
.fb-now{font-size:24px;font-weight:800;color:#c2410c;letter-spacing:-.5px;line-height:1.1}
.fb-unit{font-size:11px;color:var(--box-muted)}
.fb-hint{margin-top:4px;font-size:11px;color:var(--box-muted);line-height:1.5}
.fb-cta{margin-top:10px;display:flex;align-items:center;justify-content:center;gap:4px;min-height:32px;
 border-radius:10px;background:var(--box-soft);font-size:12px;font-weight:600;color:var(--box-ink)}

/* ---------- ★ V5.3 H5 登录态「黑色信息栏」与白色编辑卡连体 ----------
   结构（以旧版 H5 为唯一参考）：黑色信息栏在上、白色文案输入区在下，
   两者属于**同一个连续卡片容器** .editor-card，间距为 0。
   · 黑栏只保留顶部圆角，白卡承担底部圆角 —— 用相邻兄弟选择器实现，
     这样「没有黑栏」（未启用/游客/PC）时白卡自己仍是完整 17px 圆角，
     不需要在模板里写第二套类名，也不会出现「上圆角空着」的缺口。
   · 为什么用 flex 列 + gap:0 而不是靠负边距拼：负边距在 H5/小程序上
     会与 .text-wrap 的滚动容器互相干扰，且圆角接缝容易出现 1px 白线。
   · 高度定在 42–48px 区间（取 44px）：这是「信息栏」不是「介绍卡」，
     单行、垂直居中；用 min-height 而非 height，保证运营把标题换长时
     不会把文字裁掉（.eh-title 自身负责单行省略）。
   · 背景色仍由后台下发（editorBanner.bg，默认 #1E1F23），这里只给兜底。 */
.editor-card{display:flex;flex-direction:column;gap:0;min-width:0}
.editor-card>.editor-hero{border-radius:17px 17px 0 0}
.editor-card>.editor-hero+.editor-panel{border-radius:0 0 17px 17px}
.editor-hero{display:flex;align-items:center;justify-content:space-between;gap:10px;
 height:44px;min-height:44px;padding:0 14px;box-sizing:border-box;
 color:#fff;overflow:hidden;position:relative;min-width:0}
/* 左段：会员权益信息。min-width:0 + 省略号，长文案只压缩这一侧，不挤右侧入口 */
.eh-main{display:flex;align-items:center;gap:7px;flex:1 1 auto;min-width:0}
.eh-main>.box-icon{width:15px;height:15px;flex:0 0 15px}
.eh-title{font-size:13px;font-weight:600;line-height:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
/* 右段：真实价格 / 查看权益入口。价格用品牌明黄，在深色底上对比度最高 */
.eh-entry{display:flex;align-items:center;gap:2px;flex:0 0 auto;min-height:28px;
 padding:0 8px;border-radius:999px;background:rgba(255,255,255,.12)}
.eh-entry>.box-icon{width:13px;height:13px;flex:0 0 13px}
.eh-price{font-size:12px;font-weight:600;line-height:1;color:#ffe500;white-space:nowrap}

/* ============ V5.1 H5 游客营销页 ============
   顺序：顶部品牌条(明黄) → 新人整图 → 精选音色 → 登录 CTA → 配音示例。
   复用线上白卡（.panel）+ 极轻阴影体系，不新增描边；
   主 CTA 用品牌明黄 #FFE500，与编辑器主按钮同一色，不降级成浅黄。 */
.guest-market{display:flex;flex-direction:column;gap:14px;padding:0 16px 24px}
.guest-market-hero{min-width:0}
.guest-market-hero .guest-banner-img{display:block;width:100%;height:auto;border-radius:16px}
.guest-market-card{padding:16px 14px;border-radius:16px;background:var(--box-surface)}
.gm-head{display:flex;align-items:center;justify-content:space-between;gap:10px}
.gm-title{font-size:15px;font-weight:650;color:var(--box-ink);line-height:1.4}
.gm-hint{font-size:11px;color:var(--box-muted)}
.gm-more{display:flex;align-items:center;gap:2px;min-height:32px;padding:0;background:transparent;
 font-size:12px;font-weight:600;color:var(--box-text)}
.gm-lead{display:block;margin-top:4px;font-size:12px;color:var(--box-muted);line-height:1.5}
/* 单条音色：头像 + 名称/简介 + 试听，行高 56，与编辑器音色卡同一视觉语言 */
.gm-voice{display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--box-border)}
.gm-voice:first-of-type{margin-top:8px}
.gm-voice-avatar{flex:0 0 auto;width:38px;height:38px;border-radius:12px;background:var(--box-soft);
 display:flex;align-items:center;justify-content:center;overflow:hidden}
.gm-cover{width:100%;height:100%}
.gm-voice-main{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}
.gm-voice-name{font-size:14px;font-weight:600;color:var(--box-ink);line-height:1.3}
.gm-voice-desc{font-size:12px;color:var(--box-muted);line-height:1.4;overflow:hidden;
 text-overflow:ellipsis;white-space:nowrap}
.gm-try{flex:0 0 auto;display:flex;align-items:center;gap:4px;min-height:32px;padding:0 12px;
 border-radius:99px;background:var(--box-primary);color:var(--box-ink);font-size:12px;font-weight:600}
/* 主 CTA：品牌明黄实心，高度 48，整行 */
.gm-cta{display:flex;align-items:center;justify-content:center;gap:6px;width:100%;min-height:48px;
 border-radius:14px;background:var(--box-primary);color:var(--box-ink);font-size:15px;font-weight:650}
.gm-cta:active{transform:scale(.99)}
/* 配音示例行 */
.gm-sample{display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid var(--box-border)}
.gm-sample:first-of-type{margin-top:8px}
.gm-sample-icon{flex:0 0 auto;width:34px;height:34px;border-radius:10px;background:var(--box-soft);
 display:flex;align-items:center;justify-content:center}
.gm-sample-main{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}
.gm-sample-title{font-size:13px;color:var(--box-ink);line-height:1.35;overflow:hidden;
 text-overflow:ellipsis;display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical}
.gm-sample-meta{font-size:11px;color:var(--box-muted)}
.gm-sample-go{flex:0 0 auto;color:var(--box-muted);display:flex;align-items:center}
.intro-text{display:flex;flex-direction:column;min-width:0;max-width:100%}
/* 标题必须能按可用宽度自然换行：<text> 编译成 <uni-text> 默认 display:inline 且
   white-space:pre-line，父级再窄也不会断行；这里显式 block + 允许换行，
   高亮段单独 inline 跟随，长标题在窄屏自动折行而不裁切、不横向滚动。 */
.intro-title{display:block;max-width:100%;font-size:23px;line-height:1.35;font-weight:650;
 color:var(--box-ink);letter-spacing:-.02em;white-space:normal;overflow-wrap:break-word;word-break:break-word}
.intro-title .intro-plain{display:inline;white-space:normal}
/* 小标题（促销 kicker）：刻意做得比副标题更轻——它是「附加信息」而不是主标题的一部分。
   用柔和浅黄底 + 深棕字，与大面积的品牌黄选中态区分开，避免首页出现第二块高饱和黄色。
   没有 kicker 时元素整个不存在（模板 v-if 判空），所以这里的 margin-top 不会造成空行。 */
.intro-kicker{display:inline-block;align-self:flex-start;max-width:100%;font-size:11px;line-height:18px;
 font-weight:600;color:#7a6520;background:#fffbdc;border-radius:999px;padding:1px 9px;margin-bottom:6px;
 white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.intro-sub{display:block;max-width:100%;font-size:11px;color:var(--box-muted);margin-top:7px;
 line-height:1.55;white-space:normal;overflow-wrap:break-word}
.intro-aside{display:none}

/* 标题强调短语的荧光下划线（Demo .highlight::after）
   1) 模板里必须有真实的 .highlight 节点，只写伪元素 CSS 不会生效；
   2) 伪元素要落在「文字之下、卡片背景之上」：父级 .highlight 建 isolation:isolate
      形成独立层叠上下文，伪元素 z-index:-1 就只会沉到该上下文底部，不会掉到页面背景后。
   3) uni-app H5 把 <text> 编译成 <uni-text>（display:inline），absolute 定位的
      包含块会退到最近的块级祖先——所以这里必须显式 inline-block 才能让下划线贴着文字。
   4) 不再写 nowrap：高亮文本由后台配置，可能变长；窄屏下必须能跟着普通段一起换行。
      inline-block 元素默认整块不拆行，所以只对「放得下一行」时保持整体，
      放不下时由 max-width:100% 撑满并允许内部换行。 */
.intro-title .highlight{position:relative;display:inline-block;isolation:isolate;
 max-width:100%;white-space:normal;overflow-wrap:break-word;word-break:break-word}
.intro-title .highlight::after{content:"";position:absolute;left:-2px;right:-3px;
 bottom:1px;height:8px;border-radius:3px;background:#ffe147;
 transform:rotate(-1.3deg);z-index:-1;pointer-events:none}

/* ---------- 编辑卡标题行 / 设置卡小节标题（共享结构）----------
   display/flex/对齐属于结构，必须对所有宽度生效：
   旧写法把这些放进 min-width:960px，手机端只剩 align-items，
   于是「配音文案」与保存状态粘连、「调节」被挤到标题下一行。 */
.panel-title{display:flex;align-items:center;justify-content:space-between;gap:12px}
.saved{display:inline-flex;align-items:center;gap:4px;min-width:0;font-size:11px;color:#878a82;
 white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.saved>.box-icon{flex:0 0 auto}
.saved-failed{color:var(--box-danger,#b83e35)}
.section-label{display:flex;align-items:center;justify-content:space-between;gap:10px}
.setting-edit{display:inline-flex;align-items:center;gap:4px;flex:0 0 auto;background:transparent;white-space:nowrap}

/* ---------- 两卡容器 ----------
   手机：单列 + gap 提供卡片间距（不再给子卡加 margin-top，避免双倍空隙）。
   PC：同一 Grid 行、align-items:stretch，两卡由内容自然等高。
   .settings-panel 不加 align-self、不加 margin-top —— 这两条正是上一轮
   「顶边差 12px、底边差 75px」的直接原因。 */
.creation-grid{display:flex;flex-direction:column;gap:12px}
.editor-panel,.settings-panel{margin:0}

/* ---------- 底部预留（手机）----------
   固定生成条高度不再由「按钮 + 一行说明」堆出来，所以预留值也随之收敛：
   旧值是 218px（操作条 102 + 导航 70 + 余量），其中 102 里有一半是那行被删掉的长说明。
   现在用统一的布局变量表达，三处（预留 / 操作条 / 导航基线）引用同一个来源，
   避免以后再出现「96px 盖住操作条、218px 才够」的补丁叠加。
   ⚠️ 尾随余量只给 16px（Demo .main 手机 padding-bottom:105px）。
   实测给 40px 时滚到底后卡片末行与固定条之间空出 124px 的白，
   因为「卡片自身高度」已经包含在内容里，预留只需正好盖住操作条 + 导航。 */
/* ---------- 软键盘避让（手机）----------
   固定栏和底部导航都是 position:fixed —— 它们贴的是「布局视口」底边，
   而 iOS / Android 弹出软键盘时收缩的是「视觉视口」（visualViewport），
   布局视口不变。结果就是键盘盖上来时固定栏仍停在原位：
   实测 390×844 缩到 390×500 时，固定栏落在 368~432，
   而输入框占 213~384，固定栏压住输入框最后 16px。
   --kb-inset 由页面的 visualViewport 监听写入（见 script 里的 syncKeyboardInset）：
   键盘收起时恒为 0，布局与改动前完全一致；键盘弹出时等于被键盘吃掉的高度。 */
.home-screen{--dock-h:64px;--nav-h:68px;--kb-inset:0px}
.create-body{position:relative;z-index:1;padding:0 16px calc(var(--dock-h) + var(--nav-h) + 16px + env(safe-area-inset-bottom));background:var(--box-bg)}
/* 键盘弹出：固定栏贴住「键盘上沿」。
   position:fixed 的 bottom:0 贴的是布局视口底边；键盘占掉底部 --kb-inset，
   所以把 bottom 设成 --kb-inset，固定栏底边正好落在键盘顶边。
   底部导航此时整块让位（它本来就被键盘盖住，留着只会多占一截滚动高度）。 */
.home-screen.keyboard-open .generate-dock{
 bottom:var(--kb-inset);
 background:var(--box-surface);
 box-shadow:0 -8px 24px rgba(38,48,19,.10)}
.home-screen.keyboard-open .bottom-nav{display:none}
/* 手机端「文案编辑卡」：手机隐藏 .editor-bottom（消耗摘要与生成操作交给固定底栏）。 */
.editor-panel{padding:18px;border-radius:17px;background:var(--box-surface);min-height:302px}
.editor-panel .panel-h2{font-size:15px;font-weight:650;color:var(--box-ink)}
.editor-panel .editor-tools{margin-top:14px;gap:6px}
.editor-panel .template-chip{font-size:10px;padding:0 9px;min-height:28px;background:#f5f6f2;color:#74776d;border-radius:7px;display:inline-flex;align-items:center;gap:5px}
.editor-panel .text-wrap{margin-top:16px;position:relative;min-height:171px}
.editor-panel .editor-text{width:100%;min-height:171px;height:171px;font-size:15px;line-height:1.9;padding:0 0 22px;color:var(--box-ink);background:transparent;border:0}
.editor-panel .editor-count{position:absolute;right:0;bottom:0;font-size:10px;color:var(--box-muted)}
/* .editor-bottom 的显隐只由「设备」决定，不由优先级决定：
   - 基础层（手机）display:none：卡内的消耗摘要与生成按钮整块不渲染，
     手机上只会看到底部固定栏那一个生成按钮，不会出现两个按钮、两套额度文案。
   - 桌面媒体查询里 display:block：PC 保留卡内操作区。
   旧实现基础层没写 display:none（桌面才写 block），手机因此同时显示了
   卡内按钮与固定栏按钮——这是「重复操作栏」的真正原因，不是样式没盖住。 */
.editor-panel .editor-bottom{display:none}

/* ===== 作品页工具栏（v1.1 / Demo work-toolbar）=====
   筛选与搜索分两行：筛选按钮行在上，搜索框全宽在下。
   按钮不收缩（合同「标签不可收缩」同规则），数量用真实条数。 */
.works-head{display:flex;align-items:flex-end;justify-content:space-between;gap:12px}
.works-head-text{display:flex;flex-direction:column;gap:4px;min-width:0}
.works-new{display:flex;align-items:center;gap:6px;flex:0 0 auto;min-height:40px;padding:0 16px}
.work-toolbar{display:flex;flex-direction:column;gap:10px}
.filter-row{display:flex;gap:8px;overflow-x:auto;padding-bottom:2px;-webkit-overflow-scrolling:touch}
.filter-btn{flex:0 0 auto;display:flex;align-items:center;gap:5px;min-height:36px;padding:0 14px;border-radius:999px;background:var(--box-surface);color:var(--box-text);font-size:13px;white-space:nowrap}
.filter-btn.active{background:var(--box-primary);color:var(--box-ink);font-weight:600}
.filter-count{font-size:11px;opacity:.62;font-variant-numeric:tabular-nums}

/* 设置卡（Demo .settings-panel）：手机端为单列卡片，
   三块之间用 1px 分隔线（Demo .settings-divider）分隔，不再有独立的音乐条卡片。
   ⚠️ 这里不写 margin-top：卡片间距由 .creation-grid 的 gap 统一提供。
   旧值 margin-top:12px + gap:12px = 24px，且有 gap 时还会把右卡整体下推 12px，
   正是「左卡 top=113、右卡 top=125」的根因。 */
.settings-panel{border-radius:17px;padding:18px;background:var(--box-surface)}
.settings-panel .section-h2{font-size:14px;font-weight:650;color:var(--box-ink)}
.settings-panel .section-hint{font-size:10px;color:var(--box-muted)}
/* 音色行排列：手机是「封面 + 名称 + 右侧操作」一行（nowrap，操作行右对齐）；
   PC 是 wrap，操作行独占一行（.preview-row flex-basis:100%）。
   旧实现把 nowrap 写成 `.settings-panel .voice-current`（特异度 0,2,0），
   压过了桌面 `.voice-current`（0,1,0）的 wrap，于是 PC 上操作行仍挤在同一行，
   把 .voice-main 压成 0 宽（音色名看不见）。
   现在两边同用一个选择器名、只由媒体查询区分，不再靠优先级对撞。
   ⚠️ 分隔线也一并去掉 .settings-panel 前缀（原来 0,2,0 会压过桌面 0,1,0 的 20px）：
   手机 Demo 是 16px、PC Demo 是 20px，两个值各自在对应媒体查询里写一次。 */
/* 手机端分隔线上下的 12px（原 16px）：
   这是本轮唯一可以在「不碰内容」的前提下回收的空白。两条分隔线共省 8px，
   四条分隔边距就是 16px——刚好把 360x780 首屏差的那 22px 里的大头找回来。
   为什么不去动 .settings-panel 的 18px 内边距：那是卡片与屏幕的呼吸感，
   收到 16px 以下会让三块内容贴边，视觉上变成「挤」而不是「紧凑」。 */
.settings-divider{height:1px;background:var(--box-border);margin:12px 0}
.voice-current{display:flex;align-items:center;flex-wrap:nowrap;gap:10px;margin-top:13px}
.voice-cover-avatar{width:43px;height:50px;border-radius:10px;overflow:hidden;background:#fff3ba;display:flex;align-items:center;justify-content:center;flex:0 0 auto}
.voice-cover-avatar .cover-img{width:100%;height:100%}
/* min-width:0 允许收缩到容器宽，但不允许被兄弟元素压成 0：
   基础层给一个下限，PC 的 wrap 布局下自然恢复为弹性宽度。 */
.voice-main{flex:1 1 auto;min-width:72px;display:flex;flex-direction:column;gap:2px;overflow:hidden}
.settings-panel .voice-main .voice-name{font-size:14px;font-weight:600;color:var(--box-ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.settings-panel .voice-desc{font-size:11px;color:var(--box-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
/* 手机：操作行不收缩、贴右（Demo 手机 .preview-row{margin:0 0 0 auto;flex:0 0 auto}） */
.preview-row{display:flex;align-items:center;gap:6px;margin:0 0 0 auto;flex:0 0 auto}
.preview-row .preview-btn{width:58px;min-width:58px;flex-shrink:0;font-size:11px;height:32px;gap:4px;white-space:nowrap;border-radius:9px;background:#f5f6f2;display:inline-flex;align-items:center;justify-content:center}
.preview-row .voice-change{flex:0 0 60px;width:60px;font-size:11px;height:32px;white-space:nowrap;border-radius:9px;background:#fffbdc;display:flex;align-items:center;justify-content:center}
.setting-edit{font-size:10px;min-height:25px;display:flex;align-items:center;gap:4px;color:#818575;background:transparent;padding:0}
.setting-summary{margin-top:8px;display:none;grid-template-columns:repeat(3,1fr);gap:7px}
/* 手机端三参数状态栏：三等分 Grid，单行、不横向滚动。
   高度用 min-height 而不是 height：360px 窄屏时数值可能出现三位数（+12 / 音量 100%），
   写死高度会让文字被裁；给下限 + 让内容自然撑开，才能「不截断重要数值」。
   6px 间距是实测结论：360px 下内宽 328px，(328 - 12) / 3 ≈ 105px，
   每项要装下 15px 图标 + 4px 间隙 + 两字名称 + 数值，105px 刚好不挤。 */
.setting-line{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-top:6px}
/* 每项：柔和浅灰底 + 10px 圆角，图标/名称/数值同一水平线居中对齐。
   min-width:0 是关键：Grid 子项默认 min-width:auto，内容一长就把列顶宽、
   整行溢出去，这正是「三参数换行/截断」最常见的成因。
   高度定为 36px（而非 38~42 的建议值）：这 4px 是 360x780 首屏容纳背景音乐入口的
   临界值。36px 不承载点击（状态栏刻意不做编辑入口），只需保证 15px 图标与 12.5px
   数字的呼吸空间，实测 360 档最挤的一格仍有 8px 余量，不牺牲可读性。 */
.setting-param{display:flex;align-items:center;justify-content:center;gap:4px;
 min-width:0;min-height:36px;padding:0 6px;border-radius:10px;background:#f5f6f5;
 color:#6f766f;overflow:hidden}
.setting-param-name{font-size:11px;color:#6f766f;white-space:nowrap;flex-shrink:0}
/* 数值加粗并按等宽数字对齐：切换 1.0× / 1.2× 时位宽不变，三项不会互相推挤 */
.setting-param-val{font-size:12.5px;font-weight:600;color:#232421;white-space:nowrap;
 font-variant-numeric:tabular-nums;flex-shrink:0}
.setting-param-unit{font-size:10px;font-weight:500;margin-left:1px}
.setting-cell{padding:8px 5px;background:#f7f8f5;border-radius:10px;text-align:center}
.setting-strong{display:block;font-size:13px;font-weight:550;color:var(--box-ink);font-variant-numeric:tabular-nums}
.setting-unit{font-size:9px;margin-left:1px;font-weight:400}
.setting-key{display:block;font-size:9px;color:#8c8f85;margin-top:1px}
.music-row{margin-top:9px;gap:9px;display:flex;align-items:center}
.music-symbol{width:32px;height:32px;border-radius:10px;background:#fffbdc;display:flex;align-items:center;justify-content:center;flex:0 0 auto;color:#75601b}
.music-copy{flex:1;min-width:0;display:flex;flex-direction:column}
.music-title{display:block;font-size:11px;font-weight:500;color:var(--box-ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.music-sub{display:block;font-size:10px;color:#92968a;margin-top:2px}
/* 「添加音乐 / 更换音乐」：可发现性按本轮要求提升——
   未添加时用柔和浅黄 #FFFBDC（与生成配音的高饱和明黄区分，主操作仍唯一），
   已添加后（.has-music）回到中性浅灰，因为此时它只是「更换」辅助操作。
   居中必须显式写 inline-flex + align-items + justify-content：
   uni-app 把 <button> 编译成 <uni-button>，内部文字包在 <span> 里，
   只靠 line-height 居中在 PC 上会偏下 1~2px（实测文字盒比按钮盒低）。
   同时把 min-width 设为 0 并允许不换行，避免文字被内部 span 挤开。 */
.music-add{display:inline-flex;align-items:center;justify-content:center;
 font-size:12px;min-height:32px;height:32px;padding:0 12px;border-radius:9px;
 background:#fffbdc;color:#232421;white-space:nowrap;flex:0 0 auto;
 line-height:1;box-sizing:border-box;font-weight:500}
.music-add>text,.music-add>span{display:inline-flex;align-items:center;line-height:1;white-space:nowrap}
/* 已添加音乐：换成中性浅灰，视觉上退居辅助操作 */
.music-add.has-music{background:#f3f4f0;color:#555953}
@media(hover:hover){
 .music-add:hover{background:#fff3b0}
 .music-add.has-music:hover{background:#ecefe8}
}
.music-add:active:not(:disabled){background:#fff3b0}
.voice-empty{margin-top:13px;display:flex;align-items:center;gap:8px;font-size:12px;color:var(--box-muted)}

/* 生成按钮基础样式（手机固定操作区里使用；桌面在 960 媒体查询里改为卡内 190×48） */
.generate-btn{margin:0;min-height:44px;font-size:14px;font-weight:700;border-radius:12px;
 background:var(--box-primary);color:var(--box-ink)}

/* 生成操作区（仅手机）——Demo .mobile-generate：
   左「本次字数 / 可用额度」两行小字，右 158×44 主按钮，两栏 space-between。
   高度由内容决定，不写死；底部贴在主导航上沿（--nav-h 与底部预留同源）。
   ⚠️ 手机必须 padding-bottom 不为 0：iOS 全面屏的 --nav-h 是 68px，
   .bottom-nav 内部又叠加了 env(safe-area-inset-bottom)，两者不同步，
   所以固定条只贴 --nav-h，安全区那一层由导航自身承担，不重复计算。 */
.generate-dock{
 position:fixed;left:0;right:0;z-index:6;
 bottom:calc(var(--nav-h) + env(safe-area-inset-bottom));
 background:rgba(255,255,255,.95);
 backdrop-filter:blur(12px);
 padding:10px 16px;
 border-top:0;
 box-shadow:0 -5px 16px rgba(38,48,19,.02);
}
.dock-row{display:flex;align-items:center;justify-content:space-between;gap:12px}
.dock-usage{display:flex;flex-direction:column;min-width:0;line-height:1.6}
.dock-count{font-size:10px;color:#858d78}
.dock-strong{font-size:12px;font-weight:550;color:#3a4430;font-variant-numeric:tabular-nums}
.dock-quota{font-size:10px;color:#858d78;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.generate-dock .generate-btn{width:158px;min-width:158px;max-width:158px;height:44px;min-height:44px;
 border-radius:12px;font-size:14px;gap:7px;flex:0 0 auto;padding:0 12px}
/* 窄屏（≤370）按钮略收，避免挤压左侧字数（Demo @media(max-width:370px) 同规则） */
@media(max-width:370px){
 .generate-dock{padding:10px 12px}
 .generate-dock .generate-btn{width:145px;min-width:145px;max-width:145px}
}
.generate-dock .form-error{margin:0 0 8px}
/* 礼包差额提前提示（P1 #127）：写在基础层，手机端 dock 与 PC editor-bottom 共用。
   视觉弱于报错（form-error）：这是「提前提醒 + 出路」，不是失败状态；
   文字独占一行 + 两个操作按钮并排一行：窄屏（H5 390）下不会把按钮挤成竖排文字。
   ⚠️ uni-button 自带 UA 默认样式，边框圆角必须显式覆盖。 */
.quota-short-hint{display:flex;align-items:center;flex-wrap:wrap;gap:4px 8px;margin-top:8px;padding:8px 11px;border:1px solid #f1dfb6;border-radius:8px;background:#fdf6e7;color:#8a6116;font-size:12px;line-height:1.5}
.quota-short-text{flex:1 1 100%;font-weight:600}
.quota-short-act{flex:0 0 auto;display:inline-flex;align-items:center;height:26px;min-height:26px;padding:0 10px;border-radius:13px;border:1px solid #d9bd7f;background:#fff;color:#7a5a10;font-size:12px;line-height:1;width:auto;overflow:visible}
.quota-short-act::after{display:none}
.quota-short-act.is-primary{background:#7a5a10;border-color:#7a5a10;color:#fff}
.quota-short-hint .quota-short-act.is-primary{margin-left:auto}
/* 生成中按钮保持黄色主色。
   theme.scss 把 uni-button[disabled] 统一压成灰底（--box-neutral），
   那套规则适合「未达条件不可点」的按钮；但生成中的按钮是**正在执行的主操作**，
   压成灰底会让主操作在视觉上消失，与 v1.1 的黄色主操作体系不符。
   这里只覆盖本页的 .generate-btn，不动主题里的全局 disabled 规则。
   图标不重复：生成中时 <BoxIcon> 由 v-if 移除，改由 uni 自带 spinner 顶替。 */
.generate-btn[disabled]{opacity:1;background:var(--box-primary);color:var(--box-ink)}
.generate-label{white-space:nowrap}
.active-work{margin-top:14px}

/* 底部导航 ----------
   高度用 --nav-h 一个变量表达（Demo min-height:68px），
   生成条、页面底部预留都引用它，不再各写一份 70/96/218。
   min-height 必须落在 .bottom-nav 自身（不是 padding 叠加），
   否则实测 nav 高会到 70.3px、把生成条顶下去 2.3px 压住导航。 */
.bottom-nav{min-height:var(--nav-h);height:var(--nav-h);box-sizing:border-box;
 padding:6px 6px calc(6px + env(safe-area-inset-bottom));background:var(--box-surface);border-top:1px solid var(--box-border)}
.nav-item{background:transparent;border-radius:14px;min-width:64px;gap:3px;padding:4px 0 2px;color:var(--box-muted);font-size:11px;line-height:1.3}
.nav-item.selected{color:var(--box-ink);font-weight:600}
.nav-icon{width:40px;height:34px;border-radius:13px;background:transparent}
.nav-item.selected .nav-icon{background:var(--box-primary)}

/* ---------- 动效（Demo 源码对照）----------
   · 主按钮按压：Demo button{transition:background .18s,transform .18s,box-shadow .18s}
     + button:active:not(:disabled){transform:scale(.97)}
   · 卡片首次入场：.editor-panel riseIn .45s，.settings-panel .45s .07s both（右卡稍延后）
   · PC 弹层：fadeIn .15s + modalIn .22s（淡入 + 12px 轻位移 + 轻微缩放）
   · 手机底部抽屉：sheetIn .25s（从下方 50px 上移）
   uni-app 把 <button> 编译成 <uni-button>，激活态是 .uni-button-active 而不是 :active，
   所以按压效果必须同时挂在两个选择器上，否则真机/H5 都不会有反馈。 */
button,.uni-button{transition:background .18s ease,transform .18s ease,box-shadow .18s ease,color .18s ease,border-color .18s ease}
button:active:not(:disabled),button.uni-button-active:not(:disabled),
.uni-button:active:not(:disabled),.uni-button.uni-button-active:not(:disabled){transform:scale(.97)}
.rail-member,.generate-btn{will-change:transform}

/* 白卡在连体结构里要填满剩余高度：黑栏 44px 固定，其余归白卡。
   手机端 .editor-card 高度由内容决定，flex:1 无副作用；
   桌面端 .editor-card 被网格 stretch 到行高，白卡因此铺满，两卡底边仍对齐。 */
.editor-card>.editor-panel{flex:1 1 auto;min-width:0}
/* 卡片首次入场：类由脚本在首帧后挂上（.enter-once），只播一次。
   ⚠️ V5.3 起动画挂在 .editor-card 上（黑栏 + 白卡作为一整块入场），
   因为 .editor-panel 已不再是 .creation-grid 的直接子项——
   旧选择器 .creation-grid>.editor-panel 会静默失效，左卡入场动画消失。 */
.enter-once .creation-grid>.editor-card{animation:riseIn .45s ease-out both}
.enter-once .creation-grid>.settings-panel{animation:riseIn .45s .07s ease-out both}
@keyframes riseIn{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:translateY(0)}}

/* 弹层：overlay 淡入、面板轻位移（PC 居中弹层用 modalIn，手机底部抽屉用 sheetIn） */
.overlay{animation:fadeIn .18s ease-out both}
.sheet{animation:sheetIn .24s ease-out both}
@keyframes fadeIn{from{opacity:0}to{opacity:1}}
@keyframes sheetIn{from{transform:translateY(50px);opacity:.6}to{transform:translateY(0);opacity:1}}
@keyframes modalIn{from{opacity:.5;transform:translateY(12px) scale(.985)}to{opacity:1;transform:translateY(0) scale(1)}}

/* 减少动态偏好：减弱而非硬关（关掉 transform 会让布局跳一下） */
@media(prefers-reduced-motion:reduce){
 button,.uni-button{transition-duration:.01ms!important}
 button:active:not(:disabled),button.uni-button-active:not(:disabled),
 .uni-button:active:not(:disabled),.uni-button.uni-button-active:not(:disabled){transform:none}
 .enter-once .creation-grid>.editor-card,
 .enter-once .creation-grid>.settings-panel{animation-duration:.12s}
 .enter-once .creation-grid>.settings-panel{animation-delay:0s}
 .overlay,.sheet{animation-duration:.12s}
}

/* ============ 作品页文字规范（本轮）============
   页面标题由 .page-title 统一提供（20px/28px/600，与音色页同一类）；
   这里只定义作品卡与保存提示的层级，字号/行高来自 theme.scss 的变量。
   小程序沿用 px 逻辑像素（既有适配方式），不把同一数字改写成 rpx。 */
.work-notice{font-size:var(--fs-meta);line-height:var(--lh-meta);font-weight:400}
/* 提示文案改为后台可配后，长度不再可控（最长 120 字），必须允许自然换行，
   否则长文案会被 .notice 的单行省略规则截断——用户就看不到「不消耗字符」这半句。 */
.work-notice .notice-text{white-space:normal;overflow-wrap:anywhere;word-break:break-word}
/* uni-app H5 把 <text> 编译成 <uni-text>，默认 display:inline。
   而行内元素上写 overflow:hidden / text-overflow:ellipsis 是**完全无效**的——
   实测超长标题会以 674px 的原始宽度直接溢出 328px 的卡片（截图上标题冲出右边界）。
   所以这里必须显式 display:block 才能让省略号生效。
   内层还有一个 <span>（真正装文字的元素），它也要 block + 省略，
   否则父级 block 了、子 span 照旧按内容撑开。 */
.work-name{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:14px;line-height:20px;font-weight:500;color:var(--box-ink);min-width:0}
/* uni-app H5 的框架默认样式里有一条 `uni-text{white-space:pre-line}`
   （见产出物 uni.*.css）。它作用在 .work-name 内部那个 <span> 上，
   而 white-space 不被父级的 nowrap 覆盖 —— 子元素已显式声明，效果是
   长标题照旧换行、把 .work-name 从 20px 撑到 60px，父级的
   text-overflow:ellipsis 因此永远等不到「一行装不下」的场合，
   表现就是长标题换行而不是省略。这里只把内层元素拉回 nowrap，
   不动全局 uni-text，避免影响其它页面。 */
.work-name uni-text,
.work-name .uni-text{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.work-name span{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.work-name text{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.work-info{font-size:var(--fs-meta);line-height:var(--lh-meta);font-weight:400;color:var(--box-text)}
.work-date{font-size:var(--fs-sub);line-height:var(--lh-sub);font-weight:400;color:var(--box-muted)}
.work-status{font-size:var(--fs-sub);line-height:var(--lh-sub);font-weight:400;color:var(--box-text)}
.work-status.status-bad{color:var(--box-danger)}

/* ============ 背景音乐（配音页）============
   未选：一行紧凑提示，不占视觉重量；
   已选：名称行 + 「音乐音量」五档，「音乐音量」只作用于背景音乐，与人声音量互不换算。 */

/* 选择面板
   ⚠️ 原实现只有 max-height:82vh + overflow-y:auto，靠整层滚动承载所有内容，
   但底部 .sheet-foot 用了 position:sticky 想常驻——两者互相冲突：
   .overlay 是 align-items:flex-end，弹层贴底，sticky 在「整层滚动」的场景下
   找不到滚动容器，底部操作条实际跟着内容一起被顶出可视区，
   实测 1280×720 下分类行（全部/活力动感/…）落到弹层下边缘之外。
   改法：弹层本身做成纵向 flex 且不滚动，只让中间内容区滚动，
   底部操作条作为正常 flex 子项常驻底部，不再依赖 sticky。
   这样标题、分类、底部按钮三者位置由 flex 决定，在任何视口高度下都不会错位。 */
.music-sheet{max-height:82vh;overflow:hidden;display:flex;flex-direction:column;gap:2px}
/* 弹层底部操作：取消/完成并排，各占一半，触摸高≥44px。
   两者尺寸一致，避免「完成」显得比「取消」更重而诱导误点。 */
.sheet-actions{display:flex;align-items:center;gap:10px;margin-top:14px}
.sheet-actions>button{flex:1;min-height:44px}
/* ⚠️ order 必须显式归零：桌面音色库给 .cat-scroll 设了 order:1（让分类排在搜索左边），
   而弹层里的分类复用了同一个类名，于是继承了 order:1，被 flex 排到弹层最末尾——
   实测它落在弹层下边缘之外（top=658 / 弹层 bottom=720，被「完成」按钮压住）。
   这里用「容器 + 元素」两段选择器提高特异性：桌面那条 .cat-scroll{order:1} 在媒体
   查询里且特异性相同，只靠 .music-cats{order:0} 会被它盖掉（上一版就这么失效的）。 */
.music-sheet .music-cats{flex:0 0 auto;order:0;margin:4px 0 2px}
/* 列表：作为 flex 子项占据剩余高度，且允许收缩（min-height:0 是 flex 子项能滚动的必要条件，
   否则内容会把父容器撑开、overflow 失效）。滚动交给列表自己，弹层本体不滚。 */
.music-list{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:40vh;overflow-y:auto;margin-top:4px}
.music-empty{padding:16px 2px;text-align:center}
/* 弹层底部操作：作为 flex 子项常驻，不滚动、不被压缩。
   去掉原来的 position:sticky —— 弹层已不滚动，sticky 没有意义；
   保留 flex:0 0 auto 让它始终完整可见。 */
.sheet-foot{flex:0 0 auto;display:flex;flex-direction:column;gap:8px;padding-top:10px;background:var(--box-surface);box-shadow:0 -8px 12px -10px rgba(30,32,20,.28)}

/* ---------- 配音示例面板 ----------
   与背景音乐弹层同一套纵向 flex 结构：标题/分类/确认条常驻，只有列表滚动。
   不复用 .music-sheet 的类名，是因为示例面板多一个「分类条」和「确认条」，
   高度分配不同（音乐弹层的 40vh 上限对示例太矮，示例正文比音乐名长）。 */
.sample-sheet{max-height:84vh;overflow:hidden;display:flex;flex-direction:column;gap:4px}
/* 桌面居中弹层：84vh 是按「贴底抽屉」估算的，居中后上下各留 24px padding，
   实际可用高度是 100vh-48px，84vh 会顶到边缘。这里改成 100%（受 overlay 的 padding 约束），
   既不会超出，也不会在宽屏上被无谓地压矮。 */
@media(min-width:960px){
 .sample-sheet{max-height:100%}
 .sample-list{max-height:none}
}
.sample-tip{margin:-2px 0 2px;line-height:1.5}
/* 分类横滚：单行不换行，手指横滑；-webkit-overflow-scrolling 让 iOS 滚得顺 */
.sample-cats{flex:0 0 auto;white-space:nowrap;margin:2px 0 2px}
.sample-cat{display:inline-flex;align-items:center;justify-content:center;min-height:32px;padding:0 12px;margin-right:7px;
 border-radius:16px;background:#fff;border:1px solid var(--box-border);font-size:12px;color:#5f6259}
.sample-cat.on{background:var(--box-primary);border-color:var(--box-primary);color:var(--box-ink);font-weight:650}
/* 替换确认条：用暖色底把人拦住，不用红色——这不是错误，是一个需要决定的岔路 */
.sample-confirm{flex:0 0 auto;margin:2px 0 6px;padding:10px 12px;border-radius:12px;
 background:#fff8e1;border:1px solid #ffe58a}
.sample-confirm-text{display:block;font-size:12px;line-height:1.55;color:#6b5b18}
.sample-confirm-actions{display:flex;gap:8px;margin-top:8px;justify-content:flex-end}
/* 确认条里的两个按钮：比常规按钮矮一档，但仍然保住 40px 触摸高度
   （Apple/微信的触控建议下限是 44px「视觉热区」，40px 实高在带 8px 外边距时可点面积达标）。
   原来误用了未定义的 .small 类，实际继承 .primary/.secondary 的 44px，
   在一条只有两行字的确认条里显得过重，把「取消/替换」变成了视觉主次不明的两坨黄色。 */
.sample-confirm-actions .primary,
.sample-confirm-actions .secondary{min-height:36px;padding:6px 14px;font-size:12px;border-radius:999px}
/* 列表：flex 子项占剩余高度 + min-height:0 才真的能滚（flex 子项默认 min-height:auto 会撑破） */
.sample-list{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;overflow-y:auto;margin-top:2px;
 /* 底部留白：抽屉贴到屏幕下沿，最后一条若紧贴就会被 iPhone 的 Home 指示条压住，
    看起来像「还没到底」。安全区 + 12px 让最后一条有落地的余地。 */
 padding-bottom:calc(12px + env(safe-area-inset-bottom))}
.sample-item{display:flex;align-items:flex-start;gap:10px;width:100%;padding:11px 10px;margin-bottom:6px;
 text-align:left;background:#fff;border:1px solid var(--box-border);border-radius:14px;line-height:1.45}
/* 待替换的那条：加一圈强调边，让用户清楚「即将被替换的是这一条」 */
.sample-item.on{border-color:var(--box-primary);background:#fffdf0}
/* ⚠️ 微信小程序的 <button disabled> 会注入一套自带的灰化样式（opacity/背景/文字色），
   优先级高于普通类。确认条出现时所有条目暂时 disabled，如果不显式还原，
   被选中的那条会从「黄边高亮」变成「一片死灰」，用户反而看不出要点哪一条。
   这里把 disabled 状态的视觉还原成非禁用样式，只保留不可点击的语义。 */
.sample-item[disabled],.sample-item.uni-button-disabled{
 opacity:1;background:#fff;color:inherit;border-color:var(--box-border)}
.sample-item.on[disabled],.sample-item.on.uni-button-disabled{
 opacity:1;background:#fffdf0;border-color:var(--box-primary)}
.sample-icon{flex:0 0 auto;width:32px;height:32px;border-radius:10px;background:var(--box-soft);
 display:flex;align-items:center;justify-content:center;color:var(--box-ink)}
.sample-body{flex:1 1 auto;min-width:0;display:flex;flex-direction:column;gap:2px}
.sample-head{display:flex;align-items:baseline;justify-content:space-between;gap:8px}
.sample-title{font-size:13px;font-weight:650;color:var(--box-ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sample-chars{flex:0 0 auto;font-size:11px;color:var(--box-muted)}
.sample-summary{font-size:11px;color:var(--box-muted)}
/* 正文预览两行封顶：示例存在的意义是「让我判断要不要」，不是让我在这里读完 */
.sample-preview{font-size:12px;color:#5f6259;overflow:hidden;
 display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2}
.sample-empty{padding:18px 2px;text-align:center}
/* 撤销 chip：与普通 chip 区分开，但不用红色——撤销不是危险动作 */
.undo-chip{border-color:#d9d2a8;background:#fffdf0;color:#6b5b18}
.music-item{display:flex;align-items:center;gap:10px;padding:10px 2px;border-top:1px solid var(--box-border)}
.music-item:first-child{border-top:0}
.music-item.picked{background:var(--box-soft);border-radius:10px;padding-left:8px;padding-right:8px}
.music-item-main{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}
.music-item-name{font-size:13.5px;color:var(--box-ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.music-mine{font-size:11px;color:var(--box-muted);margin-left:6px}
.music-tick{width:20px;height:20px;border-radius:50%;border:1px solid var(--box-border);display:flex;align-items:center;justify-content:center;flex:0 0 auto}
.music-tick.on{background:var(--box-primary);border-color:var(--box-primary)}
.music-upload{display:flex;flex-direction:column;gap:4px;margin-top:10px;padding-top:10px;border-top:1px solid var(--box-border)}
.music-upload-btn{min-height:40px;font-size:13px;gap:6px}
.music-off{margin-top:6px;min-height:40px;font-size:13px;color:var(--box-text)}

/* ===== 桌面布局（严格按 Demo v1.1 源码移植）=====
   Demo 原始值（01-demo/index.html :root 与 .sidebar/.main/.studio-grid）：
     --sidebar:216px；.sidebar 固定 left:0 top:0 bottom:0 白底 padding:30px 20px 20px；
     .main max-width:1260px padding:12px 34px 40px；
     .studio-grid grid-template-columns:minmax(0,1.55fr) minmax(300px,1fr) gap:20px；
     .panel 白底 border-radius:20px，无描边；
     .generate-btn min-width:190px height:48px border-radius:13px。
   这一节必须位于文件末尾：基础规则在后段，写在中间会被反向覆盖（本页已踩三次）。 */
@media(min-width:960px){
 .mobile-only{display:none!important}
 /* 桌面弹层居中，而不是贴屏幕底。
    基础层 .overlay 是 align-items:flex-end（手机底部抽屉的正确语义），
    但桌面端沿用它会得到一个贴着浏览器底边、圆角只剩上两角的「半张卡片」：
    实测 1280×720 下弹层 top=258.8 / bottom=720，视觉上像被裁掉了一半。
    桌面改成居中 + 四角圆角 + 上下留白，与「模态对话框」的预期一致；
    手机仍是底部抽屉，两端的差异只由这一条断点决定，不改任何 JS 逻辑。 */
 .overlay{align-items:center;padding:24px}
 .sheet{border-radius:22px;padding:22px 22px 20px;box-shadow:0 18px 48px -18px rgba(30,32,20,.42);animation:modalIn .2s ease-out both}
 /* 桌面专用元素在这里统一恢复显示：基础层 .desktop-only{display:none}。
    - .topbar → flex（面包屑 + 右侧操作同行）
    - .app-sidebar → flex（下面侧栏块会再写一次完整属性，这里给出兜底）
    - .recent-section → block（最近作品是 <section> 块级） */
 .topbar{display:flex}
 .app-sidebar{display:flex}
 .recent-section{display:block}
 /* ⚠️ 关键：theme.scss 的 .screen{max-width:1080px;margin:auto} 会把整个首页夹在 1080px 居中容器里，
    那是旧版「导航和创作区一起塞进居中容器」的做法，与 Demo 的「侧栏 + 右侧独立主内容」冲突。
    这里必须解除该约束并改为「左内距 = 侧栏宽度」，否则主内容左侧会多出一段 100px 空白，
    实测 1280 视口下主内容只剩 864px、起始 x=316（Demo 为 216）。 */
 /* ---------- PC 应用外壳（App Shell）----------
    【右偏真实根因，实测于 1920×1080】
    旧结构：.home-screen 用 padding-left:216px 给侧栏让位；.app-sidebar 是 fixed
    贴在浏览器左边缘；.app-main 自己有 max-width:1260/1400px + margin:0 auto。
    于是 1920 下 .app-main 只有 1400 宽、可用区却有 1704（1920-216），
    auto 左右各分 152px → 主内容 x=368；2560 下各分 472px → x=688。
    **右偏不是"左边距不够"，而是"侧栏不属于主内容容器，主内容又要二次居中"**，
    侧栏与内容之间被 auto 撑出一道无意义的空白。

    新结构（不动模板层级，只换 CSS 布局模型）：
    body 灰底 → .home-screen 白色大圆角壳（居中、有上限）
      → .app-sidebar（flex 列，宽 196，在壳内自然排布，不再是 fixed）
      → .app-main（flex:1，左对齐，删除 margin:0 auto 与自身的 max-width）

    这样「壳居中、内容左对齐」由 flex 一次性决定，不需要任何负边距或 translate 补偿。
    ⚠️ 壳不能再设 overflow:hidden 来"让圆角好看"：那会把内部 sticky 顶栏、
    fixed 弹层、会员页底部购买条一起裁掉。圆角只做视觉，靠子元素自身圆角配合。 */
  .screen.home-screen{padding-bottom:0;padding-left:0;min-height:100vh;box-sizing:border-box;
   max-width:none;margin:0;width:100%;
   display:flex;align-items:stretch;justify-content:center;
   background:#eceeea!important;background-image:none!important}
  /* ⚠️ 光改 .screen 的底色不够：H5 下页面滚动容器是 uni-page-body（由 theme.scss 的
     page{background:var(--box-bg)} 给到 #f6f7f3），它包着 .screen、且比 .screen 高。
     内容超过一屏时，下方露出的那截是 uni-page-body 的底色，不是 .screen 的 ——
     实测截图里壳下面那条 #F6F7F3 就是这么来的，会与 #ECEEEA 拼成两段灰。
     外壳配色要求「外围灰与工作区浅灰要有可辨别但柔和的差异」，所以外层必须统一成 #ECEEEA。
     html/body 一并写，覆盖小程序与 H5 两种容器。 */
  uni-page-body,body,html{background:#eceeea!important}
 /* 壳本体：一个真实的块级容器，包住侧栏+工作区。
    宽度 min(100% - 48px, 1800px)：两侧至少留 24px 灰边，1920 时正好 1800。
    圆角 24px、极浅阴影（不用厚重浮空感），上下留 24px。
    margin 用 auto 让它自己居中——这是"壳"的居中，不是"内容"的居中，两者语义不同。

    ⚠️ 高度必须锁死成「视口 - 48」，而不是 min-height。
    实测缺陷：写 min-height 时壳高度随内容增长，页面整体滚动，
    滚 900px 后 shellTop=-876 —— 整个圆角卡片被滚出屏幕，外围灰底与圆角一起消失，
    "完整应用工作台"的视觉主张当场失效；同时侧栏的 sticky 也失去意义
    （sticky 是相对**滚动容器**粘的，壳本身在跑就没有可粘的基准）。
    改成固定高度 + .app-main 内部滚动后：壳永远完整占据视口，
    只有工作区内容滚动，这就是桌面应用（VS Code / Slack）的真实行为。 */
 .app-shell{display:flex;align-items:stretch;height:calc(100vh - 48px);
  width:min(calc(100% - 48px),1800px);margin:24px auto;border-radius:24px;
  background:#fff;box-shadow:0 2px 20px -8px rgba(35,36,33,.10);
  position:relative;z-index:1;overflow:hidden}
 /* 黄色弥散在工作区背景层：锚到工作区，不用 left:216px 硬编码，
    这样侧栏宽度变化时它自动跟随，且不会在壳外溢出。 */
 /* 黄色弥散：必须**没有硬边界**。
    踩过的坑：给伪元素写死 height:280px 再配 radial-gradient，椭圆在 280px 处
    还没衰减到 transparent，于是被元素高度硬切出一条水平色带（实测截图里
    在 y≈100 处出现明显横线）。
    修法：高度放到 420px 并让渐变在 55% 前就衰减到透明——色带的可见范围
    仍在前 260px 左右，但边界处 alpha 已经是 0，没有可切的"边"。
    底部再叠一层到 #f5f6f5 的线性渐变做保底，确保任何高度下都与工作区底色无缝。

    ⚠️ .app-main 变成滚动容器后，原先挂在它身上的 absolute 伪元素
    会跟着内容一起滚走（实测：作品页滚 600px 后顶部只剩纯灰，黄色氛围消失）。
    黄色渐变是**背景氛围**而不是内容，必须钉在工作区视口顶部。

    做法：不用伪元素，直接把渐变画在 .app-main 的 background-image 上。
    关键在 background-attachment：在**滚动容器自身**的坐标系里，
    scroll（默认值）= 相对该元素的 padding box 固定，不随内容移动；
    local 才是随内容滚动。所以这里必须显式写 scroll ——
    写 local 就会退回"跟着内容滚走"的错误效果。
    三层背景各自 420px 高、no-repeat，超出部分由 #f5f6f5 底色兜底，
    因此任何滚动位置都不会出现色块断层。 */
 .app-main{position:relative;z-index:1;flex:1 1 auto;min-width:0;
  max-width:none;margin:0;padding:26px 36px 40px;box-sizing:border-box;
  border-radius:0 24px 24px 0;
  height:100%;overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain;
  background-color:#f5f6f5;
  background-image:
   linear-gradient(to bottom,rgba(245,246,245,0) 62%,#f5f6f5 100%),
   radial-gradient(ellipse 70% 55% at 14% -18%,rgba(255,229,0,.40),transparent 72%),
   radial-gradient(ellipse 62% 50% at 84% -26%,rgba(255,248,76,.34),transparent 70%);
  background-repeat:no-repeat;
  background-size:100% 420px,100% 420px,100% 420px;
  background-position:0 0,0 0,0 0;
  background-attachment:scroll,scroll,scroll}
 /* 侧栏：从 fixed 改为壳内的 flex 列。
    宽度 196（参考值）——比旧 216 略窄，给工作区多 20px 呼吸空间。
    现在壳高度锁死、滚动交给 .app-main，侧栏是与滚动区并列的**静态列**，
    所以不再需要 sticky（壳不滚，它也就没有可粘的位移）。
    align-self:stretch 让 196 宽的底色完整贯通壳的上下，圆角由自身 radius 承担。

    ★ 底色从 #fff 改为暖灰 --shell-sidebar-bg(#F8F9F5)：
    纯白侧栏与浅灰工作区之间是 10 个亮度级的突变，视觉上像"贴了一块白板"，
    而且和编辑卡/设置卡同亮度，抢走了白色功能卡应有的层级。
    改暖灰后形成三级：导航 #F8F9F5 → 工作区 #F5F6F5 → 功能卡 #FFFFFF。
    ⚠️ 必须是**不透明纯色**，不能用 rgba/半透明白：
    工作区顶部有黄色弥散，半透明侧栏会被底层染成渐变，
    同一条侧栏在 1440 与 2560 上呈现两种色温。 */
 .app-sidebar{display:flex;flex-direction:column;position:relative;top:auto;left:auto;bottom:auto;
  width:196px;flex:0 0 196px;z-index:10;align-self:stretch;
  background:var(--shell-sidebar-bg);padding:30px 18px 20px;box-sizing:border-box;
  border-radius:24px 0 0 24px;
  /* 侧栏与工作区之间需要一条可辨识的边界。底色拉近之后这条线更重要，
     但绝不能画重：色值 --shell-sidebar-divider(#E7EAE4) 比两侧都暗一点，
     是「一条极浅的凹线」而不是「一道边框」。
     ⚠️ 不能用 border-right：那会把侧栏宽度变成 197px，工作区起点右移 1px，
     面包屑/标题/卡片的左边界全部跟着错位。用 inset box-shadow 画线，
     视觉有边界、盒模型不变（宽度仍是 196）。 */
  box-shadow:inset -1px 0 0 var(--shell-sidebar-divider)}
 /* 工作区内的内容上限：不再居中，永远贴左。
    1440 是"内容最宽多少"，不承担定位职责——定位由父级 flex 决定。
    这样 1920 下内容从工作区左内距开始，不会因为 auto 而浮到右侧。 */
 .app-main>.topbar,.app-main>.page-intro,.app-main>.create-body,.app-main>.recent-section{
  width:100%;max-width:1440px;margin-left:0;margin-right:auto}
 /* 侧栏样式见上方 App Shell 块（已从 fixed 改为 flex 列）。 */
 .app-sidebar .brand{display:flex;align-items:center;gap:10px;font-size:20px;font-weight:750;letter-spacing:-.04em;color:var(--box-ink)}
 .app-sidebar .brand-mark{width:36px;height:36px;border-radius:12px;background:var(--box-ink);color:var(--box-primary)}
 .sidebar-nav{display:flex;flex-direction:column;gap:8px;margin-top:46px}
 /* 导航项：未选中背景透明，直接露出侧栏暖灰——不再垫白色底板。
    选中态沿用品牌黄 --box-primary，与"关键业务操作"共用同一个品牌色，
    这是全页唯一的高饱和块，因此导航的当前位置一眼可见。
    Hover 用极浅中性灰 --shell-nav-hover(#EFF1EB)：比侧栏底色暗一点点，
    够看见、又不会与选中黄混淆（旧实现 hover 与 active 都是黄色系，
    鼠标划过已选中的项时两者叠在一起，反而看不出"当前在哪"）。 */
 .side-nav-item{display:flex;align-items:center;gap:13px;height:48px;padding:0 16px;border-radius:13px;font-size:14px;font-weight:500;color:#666963;background:transparent;text-align:left;line-height:1}
 .side-nav-item.active{background:var(--box-primary);color:var(--box-ink);font-weight:650}
 /* Focus 必须清晰可见且不依赖 hover（键盘用户不产生 hover）。
     2px 品牌墨色 outline + 3px offset，与 theme.scss 的全局
     button:focus-visible 规范完全一致——导航项不需要自己的偏移值，
     差异化只会让侧栏的焦点环和页面其余按钮看起来不是一套。
     active 项也要能被 focus 描出，所以不写 :not(.active)。
     ⚠️ 本条只有在模板带了 tabindex="0" 时才有意义（见模板处注释）。 */
 .side-nav-item:focus-visible{outline:2px solid var(--box-ink);outline-offset:3px}
 /* Hover 只在真有指针设备时生效（@media hover:hover）：
     触屏点按后 hover 态会"粘住"，在平板/带触摸的笔记本上留下一个假选中块。
     hover 浓度刻意压得很轻（--shell-nav-hover 只比侧栏底色暗 1 级），
     避免与 active 的品牌黄争夺"我在哪"的注意力。 */
 @media(hover:hover){
  .side-nav-item:not(.active):hover{background:var(--shell-nav-hover)}
 }
 .sidebar-bottom{margin-top:auto}
 /* 侧栏会员卡（Demo .rail-member）：图标+标题 / 说明 / 整宽按钮，15px 内距、15px 圆角。
    ⚠️ 三处行高必须按 Demo 的实测盒模型给足，否则整卡矮 18px、位置被动上移：
      · 标题行 Demo 是「<div class="row gap8">」含 1em 高图标 → 20px（不是 13px 文字行高）
      · 说明行 Demo 是 <p>（margin:5px 0 12px、字体 11px/1.5 → 内容 33px 含三行可用高度）
      · CTA 行 Demo 是 <button>（min-height 34px，实测 34px）
    uni-app 里 <view>/<text> 没有浏览器默认的 p 间距，必须显式写出，
    否则「少一行 5px、少一段 13px」会一路累积。 */
 .rail-member{background:var(--shell-promo-bg);padding:15px;border-radius:15px;margin-bottom:15px;
  box-shadow:inset 0 0 0 1px rgba(107,90,27,.08)}
 .rail-member .member-top{display:flex;align-items:center;gap:8px;font-weight:650;font-size:13px;line-height:20px;
  min-height:20px;color:var(--shell-promo-ink)}
 .rail-member .member-top>.box-icon{flex:0 0 auto;color:#8a7418;width:15px;height:15px}
 .rail-member .member-sub{display:block;font-size:11px;color:var(--shell-promo-sub);margin:5px 0 12px;line-height:1.5;
  min-height:33px}
 /* CTA 是"次级操作"而不是主按钮：会员卡的职责是**告知状态**（你是什么会员、到哪天），
     点击只是顺带。所以按钮退成半透明白 + 细边，让侧栏里唯一的实色块仍然是
     选中导航的品牌黄。
     ⚠️ 这里用 rgba 是可以的：它叠在**不透明的** promo 底色上，
     不依赖页面的黄色弥散，不会像侧栏本体那样被底层染出色差。 */
 .rail-member .member-cta{display:flex;align-items:center;justify-content:center;gap:5px;min-height:34px;font-size:12px;
  background:rgba(255,255,255,.72);border-radius:9px;color:#564c2f;font-weight:550;
  box-shadow:inset 0 0 0 1px rgba(107,90,27,.10)}
 /* 侧栏底部帮助入口（Demo .sidebar-footer）：绿点 + 文案 + 外链箭头 */
 .sidebar-footer{display:flex;align-items:center;gap:8px;width:100%;min-height:36px;padding:8px;
  background:transparent;font-size:12px;color:var(--box-muted);text-align:left}
 .online-dot{width:6px;height:6px;border-radius:50%;background:#8c9d87;flex:0 0 auto}
 /* 主内容：侧栏右侧独立布局，最大宽度 1260px（Demo .main max-width:1260px padding:12px 34px 40px）。
    上内距按 Demo 的 12px，但 Demo 的 .main 上方还有一条 28px 演示条（本页按纠偏要求已删），
    所以真实产品里这条 12px 内距会贴着视口顶。补 28px 让内容上下留白与 Demo 一致：
    12 + 28 = 40px 上内距，页面标题与卡片的起始基线才对得上（Demo 标题 y=114 含演示条 28）。 */
 /* .app-main 的宽度与定位已在上方 App Shell 块统一处理（flex:1 + 左对齐），
    这里不再重复声明 max-width/margin——重复声明正是旧版右偏的来源之一。 */
 /* 页面底色由 App Shell 块统一给出：外层 #eceeea（浏览器背景）、
    .app-main #f5f6f5（工作区）、壳本体 #fff（侧栏区）。
    theme.scss 的 .diffuse-home 背景图仍需关掉——那是另一套径向渐变，
    会叠在自绘的黄色弥散上让黄斑更浓、衰减位置偏移（见上方 .app-main:before）。 */
 /* 紧凑页面标题（Demo .page-intro），不再有旧两行 Hero 与图片占位。
    ⚠️ 必须显式覆盖 flex-direction/align-items：手机基础规则写的是 column，
    桌面若只写 display:flex，标题与右侧说明会竖排错位（实测标题被推到最右侧）。 */
 .page-intro{display:flex;flex-direction:row;justify-content:space-between;align-items:flex-end;gap:20px;
  margin:0 0 26px;padding:0;box-sizing:border-box}
 .intro-text{display:flex;flex-direction:column;min-width:0;flex:1 1 auto}
 .intro-kicker{font-size:12px;line-height:20px;margin-bottom:7px;padding:1px 10px}
 .intro-title{font-size:28px;line-height:1.35;font-weight:650;color:var(--box-ink);letter-spacing:-.02em}
 .intro-sub{font-size:13px;color:var(--box-muted);margin-top:8px}
 /* 辅助说明（Demo .intro-aside）：
    display:flex / align-items:center / gap:7px / 12px / #7d8077 / padding-bottom:3px 与 Demo 一致。
    图标换成 Demo 同款「盾牌 + 勾选」（static/icons/shield-check.png），
    并显式锁定图标尺寸：BoxIcon 会输出 <image>，不锁 14px 时按原图 72px 渲染，
    会把整行撑高、并把文字挤到右边，垂直居中也会失效。 */
 .intro-aside{display:flex;align-items:center;gap:7px;color:#7d8077;font-size:12px;line-height:18px;
  padding-bottom:3px;white-space:nowrap;flex:0 0 auto;text-align:right;min-width:0}
 .intro-aside>.box-icon{width:14px;height:14px;flex:0 0 14px}
 .intro-aside>text{color:#7d8077;line-height:18px}
 .create-body{padding:0;background:transparent}
 /* 两卡：同一 Grid 行、20px 间距、align-items:stretch。
    ⚠️ 旧值 align-items:start + .settings-panel{align-self:start} 让两卡各按自身内容定高，
    实测左卡 462px、右卡 387px，底边差 75px；再加上右卡 margin-top:12px 造成顶边差 12px。
    现在一律 stretch：顶边由同一行基线决定，底边由较高的一张决定，两卡自然等高，
    卡片高度不用硬写（左卡 min-height:462px 是 Demo 原值，作为「不低于」的基准保留）。 */
 .creation-grid{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(300px,1fr);gap:20px;align-items:stretch}
 /* 卡片高度：min-height 用 min() 跟视口走。
    原来写死 462px（Demo 原值），在 1280×720 上会让「顶部横幅 140 + 编辑卡 462 + 上下留白」
    合计超过 720，生成按钮被推到首屏之外 —— 用户明确要求 1280×720 下主要生成按钮要能首屏完整操作。
    min(462px, calc(100vh - 300px)) 的含义：
      · 大屏（≥900 高）仍取 462px，保持 Demo 比例；
      · 720 高时取 420px，配合下面 textarea 的收缩，整卡落在首屏内。
    为什么是 300px 而不是更小的数：需要给顶栏(72)+横幅(140)+间距(40)+底部安全余量 留位置。 */
 .editor-panel{padding:24px;display:flex;flex-direction:column;min-height:min(462px,calc(100vh - 330px));border-radius:20px;background:#fff}
 /* 超宽屏：编辑卡的主导地位要更明确。
    1260 宽时 1.55fr 已够用（左卡 462 / 右卡 387）；
    到 1400 宽时若仍是 1.55fr，左右各涨 60px，编辑区相对占比反而下降。
    这里把比例提到 1.72fr，实测 1920 下左卡约 800px、右卡约 465px——
    右卡仍放得下三段参数卡（≥420px 是它不换行的下界），编辑区则明显变宽。 */
 @media(min-width:1600px){
  .creation-grid{grid-template-columns:minmax(0,1.72fr) minmax(320px,1fr)}
 }
 .settings-panel{padding:23px 24px;border-radius:20px;background:#fff}
 /* 左卡：标题/保存状态 → 工具栏 → 输入区 → 字数 → 消耗摘要及生成操作 */
 .editor-panel .panel-h2{font-size:17px;font-weight:650;color:var(--box-ink);line-height:1.5}
 .editor-tools{display:flex;align-items:center;gap:8px;margin-top:18px;flex-wrap:wrap}
 .template-chip{min-height:30px;padding:0 11px;background:#f5f6f2;color:#74776d;font-size:11px;border-radius:7px;display:inline-flex;gap:5px;align-items:center}
 /* 选择器必须写成 .editor-panel .text-wrap / .editor-panel .editor-text：
    基础层（手机）用的是这个双类写法，特异度 0,2,0。
    这里若只写单类 .text-wrap（0,1,0），下面所有跟视口走的 min-height/height 都会被
    基础层的 171px 压住，表面上看「改了没反应」——本轮踩过这个坑。 */
 .editor-panel .text-wrap{margin-top:16px;flex:1;position:relative;min-height:min(210px,calc(100vh - 520px))}
 /* textarea 高度同样跟视口走：720 高时 (100vh-570)=150，落在 150-360 区间内不会溢出。
    原来是 calc(100vh - 470px)，在 720 高时算出 250，比可用空间多出 70 —— 正是按钮被顶出首屏的直接原因。 */
 .editor-panel .editor-text{width:100%;height:clamp(150px,calc(100vh - 570px),360px);min-height:150px;display:block;border:0;outline:none!important;
  background:transparent;font-size:16px;line-height:1.95;color:#30332c;padding:0 0 30px;box-shadow:none!important}
 .editor-count{position:absolute;right:0;bottom:3px;font-size:11px;color:#8d9087}
 .editor-count.over{color:var(--box-danger,#b83e35)}
 .editor-bottom{border-top:1px solid var(--box-border);padding-top:17px;margin-top:14px}
 /* 显隐只在「设备」维度上表达：基础层（手机）display:none，这里（PC）display:block。
    两个选择器完全相同，靠媒体查询先后覆盖，不靠特异度对撞，也不用 !important。 */
 .editor-panel .editor-bottom{display:block}
 /* 额度行：两段业务含义并列（本次预计消耗 / 可用字符），中间用间隔点分隔。
    只在 PC 出现；手机上它整块随 .editor-bottom 隐藏，额度信息只在固定栏出现一次。 */
 .usage-line{font-size:12px;color:#7b7f74;display:flex;align-items:center;gap:6px;flex-wrap:wrap;line-height:1.6}
 .usage-item{display:inline-flex;align-items:baseline;gap:2px;white-space:nowrap}
 .usage-strong{color:#4c5045;font-weight:600;font-variant-numeric:tabular-nums}
 .usage-dot{color:#c3c6bb;flex:0 0 auto}
 .usage-login{color:#8a6d00;margin-left:2px;white-space:nowrap}
 /* 礼包差额提前提示的配色与布局见基础层 .quota-short-hint（generate-dock 样式区附近），
    此处不再重复定义——同一份规则同时服务手机 dock 与 PC editor-bottom。 */
 .generate-line{display:flex;gap:16px;align-items:center;justify-content:space-between;margin-top:13px}
 /* 左侧说明不换行：给按钮固定 190px 后，说明若允许换行会被挤成两行、按钮被顶高。
    Demo 是 nowrap 的单行说明。 */
 .generate-note{display:flex;align-items:center;gap:5px;font-size:11px;color:#93978d;white-space:nowrap;flex:1 1 auto;min-width:0}
 /* 未选音色时按钮为 disabled，主题 uni-button[disabled] 会给紫灰底。
    Demo 的主操作始终是黄色（只是不可点），这里保持黄底不透明。 */
 .generate-btn[disabled]{opacity:1;background:var(--box-primary);color:var(--box-ink)}
 /* 生成按钮：卡内底部右侧，190×48（Demo .generate-btn） */
 /* 生成按钮：卡内底部右侧，190×48（Demo .generate-btn min-width:190 height:48）。
    ⚠️ 必须写死 width：首页全局 .screen 内含 .primary 的 min-height:var(--box-touch) 与
    uni-button 默认 width，只写 min-width 实测算出宽 0（截图里按钮完全不占位）。 */
 .generate-btn{width:190px;min-width:190px;max-width:190px;height:48px;min-height:48px;border-radius:13px;font-size:15px;margin:0;flex:0 0 auto;padding:0 14px}
 /* 右卡三块 */
 .section-h2{font-size:15px;font-weight:650;color:var(--box-ink)}
 .section-hint{font-size:10px;color:var(--box-muted)}

 /* ---------- 最近作品（Demo .recent-section，仅 PC）----------
    Demo：section 上距 26px、两列 grid gap 14px、卡片 padding 15px 17px、圆角 15px、
    图标 40×44、标题 14px、元信息 12px、圆形播放 34px。
    这几条只放在桌面媒体查询里：H5 本轮不要求最近作品，基础层不写死任何尺寸。 */
 .recent-section{margin-top:26px;min-width:0}
 .section-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:12px}
 .recent-link{display:inline-flex;align-items:center;gap:3px;min-height:28px;padding:0;background:transparent;
  font-size:12px;color:var(--box-muted);flex:0 0 auto}
 .recent-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
 .recent-item{background:#fff;border-radius:15px;padding:15px 17px;display:flex;align-items:center;gap:12px;min-width:0}
 .recent-icon{width:40px;height:44px;border-radius:10px;background:#f6f7f2;color:#767b6f;
  display:flex;align-items:center;justify-content:center;flex:0 0 auto}
 .recent-text{display:flex;flex-direction:column;gap:3px;flex:1 1 auto;min-width:0;padding:0;
  background:transparent;text-align:left}
 .recent-title{display:block;font-size:14px;font-weight:550;color:var(--box-ink);
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .recent-meta{display:block;font-size:12px;color:var(--box-muted);
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .recent-play{width:34px;height:34px;min-height:34px;border-radius:50%;background:#fffbdc;color:#49351f;
  display:flex;align-items:center;justify-content:center;flex:0 0 auto;padding:0}
 /* 空状态与失败降级：都在同一块里表达，不撑高、不挤压上方卡片 */
 .recent-state{display:flex;align-items:center;gap:7px;font-size:12px;color:var(--box-muted);
  background:#fff;border-radius:15px;padding:16px 17px}
 .recent-state-error{color:#8a6d00}
 .recent-retry{margin-left:auto;font-size:12px;color:#8a6d00;background:transparent;padding:0;min-height:24px}

 /* ---------- 快速体验（游客 / 已登录但无作品，仅 PC）----------
    这是「最近作品」的并列版本，不是另一种卡片体系：
    沿用它的一套规格（外距 26、两列 grid gap 14、白卡圆角 15、padding 15 17），
    因此两种状态切换时高度与左基线不会跳。
    ⚠️ 卡片左侧图标底色用浅黄 #fffbdc 而不是白色：白卡 + 白图标会糊成一片。
    ⚠️ 卡片本身不是按钮，只有右下角的 quick-cta 可点——把整张卡做成可点会让
    「选择示例 / 浏览音色」这两个不同动作的语义消失。 */
 .quick-lead{display:block;font-size:12px;line-height:18px;color:var(--box-muted);margin:-4px 0 12px}
 .quick-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
 .quick-card{background:#fff;border-radius:15px;padding:15px 17px;display:flex;align-items:center;gap:12px;min-width:0}
 .quick-icon{width:40px;height:44px;border-radius:10px;background:#fffbdc;color:#8a7418;
  display:flex;align-items:center;justify-content:center;flex:0 0 auto}
 .quick-text{display:flex;flex-direction:column;gap:3px;flex:1 1 auto;min-width:0}
 .quick-title{display:block;font-size:14px;font-weight:550;color:var(--box-ink);
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .quick-desc{display:block;font-size:12px;color:var(--box-muted);
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 /* 操作入口：次级描边按钮，不用品牌黄——黄色在这页只留给「当前导航」和生成按钮 */
 .quick-cta{display:inline-flex;align-items:center;gap:2px;flex:0 0 auto;min-height:30px;padding:0 11px;
  border-radius:999px;background:#f7f8f4;color:#4d5046;font-size:12px;font-weight:550;
  box-shadow:inset 0 0 0 1px #e6e7df}
 .quick-cta:focus-visible{outline:2px solid var(--box-ink);outline-offset:2px}
 .recent-empty{display:flex;align-items:center;gap:12px;background:#fff;border-radius:15px;padding:16px 17px}
 .recent-empty .box-icon{color:#8f9287;flex:0 0 auto}
 .recent-empty-text{display:flex;flex-direction:column;gap:3px;flex:1 1 auto;min-width:0}
 .recent-empty-title{font-size:13px;font-weight:550;color:var(--box-ink)}
 .recent-empty-desc{font-size:12px;color:var(--box-muted)}
 .recent-empty-cta{flex:0 0 auto;min-height:32px;padding:0 14px;border-radius:999px;
  background:#fffbdc;color:#49351f;font-size:12px;display:inline-flex;align-items:center}
 .pill{padding:4px 9px;border-radius:7px;font-size:11px;line-height:1.4;color:#786014}
 .pill.yellow{background:#fffbdc}
 /* PC 音色行是 wrap：封面 + 文字占第一行，操作行 flex-basis:100% 独占第二行（Demo 桌面值）。
    这里用的选择器名与基础层完全一致（都是 .voice-current），没有提升特异度，
    所以不存在「旧规则压过新媒体查询」的情况。 */
 .voice-current{display:flex;align-items:center;flex-wrap:wrap;gap:13px;margin-top:18px}
 .voice-cover-avatar{width:54px;height:64px;flex-shrink:0;border-radius:12px;overflow:hidden;background:#fff3ba;display:flex;align-items:center;justify-content:center}
 .voice-cover-avatar .cover-img{width:100%;height:100%}
 .voice-main{flex:1 1 auto;min-width:0;display:flex;flex-direction:column;gap:4px;overflow:hidden}
 .voice-main .voice-name{font-size:16px;font-weight:600;color:var(--box-ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .voice-desc{font-size:12px;color:#898d82;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .preview-row{display:flex;align-items:center;flex:0 0 100%;gap:8px;margin:1px 0 0 0}
 /* ⚠️ 必须写 height + min-height 两个：theme.scss 里 button.primary/.secondary 一类
    继承 min-height:var(--box-touch)=44px，只写 height:36px 会被 min-height 顶回 44px，
    实测「换音色」44px 把整行撑高 8px，再逐行累积成背景音乐行 y 偏 6px。 */
 .preview-row .preview-btn{height:36px;min-height:36px;min-width:90px;width:auto;font-size:12px}
 .preview-row .voice-change{flex:1;height:36px;min-height:36px;width:auto;font-size:12px}
 .settings-divider{height:1px;background:var(--box-border);margin:20px 0}
 /* 「调节」按钮高 32px（Demo .setting-edit min-height:32px）。
    父级 .section-label 是 flex 居中，行高因此被按钮撑到 32px——
    这与 Demo 完全一致（Demo 该行实测也是 32px），不是缺陷，不要用负外边距去「修」，
    否则会把行高压成 22px、把下面所有行整体上移 10px。 */
 .setting-edit{min-height:32px;font-size:12px;display:flex;gap:4px;align-items:center;color:#818575;background:transparent}
 .setting-summary{margin-top:13px;display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
 /* 桌面回到三卡，紧凑行隐藏（两套只保留一套可见，不靠 v-if 复制逻辑） */
 .setting-line{display:none} .setting-cell{padding:11px 8px 9px;background:#f7f8f5;border-radius:10px;text-align:center}
 .setting-strong{display:block;font-size:15px;font-weight:550;color:var(--box-ink);font-variant-numeric:tabular-nums}
 .setting-unit{font-size:10px;margin-left:2px;font-weight:400}
 .setting-key{display:block;font-size:10px;color:#8c8f85;margin-top:3px}
 .music-row{display:flex;gap:11px;align-items:center;margin-top:12px}
 .music-symbol{width:36px;height:36px;border-radius:10px;background:#fffbdc;display:flex;align-items:center;justify-content:center;flex-shrink:0;color:#75601b}
 .music-copy{flex:1;min-width:0;display:flex;flex-direction:column}
 .music-title{display:block;font-size:12px;font-weight:500;color:var(--box-ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .music-sub{display:block;font-size:10px;color:#92968a;margin-top:2px}
 .music-add{height:36px;min-height:36px;padding:0 12px;font-size:12px}
 .voice-empty{margin-top:16px;display:flex;align-items:center;gap:8px;font-size:12px;color:var(--box-muted)}
 /* 我的：主次双列（v1.1 / Demo account-grid 1.05fr 1fr）。
    align-items:start 在这里是**有意的**：两列各自独立，不希望左列把右列拉高；
    这与配音页双卡必须 stretch 是两回事，不要混为一谈。
    ⚠️ 1920 实测缺陷：account-side 拿 1fr 后单行 menu 宽 705.6px，
    标签在左、箭头在右被拉开 600px，视觉上是一条"空心的长条"。
    这不是容器问题而是**单行控件不该跟随容器无限变宽**——
    解决办法是把右列表格设上行高上限（max-width），同时保持整列左对齐，
    而不是把整页收窄（收货页正文仍需宽）。 */
 .account-stack{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,1fr);gap:20px;align-items:start}
 .account-main,.account-side{display:flex;flex-direction:column;gap:18px;min-width:0}
 .account-side .menu{margin:0;max-width:520px}
 .account-side .menu-row{min-height:64px;font-size:14px}
 .account-side .menu-label{flex:1}
 .account-main .panel{padding:20px}
 .bottom-nav{display:none}
 .page-hero{padding:12px 0 8px}
 .section-body{padding:24px 0}
 /* 作品列表：1920 下单行被拉到 1532px，标题在左、操作按钮在右相距 1400px。
    真实阅读动线断裂（眼睛要在两端来回跳），所以给单条作品卡一个正文宽度上限。
    选择器必须落在 .work-card 本身（不是 .works-list —— 那类名不存在，
    第一次写成 .works-list 时实测卡宽仍是 1532，即规则从未命中）。
    用 max-width 而不是改网格列数：作品卡是**单列清单**语义，
    分两列会让每条作品的元信息行更挤。 */
 .work-card{max-width:1040px}

 /* ---------- 列表页统一头部 / 工具栏：桌面版 ----------
    两页共用同一套结构类，桌面只做「放大 + 换向」两件事，不再各自维护一套模板。
    标题 22px/650 是音色库原本已经验证过的值（上一轮修过它的左基线），
    现在把它变成两页的**共同值**，作品页跟着对齐，而不是让音色库回退。 */
 /* ⚠️ 桌面端水平内距必须归零：左基线唯一来源是 .app-main 的 36px。
    上一轮为了让 H5 标题不被切，给 .lib-head 加了 16px 水平内距；
    但桌面媒体查询里没有把它收回，于是标题落在 308 而面包屑/卡片在 292 —— 16px 重复内距。
    这里显式归零，把「谁提供内距」这件事在桌面还给 .app-main。 */
 .lib-head{align-items:flex-end;padding:0}
 .lib-title{font-size:22px;line-height:1.3;font-weight:650;letter-spacing:-.02em}
 .lib-sub{font-size:12px;line-height:18px}
 .lib-meta{font-size:12px}
 .lib-action{min-height:38px;padding:0 16px;font-size:13px}
 /* 工具栏换成「左分类 / 右搜索」单行：
    分类用 flex:1 1 0 + min-width:0 承担可压缩 + 可横滑，搜索框固定 270px。
    两者宽度之和恒等于容器宽度，所以永不换行，也不需要 order 交换。
    ⚠️ 分类多到放不下时，压缩的是分类轨道（内部横向滚动），搜索框尺寸不受影响——
    这正是「不能挤压搜索框」的要求。 */
    .lib-toolbar{flex-direction:row;align-items:center;justify-content:space-between;gap:16px;padding:0}
 /* 作品页的工具栏放在 .section-body（已自带 16px 水平内距）里，
    所以它自己的内距要归零，否则会和容器叠加成 32px。
    ⚠️ 只作用于作品页这一处，不影响音色库（它的 .voice-top 内距已归零、由工具栏自担）。 */
 .section-body>.lib-toolbar{padding-left:0;padding-right:0}
 .section-body>.lib-toolbar{margin-top:6px}
 .lib-toolbar .cat-scroll{order:1;flex:1 1 0;min-width:0;max-width:none;margin-top:0;width:auto}
 .lib-toolbar .searchbox{order:2;flex:0 0 auto;width:270px;min-width:270px;max-width:270px;height:42px;margin-top:0}
 .lib-toolbar .cat-row{padding:2px 0}
 /* 搜索结果为空、无作品、接口失败三种状态统一走 PageState，但卡片要跟列表同宽，
    不被 .work-card 的 1040 上限单独影响。 */
 /* ---------- 音色库：桌面结构（Demo .view-head + .library-toolbar + .voice-library-grid）----------
    ⚠️ 上一轮验收的真实缺陷：这一页从未写过桌面规则，于是整页沿用手机版的
    「16px 水平内距 + 单列 + 每卡 margin-bottom」。而面包屑来自 .topbar 自己的
    34px 内距，两者叠加出 16px 差值（实测面包屑 x=284、标题与卡片 x=266，
    差值 18px 含 2px 字形留白）。修法不是给面包屑补负边距，
    而是让音色库的水平内距与配音页一样归零，由 .app-main 的 34px 统一提供左基线。 */
 .voice-top{padding:0}
 .voice-body{padding:16px 0 24px}
 /* 双列：Demo 在 1280 及以上是 1fr 1fr / gap 14px；
    可用宽度不足时（约 1180 视口以下，内容区 < 900px）退化为单列，
    与 Demo「窄桌面 .voice-library-grid 1fr」同一逻辑，不新增断点体系。 */
 .voice-body{grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:14px}
 /* 工具栏：Demo .library-toolbar = display:flex + justify-content:space-between + align-items:center，
    即「左分类 / 右搜索」严格同一行。旧实现靠 flex-wrap + order 模拟，但 .cat-scroll 用了
    flex:1 1 auto 且没有宽度上限：分类一多就把整行占满，搜索框被挤到第二行（实测 1280 下
    搜索框 x=250、落在分类下方），看起来是「搜索整行 + 分类下一行」的手机版残留。
    改法：分类轨道 flex:1 1 0 + min-width:0（可压缩、可横滑），搜索框 flex:0 0 270px 固定。
    两者宽度之和恒等于容器宽度，不会换行，也不需要 order 交换。
    ⚠️ 这条规则作用于 .lib-toolbar 自己（它是独立的 flex 容器），与 .voice-top 已无关系。 */
 /* 容器退回普通块级流：.lib-head 与 .lib-toolbar 各自负责自己的横向布局。
    ⚠️ 上一轮这里还是 .voice-top{display:flex;flex-wrap:wrap}（旧 .voice-head + .cat-scroll 时代的结构），
    换成 .lib-head/.lib-toolbar 之后它变成了两个 flex 子项的父容器：
    .lib-toolbar 作为 flex 项不会被拉满，只占内容宽度并被 space-between 推到右边
    （实测 x=554.59、w=862，本应 x=292、w=1532）。
    块级化后两者自然各占一行、铺满 .app-main 的内容宽度。 */
 .voice-top{display:block;padding:0}
 /* 旧 .voice-head / .voice-count 与 .voice-top .cat-scroll{order:1} / .searchbox{order:2}
    一并移除：模板已改用 .lib-head + .lib-toolbar（工具栏内部自己用 order 排「分类在左、
    搜索在右」），旧选择器在块级容器里既不会生效、又容易误导后来者。
    ⚠️ 保留 .cat-row{padding:2px 0}：它是分类轨道的纵向留白，与容器类型无关。 */
 .cat-row{padding:2px 0}
 /* 卡片：Demo .voice-card padding 17px 16px、gap 12px、圆角 16px、纯白无描边 */
 .voice-card2{padding:17px 16px;gap:12px;min-height:0}
 .voice-card2 .voice-name{font-size:15px;line-height:21px}
}

/* ===== 桌面窄区间（960–1179.98）：音色库退化为单列 =====
   Demo 的退化点是 @media(max-width:1179px)；本项目桌面块从 960 起，
   所以 960–1179 这一段同样用单列，避免两列各 ~440px 时卡片内
   「封面 + 文本 + 试听 + 选用」被压得放不下。
   必须写在桌面媒体查询之外（嵌套 @media 是非法 CSS，会被整块丢弃）。
   条件用 min-width:960 收口，保证不干预手机端（手机本来就是单列）。 */
@media(min-width:960px) and (max-width:1179.98px){
 .voice-body{grid-template-columns:minmax(0,1fr)}
 /* ⚠️ 960–1180 实测缺陷：新外壳下侧栏 196 + 工作区内边距 72 已吃掉 268，
    1024 视口工作区只剩 756，再按 1.55fr/minmax(300px,1fr) 分栏 →
    编辑卡 388、设置卡 300，两边都到临界值（设置卡三参数卡换行、编辑区单行不到 24 个汉字）。
    用户要求「按真实可用空间决定双栏或单栏，保证设置卡和编辑区不互相挤压」，
    这一区间真实空间不足，改单栏：编辑卡在上、设置卡在下，宽度都拿满工作区。 */
 .creation-grid{grid-template-columns:minmax(0,1fr)}
}

/* ===== 手机（<960）唯一一处兜底 =====
   断点全项目统一为 960：桌面块是 min-width:960，这里用 max-width:959.98
   （不用 959 整数，避免 959.x 设备落进夹缝）。这样 768–959 区间不会再出现
   「半桌面半手机」——小于 960 一律按手机处理。
   这两条只是「我的」页手机单列的间距，因为 .account-main / .account-side
   在手机上变成普通块级元素、grid gap 不生效，间距要显式给。 */
@media(max-width:959.98px){
 .app-sidebar{display:none}
 .account-main>.panel{margin-top:16px}
 .account-side{margin-top:16px}
}

/* ===== 额度来源选择（V1.1 邀请礼包） =====
   来源切换条只在「有邀请礼包」时渲染（模板 v-if），这里只管样式。
   PC 生成区用分段 tab 样式，手机 dock 用一行轻量切换。 */
.quota-source-row{display:flex;align-items:center;justify-content:space-between;gap:10px;
 margin-bottom:8px;padding:6px 8px;background:var(--box-soft);border-radius:10px}
.quota-source-tabs{display:flex;gap:4px}
.quota-source-tab{display:flex;align-items:center;gap:5px;min-height:30px;padding:0 10px;
 font-size:12px;border-radius:8px;color:var(--box-text);background:transparent}
.quota-source-tab.active{background:var(--box-surface);color:var(--box-ink);font-weight:600;
 box-shadow:0 1px 3px rgba(30,32,20,.08)}
.quota-source-meta{font-size:11px;color:var(--box-muted);white-space:nowrap}
/* 手机 dock 来源切换条 */
.dock-source{display:flex;align-items:center;justify-content:space-between;padding:0 2px 6px}
.dock-source-label{font-size:12px;font-weight:600;color:var(--box-ink)}
.dock-source-switch{font-size:12px;color:var(--box-primary,var(--box-ink));background:transparent;
 padding:0;min-height:28px;display:flex;align-items:center}
/* 首用礼包确认弹窗 */
.confirm-sheet{display:flex;flex-direction:column;align-items:center;gap:10px;text-align:center;
 padding:26px 22px calc(24px + env(safe-area-inset-bottom))}
.confirm-icon{width:48px;height:48px;border-radius:14px;background:#fff4c2;color:#6b5a1b;
 display:flex;align-items:center;justify-content:center}
.confirm-title{font-size:16px;font-weight:650;color:var(--box-ink)}
.confirm-desc{font-size:13px;line-height:1.7;color:var(--box-text);max-width:320px}
.confirm-actions{display:flex;gap:10px;width:100%;margin-top:8px}
.confirm-actions .secondary,.confirm-actions .primary{flex:1}

</style>
