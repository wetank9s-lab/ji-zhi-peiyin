export type Tab = 'create' | 'voices' | 'works' | 'account'
export type TaskStatus = 'queued' | 'running' | 'succeeded' | 'failed'
// 音色标签：稳定 id + 名称；筛选与卡片展示用同一份关联
//
// 样式字段（iconKey/bgColor/textColor）由后台配置，前端只负责渲染。
// 三个字段都声明为可选：旧后端不返回时组件会回落到默认配色与无图标，
// 保证「升级前端但后端未更新」不会白屏或报错。
export interface VoiceTag {
  id:string;
  name:string;
  /** 预置图标 key（白名单见 src/static/tag-icons.ts），空=纯文字标签 */
  iconKey?:string;
  /** 背景色 #RRGGBB */
  bgColor?:string;
  /** 文字色 #RRGGBB */
  textColor?:string;
}
export interface Voice { id:string;name:string;description:string;icon:string;tone:'warm'|'neutral'|'dark';sampleUrl:string|null;capabilities:{speed:boolean;volume:boolean;pitch:boolean};cover?:string;tags?:VoiceTag[];/** 简介文字色 #RRGGBB，后端已回落到默认色；旧后端不返回时用主题默认 */introColor?:string }
/** @deprecated 旧「分类」结构，已由 VoiceTag 取代 */
export interface VoiceCategory { id:string;name:string;count:number }
export interface Plan { id:string;name:string;months:number;priceFen:number;originalPriceFen:number;monthlyCharacters:number;promotionLabel?:string;promotionRate?:number }

export interface HomePromo {
 planId:string;planName:string;label:string;cta:string;priceFen:number;originalFen:number;discounted:boolean;target:string;
 /** 以下为可选：旧后端不返回时前端沿用原有展示，不会报错 */
 firstPurchase?:boolean;
 /** 当前用户的会员状态，服务端判定；paid 时这块展示的是会员有效期而非新客优惠 */
 memberState?:'paid'|'trial'|'none'|'expired';
 /** 可选的自定义按钮文案（paid 状态下服务端给出「查看会员权益」） */
 button?:string
}
export interface HomeConfig {
 /** titlePlain/highlight/aside 为可选：旧后端不返回时前端走默认值，不会报错 */
 hero:{enabled:boolean;kicker:string;title:string;titleLines:string[];titlePlain?:string;highlight?:string;subtitle:string;aside?:string};
 image:{enabled:boolean;url:string};
 promo:HomePromo|null;
 input:{placeholder:string;sampleEnabled:boolean;sampleText:string}
}

/**
 * 配音示例（后台可维护的示例文案）。
 *
 * 与 `home.input.sampleText` 的区别：
 * - sampleText 是输入框旁「一键填入」的那一条快捷文案，单个；
 * - 本接口下发的是**列表**，用 popover / 抽屉让用户先挑再填。
 * 两者读不同存储，互不覆盖。
 *
 * `chars` 由服务端给出（按字符数），与编辑框计数口径一致，
 * 前端不自己算——否则中英文混排时会与真正扣费的字数对不上。
 */
export interface VoiceSample {
 id:string; title:string; summary:string; content:string;
 category:string; iconKey:string; chars:number
}
export interface SampleList { list:VoiceSample[]; categories:string[] }

export interface MemberPeriod {
  grantId:string; source:string; sourceLabel:string; characters:number; used:number; reserved:number;
  available:number; startsAt:string|null; endsAt:string|null; index:number; total:number
  /** V1.1 邀请礼包专用：状态机 state/stateLabel，使用期限天数（快照） */
  state?:string; stateLabel?:string; days?:number; remaining?:number
}
export interface MemberSummary {
 level:'none'|'trial'|'paid'; levelLabel:string; planId:string|null; planCode:string; planName:string;
 monthsTotal:number; startedAt:string|null; endsAt:string|null; currentEndsAt:string|null;
 period:MemberPeriod|null; nextRefreshAt:string|null; renewals:{planName:string;months:number;startsAt:string;endsAt:string}[];
 available:number; extras:MemberPeriod[]; trialReplaced:boolean
}
export interface PublicConfig { brand:string;maxTextLength:number;retentionDays:number;trialDays:number;trialCharacters:number;inviteEnabled:boolean;inviteDays:number;inviteCharacters:number;plans:Plan[];capabilities:{checkout:boolean;smsLogin:boolean;redeem:boolean};checkout?:CheckoutCapability;notice:string;legal?:{terms:LegalDoc;privacy:LegalDoc};support?:{email:string;channel:string};home?:HomeConfig;build?:BuildInfo;samples?:SampleList|null;
 /** 作品页保存提示：后台可配文案/图标；关闭时为 null（前端整块不渲染） */
 worksNotice?:{text:string;icon:string;retentionDays:number}|null }
/** 后端构建版本号：用于线上排查「改动是否生效」「回滚到哪一版」。字段可选，旧后端不返回也不会报错。 */
export interface BuildInfo { version:string;commit:string;builtAt:string;buildId:string }
export interface User { id:string;phoneMasked:string;membership:'trial'|'paid'|'none'|'expired';remainingCharacters:number;expiresAt:string|null;nextGrantAt:string|null;member?:MemberSummary }
/** 背景音乐来源：none=明确不使用（独立关闭状态，不是音量第 0 级） */
export type MusicSource='none'|'library'|'upload'
/**
 * 界面上的背景音乐选择状态（只用于本地 UI）。
 * 提交给服务端时展开成扁平字段 musicSource/musicId/uploadId/musicVolume——
 * 服务端按扁平字段解析，不接受嵌套对象。
 * 素材只以 id 提交，不提交任何远程 URL；播放地址由服务端按权限下发。
 */
export interface MusicSelection {
 source:'library'|'upload';
 /** 音乐库音乐 id（source=library 时有效） */
 musicId?:number;
 /** 本人上传素材 id（source=upload 时有效） */
 uploadId?:number;
 /** 音乐音量档位 1—5，默认取后台配置（首版 2）；与人声音量 volume 完全独立 */
 volume:number
}
/** 提交给服务端的扁平音乐参数 */
export interface GenerationInput {
  text:string;voiceId:string;speed:number;volume:number;pitch:number;
  /** 不传或 'none' 表示不使用背景音乐，走原有链路不额外转码 */
  musicSource?:'none'|'library'|'upload';musicId?:number;uploadId?:number;musicVolume?:number
  /** V1.1 额度消耗来源：'package'=邀请礼包，缺省=会员额度。前端只传来源，不传 grant_id */
  quotaSource?:'member'|'package'
}
/** 音乐库条目：只含选择与试听所需字段，不含文件路径。服务端 id 是字符串 */
export interface MusicItem { id:string;name:string;categoryId?:string;durationMs:number;previewUrl:string;mine?:boolean }
export interface MusicCategory { id:string;name:string }
/**
 * 服务端下发的音乐库。music=公共库，mine=本人上传（未登录为空）。
 * enabled=false 时前端隐藏入口，服务端同时拒绝带音乐提交。
 */
export interface MusicLibrary {
 enabled:boolean;reason:string;uploadEnabled:boolean;
 categories:MusicCategory[];music:MusicItem[];mine:MusicItem[];
 levels:{level:number;label:string}[];
 maxMb:number;maxMinutes:number;defaultLevel:number
}
export interface MusicUploadResult { id:string;name:string;durationMs:number;sizeBytes:number;previewUrl:string }
export interface Work { id:string;title:string;text:string;voiceId:string;voiceName:string;status:TaskStatus;createdAt:string;expiresAt:string;characters:number;audioUrl:string|null;error?:string;demo:boolean }
export interface Order {
 orderNo:string;planName:string;months:number;listFen:number;discountFen:number;amountFen:number;
 firstPurchase:boolean;promotionLabel:string;
 status:'pending'|'paid'|'closed'|'refunding'|'refunded';
 payStatus:'unpaid'|'paid'|'refunded';grantStatus:'none'|'issued'|'failed';
 paidAt:string|null;createdAt:string|null;payable:boolean;demo?:boolean
}
export interface Quote {
 planId:string;planName:string;months:number;charactersPerPeriod:number;
 quoteFingerprint:string;
 listFen:number;discountFen:number;amountFen:number;
 promotionLabel:string;firstPurchase:boolean;firstPurchaseBlocked:string;
 entitlement:{mode:'replace'|'renew'|'reopen';modeLabel:string;startsAt:string;endsAt:string;nextRefreshAt:string|null;trial:{remaining:number;expiresAt:string|null;handling:string}};
 payable:boolean;blockedReason:string;quoteExpiresAt:string;quoteConditions:string
}
/**
 * 邀请中心（V1.1）
 *
 * 所有数字都来自服务端，前端**不做任何本地累加或推算** ——
 * 一旦前端自己算，活动改配置、风控判定、上限拦截这些状态就会和后台对不上。
 */
export interface InvitePublicConfig {
  version:number;
  title:string;
  subtitle:string;
  /** 每成功邀请 1 人获得的会员天数 */
  rewardDays:number;
  /** 每成功邀请 1 人获得的配音字符 */
  rewardCharacters:number;
  /** 字符有效期（天） */
  charExpiresDays:number;
  /** V1.1 礼包待启用保留期限（天，未使用多久后失效） */
  packageKeepDays:number;
  dailyLimit:number;
  monthlyLimit:number;
  shareDesc:string;
  shareCover:string;
  rules:string;
  startsAt:string|null;
  endsAt:string|null;
  channels:{pc:boolean;h5:boolean;mp:boolean};
}

/** 活动窗口：open=false 时 reason 说明原因，前端据此展示不同提示 */
export interface InviteWindow { open:boolean; reason:string }

export interface InviteSummary {
  /** 成功邀请人数（已绑定归因） */
  invited:number;
  /** 已到账笔数 */
  grantedCount:number;
  /** 待审核笔数 */
  pendingCount:number;
  failedCount:number;
  rejectedCount:number;
  /** 累计奖励天数 */
  totalDays:number;
  /** 累计奖励字符 */
  totalCharacters:number;
  todayUsed:number;
  monthUsed:number;
  dailyLimit:number;
  monthlyLimit:number;
}

export interface InviteRecord {
  id:string;
  /** 脱敏好友标识，服务端已处理，前端不再加工 */
  phoneMasked:string;
  joinedAt:string|null;
  /** 中文状态（已到账 / 待审核 / 未通过 …） */
  status:string;
  /** 机器可读状态，用于配色与图标 */
  statusCode:'pending'|'approved'|'granted'|'rejected'|'revoked'|'failed'|string;
  days:number;
  characters:number;
  grantedAt:string|null;
  /** 字符到期时间（注意：不是会员加成到期） */
  expiresAt:string|null;
  /** V1.1 礼包状态机：pending/active/exhausted/expired（服务端判定，前端只展示）；旧后端不返回时为空串 */
  packageState?:string;
  /** 礼包状态中文（待启用/使用中/已用尽/已过期）；旧后端不返回时为空串 */
  packageStateLabel?:string;
  /** 失败或审核说明，服务端已做脱敏 */
  note:string;
}

/** 邀请礼包（V1.1「我的礼包」列表项），days 取自发放时快照 */
export interface InvitePackageItem {
  grantId:number;
  state:string;
  stateLabel:string;
  /** 礼包使用期限天数（快照 snapshot.package.days，首次启用确认弹窗的 X） */
  days:number;
  characters:number;
  used:number;
  remaining:number;
  startsAt:string|null;
  endsAt:string|null;
  /** 待启用礼包的「最晚启用日期」（保留期限截止）；其它状态为 null */
  keepEndsAt?:string|null;
  createdAt:string;
}

/** 礼包四态统计（紧凑成果栏用） */
export interface InvitePackageStats {
  pending:number;
  active:number;
  exhausted:number;
  expired:number;
  total:number;
}

export interface InviteInfo {
  enabled:boolean;
  window:InviteWindow;
  code:string;
  config:InvitePublicConfig|null;
  summary:InviteSummary;
  records:InviteRecord[];
  /** V1.1 当前用户拥有的邀请礼包（各状态） */
  packages:InvitePackageItem[];
  /** 礼包四态统计 */
  packageStats:InvitePackageStats;
  page:number;
  size:number;
  total:number;
}

/** 落地页返回：邀请码校验结果 + 活动状态 + 对外配置 */
export interface InviteLanding {
  valid:boolean;
  reason:string;
  attrId:number;
  window:InviteWindow;
  config:InvitePublicConfig|null;
}
export interface Session { token:string;user:User }

/** 支付终端：决定收银台走哪条链路，与服务端授权表一一对应 */
export type PayTerminal='pc'|'mobileOutsideWechat'|'mobileInsideWechat'|'mpWeixin'
/** 支付通道：与小豆易支付的 type 取值一致 */
export type PayChannel='alipay'|'wxpay'

/** 服务端下发的终端购买能力。allowed=false 时前端不显示购买入口（服务端还会再判一次） */
export interface CheckoutCapability { allowed:boolean;channels:PayChannel[];reason:string;terminal:PayTerminal }

/** 一次支付尝试的收款材料。payUrl/qrCode 都是渠道原值：不许拼接、改写、转发第三方 */
export interface PaymentMaterial {
 attemptNo:string;provider:string;channel:PayChannel;
 payUrl:string;qrCode:string;amountFen:number;expiresAt:string;terminalHint?:string;
}

export interface Checkout {
 order:Order;
 payment:PaymentMaterial|null;
 payable:boolean;
 payError:string;
 paid?:boolean;
}
export interface GrantItem {
 id:string;source:string;sourceLabel:string;characters:number;used:number;remaining:number;
 expiresAt:string;startsAt:string;expired:boolean;notStarted:boolean;remark:string;createdAt:string;status?:string
}
export interface GrantDetail {remaining:number;items:GrantItem[]}

export interface LegalDoc {version:number;title:string;content:string;publishedAt:string|null}

export interface Api {
 config(terminal?:PayTerminal):Promise<PublicConfig>;voices():Promise<Voice[]>;voiceTags():Promise<VoiceTag[]>;me():Promise<User>;
 captcha():Promise<{captchaId:string;image:string;expiresIn:number}>;
 sendCode(phone:string,captcha?:{captchaId:string;captchaCode:string}):Promise<{retryAfter:number;demoCode?:string}>;
 login(phone:string,code:string,invitation?:string,legal?:{terms:number;privacy:number}):Promise<Session>;logout():Promise<void>;
 grants():Promise<GrantDetail>;
 works():Promise<Work[]>;work(id:string):Promise<Work>;generate(input:GenerationInput,idempotencyKey:string):Promise<Work>;
 download(id:string):Promise<{url:string;filename:string}>;redeem(code:string):Promise<User>;orders():Promise<Order[]>;
 checkout(planId:string,idempotencyKey:string,fingerprint?:string,pay?:PayRequest):Promise<Checkout>;
 repay(orderNo:string,pay?:PayRequest):Promise<Checkout>;
 /** 主动查单：结果只认服务端返回，前端不推断 */
 queryOrder(orderNo:string):Promise<Order>;
 order(orderNo:string):Promise<Order>;
 quote(planId:string):Promise<Quote>;
 /** 邀请中心：分页由服务端负责，前端只渲染 */
 invites(page?:number,size?:number):Promise<InviteInfo>;
 /** 落地页校验邀请码（游客可调用，只记录归因不发奖） */
 inviteLanding(code:string,visitor:string,channel?:string):Promise<InviteLanding>;
 /** 登录后补绑邀请码（仅从未绑定过的账号） */
 inviteBind(code:string,visitorKey:string,channel?:string):Promise<{bound:boolean;reward:{status:string}|null}>;
 /** 音乐库：enabled=false 时前端不露出添加入口，服务端同时拒绝带音乐提交 */
 musicLibrary():Promise<MusicLibrary>;
 /** 本人上传素材（只有本人可见，不进入公共库） */
 myMusic():Promise<MusicItem[]>
 /** 上传 MP3：只传本地临时文件路径，由服务端生成存储名并重新校验 */
 uploadMusic(filePath:string,onProgress?:(pct:number)=>void):Promise<MusicUploadResult>
}
/** 下单时带上终端与通道：服务端据此判「这个端能不能买」「走哪个通道」 */
export interface PayRequest { terminal:PayTerminal; channel?:PayChannel }
