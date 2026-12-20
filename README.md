# 极致配音（Peiyin Box）V5.3

> AI 文字转语音 + 背景音乐合成 的 Web/H5 + 微信小程序产品（可二次开发交付包）
> 技术栈：**uni-app + Vue 3 + TypeScript**（用户端）· **ThinkPHP 8 + MySQL**（API）· **BuildAdmin / Element Plus**（管理后台）

[![tech](https://img.shields.io/badge/uni--app-H5%20%2F%20mp--weixin-42b883)](#)
[![tech](https://img.shields.io/badge/ThinkPHP-8.1.4-8892bf)](#)
[![tech](https://img.shields.io/badge/Vue-3%20%2B%20TS-42b883)](#)
[![tech](https://img.shields.io/badge/Admin-BuildAdmin%202.3-409eff)](#)

---

## ✨ 项目简介

「极致配音」是一个面向个人创作者 / 自媒体 / 商家的 **在线 AI 配音工具**：

- 输入文案 → 选择音色 → 调节语速 / 音量 / 音调 → 可选背景音乐 → 一键生成 MP3 → 试听 / 下载
- 完整的商业化能力：手机号短信登录、新用户试用、会员套餐、支付下单（支付宝 / 微信）、
  订单记录、兑换码、邀请奖励（邀请礼包 / 换包 / 风控审核）、作品保存期
- 运营后台：内容配置（音色 / 标签 / 背景音乐 / 配音示例 / 首页 / 协议 / 品牌客服）、
  用户权益发放与补偿、支付与订单管理、短信管理、工作台数据看板、操作日志、数据回收站

> 这是一个**交接给第三方继续开发**的完整代码仓库：源码 + 架构/功能/接口/数据/部署文档 +
> 全界面高清截图。

---

## 📸 界面截图（节选，完整见 [`docs/SCREENSHOTS.md`](docs/SCREENSHOTS.md)）

| 用户端 · 首页工作台（桌面） | 用户端 · 音色库（桌面） | 用户端 · 会员中心（桌面） |
|---|---|---|
| ![home](screenshots/h5-desktop/02-home-logged-in.png) | ![voices](screenshots/h5-desktop/03-voices-library.png) | ![member](screenshots/h5-desktop/08-member.png) |
| **用户端 · 首页（移动）** | **用户端 · 邀请中心（移动）** | **用户端 · 登录（移动）** |
| ![home-m](screenshots/h5-mobile/02-home-logged-in.png) | ![invite](screenshots/h5-mobile/09-invite-center.png) | ![login](screenshots/h5-mobile/07-login.png) |
| **管理后台 · 工作台** | **管理后台 · 音色管理** | **管理后台 · 首页设置** |
| ![workbench](screenshots/admin/02-workbench.png) | ![voice](screenshots/admin/12-voice.png) | ![home-set](screenshots/admin/19-home-set.png) |

> 全部截图来自真实运行环境（演示账号 / 演示数据），共 **81 张**：
> H5 桌面端 20 张（2880 宽）· H5 移动端 17 张（1170 宽）· 管理后台 44 张（2400 宽）。
> 手机号 / IP 等已做掩码或模糊脱敏。

---

## 📦 仓库结构

```
.
├─ README.md                 本文件（总览 / 快速开始 / 交付说明）
├─ docs/
│  ├─ ARCHITECTURE.md        技术架构（系统拓扑、请求链路、鉴权、核心领域逻辑、模块划分、已知限制）
│  ├─ FEATURES.md            功能介绍（用户端 12 页 + 后台 44 页 + 业务规则 + 流程图）
│  ├─ API-CONTRACT.md        v1 用户端接口契约（31 条路由、请求/响应、错误码、鉴权）
│  ├─ DATA-MODEL.md          数据模型（62 张表、关键字段、索引约束、关系）
│  ├─ DEPLOYMENT.md          部署指南（环境/构建/迁移/worker/Nginx/HTTPS/排查/升级）
│  └─ SCREENSHOTS.md         81 张界面截图索引（含分辨率与页面说明）
├─ frontend/                 用户端 uni-app 源码（Vue3 + TS，H5 / 微信小程序）
│  ├─ src/                   12 个页面 + services / state / domain / components / styles
│  ├─ tests/                 纯函数/接口 mock 单测（node --test）
│  ├─ package.json / vite.config.ts / tsconfig.json / index.html
│  └─ .env.example / .env.production.example
├─ admin/                    管理后台前端源码（BuildAdmin 2.3，Vue3 + Element Plus）
│  ├─ src/                   页面组件（views/backend/peiyin/*）、stores、api、router、lang…
│  ├─ types/ / public/ / scripts/
│  ├─ package.json / vite.config.ts / tsconfig.json
│  └─ .env.production.example
├─ backend/                  后端（ThinkPHP 8.1 多应用）
│  ├─ app/v1/                用户端 API（控制器 / 中间件 / 路由）
│  ├─ app/admin/             管理后台 API（BuildAdmin + 24 个配音业务控制器）
│  ├─ app/common/service/    业务核心服务（peiyin/*：额度、任务、TTS、支付、邀请、音色…）
│  ├─ app/command/           17 个 CLI 命令（worker / cleanup / doctor / …）
│  ├─ database/migrations/   39 个迁移（基础表 + 业务表）
│  ├─ config/                peiyin.php 等（短信真实凭据文件不入库，只保留 example）
│  ├─ .env.example
│  └─ composer.json / composer.lock / think
├─ deploy/
│  ├─ nginx.conf.example     双域名 / 单域名 Nginx 示例（API、后台、H5、安全规则）
│  ├─ mysql.cnf.example      MySQL 关键参数（sql_mode / 隔离级别 / 锁超时）
│  └─ systemd/               worker、cleanup、grant-periods 的 systemd 单元示例
└─ screenshots/              h5-desktop/（20）· h5-mobile/（17）· admin/（44）
```

**代码规模**：后端 `app/` 280 个 PHP 文件 / 约 3.96 万行（其中用户端 API 19 文件 1652 行、
业务服务 69 文件 1.87 万行、后台 142 文件 1.35 万行）；用户端 `frontend/src` 132 文件 / 1.12 万行；
后台 `admin/src` 345 文件 / 4.67 万行；数据库迁移 39 个文件 / 4544 行。

---

## 🏗 技术架构（速览，详情见 [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md)）

```
 用户浏览器 / 小程序
        │
        ▼
 Nginx（TLS）
   ├─ voice.example.com  → 用户端 H5 静态资源（public/）
   └─ py.example.com     → /v1/* 用户端 API · /admin/* /api/* 后台 API · /console/ 管理后台 SPA
        │ fastcgi
        ▼
 PHP-FPM 8.2 + ThinkPHP 8（多应用：v1 / admin / api）
   ├─ 中间件：Throttle → (v1: Cors → Identity)
   ├─ 业务服务层 app/common/service/peiyin/*（额度/任务/合成/支付/邀请/音色/内容）
   └─ MySQL（会员、额度批次、流水、任务、作品、订单、支付、邀请、兑换、短信、协议…）
        ▲
        │
 peiyin-worker（常驻，消费生成任务）· cleanup / grant-periods（定时）· music-probe（cron）
        │
 外部依赖：豆包语音 V3 SSE · 腾讯云 COS / 本地存储 · 短信宝 · 支付网关（易支付协议）· ffmpeg
```

**核心设计要点**：

- **额度模型**：`grant`（批次） + `ledger`（流水 `reserve / settle / refund / abandon`），
  提交预占、成功结算、失败返还；`quota` 行锁（`SELECT ... FOR UPDATE`）+ 关系数据库唯一索引
  `uk_task_type_grant(task_id,type,grant_id)` 双层保证并发安全。
- **任务状态机**：`queued → running → succeeded / failed / uncertain`；worker 原子抢任务。
- **鉴权**：用户端 `Authorization: Bearer <token>`（服务端只存 `sha256(token)`）；
  管理后台 `batoken`（BuildAdmin，token 服务端 HMAC 存储）。
- **支付**：易支付协议（`EpaySignature`），支付配置版本化存储（密钥 AES 加密，`PEIYIN_CRED_KEY`）。
- **邀请**：总开关（`open/closed/paused`）+ 配置版本（不可变）+ 归因/绑定 + 礼包状态机 + 风控审核。
- **CORS**：`config/peiyin.php` 精确白名单（H5 与 API 分域部署时需登记两个域名）。

---

## 🚀 快速开始（本地开发）

**前置条件**：PHP 8.2（含扩展 `bcmath gd intl mbstring pdo_mysql zip pcntl`）· MySQL 5.7+/8.x ·
Node 18+ · Composer 2 ·（可选）ffmpeg。

```bash
# 1) 后端
cd backend
composer install                              # 生成 vendor 与 vendor/services.php（多应用必需）
cp .env.example .env && vim .env              # 填数据库、豆包语音、CRED_KEY、存储等
cp config/smsbao.php.example config/smsbao.php  # 需要短信登录时再填
php think migrate:run                         # 建表（39 个迁移）
php think peiyin:doctor                       # 环境自检
php think peiyin:menu-sync                    # 同步后台菜单
sudo -u www php think peiyin:worker           # 另开终端：启动合成 worker（开发时可用当前用户跑）

# 2) 用户端 H5
cd ../frontend
npm install
npm run dev:h5                                # 开发（前端口 .env.example 默认 mock 模式，可不依赖后端）
#   要连本地后端：复制 .env.production.example 为 .env.development 并设
#   VITE_API_MODE=live、VITE_API_BASE_URL=http://127.0.0.1:<后端端口>
npm run build:h5                              # 生产构建

# 3) 管理后台
cd ../admin
npm install
cp .env.production.example .env.production    # VITE_BASE_PATH=/console/ 等
npm run dev                                   # 或 npm run build 后部署到 backend/public/console
```

> 更完整的部署步骤（Nginx / HTTPS / systemd / 验收 / 排障）见 [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md)。

---

## 🔐 脱敏与安全说明

本仓库在发布前做了脱敏处理，**不包含**任何生产密钥 / 真实业务数据：

| 项目 | 处理方式 |
|---|---|
| `.env`（豆包 API Key、COS 密钥、`PEIYIN_CRED_KEY`、数据库密码） | 全部未入库；仅提供占位模板 `.env.example` |
| `backend/config/smsbao.php`、`backend/config/sms.php`（真实短信凭据） | 已删除 / 未入库；仅保留 `*.example`（空凭据） |
| 短信签名（真实企业签名） | 代码 / 示例 / 后台占位文案中的真实签名已替换为「示例签名」 |
| 支付网关默认地址 | 生产网关地址已替换为 `https://pay.example.com` 占位 |
| 数据库数据（用户、订单、任务等） | **未入库**；仓库不含任何 `*.sql` 数据备份 |
| 服务器 IP / 账号 / 密码 / 域名 | 文档与配置示例统一用 `example.com` 占位，无真实服务器信息 |
| 截图中的个人信息 | 手机号列按产品自身掩码（`138****8000`）；后台用户管理页完整手机号已模糊处理；操作日志 IP 列已模糊 |

**二次开发安全提醒**：
1. `.env` 与 `config/smsbao.php`、`config/sms.php` 必须加入自己的 `.gitignore`（本仓库已配置）。
2. `PEIYIN_DEV_TOOLS` 生产务必 `false`（会关闭开发会话等调试能力）。
3. 支付/短信等凭据在数据库中加密存储，主密钥 `PEIYIN_CRED_KEY` 一旦更换需重新保存配置。
4. 若开放公网，请保持 Nginx 对 `.env` / `runtime` / `vendor` / `install` 的拒绝规则。

---

## 📚 文档索引

| 文档 | 内容 |
|---|---|
| [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) | 系统拓扑、目录结构、请求链路、鉴权体系、额度/任务/支付/邀请/内容领域逻辑、前端与后台架构、已知限制 |
| [`docs/FEATURES.md`](docs/FEATURES.md) | 产品功能全景：用户端 12 个页面、管理后台 44 个菜单页面、业务规则、典型流程 |
| [`docs/API-CONTRACT.md`](docs/API-CONTRACT.md) | v1 用户端 31 条接口契约：鉴权、统一响应、逐接口出入参、错误码（含源码行号引用） |
| [`docs/DATA-MODEL.md`](docs/DATA-MODEL.md) | 62 张表的分组、关键字段、索引约束、表关系与迁移 |
| [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) | 从零部署、构建、迁移、worker/定时任务、Nginx/HTTPS、验收、排障、升级、备份 |
| [`docs/SCREENSHOTS.md`](docs/SCREENSHOTS.md) | 81 张高清界面截图索引与说明 |

---

## 🤝 二次开发指引（从这里开始）

1. **先读** [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) 的 §4（后端核心逻辑）与 §12（已知限制）。
2. **改后端**：业务逻辑集中在 `backend/app/common/service/peiyin/`，控制器很薄；
   新增用户端接口：`app/v1/route/route.php` + `app/v1/controller/*`（继承 `Base`，用 `run()` 包装）；
   新增后台页面：`app/admin/controller/peiyin/*` + `admin/src/views/backend/peiyin/*` + 菜单规则。
3. **改前端**：用户端页面在 `frontend/src/pages/`，接口封装在 `services/api.ts`，
   全局状态在 `state/store.ts`；注意 `pages/index/index.vue` 是 3600 行的大文件，
   建议按「编辑器 / 音色选择 / 示例 / 音乐 / 游客首页」拆分。
4. **改额度/并发逻辑**：务必先读 `Quota.php` 顶部注释（行锁、REPEATABLE-READ 快照读、
   唯一索引兜底），并做并发回归测试。
5. **发布前**：`php think peiyin:doctor`、`npm run type-check`、`npm test`（frontend 单测）。

---

## ⚠️ 已知限制（摘要）

- 仅单人配音（无多角色对话）、单个背景音乐（无多轨编辑）
- 微信小程序端暂未开通支付（`mpWeixin` 终端被强制关闭）
- `pages/index/index.vue` 体积偏大（技术债，待拆分）
- 额度并发结算在极端并发下仍建议按 `Quota.php` 注释自审后再改
- 更多见 `docs/ARCHITECTURE.md` §12

---

## 📄 交付与使用约定

- 本仓库为 **项目源码与技术文档交付**，不含生产数据、密钥与服务器凭据。
- 截图与文档中的品牌名「极致配音」、示例文案等为项目固有内容；域名、邮箱、网关等均为占位（`example.com`）。
- 第三方接手开发前，请先配置自己的 `.env`、短信通道、支付网关、语音服务凭据与对象存储。
