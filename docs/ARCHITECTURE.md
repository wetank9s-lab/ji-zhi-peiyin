# 极致配音 · 技术架构说明

> 适用版本：V5.3（本仓库 `main` 分支）
> 读者：接手二次开发的工程师 / 运维
> 配套文档：`README.md`（总览与快速开始）、`FEATURES.md`（功能清单）、`API-CONTRACT.md`（v1 接口契约）、`DATA-MODEL.md`（数据表）、`DEPLOYMENT.md`（部署）

---

## 1. 系统定位

「极致配音」是一个 **AI 文字转语音（TTS）+ 配乐合成** 的 Web/H5 产品：

- 用户输入文案 → 选择音色 → 调节语速 / 音量 / 音调 → 可选背景音乐 → 生成配音 → 试听 / 下载
- 完整商业闭环：手机号短信登录、免费体验、会员套餐、支付下单、订单管理、兑换码、邀请奖励（双来源、邀请礼包）、作品保存期限
- 运营后台：内容配置（音色 / 标签 / 背景音乐 / 配音示例 / 首页 / 协议 / 品牌客服）、用户权益发放与补偿、支付与订单、短信通道、操作日志、数据回收站等

系统由四个可独立部署的部分组成：

| 部分 | 技术 | 目录 |
|---|---|---|
| 用户端 H5 / 微信小程序 | uni-app + Vue 3 + TypeScript | `frontend/` |
| 用户端 API + 管理后台 API | ThinkPHP 8.1.4（多应用）+ MySQL | `backend/` |
| 运营管理后台（SPA） | BuildAdmin（Vue 3 + Element Plus + Pinia） | `admin/` |
| 同步 worker + 定时任务 | PHP CLI（`think` 命令）+ systemd timer + cron | `backend/app/command/` + `deploy/` |

---

## 2. 系统拓扑

```
                 ┌──────────────────────────────┐
   用户浏览器 ──▶ │  Nginx（TLS 终止）           │
   小程序     ──▶ │  voice.example.com  → H5     │
                 │  py.example.com     → API +  │
                 │                      /console/（后台 SPA）
                 └──────────────┬───────────────┘
                                │ fastcgi（unix socket）
                      ┌─────────▼──────────┐
                      │  PHP-FPM 8.2       │
                      │  ThinkPHP 8 多应用 │
                      │  ├─ v1  用户端 API │
                      │  ├─ admin 后台 API │
                      │  └─ api BuildAdmin │
                      └───┬───────────┬────┘
                          │           │ HTTPS
                  ┌───────▼───┐   ┌───▼───────────────────────────┐
                  │  MySQL    │   │  外部服务（可替换/可关闭）    │
                  │  8.0+/5.7 │   │  · 豆包语音 V3（TTS SSE）     │
                  └───────────┘   │  · 腾讯云 COS（或本地存储）   │
                                  │  · 短信宝（短信验证码）       │
                                  │  · 支付网关（易支付协议）     │
                                  │  · ffmpeg / ffprobe（混音）   │
                                  └───────────────────────────────┘
                          ▲
        ┌─────────────────┴──────────────────┐
        │ peiyin-worker.service（常驻）       │
        │  · 轮询 ba_peiyin_task，调用 TTS     │
        │  · 用 ffmpeg 混音（人声 + 背景音乐）  │
        │  · 落库作品 / 结算或返还额度          │
        │ peiyin-cleanup.timer（30 分钟一次）  │
        │ peiyin-grant-periods.timer（30 分钟）│
        │ cron：peiyin:music-probe（每分钟）    │
        └──────────────────────────────────────┘
```

> 两个域名并非必须：也可单域名部署（`/` 用户端、`/console/` 后台、`/v1` `/admin` `/api` API）。
> 本仓库线上配置采用 **voice（H5）/ py（API + 后台）拆分**，H5 构建时通过 `VITE_API_BASE_URL`
> 指向 API 域，两边在 `backend/config/peiyin.php` 的 `cors_origins` 里登记跨域白名单。

---

## 3. 技术栈与版本

| 层 | 依赖 | 版本 | 备注 |
|---|---|---|---|
| 后端框架 | topthink/framework | 8.1.4 | 多应用模式 |
| ORM | topthink/think-orm | 3.0.33 | |
| 多应用路由 | topthink/think-multi-app | 1.1.1 | 需 `vendor/services.php`（`service:discover` 生成） |
| 限流 | topthink/think-throttle | 2.0.2 | 全局中间件 `\think\middleware\Throttle` |
| 迁移 | topthink/think-migration | 3.1.1 | 39 个迁移文件，含 BuildAdmin 基础表 + 配音业务表 |
| 管理后台基底 | BuildAdmin（`wonderful-code/buildadmin`） | 2.3.x 系列 | `admin/` 前端 + `backend/app/admin` + `app/api` |
| 前端框架 | uni-app（`@dcloudio/uni-*`） | 3.0.0-5020620260917001 | 生产构建 target H5 + `mp-weixin` |
| UI | Vue 3 + TypeScript + SCSS | vue ^3.4.21 / TS ^4.9 | 自研业务组件，非 UI 库 |
| 后台前端 | Vue 3 + Element Plus + Pinia + vue-router(hash) | 见 `admin/package.json` | Vite 构建，base `/console/` |
| 运行时（服务器） | PHP 8.2 + MySQL | 8.2.x / 5.7~8.x | 需 pear 扩展：`bcmath gd intl mbstring pdo_mysql zip pcntl` |
| 音视频 | ffmpeg / ffprobe | ≥ 7.0（含 libmp3lame、amix 等滤镜） | 未安装时「背景音乐」功能自动降级为不可用 |
| 存储 | 本地磁盘 或 腾讯云 COS | `PEIYIN_STORAGE_DISK=local|cos` | 音频对象存储 |
| 短信 | 短信宝（smsbao） | `config/smsbao.php` | 可选，关闭时 `smsLogin=false`，登录不可用（仅 dev 会话） |

**服务器基线（线上实测）**：OpenCloudOS 9.6 x86_64 · nginx 1.29 · PHP 8.2.37（remi）· MySQL 8.4 ·
Let's Encrypt（certbot）。

---

## 4. 后端架构（`backend/`）

### 4.1 目录

```
backend/
├─ app/
│  ├─ v1/                  用户端 API（/v1/*）
│  │  ├─ controller/       15 个控制器（见 API-CONTRACT.md）
│  │  ├─ middleware/       Cors.php、Identity.php
│  │  └─ route/route.php   31 条路由
│  ├─ admin/               管理后台 API（/admin/*），BuildAdmin 基底 + 24 个配音业务控制器
│  │  ├─ controller/peiyin/  业务后台接口（Voice / VoiceTag / BgMusic / Sample / Plan /
│  │  │                      Trial / Campaign / Invite / Redeem / Orders / PaySetting /
│  │  │                      Grant / HomeSet / Brand / Legal / WorksNotice / SynthAccount /
│  │  │                      SynthSetting / GenerationRecord / Workbench / Devtools …）
│  │  └─ library/          Auth / Token 驱动等 BuildAdmin 基础设施
│  ├─ api/                 BuildAdmin 自带「前台会员」API（本项目未启用，留存）
│  ├─ common/              业务核心（跨应用共享）
│  │  ├─ service/peiyin/   ★ 44 个业务服务（见 §4.3）约 1.9 万行
│  │  ├─ middleware/       AllowCrossDomain 等
│  │  ├─ library/          Token 驱动、随机数等
│  │  └─ controller/       Api 基类等
│  └─ command/             17 个 CLI 命令（worker / cleanup / grant-periods / doctor …）
├─ config/                 16 个配置文件（peiyin.php 是业务配置核心）
├─ database/migrations/    39 个迁移（BuildAdmin 基础表 + peiyin 业务表）
├─ extend/                 （空）
├─ public/                 唯一 Web 根：index.php、router.php
├─ composer.json / .lock
├─ think                   CLI 入口（需可执行权限）
└─ .env.example            环境变量模板
```

### 4.2 请求链路

1. **Nginx**：`location ^~ /v1/`、`location ~ ^/(admin|api)(/|$)`、`location = /index.php`
   统一 `fastcgi_pass` 到 PHP-FPM，并将 `PATH_INFO=$uri`、`SCRIPT_FILENAME=$document_root/index.php`。
   `/assets/` `/static/` `/storage/` 走静态直读；`/.env`、`/runtime/`、`/vendor/`、`/install/`
   `composer.*`、`*.php`（除 index.php）一律拒绝/404。
2. **ThinkPHP 多应用**：按 URL 首段定位应用（`v1` / `admin` / `api`）。默认应用 `api`。
   - `/v1/*` → 应用 `v1`（用户端）
   - `/admin/*` → 应用 `admin`（管理后台）
   - `/api/*` → 应用 `api`（BuildAdmin 预留）
3. **中间件**：
   - 全局：`think\middleware\Throttle`（`config/throttle.php`，默认放行、含 CORS 头）
   - `v1` 应用：`Cors` → `Identity`
     - **Cors**：仅允许 `config/peiyin.php` 的 `cors_origins` 白名单（精确匹配 `Origin`），
       OPTIONS 预检直接 204；不使用通配符。
     - **Identity**：解析 `Authorization: Bearer <token>`，把用户放进 `Context`（不强制）；
       各控制器按需调用 `$this->user()` 要求登录。
   - `admin` 应用：BuildAdmin Auth（`batoken` 请求头）— 详见 §6。
4. **控制器基类** `app/v1/controller/Base.php`：
   - 成功：`{"code":"OK","data":...}`
   - 业务失败：`{"code":"BIZ_CODE","message":"中文提示","requestId":"req_..."}`，HTTP 状态码来自
     `PeiyinException::status`（缺省 400）
   - 未捕获异常：`{"code":"SYSTEM_ERROR","message":"服务异常，请稍后重试","requestId":...}` HTTP 500
   - 例外：`/v1/files/:id`、`/v1/music/preview`、`/v1/music/upload-preview` 成功返回二进制流；
     `/v1/pay/notify/:channel` 返回纯文本 `success`/`fail`（详见 `API-CONTRACT.md` §1.1）。

### 4.3 服务层（`app/common/service/peiyin/`）

按职责分组（文件名即类名，均为 `app\common\service\peiyin\*`）：

| 域 | 服务 |
|---|---|
| 会员 / 额度 | `Membership`（权益汇总）、`Quota`（预占/结算/返还）、`Periods`（周期计算）、`Grants`（发放/补偿台账） |
| 合成 | `Tasks`（任务状态机）、`Tts`（豆包 TTS 调用）、`Mixer`（ffmpeg 混音）、`AudioProbe`（ffmpeg 能力探测）、`SynthAccounts`（合成账号池）、`SynthSettings`、`Works`（作品）、`WorksNotice` |
| 背景音乐 | `BgMusic`（配置/曲库/上传校验）、`AudioProbe` |
| 音色 | `Voices`、`VoiceTags`、`TagStyle`、`Samples`（配音示例） |
| 认证 | `Sessions`（用户端会话）、`SmsAuth`（验证码）、`Smsbao`（短信宝通道）、`Context`（当前请求用户） |
| 支付 | `Orders`、`Checkout`（建单/报价）、`Payment`（支付物料）、`OrderPay`、`PayConfig`、`EpaySignature`（易支付签名）、`PayNotify` 控制器 |
| 邀请 | `InviteActivity`（总开关）、`Invites`（规则/归因/结算）、`InviteAdmin`、`InvitePackage`（礼包状态机）、`InviteRules` |
| 兑换码 | `Redeem` |
| 运营 | `HomePage`（首页配置/广告位）、`Brand`、`Legal`（协议版本）、`Campaign`（会员活动）、`UserView`、`Workbench`（后台工作台统计） |
| 存储 | `Storage`（本地/COS 抽象与签名 URL）、`BuildInfo` |
| 基础 | `PeiyinException`（业务异常） |

### 4.4 会员与额度模型（最核心的领域逻辑）

**四张表**：`ba_peiyin_subscription`（正式订阅）· `ba_peiyin_grant`（额度批次）·
`ba_peiyin_ledger`（额度流水）· `ba_peiyin_plan`（套餐定义）。

- **身份**（`Membership::summary`）：
  `active` 订阅 covering 当前时刻 → `paid`；否则存在有效 trial 批次 → `trial`；否则 `none`。
- **额度批次** `ba_peiyin_grant` 字段：`characters` 总额度、`used` 已用、`reserved` 预占中；
  来源 `source`：`plan`（会员周期额度）/ `trial`（注册体验）/ `invite`（邀请礼包）/
  `redeem`（兑换）/ `admin`（人工补偿）。
- **可用字符** = `characters - used - reserved`（仅统计未过期、已生效且状态 `active` 的批次）。
  正式会员的周期额度只认「与当前订阅关联（`subscription_id` 匹配）」的 `plan` 批次。
- **预占（生成提交时）** `Quota::reserve()`：
  - 事务内按来源筛选可消耗批次（`member` = 会员周期 + 补偿；`package` = 当前邀请礼包），
    按到期时间优先 → `id` 升序 `SELECT ... FOR UPDATE` 锁行；
  - 逐批 `reserved += take`，写 `ledger(type=reserve)`；
  - 额度不足抛 `QUOTA_INSUFFICIENT`（409），事务回滚。
- **结算 / 返还** `Quota::settle($taskId)` / `Quota::refund($taskId)`（同一实现 `finalize()`）：
  - 对涉及的所有 `grant` 行按 `id` 升序 `FOR UPDATE` 加锁，再**重新读取**台账；
  - 同一任务、同一批次只允许一个终态（`settle` 或 `refund`），已存在则幂等跳过；
  - 结算：`reserved -= chars; used += chars`；返还：`reserved -= chars`；
  - 数据库兜底唯一索引：`uk_task_type_grant(task_id, type, grant_id)`。
  - 并发说明：依赖 MySQL `REPEATABLE-READ`；`FOR UPDATE` 为当前读。详细并发实测见
    `docs/ARCHITECTURE-NOTES.md`（如保留）或代码注释；**二次开发改动此逻辑务必重跑并发回归**。
- **字符计数**：`mb_strlen($text, 'UTF-8')` / 前端 `Array.from(text).length`
  （Unicode 码点，emoji 记 1）；空格、标点、换行均计入。
- **保存期**：作品成功生成后保留 `public.retentionDays`（默认 30 天），过期后不可下载；
  额度不受保存期影响。

### 4.5 合成任务状态机（`Tasks` / `peiyin:worker`）

```
提交（POST /v1/generations）
   └─ 事务：Quota::reserve → 建 task(status=queued) → 返回 task/work 对象
worker 轮询（peiyin:worker 常驻）
   ├─ queued → running（原子抢锁，仅一个 worker 处理）
   ├─ 调 TTS（豆包 V3 SSE）→ 得到音频
   ├─ 若有背景音乐：Mixer 用 ffmpeg 混音（amix/volume/loudnorm/...）+ 上传存储
   ├─ 成功：写 ba_peiyin_work(status=ready) → task=succeeded → Quota::settle
   └─ 失败：task=failed + error_message → Quota::refund
异常中断：cleanup 把超时 running/queued 任务标记 failed/uncertain 并返还额度
```

- 任务表 `ba_peiyin_task`：`text` `characters` `voice_id` `voice_name` `params_json`
  `music_source/music_snapshot` `status` `error_code/error_message` `work_id`
  `provider/provider_request_id/usage_characters` 等。
- 作品表 `ba_peiyin_work`：`task_id` `user_id` `title` `text` `storage_key` `disk`
  `size` `mime` `duration_ms` `music_name` `music_volume` `expires_at` 等。
- 幂等：`POST /v1/generations` 必须带 `Idempotency-Key`，同 key 同 payload 返回同一结果
  （`ba_peiyin_idem` 相关字段）。

### 4.6 支付（`Orders` / `Checkout` / `Payment` / `PayConfig`）

- 支付协议：**易支付（EPay）兼容**（`EpaySignature`，MD5/RSA 签名，`pid/secret` 由后台配置）。
  `PayConfig` 保存网关地址 / pid / 密钥（密文，`PEIYIN_CRED_KEY` 解密） / 通道开关 / 终端开关 /
  购买总开关 / notifyUrl / returnBase。
- 通道：`alipay`（支付宝）、`wxpay`（微信支付）；终端：`pc`、`mobileOutsideWechat`、
  `mobileInsideWechat`（小程序 `mpWeixin` 强制关闭）。
- 下单流程：`POST /v1/checkout/quote`（报价、首购优惠）→ `POST /v1/checkout`
  （`Idempotency-Key`）建 `ba_peiyin_order(status=pending)` → 收银台 `POST /v1/orders/:no/pay`
  取支付材料（二维码/跳转链接）→ 用户支付 → 网关回调 `GET|POST /v1/pay/notify/:channel`
  （验签 → 置 `paid` → 开通订阅/发放额度，幂等）→ 前端 `POST /v1/orders/:no/query` 主动查单。
- 订单状态：`pending → paid` 或 `pending → closed`（超时/取消）；支持退款状态字段
  （`refunding/refunded`，以代码为准）。`pay_status` 独立记录支付态。
- 对账：CLI `php think peiyin:pay-reconcile` 协助核对未决订单。

### 4.7 邀请奖励（`Invites` / `InviteActivity` / `InvitePackage`）

- **总开关** `ba_peiyin_invite_activity`（单行 `id=1`，状态 `open/closed/paused`，变更写审计）。
  `closed/paused` 时停止接受新的归因，但已建立的合法归因继续结算。
- **配置版本** `ba_peiyin_invite_config`（版本号单调递增，含时间窗 `starts_at/ends_at`、
  奖励天数/字符数、每日/每月上限、礼包保留期 `package_keep_days`、归因 TTL `attr_ttl_days`、
  标题/副标题/分享文案/封面、邀请人额外奖励等）。
- **邀请码** 每用户唯一（`ba_peiyin_invite_code`），落地页 `GET /v1/invitations/landing`
  记录访问归因（`ba_peiyin_invite_attr`），登录后绑定；注册后按规则发放礼包/奖励。
- **礼包** `ba_peiyin_invite_package` / `ba_peiyin_invite_reward`：礼包有状态机
  （待启用 → 使用中 → 用尽/过期/放弃），支持「换包」（用户主动放弃当前礼包改用下一份，
  同一事务内完成，新礼包预占失败整体回滚）；同一任务只消耗一份礼包，不跨礼包混扣。
- 详细字段见 `DATA-MODEL.md`。

### 4.8 其他

- **兑换码**：后台批量生成 `ba_peiyin_redeem_batch` / `ba_peiyin_redeem_code`，
  用户 `POST /v1/redemptions` 兑换 → 写 `ba_peiyin_redeem_record` + 发放 `grant`。
- **短信**：`SmsAuth` 生成/校验验证码（`ba_peiyin_sms_code`），`Smsbao` 走短信宝 HTTP API；
  `config/smsbao.php` 保存真实凭据（**不入库**，示例 `config/smsbao.php.example`）；
  发送记录落 `ba_peiyin_sms_log` 等。`PEIYIN_SMS_ENABLED=false` 时 `/v1/auth/sms` 不可用。
- **内容配置**：首页广告位/文案/示例（`HomePage`、`ba_peiyin_setting` 键值表）、协议版本
  （`ba_peiyin_legal_doc`，`Legal`）、作品保存提示（`WorksNotice`）、品牌与客服（`Brand`）。
  `/v1/config` 合并返回前端 `PublicConfig`。
- **管理后台（BuildAdmin）**：RBAC 菜单/按钮权限（`ba_admin_rule` / `ba_admin_group`）、
  操作日志（`ba_admin_log`）、数据回收站/敏感字段脱敏（BuildAdmin 内置）。
  菜单同步命令 `php think peiyin:menu-sync`；`php think peiyin:doctor` 做部署自检。

---

## 5. CLI 命令清单（`backend/app/command/`）

| 命令 | 用途 |
|---|---|
| `peiyin:worker` | 合成 worker 常驻进程（消费任务队列） |
| `peiyin:cleanup [--queued-minutes=30] [--stale-minutes=15]` | 清理过期作品、超时任务、卡单返还 |
| `peiyin:grant-periods` | 会员周期额度发放（30 分钟一次） |
| `peiyin:music-probe` | 背景音乐试听探测（cron 每分钟） |
| `peiyin:music-capability [--refresh]` | ffmpeg/ffprobe 能力探测并写缓存 |
| `peiyin:queue-status` | 查看队列/任务概览 |
| `peiyin:pay-reconcile` | 支付订单对账 |
| `peiyin:build-info` | 写入 `runtime/build.json`（版本号自检） |
| `peiyin:doctor` | 环境/配置体检（缺项给出可执行提示） |
| `peiyin:cos-check` | COS 存储连通性检查 |
| `peiyin:dev-session` | 本机开发会话（生产拒绝） |
| `peiyin:admin-grant` | 命令行发放/补偿额度 |
| `peiyin:redeem-batch` | 命令行生成兑换码批次 |
| `peiyin:sms-test` | 测试短信发送 |
| `peiyin:synth-migrate` / `peiyin:voice-tag-migrate` | 数据迁移脚本（合成配置/音色标签） |
| `peiyin:menu-sync` | 同步后台菜单规则 |

---

## 6. 鉴权与安全

| 端 | 机制 |
|---|---|
| 用户端 | 登录（手机号 + 图形验证码 + 短信验证码）→ 生成随机 64 位 hex token，仅把 `sha256(token)` 存 `ba_peiyin_session.token_hash`；请求带 `Authorization: Bearer <token>`；服务端按哈希查会话 + 过期时间 + `revoked_at`；每次请求再查用户 `status=enable`。 |
| 管理后台 | BuildAdmin：`POST /admin/index/login`（ClickCaptcha 点击验证码）→ 返回 token；前端存 `localStorage['adminInfo']`（pinia persist），axios 自动带 `batoken` 头；服务端 `ba_token` 表存 HMAC 加密后的 token（`config/buildadmin.php` 的 `token.key/algo`），支持 refresh_token / 过期 / 单用户多端清理。 |
| 跨域 | `config/peiyin.php` `cors_origins` 白名单；生产把 H5 域名与 API 域名都加入。 |
| 敏感配置 | `.env`（不入库）保存豆包/COS/短信/加密主密钥；`config/smsbao.php`、`config/sms.php` 不入库；支付密钥在 DB 中加密存储（`PEIYIN_CRED_KEY`，AES）。 |
| 传输 | 生产强制 HTTPS；前端 `api.ts` 的 `isAllowedEndpoint()` 在非 DEV 构建只放行 `https://`。 |
| 其它 | Nginx 拒绝 `.env/runtime/vendor/install/composer*/*.php`；限流 `think-throttle`；上传做真实格式/大小/时长校验（`BgMusic` 等）。 |

---

## 7. 前端架构（`frontend/`，uni-app + Vue 3 + TS）

```
frontend/
├─ src/
│  ├─ main.ts / App.vue
│  ├─ pages.json / manifest.json
│  ├─ pages/          12 个页面（见 FEATURES.md）
│  ├─ components/     VoiceTagPill、SoundParamIcon、BoxIcon、PageState
│  ├─ services/       api.ts（API 客户端/双实现）、platform.ts、session.ts、
│  │                  config.ts、mock.ts、activeTask.ts、errors.ts
│  ├─ state/store.ts  轻量全局 reactive store（配置/用户/音色/当前编辑态）
│  ├─ domain/         types.ts（全部 TS 类型）、rules.mjs（字符计数/价格格式化等纯函数）
│  ├─ styles/ theme.scss、static/ 图标与图片
├─ tests/             node --test 单测（api/mock/preview/rules）
├─ package.json / vite.config.ts / tsconfig.json
├─ index.html
└─ .env.example       VITE_API_MODE=mock|live、VITE_API_BASE_URL=…
```

- **运行模式**：`VITE_API_MODE=live` 走真实 API；`mock` 时用 `services/mock.ts` 的本地假数据
  （用于 UI 预览，不依赖后端）。生产 `.env.production` 需要 `VITE_API_MODE=live` +
  `VITE_API_BASE_URL=https://<你的 API 域名>`（构建期内联进产物）。
- **请求层** `services/api.ts`：uni.request 封装，自动带 `Authorization` 与 `Idempotency-Key`，
  401 清 token 并跳登录，统一错误 `ApiError`；`isAllowedEndpoint()` 限制生产只允许 HTTPS。
- **路由**：`manifest.json` → `h5.router.mode = history`、`base = /`。Nginx 只对 `/pages/` 前缀
  做 `index.html` 兜底，其它未知路径 404（不吞错误）。
- **适配**：一套代码同时构建 H5 与微信小程序（`build:mp-weixin`）；PC/H5 自适应（`pages/index/index.vue`
  含桌面侧栏 + 移动底部 tab 两套布局）。
- **已知技术债**：`pages/index/index.vue` 约 3600 行，为全站核心（占前端代码近一半），
  建议二次开发时按「编辑器 / 音色选择 / 示例弹层 / 音乐弹层 / 游客首页」拆分组件。

---

## 8. 管理后台前端（`admin/`，BuildAdmin）

- 技术：Vue 3 + Element Plus + Pinia（持久化）+ vue-router（**hash 模式**）+ Vite；
  构建 `base=/console/`，部署到 `backend/public/console/`（或不构建，直接使用构建产物）。
- 入口路由：`/console/#/admin/...`；页面组件位于 `admin/src/views/backend/...`。
- 业务页面（`src/views/backend/peiyin/`，23 个目录）：
  `bgMusic brand campaign console content devtools generationRecord homeSet invite orders
   paySetting sample settings sms synthAccount synthSetting userGrant voice voiceTag worksNotice`
- 网络层：`src/utils/axios.ts` 自动附加 `batoken`；401 时尝试 refresh_token。
- 菜单与权限：由 `ba_admin_rule` 表驱动（`php think peiyin:menu-sync` 可重新同步），
  `admin/src/router` 静态路由 + 动态菜单渲染。
- 二次开发建议：新增后台页面 → 在 `views/backend/peiyin/` 建页面 + 后端控制器
  （`app/admin/controller/peiyin/*`）+ 菜单规则；复用 `useTable`/`baTable` 等 BuildAdmin 封装。

---

## 9. 存储与文件

- 抽象层 `app/common/service/peiyin/Storage.php`：`PEIYIN_STORAGE_DISK=local|cos`。
  - `local`：文件写 `backend/public/storage/`，通过 `GET /v1/files/:id?sig=...&exp=...` 短时签名下载；
  - `cos`：上传到腾讯云 COS，返回带签名的临时 URL。
- 上传入口：`POST /v1/music/upload`（用户背景音乐，multipart）；管理后台上传（音色封面、
  示例、首页素材、背景音乐等）走 BuildAdmin 附件/自定义上传。
- 对象键规律：`works/{Ymd}/{userId}/{taskId}_{rand}.mp3`；音色封面/静态素材在
  `public/storage/default/...`、`v52/`、`v53/` 等目录。

---

## 10. 配置一览

| 文件 | 说明 |
|---|---|
| `backend/.env`（不入库，`.env.example` 为模板） | 应用调试、语音/TTS、存储、COS、短信开关、加密主密钥、开发开关、数据库 |
| `backend/config/peiyin.php` | 业务公开配置：CORS 白名单、构建信息、PublicConfig 默认值（会员计划、试用、试用文本、音色默认列表等）、TTS/Doubao/LAS、存储参数（URL TTL 等） |
| `backend/config/buildadmin.php` | BuildAdmin：token（table/key/algo/过期）、登录验证码开关、上传等 |
| `backend/config/database.php` | ThinkPHP 数据库连接（读 `.env` 的 `[DATABASE]` 段） |
| `backend/config/smsbao.php`（不入库） | 短信宝通道真实凭据；模板见 `smsbao.php.example` |
| `backend/config/sms.php`（不入库） | BuildAdmin 短信网关配置（本项目主要用短信宝） |
| `frontend/.env.production`（不入库，需自行创建） | `VITE_API_MODE=live`、`VITE_API_BASE_URL=https://py.example.com` |
| `admin/.env`（可选） | BuildAdmin 前端开发时 API 代理配置（见 `admin/vite.config.ts`） |

> `config/peiyin.php` 的 `public.*` 只是**默认值**；后台「首页设置/套餐/体验设置/协议」等
> 会把运行期配置写入数据库并覆盖展示（以 `/v1/config` 实际返回为准）。

---

## 11. 部署与运维要点（摘要，详版见 `DEPLOYMENT.md`）

- **Nginx**：`deploy/nginx.conf.example`（双域名/单域名均可）。
- **PHP-FPM**：`memory_limit=128M`、`upload_max_filesize/post_max_size=50M`、`max_execution_time=0`、
  `date.timezone=PRC`；php-fpm 池用户与 `www` 一致；socket 路径与 Nginx `fastcgi_pass` 对齐。
  ⚠️ systemd 单元（php-fpm 与 nginx）若加 `PrivateTmp=yes`，`/tmp` 下的 unix socket 互不可见，
  需 `PrivateTmp=false`（详见 `DEPLOYMENT.md` 排障）。
- **MySQL**：`deploy/mysql.cnf.example`（`sql_mode=STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION`、
  `REPEATABLE-READ`、`innodb_lock_wait_timeout=50`、`utf8mb4/utf8mb4_unicode_ci`）。
- **PHP 扩展**：`bcmath gd intl mbstring pdo_mysql zip pcntl opcache`（以及 `curl fileinfo sodium` 等）。
- **ffmpeg**：系统安装并在 `PATH`；否则背景音乐不可用；改完执行
  `php think peiyin:music-capability --refresh`。
- **常驻进程**：`deploy/systemd/peiyin-worker.service`；定时器 `peiyin-cleanup.timer`、
  `peiyin-grant-periods.timer`；crontab 加 `peiyin:music-probe` 每分钟。
- **首次部署**：`composer install --no-dev` → 配置 `.env` → 导入数据库/迁移 → 构建前端 →
  部署静态资源 → `php think peiyin:doctor` 自检 → `peiyin:menu-sync` → 启动 worker。
- **升级**：`git pull` → `composer install`（如锁文件变化）→ `php think migrate:run`（如有迁移）
  → 重建前端资源 → 重启 php-fpm / worker。

---

## 12. 已知限制与二次开发注意事项

1. **额度并发**：`Quota::finalize()` 依赖 `FOR UPDATE` 行锁 + 重新读取台账 + 唯一索引兜底。
   在 REPEATABLE-READ 下，若把「查台账」改成普通快照读（不加锁）或在事务外判断，会出现并发误判；
   改动前请阅读 `Quota.php` 顶部大段注释，并保留 `uk_task_type_grant` 唯一索引。
2. **任务终态自洽**：`settle`/`refund` 只允许其一；`cleanup` 对 `uncertain` 状态需人工确认。
3. **微信小程序**：`mpWeixin` 支付终端被硬编码关闭（`PayConfig::TERMINAL_FORCED_OFF`），
   小程序目前仅作为内容/登录端；如需开通请同步调整支付配置校验与产品文案。
4. **短信依赖**：默认 `PEIYIN_SMS_ENABLED` 开关 + 短信宝凭据；未配置时只能开发会话登录。
5. **单 worker**：`peiyin:worker` 单实例轮询（`pm=1` 语义）；多实例需确认任务抢占 SQL 是否安全。
6. **构建产物与源码**：`backend/public/assets`（H5）、`backend/public/console`（后台）、
   `frontend/` 的 `dist*`、`admin/` 的 `dist` 均不入库，部署时现场构建或使用发布产物。
7. **`vendor/services.php`**：多应用依赖 `composer install` 的 `post-autoload-dump`
   执行 `php think service:discover`；若手动部署缺此文件，多应用路由会全部「控制器不存在」。
8. **目录权限**：`backend/runtime` 需 www 可写（缓存/日志/能力缓存文件）；`public/storage` 需可写（local 模式）。
