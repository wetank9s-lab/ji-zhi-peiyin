# 极致配音 · v1 用户端接口契约（API Contract）

> 依据：本地已拉取的后端源码 `backend/`（本仓库）（ThinkPHP 8 多应用 + BuildAdmin 基底）。
> 本文所有结论均标注 `文件:行号`；源码中读不到的一律写「未在源码中找到」，不做推测。
> 只读正式文件，已忽略所有 `.bak-*` 备份。

---

## 0. 覆盖范围与统计

| 项 | 值 | 证据 |
|---|---|---|
| 路由注册总数 | **31** 条（不是 28；逐行核对见下） | `app/v1/route/route.php:6-54` |
| 需登录端点 | **17** 个 | 见 §2 表格「登录」列 |
| 公开端点（不强制登录） | **14** 个 | 同上 |
| 中间件 | `Cors` + `Identity`（全局） | `app/v1/middleware.php` |
| 响应包装基类 | `Base::ok()` / `Base::fail()` / `Base::run()` | `app/v1/controller/Base.php:17-53` |

> 统计口径：`route.php` 中 6、7、8、10、11、14、15、16、17、18、19、23、24、25、27、28、29、30、31、34、35、36、37、38、41、42、43、44、45、47、51 共 31 行 `Route::` 注册。此前口头按功能块数出 28 条，遗漏了 `voice-categories`、`files/:id`、`pay/notify` 之类，以本表为准。

---

## 1. 通用约定

### 1.1 响应包

成功（`Base::ok()`，`Base.php:17-20`）：

```json
{ "code": "OK", "data": <任意 JSON> }
```

- `code` 是**字符串** `"OK"`，不是 200、不是 true。
- 外层只有 `code` / `data` 两个键。

失败（`Base::fail()`，`Base.php:25-36`）：

```json
{ "code": "<BIZ_CODE>", "message": "用户可读话术", "requestId": "req_..." }
```

- `requestId` 由 `uniqid('req_', true)` 生成，每次请求不同（`Base.php:30`）。
- 可选 `data`：仅当业务异常携带结构化附加信息时出现（`Base.php:32-34`），例如验证码核销状态。
- HTTP 状态码取自 `PeiyinException::status`（缺省 400）。

兜底异常（`Base::run()`，`Base.php:49-52`）：

```json
{ "code": "SYSTEM_ERROR", "message": "服务异常，请稍后重试", "requestId": "req_..." }
```

HTTP 500；`detail` 只写日志、不进响应（`Base.php:44-47`）。

**三处刻意偏离统一响应包**（前端必须单独处理，不能假设所有接口都返回 `{code,message,requestId}`）：

| 端点 | 实际响应 | 证据 |
|---|---|---|
| `GET /v1/files/:id` | 失败为 `{"code","message"}`，**没有 requestId**；成功直接是 `audio/mpeg` 二进制流 | `Files.php:70-73`、`Files.php:62-67` |
| `GET /v1/music/preview`、`GET /v1/music/upload-preview` | 成功是 `audio/mpeg` 二进制流；失败是 `{"code":"FORBIDDEN"/"NOT_FOUND","message":...}`，无 requestId | `Music.php:108-121`、`Music.php:133-147` |
| `GET\|POST /v1/pay/notify/:channel` | 纯文本，字节正好是 `success` 或 `fail`（`text/plain; charset=utf-8`） | `PayNotify.php:113-117` |

### 1.2 鉴权

- 令牌来源：请求头 `Authorization: Bearer <token>`，大小写不敏感的正则 `/^Bearer\s+(.+)$/i`（`Identity.php:20-24`）。
- 中间件 `Identity` **不做阻断**，只解析并写入上下文；由各控制器按需调用 `$this->user()` 抛 401（`Identity.php:12-28`）。
- `Sessions::resolve()` 校验三件事：`token_hash` 命中、`revoked_at` 为空、`expires_at > now`；再校验用户 `status === 'enable'`（`Sessions.php:28-46`）。任一不满足返回 `null` → 控制器抛 `UNAUTHORIZED`。
- 令牌 = `bin2hex(random_bytes(32))`（64 位十六进制），库内只存 `sha256` 哈希（`Sessions.php:15-20`）。
- 有效期 `peiyin.auth.session_hours`，默认 720 小时（`config/peiyin.php` auth 段；用于 `Auth.php:235-236`）。**响应里不下发 token 到期时间**。

未登录时调用需要登录的接口（`Base::user()`，`Base.php:55-62`）：

```json
{ "code": "UNAUTHORIZED", "message": "登录已失效，请重新登录", "requestId": "req_..." }
```
HTTP 401。

### 1.3 错误码体系

异常类 `PeiyinException`（`app/common/service/peiyin/PeiyinException.php:18-25`）：

| 字段 | 类型 | 含义 |
|---|---|---|
| `bizCode` | string | 业务错误码，直接作为响应 `code` |
| `message` | string | 用户可读话术，直接作为响应 `message` |
| `status` | int（默认 400） | HTTP 状态码 |
| `detail` | string（默认 `''`） | **仅内部诊断**，只写日志（`Base.php:45-46`），绝不下发 |
| `data` | array（默认 `[]`） | 结构化附加信息，非空时作为响应 `data` 下发 |

链式方法：`withDetail(string)`、`withData(array)`（`PeiyinException.php:28-37`）。

错误码全表（按业务域，均来自各 Service 的 `throw` 语句，详见 §3 各端点）：

| 域 | 错误码 |
|---|---|
| 通用 | `UNAUTHORIZED`(401) `SYSTEM_ERROR`(500) `PARAM_INVALID`(400) `PARAM_UNSUPPORTED`(400) |
| 配置 | `CONFIG_UNAVAILABLE`(503) |
| 用户/协议 | `USER_NOT_FOUND`(404) `USER_DISABLED`(403) `LEGAL_NOT_PUBLISHED`(503) `LEGAL_NOT_ACCEPTED`(400) `LEGAL_VERSION_MISMATCH`(409) `LOGIN_UNAVAILABLE`(409) |
| 短信/验证码 | `MOBILE_INVALID`(400) `CAPTCHA_REQUIRED`(400) `CAPTCHA_INVALID`(400) `SMS_TOO_FREQUENT`(429) `SMS_LIMIT_MOBILE`(429) `SMS_LIMIT_IP`(429) `SMS_RESULT_UNKNOWN`(503) `SMS_SEND_FAILED`(503) `SMS_NOT_CONFIGURED`(503) `CODE_INVALID`(400) `CODE_EXPIRED`(410) `CODE_LOCKED`(429) `CODE_USED`(409) |
| 生成 | `IDEMPOTENCY_KEY_REQUIRED`(400) `IDEMPOTENCY_CONFLICT`(409) `TEXT_EMPTY`(400) `TEXT_TOO_LONG`(400) `VOICE_UNAVAILABLE`(400) `TOO_MANY_RUNNING`(429) `QUOTA_INSUFFICIENT`(409) `QUOTA_SOURCE_INVALID`(400) `QUOTA_LEDGER_INCONSISTENT`(500) `PACKAGE_IN_FLIGHT`(409) `NO_NEXT_PACKAGE`(409) `PACKAGE_UNAVAILABLE`(409) |
| 音乐 | `MUSIC_DISABLED`(403) `MUSIC_UPLOAD_DISABLED`(403) `MUSIC_NO_FILE`(400) `MUSIC_TOO_LARGE`(400) `MUSIC_UPLOAD_FAILED`(400) `MUSIC_INVALID`(400) `MUSIC_FORMAT`(400) `MUSIC_TOO_LONG`(400) `MUSIC_REQUIRED`(400) `MUSIC_UPLOAD_NOT_FOUND`(400) `MUSIC_UPLOAD_FORBIDDEN`(403) `MUSIC_UPLOAD_INVALID`(409) `MUSIC_UNAVAILABLE`(409) |
| 作品/文件 | `WORK_NOT_FOUND`(404) `WORK_FORBIDDEN`(404) `WORK_NOT_READY`(409) `WORK_EXPIRED`(410) `LINK_INVALID`(403) `LINK_EXPIRED`(410) `FILE_MISSING`(404) `STORAGE_FAILED`(500) |
| 订单/支付 | `CHECKOUT_CLOSED`(503) `CHECKOUT_TERMINAL_BLOCKED`(403) `PLAN_NOT_FOUND`(404) `PLAN_UNAVAILABLE`(409) `QUOTE_REQUIRED`(409) `QUOTE_EXPIRED`(409) `QUOTE_INVALID`(409) `QUOTE_CHANGED`(409) `QUOTE_SIGNING_UNAVAILABLE`(503) `ORDER_NOT_FOUND`(404) `ORDER_PAID`(409) `ORDER_CLOSED`(409) `ORDER_REFUNDED`(409) `PAY_NOT_CONFIGURED`(503) `PAY_CHANNEL_UNSUPPORTED`(400) `PAY_CREATE_FAILED`(502) `PAY_QUERY_FAILED`(502) `PAY_NOTIFY_INVALID`(401) `PAY_UNVERIFIED`(409) `PAY_AMOUNT_MISMATCH`(409) `PAY_TRADE_DUPLICATED`(409) |
| 兑换 | `REDEEM_DISABLED`(503) `CODE_EMPTY`(400) `CODE_NOT_FOUND`(404) `BATCH_NOT_FOUND`(404) `BATCH_DISABLED`(409) `CODE_NOT_STARTED`(409) `CODE_LIMIT`(409) |
| 邀请 | `INVITE_CODE_REQUIRED`(400) `INVITE_BIND_FAILED`(409) |

### 1.4 分页

- **只有** `GET /v1/invitations` 支持分页：`page`（默认 1，`max(1,...)`）、`size`（默认 20）。
- `size` 在服务层被钳到 **1..50**（`Invites.php:1165`），并回显 `page`/`size`/`total`（`Invites.php:1240-1242`）。
- 其余列表接口（`works`、`orders`、`music/mine`、`grants.items`）**没有分页参数**，服务层固定 `limit`（作品/订单/批次均 50、我的音乐 20），源码中未找到分页实现：

| 端点 | 上限 | 证据 |
|---|---|---|
| `GET /v1/works` | 50 | `Tasks.php:526-530`（`Works::index` 以 `Tasks::listByUser` 为准，`Works.php:22`） |
| `GET /v1/orders` | 50 | `Orders.php:569` |
| `GET /v1/grants` 的 `items` | 50 | `Membership.php:400` |
| `GET /v1/music/mine` | 20 | `BgMusic.php:753` |

### 1.5 幂等

两个写接口要求幂等键，但**规则不同**（这是真实差异，务必按端点分别处理）：

| 端点 | 头名 | 校验 | 证据 |
|---|---|---|---|
| `POST /v1/generations` | `idempotency-key`（小写读取） | 去空后长度 > **80** 拒绝（按字节 `strlen`） | `Generations.php:20`、`Tasks.php:17-20` |
| `POST /v1/checkout` | `Idempotency-Key` | 空或 `mb_strlen` > **64** 拒绝 | `Checkout.php:47-50` |

- 生成任务的幂等键作用域：`(user_id, idem_key)` 唯一；同键不同内容 → `IDEMPOTENCY_CONFLICT` 409（`Tasks.php:80-83`、`Tasks.php:192-197`）。
- 下单的幂等键落到 `peiyin_order.quote_key`；同键重试返回原单并附 `reused:true`、`idempotent:true`（`Orders.php:249-257`、`Orders.php:344`）。
- CORS 已放行该头：`Access-Control-Allow-Headers: Content-Type, Authorization, Idempotency-Key`（`Cors.php:34`）。

### 1.6 时间与金额格式

- 时间：ISO 8601（PHP `date('c')`），如 `2026-12-05T10:00:00+08:00`；不适用时为 `null` 或空串 `''`（各接口单独说明）。
- 金额：**整数分**（`*Fen` 后缀），前端自行除 100。
- 字数：按 `mb_strlen(..., 'UTF-8')` 计字符数，不按字节。

### 1.7 CORS

- 来源白名单来自 `peiyin.cors_origins`，命中才回 `Access-Control-Allow-Origin`（`Cors.php:21`）。
- 允许方法 `GET, POST, OPTIONS`（`Cors.php:33`）。

---

## 2. 端点总表（按业务域）

| # | 方法 | 路径 | 控制器 | 登录 | 路由行 |
|---|---|---|---|---|---|
| 1 | GET | `/v1/config` | `Config::index` | 否 | `route.php:6` |
| 2 | GET | `/v1/voices` | `Voices::index` | 否 | `route.php:7` |
| 3 | GET | `/v1/voice-tags` | `Voices::tags` | 否 | `route.php:8` |
| 4 | GET | `/v1/voice-categories` | `Voices::categories` | 否 | `route.php:10` |
| 5 | GET | `/v1/me` | `Me::index` | **是** | `route.php:11` |
| 6 | GET | `/v1/auth/captcha` | `Auth::captcha` | 否 | `route.php:14` |
| 7 | POST | `/v1/auth/sms` | `Auth::sms` | 否 | `route.php:15` |
| 8 | POST | `/v1/auth/login` | `Auth::login` | 否 | `route.php:16` |
| 9 | POST | `/v1/auth/logout` | `Auth::logout` | 否（无 token 也回 ok） | `route.php:17` |
| 10 | GET | `/v1/grants` | `Grants::index` | **是** | `route.php:18` |
| 11 | POST | `/v1/redemptions` | `Redemptions::create` | **是** | `route.php:19` |
| 12 | GET | `/v1/invitations` | `Invitations::index` | **是** | `route.php:23` |
| 13 | GET | `/v1/invitations/landing` | `Invitations::landing` | 否 | `route.php:24` |
| 14 | POST | `/v1/invitations/bind` | `Invitations::bind` | **是** | `route.php:25` |
| 15 | POST | `/v1/generations` | `Generations::create` | **是** | `route.php:27` |
| 16 | GET | `/v1/works` | `Works::index` | **是** | `route.php:28` |
| 17 | GET | `/v1/works/:id` | `Works::read` | **是** | `route.php:29` |
| 18 | POST | `/v1/works/:id/download` | `Works::download` | **是** | `route.php:30` |
| 19 | GET | `/v1/files/:id` | `Files::index` | 否（签名鉴权） | `route.php:31` |
| 20 | GET | `/v1/music/library` | `Music::library` | 否 | `route.php:34` |
| 21 | GET | `/v1/music/mine` | `Music::mine` | **是** | `route.php:35` |
| 22 | POST | `/v1/music/upload` | `Music::upload` | **是** | `route.php:36` |
| 23 | GET | `/v1/music/preview` | `Music::preview` | 否（签名） | `route.php:37` |
| 24 | GET | `/v1/music/upload-preview` | `Music::uploadPreview` | 否（签名） | `route.php:38` |
| 25 | POST | `/v1/checkout/quote` | `Checkout::quote` | **是** | `route.php:41` |
| 26 | POST | `/v1/checkout` | `Checkout::create` | **是** | `route.php:42` |
| 27 | GET | `/v1/orders` | `Orders::index` | **是** | `route.php:43` |
| 28 | GET | `/v1/orders/:orderNo` | `Orders::detail` | **是** | `route.php:44` |
| 29 | POST | `/v1/orders/:orderNo/query` | `Orders::query` | **是** | `route.php:45` |
| 30 | POST | `/v1/orders/:orderNo/pay` | `Orders::repay` | **是** | `route.php:47` |
| 31 | GET\|POST | `/v1/pay/notify/:channel` | `PayNotify::index` | 否（验签） | `route.php:51-54` |

路径参数正则（`completeMatch` 全部开启，`route.php:3` 注释说明）：

| 参数 | 正则 | 端点 |
|---|---|---|
| `id` | `\d+` | `/v1/works/:id`、`/v1/works/:id/download`、`/v1/files/:id` |
| `orderNo` | `[A-Za-z0-9]+` | `/v1/orders/:orderNo`、`/orders/:orderNo/query`、`/orders/:orderNo/pay` |
| `channel` | `[a-z\-]+` | `/v1/pay/notify/:channel` |

---

## 3. 端点详细契约

### 3.1 配置域

#### 3.1.1 `GET /v1/config`

- **控制器**：`app\v1\controller\Config::index`（`Config.php:17`）
- **登录**：否。未登录时 `viewerId=0`，按「条件价」展示（`Config.php:27-28`）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | query | `terminal` | string | 否 | 仅识别 `pc` / `mobileOutsideWechat` / `mobileInsideWechat` / `mpWeixin`（小写比较），另有 `pc`/`h5` 用于广告位选图；都不匹配时按 UA 推断（`Config.php:81-94`） |
- **成功 `data`**：`peiyin.public` 静态配置 + 运行时覆盖项。
  | 字段 | 类型 | 来源 |
  |---|---|---|
  | `brand` | string | `config/peiyin.php:28`，默认 `极致配音` |
  | `maxTextLength` | int | **覆盖**为 `SynthSettings::get()['maxChars']`（`Config.php:53`） |
  | `retentionDays` | int | `config/peiyin.php:30`，默认 30 |
  | `notice` | string | `config/peiyin.php:41` |
  | `plans[]` | array | 由数据库套餐 + `Campaign::price()` 计算（`Config.php:30-44`） |
  | `plans[].id` | string | 套餐 id 的字符串形式 |
  | `plans[].name` | string | |
  | `plans[].months` | int | |
  | `plans[].priceFen` | int | **服务端价**：`Campaign::price()['amountFen']`（`Config.php:36`） |
  | `plans[].originalPriceFen` | int | **服务端价**：`listFen`（`Config.php:37`） |
  | `plans[].promotionLabel` | string | 活动名称 |
  | `plans[].promotionEligible` | bool | 本人是否真享折扣（`discounted`） |
  | `plans[].promotionConditional` | bool | 仅游客且当前有折扣时为 true（`Config.php:40`） |
  | `plans[].monthlyCharacters` | int | **服务端额度**：`characters_per_period` |
  | `plans[].description` | string | 可为空串 |
  | `trialDays` | int | **覆盖**：`Membership::trialConfig()['days']`（`Config.php:55`） |
  | `trialCharacters` | int | **覆盖**：`trialConfig()['characters']`（`Config.php:56`） |
  | `inviteEnabled` | bool | **覆盖**：`Invites::windowOpen()['open']`（`Config.php:63`） |
  | `inviteDays` | int | `inviteCfg.reward_days`（`Config.php:64`） |
  | `inviteCharacters` | int | `inviteCfg.reward_characters`（`Config.php:65`） |
  | `inviteState` | string | `windowOpen()['reason']`：`ok`/`activity_closed`/`paused`/`not_configured`/`not_started`/`ended`（`Invites.php:156-191`） |
  | `capabilities.checkout` | bool | `Payment::ready()`（`Config.php:73`） |
  | `capabilities.smsLogin` | bool | `Membership::loginAvailable()`（`Config.php:74`） |
  | `capabilities.redeem` | bool | **硬编码 `true`**（`Config.php:75`）— 与兑换接口的开关判断存在口径差异，见 §5.3 |
  | `home` | object | `HomePage::publicView($userId, $adDevice)`（`Config.php:104`），结构见下 |
  | `checkout` | object | `Payment::terminalView($terminal)` + `terminal`（`Config.php:106-108`）→ `{allowed:bool, channels:string[], reason:string, terminal:string}`（`Payment.php:131-139`） |
  | `samples` | object\|null | 输入区示例总开关关闭时为 `null`；否则 `{list: Sample[], categories: string[]}`（`Config.php:122-127`） |
  | `worksNotice` | object\|null | `{text:string, icon:string, retentionDays:int}` 或 `null`（`WorksNotice.php:115-134`） |
  | `legal` | object | **仅两份协议都已发布时出现**，否则键不存在（`Config.php:134-140`）→ `{terms:{version,title,content,publishedAt}, privacy:{...}}`（`Legal.php:204-228`） |
  | `support` | object | `{email:string, channel:string}`（`Config.php:144-147`） |
  | `build` | object | `{version,commit,builtAt,buildId}`（`BuildInfo.php:110-120`） |

  `home` 结构（`HomePage::publicView()`，`HomePage.php:679-822`）：
  | 字段 | 类型 | 说明 |
  |---|---|---|
  | `hero` | object | `{enabled, kicker, title, titleLines:string[], titlePlain, highlight, subtitle, subtitleKind, aside}`（`HomePage.php:785-799`） |
  | `image` | object | `{enabled, url}`（`HomePage.php:800-803`） |
  | `promo` | object\|null | 活动条；关闭时为 `null`（`HomePage.php:804`）。存在时字段：`label, cta, planId, planName, priceFen, originalFen, discounted, firstPurchase, memberState, target`，部分分支另有 `button`（`HomePage.php:740-780`） |
  | `positions` | object | **强制为对象**，空为 `{}`；键名由后台配置驱动（`HomePage.php:812`、`HomePage.php:857-893`）。每项至少 `{image, clickTarget, slot}`；`pc_first_purchase_discount` 位置另有 `discountLabel, campaignName, planName, priceText, originalText, endsAt`（`HomePage.php:871-889`） |
  | `input` | object | `{placeholder, sampleEnabled, sampleText}`（`HomePage.php:813-817`） |
  | `editorBanner` | object | 仅登录态返回 `{enabled, title, desc, bg}`；游客一律 `enabled=false` 且文案清空（`HomePage.php:821`、`HomePage.php:831-843`） |

  `samples.list[]` 元素：`{id:int, title, summary, content, category, iconKey, chars:int}`（`Samples.php:69-100`）；`samples.categories` 为去重后的字符串数组（`Samples.php:105-...`）。

- **响应头**：`Cache-Control: no-store, private, max-age=0`、`Pragma: no-cache`（`Config.php:158-161`）。**前端/网关不得缓存**。
- **错误码**：`CONFIG_UNAVAILABLE` 503（`peiyin.public` 为空，`Config.php:21-23`）、`SYSTEM_ERROR` 500。

> **约束 9 的落点**：全站唯一的价格展示口径是 `Config.plans[].priceFen/originalPriceFen`，与 `POST /v1/checkout/quote` 的 `listFen/amountFen` 出自同一个 `Campaign::price()`（`Config.php:31` vs `Orders.php:40`）。额度同理来自服务端 `characters_per_period` 与 `SynthSettings::maxChars`。**前端不得自行计算或硬编码价格/额度。**

#### 3.1.2 `GET /v1/voices`

- **控制器**：`Voices::index`（`Voices.php:17`）
- **登录**：否。
- **请求参数**：无。
- **成功 `data`**：`array`，元素为 `Voices::toPublic()`（`Voices.php:235-258`）：
  `{id(code), name, description, introColor, cover, tags[], icon, tone, sampleUrl, isDefault:bool, capabilities:{speed,volume,pitch:bool}, limits:{speed|volume|pitch:{enabled,min,max,step}}}`。
  - `tags[]` 元素来自 `TagStyle::toPublic()`：`{id, name, iconKey, bgColor, textColor}`（`TagStyle.php:251-266`）。
  - 只返回**可用**音色：`status=1`、`speaker` 与 `resource_id` 非空、账号可用等（`Voices.php:33-46`、`Voices.php:118-...`）。
  - 数据库无数据时回落到 `config/peiyin.php` 的 `voices`（`Voices.php:48-66`）。当前默认配置只有 1 个 `clear_female`（`config/peiyin.php:79-87`）。
- **错误码**：`SYSTEM_ERROR` 500。

#### 3.1.3 `GET /v1/voice-tags`

- **控制器**：`Voices::tags`（`Voices.php:27`）
- **登录**：否。
- **请求参数**：无。
- **成功 `data`**：`[{id:string, name:string}]`，仅启用标签（`VoiceTags.php:109-115`），排序 `sort desc, id asc`（`VoiceTags.php` all(true)）。
- **错误码**：`SYSTEM_ERROR` 500。

#### 3.1.4 `GET /v1/voice-categories`（旧客户端兼容，别名为 deprecated）

- **控制器**：`Voices::categories`（`Voices.php:43`）
- **登录**：否。
- **请求参数**：无。
- **成功 `data`**：`[{id:string, name:string, count:int}]`，读老表 `peiyin_voice_category`，仅 `status=1` 且有关联音色的分类（`Voices.php:49-73`）。
- **说明**：形状与 `voice-tags` 相同，但 **`id` 语义不同**（旧=分类，新=标签），注释明确不排期删除（`route.php:9`）。
- **错误码**：`SYSTEM_ERROR` 500（老表缺失时内部吞异常返回 `[]`，`Voices.php:56-60`）。

### 3.2 用户域

#### 3.2.1 `GET /v1/me`

- **控制器**：`Me::index`（`Me.php:15`）
- **登录**：**是**（`Me.php:18` 调用 `$this->user()`）。
- **请求参数**：无。
- **成功 `data`**（`UserView.php:22-32`）：
  | 字段 | 类型 | 说明 |
  |---|---|---|
  | `id` | string | 用户 id 字符串 |
  | `phoneMasked` | string | 脱敏手机号，规则：前 3 + `*`×(len-7) + 后 4（`Sessions.php:59-66`） |
  | `membership` | string | `paid` / `trial` / `expired` / `none`（`Membership.php:379-397`） |
  | `remainingCharacters` | int | 当前可用字符 |
  | `expiresAt` | string\|null | **真实会员结束时间**（`date('c')`），不是本期额度到期日 |
  | `nextGrantAt` | string\|null | 下次额度刷新时间 |
  | `member` | object | `Membership::summary()` 完整摘要，字段见 §5.1 |
- **错误码**：`UNAUTHORIZED` 401、`USER_NOT_FOUND` 404（`UserView.php:16-18`）、`SYSTEM_ERROR`。

### 3.3 认证域

#### 3.3.1 `GET /v1/auth/captcha`

- **控制器**：`Auth::captcha`（`Auth.php:32`）
- **登录**：否。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | query | `id` | string | 否 | 需匹配 `/^[A-Za-z0-9]{8,64}$/`，否则服务端生成 `bin2hex(random_bytes(16))`（`Auth.php:35-38`） |
- **成功 `data`**：`{captchaId:string, image:string, expiresIn:int}`
  - `image` 为 `data:image/png;base64,...`（`Auth.php:44`）
  - `expiresIn` 固定 `300` 秒（`Auth.php:45`）
- **错误码**：`SYSTEM_ERROR` 500。

#### 3.3.2 `POST /v1/auth/sms`

- **控制器**：`Auth::sms`（`Auth.php:50`）
- **登录**：否。
- **请求参数**（全部为 body，`Auth.php:53`、`Auth.php:61-64`）：
  | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|
  | `phone` | string | 是 | `/^1[3-9]\d{9}$/`（`SmsAuth.php:31-36`） |
  | `captchaId` | string | 是 | 取自 `/auth/captcha` 的 `captchaId` |
  | `captchaCode` | string | 是 | 服务端转大写后校验，一次性核销 |
- **成功 `data`**：`{retryAfter:int, captchaConsumed:true, captchaState:"passed"}`（`Auth.php:73`；`retryAfter` 来自 `SmsAuth::send()`）。
- **错误码**：
  - `MOBILE_INVALID` 400
  - `CAPTCHA_REQUIRED` 400，附 `data:{captchaConsumed:false, captchaState:"missing"}`（`Auth.php:88-95`）
  - `CAPTCHA_INVALID` 400，附 `data:{captchaConsumed:true, captchaState:"invalid"}`（`Auth.php:103-...`）
  - 验证码已核销后的后续失败，统一附加 `{captchaConsumed:true, captchaState:"consumed"}`（`Auth.php:68-71`）
  - `LEGAL_NOT_PUBLISHED` 503、`SMS_NOT_CONFIGURED` 503（`Membership::assertLoginAvailable()`）
  - `SMS_TOO_FREQUENT` 429（60 秒内重复，`SmsAuth.php:52-56`）
  - `SMS_LIMIT_MOBILE` 429（同号每小时上限，`SmsAuth.php:58-62`）
  - `SMS_LIMIT_IP` 429（同 IP 每小时上限，`SmsAuth.php:64-71`）
  - `SMS_RESULT_UNKNOWN` 503、`SMS_SEND_FAILED` 503（通道异常，`SmsAuth.php` send 尾部）

#### 3.3.3 `POST /v1/auth/login`

- **控制器**：`Auth::login`（`Auth.php:127`）
- **登录**：否。
- **请求参数**（`Auth.php:130-161`）：
  | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|
  | `phone` | string | 是 | `/^1[3-9]\d{9}$/` |
  | `code` | string | 是 | `/^\d{6}$/`（`SmsAuth.php:139-146`） |
  | `termsVersion` | int | 是 | 必须等于当前线上已发布版本（`Legal::assertAcceptedVersions`） |
  | `privacyVersion` | int | 是 | 同上 |
  | `inviteCode` | string | 否 | 空则不传归因；非空时服务端转大写（`Auth.php:154-161`） |
  | `visitorKey` | string | 否 | 匿名访客标识，仅随 `inviteCode` 生效 |
  | `inviteChannel` | string | 否 | `pc` / `h5` / `mp`，默认 `h5` |
- **成功 `data`**（`Auth.php:244-254`）：
  ```json
  {
    "token": "64位hex",
    "user": { ...UserView 同 /v1/me },
    "isNew": true,
    "invite": { "bound": true, "reason": "ok", "reward": { "status": "granted", "ok": true } }
  }
  ```
  - 老用户 `invite` 恒为 `null`（`Auth.php:249-253`）。
  - `reward` 可能为 `null`（结算异常）或 `{status, ok}`。
- **副作用**：新建用户时在同一事务内发体验额度（`Auth.php:207`、`Grants::issueTrial`）、绑定邀请归因（`Auth.php:212-219`）；提交后结算奖励（`Auth.php:226-233`）；记录协议同意（`Auth.php:239-240`）。
- **错误码**：
  - `LEGAL_NOT_PUBLISHED` 503、`SMS_NOT_CONFIGURED` 503、`LOGIN_UNAVAILABLE` 409（`Membership::assertLoginAvailable()`）
  - `LEGAL_NOT_ACCEPTED` 400、`LEGAL_VERSION_MISMATCH` 409（`Legal::assertAcceptedVersions`）
  - `MOBILE_INVALID` 400、`CODE_INVALID` 400、`CODE_EXPIRED` 410、`CODE_LOCKED` 429、`CODE_USED` 409（`SmsAuth::verify`）
  - `USER_DISABLED` 403（`Auth.php:202-204`）

#### 3.3.4 `POST /v1/auth/logout`

- **控制器**：`Auth::logout`（`Auth.php:258`）
- **登录**：**否**（不调 `$this->user()`；无 token 也返回成功）。若上下文有 token 则吊销（`Auth.php:261-264`）。
- **请求参数**：无。
- **成功 `data`**：`{ok:true}`（`Auth.php:265`）。
- **错误码**：`SYSTEM_ERROR` 500。

### 3.4 额度域

#### 3.4.1 `GET /v1/grants`

- **控制器**：`Grants::index`（`Grants.php:16`）
- **登录**：**是**（`Grants.php:19`）。
- **请求参数**：无。
- **成功 `data`**（`Grants.php:21-27`）：
  | 字段 | 类型 | 说明 |
  |---|---|---|
  | `remaining` | int | `Quota::available()`，即会员摘要里的 `available`（`Quota.php:28-32`） |
  | `items` | array | `Membership::grantDetail()`，每批次一项（见下） |
  | `member` | object | `Membership::summary()` 完整摘要（见 §5.1） |
- `items[]` 字段（`Membership.php:400-460`）：
  普通批次：`{id:string, source:string, sourceLabel, characters:int, used:int, remaining:int, expiresAt:ISO, startsAt:ISO, expired:bool, notStarted:bool, remark, status, createdAt:ISO}`。
  `source` 取值域为 `trial|plan|redeem|admin|invite|dev`（`Membership.php:460-471` 的 `sourceLabel()` 映射）；`invite` 走礼包分支。
  邀请礼包批次额外带 `packageState`、`packageStateLabel`（`Membership.php:417-434`），且待启用时 `remaining` 为 `0`。
- **错误码**：`UNAUTHORIZED` 401、`SYSTEM_ERROR`。

#### 3.4.2 `POST /v1/redemptions`

- **控制器**：`Redemptions::create`（`Redemptions.php:16`）
- **登录**：**是**（`Redemptions.php:19`）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | body | `code` | string | **是**（源码未做空值前置校验，空串进入服务层由 `CODE_EMPTY` 拦截） | 兑换码 |
- **成功 `data`**：与 `/v1/me` 相同的 `UserView::payload()`（`Redemptions.php:29`）。
- **错误码**：`UNAUTHORIZED` 401、`REDEEM_DISABLED` 503（`Redemptions.php:21-23`；读 `peiyin.public.capabilities.redeem`，仅当值为 `'0'` 时关闭）、`CODE_EMPTY` 400、`CODE_NOT_FOUND` 404、`CODE_USED` 409、`BATCH_NOT_FOUND` 404、`BATCH_DISABLED` 409、`CODE_NOT_STARTED` 409、`CODE_EXPIRED` 410、`CODE_LIMIT` 409、`PLAN_NOT_FOUND` 404、`USER_NOT_FOUND` 404。

### 3.5 邀请域

#### 3.5.1 `GET /v1/invitations`

- **控制器**：`Invitations::index`（`Invitations.php:27`）
- **登录**：**是**（`Invitations.php:30`）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | query | `page` | int | 否 | 默认 1，`max(1,...)`（`Invitations.php:31`） |
  | query | `size` | int | 否 | 默认 20，服务层钳到 1..50（`Invites.php:1165`） |
- **成功 `data`**（`Invites.php:1219-1250`）：
  | 字段 | 类型 | 说明 |
  |---|---|---|
  | `enabled` | bool | 独立总开关 `InviteActivity::isOpen()` |
  | `window` | object | `{open:bool, reason:string, status:string}`（`Invites.php:156-191`） |
  | `code` | string | 我的邀请码，8 位（字符集 `ABCDEFGHJKMNPQRSTUVWXYZ23456789`） |
  | `config` | object\|null | `publicConfig()`，见 3.5.2 表 |
  | `summary` | object | `{invited, grantedCount, pendingCount, failedCount, rejectedCount, totalDays, totalCharacters, todayUsed, monthUsed, dailyLimit, monthlyLimit}`（`Invites.php:1226-1238`） |
  | `records[]` | array | 每项 `{id, phoneMasked, joinedAt, status, statusCode, days, characters, packageState, packageStateLabel, grantedAt, expiresAt, note}`（`Invites.php:1200-1216`） |
  | `page` / `size` / `total` | int | 分页回显 |
  | `packages[]` | array | `InvitePackage::listFor()`：`{grantId, state, stateLabel, days, characters, used, remaining, startsAt, endsAt, keepEndsAt, createdAt}`（`InvitePackage.php:360-391`） |
  | `packageStats` | object | `{pending, active, exhausted, expired, total}`（`InvitePackage.php:415-429`） |
- **错误码**：`UNAUTHORIZED` 401、`SYSTEM_ERROR`。

#### 3.5.2 `GET /v1/invitations/landing`

- **控制器**：`Invitations::landing`（`Invitations.php:41`）
- **登录**：否（注释明确「游客可调用」，`route.php:22`）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | query | `code` | string | **是** | 空 → `INVITE_CODE_REQUIRED` |
  | query | `visitor` | string | 否 | 匿名访客标识 |
  | query | `channel` | string | 否 | 默认 `h5` |
- **成功 `data`**（`Invitations.php:65-71`）：
  `{valid:bool, reason:string, attrId:int, window:{open,reason,status}, config: PublicConfig|null}`
  - `valid=false` 不代表报错：活动关闭/码无效也会正常返回原因（`Invitations.php:63-64`）。
  - `reason` 取值来自 `Invites::recordVisit()`：`not_configured` / `channel_closed` / `invalid_code` / `invalid_visitor` / `not_started` / `ended` / `ok`（`Invites.php:407-465`）。
- `config` 字段（`Invites::publicConfig()`，`Invites.php:1261-1288`）：
  `{version:int, title, subtitle, rewardDays:int, rewardCharacters:int, charExpiresDays:int, packageKeepDays:int, dailyLimit:int, monthlyLimit:int, shareDesc, shareCover, rules:string, startsAt:ISO|null, endsAt:ISO|null, channels:{pc:bool,h5:bool,mp:bool}}`
  - `rules` 是**服务端按当前配置渲染后**的最终文案，不是原始模板（`Invites.php:1256-1263`）。
- **错误码**：`INVITE_CODE_REQUIRED` 400（`Invitations.php:48-50`）、`SYSTEM_ERROR` 500。

#### 3.5.3 `POST /v1/invitations/bind`

- **控制器**：`Invitations::bind`（`Invitations.php:79`）
- **登录**：**是**（`Invitations.php:82`）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | body | `code` | string | **是** | 空 → `INVITE_CODE_REQUIRED` |
  | body | `visitorKey` | string | 否 | |
  | body | `channel` | string | 否 | 默认 `h5` |
- **成功 `data`**：`{bound:true, reward:{status:string}|null}`（`Invitations.php:118`）。注意 `reward` 里**没有 `ok`**，与 login 的 `invite.reward` 形状不同。
- **语义**：只对「从未绑定过归因」的账号生效，不可覆盖已有归属（`Invitations.php:76-77`）。
- **错误码**：`UNAUTHORIZED` 401、`INVITE_CODE_REQUIRED` 400、`INVITE_BIND_FAILED` 409（`reason` 映射话术：`already_bound`/`self_invite`/`expired`/`no_attr`，`Invitations.php:99-107`）、`SYSTEM_ERROR`。

### 3.6 生成域

#### 3.6.1 `POST /v1/generations`

- **控制器**：`Generations::create`（`Generations.php:16`）
- **登录**：**是**（`Generations.php:19`）。
- **请求参数**（`Generations.php:20-24` 把原始 `post()` 整体交给服务层）：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | header | `idempotency-key` | string | **是** | 去空后 `strlen` ≤ 80（按字节），否则 `IDEMPOTENCY_KEY_REQUIRED`（`Tasks.php:17-20`） |
  | body | `text` | string | **是** | 去空后非空；`\r\n` 规范为 `\n`；`mb_strlen ≤ maxChars`（50..20000，默认 2000）（`Tasks.php:22-33`） |
  | body | `voiceId` | string | **是** | 必须是「可用音色」的 `code`（`Tasks.php:35-38`） |
  | body | `speed` | number | 否 | 0.5–2.0，步长 0.1；默认取 `SynthSettings.defaults.speed`（`Tasks.php:227-246`） |
  | body | `volume` | number | 否 | 0.5–2.0，步长 0.1（`Tasks.php:234-246`） |
  | body | `pitch` | int | 否 | -12..12 且必须为整数（`Tasks.php:237-239`） |
  | body | `params` | object | **禁止** | 出现即 `PARAM_INVALID`（要求三个参数与 `text`/`voiceId` 同级）（`Tasks.php:217-224`） |
  | body | `musicSource` | string | 否 | `''`/`none`/`library`/`upload`，其它值 → `PARAM_INVALID`（`Tasks.php:312-362`） |
  | body | `musicId` | int | 条件 | `musicSource=library` 时必填 >0，否则 `MUSIC_REQUIRED`（`Tasks.php:337-341`） |
  | body | `uploadId` | int | 条件 | `musicSource=upload` 时必填 >0，否则 `MUSIC_REQUIRED`（`Tasks.php:348-352`） |
  | body | `musicVolume` | int | 否 | 1..5，默认 `BgMusic.defaultLevel`（`Tasks.php:326-335`） |
  | body | `quotaSource` | string | 否 | 只识别 `package`，其它一律回落 `member`（`Tasks.php:48-52`） |
  | body | `switchPackage` | bool | 否 | 仅 `quotaSource=package` 时生效（`Tasks.php:56-57`） |
- **成功 `data`**：`Tasks::toWork()` 的单个对象（`Tasks.php:540-582`）：
  | 字段 | 类型 | 说明 |
  |---|---|---|
  | `id` | string | 任务 id |
  | `title` | string | 作品标题，无作品时取正文前 20 字 |
  | `text` | string | 原文 |
  | `voiceId` | string | 音色 code |
  | `voiceName` | string | |
  | `status` | string | **`queued` / `running` / `succeeded` / `failed`**（`uncertain` 归并为 `failed`，`Tasks.php:542-547`） |
  | `createdAt` | ISO | |
  | `expiresAt` | ISO 或 `''` | 未成功时为空串（`Tasks.php:574`） |
  | `characters` | int | 计费字符数 |
  | `audioUrl` | string\|null | 仅在 `succeeded` + 作品 ready + 未过期时有值，且是**短时签名地址**（`Tasks.php:551-557`） |
  | `error` | string | 失败话术，非失败为空串 |
  | `musicName` | string | 无音乐为空串 |
  | `musicVolume` | int | 无音乐为 0 |
  | `demo` | bool | 恒 `false` |
- **错误码**（`Tasks::create` 及其下游，按执行顺序）：
  `IDEMPOTENCY_KEY_REQUIRED` 400 → `TEXT_EMPTY` 400 → `TEXT_TOO_LONG` 400 → `VOICE_UNAVAILABLE` 400 → `PARAM_INVALID` 400 / `PARAM_UNSUPPORTED` 400 → `MUSIC_DISABLED` 403 / `MUSIC_REQUIRED` 400 / `MUSIC_UPLOAD_NOT_FOUND` 400 / `MUSIC_UPLOAD_FORBIDDEN` 403 / `MUSIC_UPLOAD_INVALID` 409 / `MUSIC_UNAVAILABLE` 409 → `IDEMPOTENCY_CONFLICT` 409 → `TOO_MANY_RUNNING` 429 → `QUOTA_INSUFFICIENT` 409 / `QUOTA_SOURCE_INVALID` 400 / `PACKAGE_IN_FLIGHT` 409 / `NO_NEXT_PACKAGE` 409 / `PACKAGE_UNAVAILABLE` 409 / `QUOTA_LEDGER_INCONSISTENT` 500。
  另加 `UNAUTHORIZED` 401。

### 3.7 作品域

#### 3.7.1 `GET /v1/works`

- **控制器**：`Works::index`（`Works.php:18`）
- **登录**：**是**（`Works.php:21`）。
- **请求参数**：无。
- **成功 `data`**：`array`，元素为 `Tasks::toWork()`（字段同 3.6.1），按任务列表顺序，最多 50 条（`Works.php:22-33`、`Tasks.php:526-530`）。
- **重要**：作品列表返回的是**任务**列表，包含 `queued / running / succeeded / failed / uncertain` 五种状态（`Tasks.php:529`），即**失败任务也会出现在作品列表里**（`status` 映射为 `failed` 并带 `error` 话术，`Tasks.php:542-563`）。前端不能假定列表里全是可播放作品。
- **错误码**：`UNAUTHORIZED` 401、`SYSTEM_ERROR`。

#### 3.7.2 `GET /v1/works/:id`

- **控制器**：`Works::read`（`Works.php:35`）
- **登录**：**是**（`Works.php:38`）。
- **请求参数**：route `id`，正则 `\d+`（`route.php:29`）。
- **成功 `data`**：与列表**同构**的 `Tasks::toWork()` 单对象（`Works.php:44`）。即列表项与详情项字段完全一致；详情不额外返回音频二进制，只有签名 `audioUrl`。
- **错误码**：`UNAUTHORIZED` 401、`WORK_NOT_FOUND` 404（同时覆盖「不存在」与「不属于本人」，`Works.php:40-42`）、`SYSTEM_ERROR`。

#### 3.7.3 `POST /v1/works/:id/download`

- **控制器**：`Works::download`（`Works.php:47`）
- **登录**：**是**（`Works.php:50`）。
- **请求参数**：route `id`，正则 `\d+`（`route.php:30`）。无 body 参数。
- **成功 `data`**：`{url:string, filename:string}`（`Works.php:90-115`）。
  - `url` 为本地签名下载地址或 COS 签名地址；本地形态 `/v1/files/{id}?exp=&sig=&dl=1`（`Storage.php:90-100`）。
  - 签名有效期 `min(peiyin.storage.url_ttl(默认600), 作品剩余保存期)`（`Works.php:109-110`）。
- **错误码**：`UNAUTHORIZED` 401、`WORK_NOT_FOUND` 404（归属不符 `WORK_FORBIDDEN` 404 见服务层，`Works.php:90-95`）、`WORK_NOT_READY` 409、`WORK_EXPIRED` 410、`SYSTEM_ERROR`。
- **注意**：会员到期**不**作为拒绝下载的条件（`Works.php:88-89`）。

#### 3.7.4 `GET /v1/files/:id`

- **控制器**：`Files::index`（`Files.php:17`）
- **登录**：否（签名鉴权，客户端 `<audio>` 直接请求，无法带 Bearer）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | route | `id` | int | 是 | `\d+`，作品 id |
  | query | `exp` | int | 是 | 过期时间戳，> 0 |
  | query | `sig` | string | 是 | `hash_hmac('sha256', "work:{id}:{exp}", secret)`（`Storage.php:103-107`） |
  | query | `dl` | string | 否 | 值为 `1` 时 `Content-Disposition: attachment`，否则 `inline`（`Files.php:22`、`Files.php:59`） |
- **成功**：`200` + `Content-Type: audio/mpeg` + `Content-Length` + `Content-Disposition` + `Cache-Control: private, max-age=0, no-store`（`Files.php:62-67`）。
- **错误码**（`{code,message}` 形状，**无 requestId**，`Files.php:70-73`）：
  `LINK_INVALID` 403（参数缺失 或 签名不符，`Files.php:24-29`）、`LINK_EXPIRED` 410（`Files.php:30-32`）、`WORK_NOT_FOUND` 404（`Files.php:35-37`）、`WORK_EXPIRED` 410（作品过期，`Files.php:38-40`）、`WORK_NOT_READY` 409（任务非 `succeeded`，`Files.php:42-45`）、`FILE_MISSING` 404（`Files.php:47-51`）。

### 3.8 音乐域

#### 3.8.1 `GET /v1/music/library`

- **控制器**：`Music::library`（`Music.php:28`）
- **登录**：否（`Music.php:24-26` 注释；仅当有登录态时附带 `mine`）。
- **请求参数**：无。
- **成功 `data`**：
  - 功能未就绪（`ready=false`，`Music.php:32-44`）：
    `{enabled:false, reason:string, uploadEnabled:false, categories:[], music:[], levels:[], defaultLevel:int, maxMb:int, maxMinutes:int}` — **无 `mine`**。
  - 就绪（`Music.php:48-60`）：
    | 字段 | 类型 | 来源 |
    |---|---|---|
    | `enabled` | true | |
    | `reason` | `''` | |
    | `uploadEnabled` | bool | 后台开关 |
    | `categories` | `[{id:string,name:string}]` | `BgMusic::publicCategories()`（`BgMusic.php:139`） |
    | `music` | `[{id:string,name,categoryId:string,durationMs:int,previewUrl:string}]` | `publicLibrary()`（`BgMusic.php:271-296`） |
    | `levels` | `[{level:int,label:string}]` | `BgMusic::config()['levels']`（`BgMusic.php:65-68`） |
    | `defaultLevel` | int | |
    | `maxMb` | int | 硬上限 10 |
    | `maxMinutes` | int | 硬上限 10 |
    | `mine` | array（未登录为 `[]`） | `myUploads()`：`[{id:string,name,durationMs:int,previewUrl:string}]`（`BgMusic.php:753-767`） |
- **错误码**：`SYSTEM_ERROR` 500（不因功能关闭而报错，而是 `enabled=false`）。

#### 3.8.2 `GET /v1/music/mine`

- **控制器**：`Music::mine`（`Music.php:64`）
- **登录**：**是**（`Music.php:67`）。
- **请求参数**：无。
- **成功 `data`**：`{list:[{id:string,name,durationMs:int,previewUrl:string}]}`（`Music.php:69`），最多 20 条。
- **错误码**：`UNAUTHORIZED` 401、`SYSTEM_ERROR`。

#### 3.8.3 `POST /v1/music/upload`

- **控制器**：`Music::upload`（`Music.php:77`）
- **登录**：**是**（`Music.php:80`）。
- **请求参数**：`multipart/form-data` 字段 `file`（`Music.php:81`）。
- **成功 `data`**（`BgMusic::uploadUserFile()`，`BgMusic.php:693-748`）：
  `{id:string, name:string, durationMs:int, sizeBytes:int, previewUrl:string, pending?:true}`
  - `pending=true` 仅出现在「本机探测能力不可用、先落待探测」分支（`BgMusic.php:734-748`）。
  - 返回的 `id` 就是生成时的 `uploadId`（`Music.php:74-76`）。
- **错误码**：`UNAUTHORIZED` 401、`MUSIC_NO_FILE` 400（`Music.php:82-88`）、`MUSIC_DISABLED` 403、`MUSIC_UPLOAD_DISABLED` 403、`MUSIC_TOO_LARGE` 400、`MUSIC_UPLOAD_FAILED` 400、`MUSIC_INVALID` 400、`MUSIC_FORMAT` 400、`MUSIC_TOO_LONG` 400。

#### 3.8.4 `GET /v1/music/preview`

- **控制器**：`Music::preview`（`Music.php:101`）
- **登录**：否（签名鉴权）。
- **请求参数**：`k`（存储 key）、`exp`（时间戳）、`sig`（`sha256` HMAC over `music:{k}:{exp}`，`BgMusic.php:314`）。
- **成功**：`200` + `audio/mpeg` 二进制 + `Cache-Control: private, max-age=600`（`Music.php:115-119`）。
- **错误码**（无 requestId）：`FORBIDDEN` 403（签名失效 或 key 不以 `music/` 开头，`Music.php:107-112`）、`NOT_FOUND` 404（`Music.php:120-121`）。

#### 3.8.5 `GET /v1/music/upload-preview`

- **控制器**：`Music::uploadPreview`（`Music.php:126`）
- **登录**：否（签名鉴权）。
- **请求参数**：`id`（素材 id）、`exp`、`sig`（HMAC over `upload:{id}:{exp}`，`BgMusic.php:786-...`）。
- **成功**：`200` + `audio/mpeg` + `Cache-Control: private, max-age=600`。
- **错误码**（无 requestId）：`FORBIDDEN` 403（`Music.php:132-134`）、`NOT_FOUND` 404（记录不存在或状态非 `ready`，`Music.php:135-138`、`Music.php:146-147`）。

### 3.9 订单域

#### 3.9.1 `POST /v1/checkout/quote`

- **控制器**：`Checkout::quote`（`Checkout.php:24`）
- **登录**：**是**（`Checkout.php:27`）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | body | `planId` | int | **是** | `> 0`，否则 `PARAM_INVALID`（`Checkout.php:28-31`） |
- **成功 `data`**（`Orders::quote()`，`Orders.php:54-83`）：
  | 字段 | 类型 | 说明 |
  |---|---|---|
  | `planId` | int | |
  | `planName` | string | |
  | `months` | int | |
  | `charactersPerPeriod` | int | 每期额度（**服务端口径**） |
  | `listFen` | int | 原价（分） |
  | `discountFen` | int | 优惠金额（分） |
  | `amountFen` | int | **应付金额**（分） |
  | `promotionLabel` | string | 首购才带活动名，否则 `''` |
  | `firstPurchase` | bool | |
  | `firstPurchaseBlocked` | string | 不享折扣的原因，如「首购优惠已使用」；可享时为 `''` |
  | `campaignId` | int | |
  | `entitlement` | object | `{mode, modeLabel, startsAt, endsAt, nextRefreshAt, trial}`（`Grants::planPreview()`） |
  | `payable` | bool | 支付通是否就绪 |
  | `blockedReason` | string | 不可购买时统一话术「暂未开放购买」，可买为 `''` |
  | `quoteFingerprint` | string | **下单必须回传**的签名报价凭证 |
  | `quoteExpiresAt` | ISO | 报价有效期，**900 秒**（`Orders.php:87`、`Orders.php:119`） |
  | `quoteConditions` | string | 条件摘要（40 位 sha1），仅排错用，**不是幂等键**（`Orders.php:81-82`） |
- **错误码**：`UNAUTHORIZED` 401、`PARAM_INVALID` 400、`PLAN_NOT_FOUND` 404（`Orders.php:32-34`）、`PLAN_UNAVAILABLE` 409（套餐下架，`Orders.php:35-37`）、`QUOTE_SIGNING_UNAVAILABLE` 503（未配置签名密钥）、`SYSTEM_ERROR`。

#### 3.9.2 `POST /v1/checkout`

- **控制器**：`Checkout::create`（`Checkout.php:36`）
- **登录**：**是**（`Checkout.php:39`）。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | body | `planId` | int | **是** | `> 0` |
  | header | `Idempotency-Key` | string | **是** | 非空且 `mb_strlen ≤ 64`（`Checkout.php:47-50`） |
  | body | `quoteFingerprint` | string | **是**（服务层强制） | 由 `/checkout/quote` 签发；为空等到 `QUOTE_REQUIRED` |
  | body | `terminal` | string | 否 | 显式声明；不合法时按 UA 推断（`Checkout.php:129-145`） |
  | body | `channel` | string | 否 | `alipay` / `wxpay` 之一；空则由渠道取默认（`Payment.php:156`、`Payment.php:160-167`） |
- **成功 `data`**（`Checkout.php:112-118`）：
  ```json
  {
    "order": { ...OrderView },
    "payment": { "attemptNo":"", "provider":"", "channel":"", "payUrl":"", "qrCode":"", "amountFen":0, "expiresAt":"", "terminalHint":"" } | null,
    "payable": true,
    "payError": "",
    "paid": false
  }
  ```
  - `OrderView` = `Orders::toView()`：`{orderNo, planName, months, listFen, discountFen, amountFen, firstPurchase:bool, promotionLabel, status, payStatus, grantStatus, paidAt, createdAt, payable}`（`Orders.php:580-601`）。同键重试命中旧单时额外带 `reused:true`、`idempotent:true`（`Orders.php:256`）。
  - `payment` 字段来自 `OrderPay::begin()`（`OrderPay.php`，尝试有效期 30 分钟）。
  - 已支付（同键重试命中历史单）：`{payment:null, payable:true, payError:'', paid:true}`（`Checkout.php:74-82`）。
  - 支付通道未就绪：**订单已落库**，返回 `{payment:null, payable:false, payError:'支付通道尚未开通', paid:false}`，不伪造成功（`Checkout.php:84-93`）。
  - 拉起支付失败：订单保留、`payError` 如实回传错误话术（`Checkout.php:104-110`）。
- **错误码**：`UNAUTHORIZED` 401、`PARAM_INVALID` 400、`IDEMPOTENCY_KEY_REQUIRED` 400、`CHECKOUT_CLOSED` 503（`Orders.php:209-211`）、`CHECKOUT_TERMINAL_BLOCKED` 403（`Orders.php:213-215`）、`USER_NOT_FOUND` 404、`PLAN_NOT_FOUND` 404、`QUOTE_REQUIRED` 409（`Orders.php:277-279`）、`QUOTE_EXPIRED` 409（`Orders.php:281-283`）、`QUOTE_INVALID` 409（`Orders.php:284-286`）、`QUOTE_CHANGED` 409（`Orders.php:288-291`）、`IDEMPOTENCY_CONFLICT` 409（`Orders.php:340-342`）、`ORDER_NOT_FOUND` 500（`Checkout.php:68-71`）。
  注：`PAY_CHANNEL_UNSUPPORTED`、`PAY_CREATE_FAILED` 在本端点**不会**作为响应 `code` 抛出，而是被捕获后写进 `payError`（`Checkout.php:106-110`）。

#### 3.9.3 `GET /v1/orders`

- **控制器**：`Orders::index`（`Orders.php:21`）
- **登录**：**是**（`Orders.php:24`）。
- **请求参数**：无（源码无分页）。
- **成功 `data`**：`array`，元素为 `OrderView`（`Orders.php:580-601`），`id desc`，最多 50 条（`Orders.php:569-574`）。
- **错误码**：`UNAUTHORIZED` 401、`SYSTEM_ERROR`。

#### 3.9.4 `GET /v1/orders/:orderNo`

- **控制器**：`Orders::detail`（`Orders.php:29`）
- **登录**：**是**。
- **请求参数**：route `orderNo`，正则 `[A-Za-z0-9]+`（`route.php:44`）。
- **成功 `data`**：`OrderView` **加上**（`Orders.php:33-41`）：
  | 字段 | 类型 | 说明 |
  |---|---|---|
  | `planSnapshot` | object\|null | 建单时冻结的套餐快照 |
  | `channel` | string | 建单时选定的支付通道 |
  | `channelType` | string | `pay_channel_type` |
  | `material` | object\|null | 最近一次支付材料；**已支付时为 `null`** |
- `material` 结构：`{attemptNo, channel, payUrl, qrCode, amountFen, expiresAt, status}`（`OrderPay::latestMaterial()`）。
- **错误码**：`UNAUTHORIZED` 401、`ORDER_NOT_FOUND` 404（`Orders.php:114-120`，不区分不存在/别人的）、`SYSTEM_ERROR`。

#### 3.9.5 `POST /v1/orders/:orderNo/query`

- **控制器**：`Orders::query`（`Orders.php:49`）
- **登录**：**是**。
- **请求参数**：route `orderNo`（`[A-Za-z0-9]+`）。
- **成功 `data`**：`OrderView`。
  - 已支付：直接返回（`Orders.php:53-55`）。
  - 未支付且通道未配置：抛 `PAY_NOT_CONFIGURED` 503（`Orders.php:56-58`）。
  - 渠道查询为已付：落账后返回确认后的订单（`Orders.php:60-64`）。
  - 渠道查询未付：原样返回，不猜测（`Orders.php:65-66`）。
- **错误码**：`UNAUTHORIZED` 401、`ORDER_NOT_FOUND` 404、`PAY_NOT_CONFIGURED` 503、`PAY_QUERY_FAILED` 502、`PAY_UNVERIFIED` 409、`PAY_AMOUNT_MISMATCH` 409、`PAY_TRADE_DUPLICATED` 409、`ORDER_REFUNDED` 409、`SYSTEM_ERROR`。

#### 3.9.6 `POST /v1/orders/:orderNo/pay`

- **控制器**：`Orders::repay`（`Orders.php:77`）
- **登录**：**是**。
- **请求参数**：
  | 来源 | 名称 | 类型 | 必填 | 约束 |
  |---|---|---|---|---|
  | route | `orderNo` | string | 是 | `[A-Za-z0-9]+` |
  | body | `channel` | string | 否 | `alipay` / `wxpay`，空则由渠道取默认 |
  | header | `user-agent` | string | 否 | 用于终端推断（`Orders.php:137`） |
- **成功 `data`**：`{order: OrderView, payment: {attemptNo, provider, channel, payUrl, qrCode, amountFen, expiresAt, terminalHint}}`（`Orders.php:106-109`、`OrderPay.php:begin()`）。
- **语义**：每次都**新建一次支付尝试**，不复用旧码（`Orders.php:70-75`）。
- **错误码**：`UNAUTHORIZED` 401、`ORDER_NOT_FOUND` 404、`ORDER_PAID` 409（`Orders.php:82-84`）、`ORDER_CLOSED` 409（`Orders.php:85-87`）、`ORDER_REFUNDED` 409（`Orders.php:88-90`）、`CHECKOUT_TERMINAL_BLOCKED` 403（`Orders.php:93-95`）、`PAY_NOT_CONFIGURED` 503、`PAY_CHANNEL_UNSUPPORTED` 400、`PAY_CREATE_FAILED` 502、`SYSTEM_ERROR`。

### 3.10 支付通知域

#### 3.10.1 `GET|POST /v1/pay/notify/:channel`

- **控制器**：`PayNotify::index`（`PayNotify.php:33`）
- **登录**：否（渠道回调，靠**验签**鉴权，`PayNotify.php:38-45`）。
- **请求参数**：`channel`（route，`[a-z\-]+`，当前实际使用 `xiaodou`，见 `PayConfig.php:369-375`）；其余字段为渠道原始报文，`query` 与 `body` 合并，**只保留标量**，同键以 body 为准（`PayNotify.php:93-107`）。具体字段名由 `Payment::verifyNotify()` 驱动解析，**未在 PayNotify 层出现**（未在源码中找到明细字段表）。
- **响应**：纯文本，`Content-Type: text/plain; charset=utf-8`。
  | 场景 | 响应 | 状态 |
  |---|---|---|
  | 验签失败 | `fail` | 400（`PayNotify.php:42-45`） |
  | 非支付成功状态 | `success` | 200，留证后收下（`PayNotify.php:51-54`） |
  | 缺订单号 | `fail` | 400（`PayNotify.php:56-59`） |
  | 业务拒绝（金额不符/重复交易/已退款） | `success` | 200，阻止无意义重投（`PayNotify.php:69-74`） |
  | 系统异常 | `fail` | 500，让平台重投（`PayNotify.php:75-80`） |
  | 成功/重复投递 | `success` | 200（`PayNotify.php:82-87`） |
- **错误码**：不走 `Base` 包装，**没有 JSON 错误码**。

---

## 4. 复杂流程时序

### 4.1 `POST /v1/generations`（`Tasks::create`）

入口：`Generations.php:18-28` → `Tasks::create()`（`Tasks.php:15`）。

| 步 | 动作 | 失败输出 | 证据 |
|---|---|---|---|
| 1 | 幂等键规范化：去空、长度 > 80 拒绝 | `IDEMPOTENCY_KEY_REQUIRED` 400 | `Tasks.php:17-20` |
| 2 | 正文规范化：`trim`、`\r\n`→`\n`、空则拒绝 | `TEXT_EMPTY` 400 | `Tasks.php:22-26` |
| 3 | 读合成设置，计算 `mb_strlen`，超上限拒绝 | `TEXT_TOO_LONG` 400 | `Tasks.php:28-33` |
| 4 | 按 `code` 查可用音色 | `VOICE_UNAVAILABLE` 400 | `Tasks.php:35-38` |
| 5 | 参数归一化（同级传参、范围、步长、能力开关、后台范围） | `PARAM_INVALID` / `PARAM_UNSUPPORTED` 400 | `Tasks.php:40`、`Tasks.php:211-283` |
| 6 | 背景音乐归一化并冻结快照 | `MUSIC_DISABLED`/`MUSIC_REQUIRED`/`MUSIC_UPLOAD_*`/`MUSIC_UNAVAILABLE` | `Tasks.php:43`、`Tasks.php:310-363` |
| 7 | 解析 `quotaSource`（仅 `package` 被采信）与 `switchPackage` | — | `Tasks.php:48-57` |
| 8 | 计算 `request_hash`（含来源/换包）；`member` 且非换包时**额外**算 V1.0 `legacyHash` | — | `Tasks.php:75-78` |
| 9 | 按 `(user_id, idem_key)` 查已有任务 → 比对 hash → 复用或冲突 | `IDEMPOTENCY_CONFLICT` 409 | `Tasks.php:80-83`、`Tasks.php:192-197` |
| 10 | 统计 `queued|running` 任务数，达上限拒绝（**在事务外**，快速失败） | `TOO_MANY_RUNNING` 429 | `Tasks.php:86-90` |
| 11 | 冻结音色/配置快照（只记版本与 id，不记密钥） | — | `Tasks.php:92-115` |
| 12 | **事务内**：插入 `peiyin_task`（`status=queued`）→ `Quota::reserve()` 预占额度 | 见下 | `Tasks.php:117-145` |
| 13 | 唯一索引并发冲突（同键）→ 回读已存在任务并复用 | `IDEMPOTENCY_CONFLICT` 409 | `Tasks.php:146-153` |
| 14 | 返回任务行，控制器再 `toWork()` 组装响应 | — | `Tasks.php:155`、`Generations.php:27` |

`Quota::reserve()`（`Quota.php:77`）在事务内的失败面：`QUOTA_INSUFFICIENT` 409（额度不足）、`QUOTA_SOURCE_INVALID` 400、`PACKAGE_IN_FLIGHT` 409（礼包在途）、`NO_NEXT_PACKAGE` 409、`PACKAGE_UNAVAILABLE` 409、`QUOTA_LEDGER_INCONSISTENT` 500。**任何一项失败都会让整个事务回滚，任务不会残留。**

关键设计点：
- 参数里出现 `params` 对象 → 直接 400，不静默取默认值（`Tasks.php:217-224`）。
- 背景音乐任何一项不可用 → 明确报错，**绝不悄悄降级为无声**（`Tasks.php:41-42`）。
- `request_hash` 纳入消耗来源，防止同键下偷换来源被静默复用（`Tasks.php:59-61`）。
- V1.0 兼容只对「`member` 且非换包」这类唯一可能遗留的请求开放（`Tasks.php:63-78`）。

### 4.2 `POST /v1/checkout`（报价 → 建单 → 拉起支付）

| 步 | 动作 | 证据 |
|---|---|---|
| 1 | 校验 `planId` | `Checkout.php:40-43` |
| 2 | 校验 `Idempotency-Key`（≤64） | `Checkout.php:47-50` |
| 3 | 解析终端（显式声明优先，UA 兜底）与通道 | `Checkout.php:56-57`、`Checkout.php:129-161` |
| 4 | `Orders::create()`：**先**判支付总开关 → 再判终端授权 → 进入 `createOrder()` 事务 | `Orders.php:209-217` |
| 5 | 事务内锁用户行（串行化同用户下单） | `Orders.php:237` |
| 6 | 同 `quote_key` 命中 → 原样返回原单（**包括已关闭/已退款终态**，且**不校验报价**） | `Orders.php:249-257` |
| 7 | 存在未支付单：同套餐且未超 30 分钟则复用；否则关闭旧单（换套餐 / 超时） | `Orders.php:261-272`、`Orders.php:23` |
| 8 | 无报价凭证 → 409；验签失败/过期 → 409 | `Orders.php:276-286` |
| 9 | 以当前条件重算报价，条件摘要前 16 位不符 → `QUOTE_CHANGED` | `Orders.php:288-291` |
| 10 | 插入订单（冻结 `plan_snapshot_json`、支付配置版本、终端、通道），唯一键冲突则回读 | `Orders.php:292-345` |
| 11 | 返回 `toView()`；**支付拉起的细节（payUrl/qrCode）由 `OrderPay::begin()` 负责** | `Orders.php:347-348` |

`quote` 与 `create` 的差别：`quote` **不建单、不加锁、不检查支付开关**（只检查套餐存在/上架），仅负责算价 + 签发凭证（`Orders.php:28-83`）；`create` 才校验支付能力、终端、报价凭证并落库（`Orders.php:199-217`）。

### 4.3 价格与额度的唯一来源（约束 9）

```
peiyin_plan(DB) ──price_fen──┐
                             ├─→ Campaign::price(userId, plan) ─→ {listFen, amountFen, discountFen, discounted, promotionLabel, reason, campaignId}
peiyin_campaign(DB) ─折───┘
                                        │
        ┌───────────────────────────────┼────────────────────────────┐
        ▼                               ▼                            ▼
/v1/config.plans[]              /v1/checkout/quote              HomePage.promo
(Config.php:31)                 (Orders.php:40)                 (HomePage.php:723)
```

折扣换算：`rate = round(discount * 100) / 1000`（`5` 折 → `0.5`），金额只用整数分运算（`Campaign.php:118-121`）。受众 `first_paid` 且 `userId=0` 视为首购（`Campaign.php:isFirstPaid`）。

额度：`SynthSettings::maxChars`（50..20000，默认 2000）同时供 `/config.maxTextLength` 展示与 `Tasks::create` 校验（`Config.php:53` vs `Tasks.php:29-32`）；套餐每期额度取 `characters_per_period`。

### 4.4 邀请：落地归因 → 注册绑定 → 事务后结算

1. 游客打开落地页：`GET /v1/invitations/landing` 只记录归因，**不发奖、不建号**（`Invitations.php:39`、`Invites.php:407-465`）。
2. 注册登录：`Auth::login` 在**建号事务内**调用 `Invites::bindOnRegister()`（`Auth.php:209-219`）。归因必须与建号同事务，否则会出现「建号成功但归因丢失」，且用户已存在后无法补绑。
3. 事务提交后：`Invites::settle()` 结算奖励；失败只记录状态，不影响登录成功（`Auth.php:224-233`）。
4. 礼包发放后进入四态状态机 `pending / active / exhausted / expired`（`InvitePackage.php:54`、`STATE_LABEL`），`/v1/invitations` 与 `/v1/grants` 都按该状态机渲染（`Invites.php:1245-1249`、`Membership.php:415-434`）。

---

## 5. 附录

### 5.1 `Context` 用户结构

`Context` 是**请求级静态容器**，只存当前用户与令牌（`Context.php:11-36`）：

| 方法 | 返回 | 说明 |
|---|---|---|
| `setUser(?array)` / `user()` | `array\|null` | 存/取当前用户 |
| `setToken(string)` / `token()` | `string` | 存/取 Bearer 令牌原文 |
| `userId()` | `int` | `user()['id'] ?? 0` |

**`user()` 返回的是 `user` 表的整行**（`Sessions.php:41-45`），不是精简结构。因此业务代码里可直接拿到 `id`、`mobile`、`status`、`join_time`、`last_login_time` 等全部列。对外输出时**必须**用 `UserView::payload()` 脱敏，控制器里没有任何一处在响应里直接返回 `Context::user()`（已逐个核对：所有返回都经 `UserView::payload()` / `toWork()` / `toView()` 等视图函数）。

### 5.2 中间件逻辑

**`Identity`（`app/v1/middleware/Identity.php:18-28`）**

```php
$header = (string)$request->header('authorization', '');
if ($header !== '' && preg_match('/^Bearer\s+(.+)$/i', $header, $m)) $token = trim($m[1]);
Context::setToken($token);
Context::setUser($token !== '' ? Sessions::resolve($token) : null);
return $next($request);   // 永不阻断
```

- 不阻断是**有意设计**：公开接口自然跳过，受保护接口由 `$this->user()` 抛 401（`Identity.php:12-15`）。
- 因此「是否需登录」完全取决于控制器有没有调用 `$this->user()`，与本表一致。

**`Cors`（`app/v1/middleware/Cors.php`）**：来源白名单 `peiyin.cors_origins`，放行 `GET, POST, OPTIONS` 与 `Content-Type, Authorization, Idempotency-Key`。

**全局注册**：`[Cors::class, Identity::class]`（`app/v1/middleware.php`）。

### 5.3 异常体系与实现偏差清单

`PeiyinException extends \Exception`，`message` 直接透传给用户（`PeiyinException.php:25`），`detail` 只写日志。`Base::run()` 是唯一统一的错误出口（`Base.php:39-53`）。

**已确认的 6 处契约偏差 / 风险点**（前端或联调必须知道）：

| # | 现象 | 影响 | 证据 |
|---|---|---|---|
| 1 | 幂等键上限不一致：下单 `mb_strlen > 64`，生成 `strlen > 80` | 64–80 字符的键在下单被拒、在生成可通过；含多字节字符时两者不等价 | `Checkout.php:48` vs `Tasks.php:18` |
| 2 | `GET /v1/files/:id`、两个音乐试听接口的错误响应**没有 `requestId`** | 统一错误处理中间件若强依赖 `requestId` 会拿到 `undefined` | `Files.php:70-73`、`Music.php:108-121` |
| 3 | `GET\|POST /v1/pay/notify/:channel` 返回纯文本 `success`/`fail` | 任何 JSON 拦截器、全局 loading、统一响应包装都会破坏渠道判定 | `PayNotify.php:18-19`、`PayNotify.php:113-117` |
| 4 | `capabilities.redeem` 在 `/config` 硬编码为 `true`，而兑换接口读 `peiyin.public.capabilities.redeem`（默认 `'1'`，为 `'0'` 才关闭） | 后台把该值配成 `'0'` 时，前端仍显示兑换入口，点了才 503 | `Config.php:75` vs `Redemptions.php:21-23` |
| 5 | `POST /v1/auth/logout` 不要求登录，无 token 也返回 `{ok:true}` | 前端不能靠它判断会话是否有效 | `Auth.php:258-266` |
| 6 | `POST /v1/invitations/bind` 的 `reward` 只有 `{status}`，而 `login` 的 `invite.reward` 是 `{status, ok}` | 同一个奖励对象两种形状，类型定义需分开 | `Invitations.php:118` vs `Auth.php:252` |

### 5.4 「未在源码中找到」的项

| 项 | 原因 |
|---|---|
| `/v1/config.home.positions` 的**具体键名集合** | 由后台 `HomePage::positions()` 动态生成（`HomePage.php:140`），代码里只有「当前可投放位」的过滤逻辑，键名随配置变化，未逐一枚举 |
| `/v1/pay/notify/:channel` 的**渠道原始字段名**（如 `out_trade_no`） | 由 `Payment::verifyNotify()`（`Payment.php:189`）及其驱动解析，`PayNotify` 层只收「标量键值对」，未展开驱动实现 |
| `payment.qrCode` / `payUrl` 的**实际形态** | 由渠道驱动生成，`OrderPay::begin()` 只回传已组装结果；本地源码未包含驱动内部生成规则 |
| `/v1/orders` 的分页 | 源码中不存在分页参数与分页逻辑，固定 `limit 50`（`Orders.php:569`） |
| 各接口的显式限流（除短信外） | 源码中未见除 `SmsAuth` 之外的限流实现 |
