# 极致配音 · 数据模型

> 数据库：MySQL（utf8mb4 / utf8mb4_unicode_ci），表前缀 `ba_`。
> 共 **62 张表**：BuildAdmin 基础 25 张 + 配音业务 37 张。
> 表结构以 `backend/database/migrations/`（39 个迁移）为准；下表为按领域分组的字段速查。

---

## 1. 表分组总览

### 1.1 会员与额度（核心）

| 表 | 作用 |
|---|---|
| `ba_user` | 用户（BuildAdmin 会员表：id、username、nickname、mobile、avatar、status、group_id、join_time…）|
| `ba_peiyin_plan` | 会员套餐：`code`、`name`、`months`、`price_fen`、`characters_per_period`、`status`、`sort`、`promotion_label`、`promotion_rate`、`description` |
| `ba_peiyin_subscription` | 正式会员订阅：`user_id`、`plan_id`、`anchor_at`（周期锚点）、`periods`、`status(active/finished…`、`snapshot_json`（下单时套餐快照：`plan_code/plan_name/months_total/characters_per_period/price_fen`）|
| `ba_peiyin_grant` | **额度批次**：`user_id`、`source`（`plan/trial/invite/redeem/admin`）、`characters`、`used`、`reserved`、`starts_at`、`expires_at`、`status`（active/expired/superseded…）、`subscription_id`、`source_id`、`issue_key`（唯一幂等键）、`snapshot_json` |
| `ba_peiyin_ledger` | **额度流水**：`user_id`、`grant_id`、`task_id`、`type`（`reserve/settle/refund/abandon` 等）、`characters`、`balance_after`、`remark`、`created_at`；唯一索引 `uk_task_type_grant(task_id,type,grant_id)` |
| `ba_peiyin_setting` | 键值配置（会员/首页/音乐/合成/邀请展示等运行期配置）：`key_name`(唯一)、`value`、`remark` |

**关键不变量**：`grant.characters = used + reserved + available`；
一个 `grant` 同一任务只允许一个终态；`available = characters - used - reserved ≥ 0`。

### 1.2 生成任务与作品

| 表 | 作用 |
|---|---|
| `ba_peiyin_task` | 生成任务：`user_id`、`idem_key`（幂等键）、`request_hash`、`text`、`characters`、`voice_id`、`voice_name`、`params_json`（语速/音量/音调）、`voice_snapshot`、`config_snapshot`、`music_source`、`music_snapshot`、`status(queued/running/succeeded/failed/uncertain)`、`provider`、`account_id/account_version`、`provider_request_id`、`usage_characters`、`error_code/error_message`、`work_id`、`attempts`、`started_at/finished_at`、`created_at/updated_at` |
| `ba_peiyin_work` | 作品：`task_id`、`user_id`、`title`、`text`、`voice_id/voice_name`、`characters`、`provider`、`disk`、`storage_key`、`size`、`mime`、`music_name/music_volume`、`duration_ms`、`status(ready/expired…)`、`created_at`、`expires_at` |
| `ba_peiyin_voice` | 音色目录：`code`、`name`、`cover`、`intro`、`tags`、`category_id`、`sample_url`、`sort`、`status`、`is_default`、`account_id`、`provider`、`speaker`、`resource_id`、`model`、`capabilities`、`verify_state/verified_fingerprint/verified_at`、`intro_color` |
| `ba_peiyin_voice_tag` / `ba_peiyin_voice_tag_rel` | 音色标签（`name/sort/status/icon_key/bg_color/text_color`）与 音色↔标签 关联 |
| `ba_peiyin_voice_category` | 音色分类 |
| `ba_peiyin_voice_probe` | 音色试听/测试合成结果（`voice_id`、`params_json`、`url`、`bytes`、`duration_ms`、`provider_request_id`、`used_as_sample`…）|
| `ba_peiyin_synth_account` | TTS 合成账号池：`provider`、`endpoint`、`credential_enc`（加密凭据）、`key_version`、`resource_hint`、`status` |
| `ba_peiyin_credential_version` | 合成凭据版本 |
| `ba_peiyin_music_category` / `ba_peiyin_music` / `ba_peiyin_music_upload` | 背景音乐分类 / 曲库（`storage_key`、`duration_ms`、`version`、`origin_id`、`status`、`license_*`）/ 用户私有上传 |
| `ba_peiyin_sample` | 配音示例：`title`、`summary`、`content`、`category`、`icon_key`、`sort`、`status`、`terminals` |

### 1.3 支付 / 订单

| 表 | 作用 |
|---|---|
| `ba_peiyin_order` | 订单：`order_no`（唯一）、`user_id`、`plan_id`、`plan_code`、`plan_name`、`months`、`characters_per_period`、`list_fen`、`discount_fen`、`amount_fen`、`promotion_label`、`first_purchase`、`plan_snapshot_json`、`status`（pending/paid/closed/…）、`pay_status`、`grant_status`、`grant_id`、`subscription_id`、`channel`、`channel_trade_no`、`paid_fen`、`paid_at`、`closed_at`、`close_reason`、`quote_key`、`flags`、`created_at/updated_at`、`pay_config_version`、`pay_channel_type`、`pay_terminal` |
| `ba_peiyin_pay_config_version` | 支付配置版本（不可变）：`gateway`、`pid`、`name`、`secret_set/secret_changed`、`channels`、`terminals`、`purchase`、`admin_id` |
| `ba_peiyin_pay_attempt` | 支付尝试：`order_no`、`attempt_no`、`channel_type`、`terminal`、`pay_url`、`qr_code`、`amount_fen`、`config_version`、`status`、`expires_at` |
| `ba_peiyin_pay_notify` | 渠道回调记录：`order_no`、`trade_no`、`trade_status`、`money`、`params_json`、`sign_ok`、`result`、`reason`、`ip` |

### 1.4 邀请

| 表 | 作用 |
|---|---|
| `ba_peiyin_invite_activity` | 总开关（单行 `id=1`）：`status(open/closed/paused)`、`reason`、`operator_id`、`changed_at` |
| `ba_peiyin_invite_activity_log` | 开关审计（append-only）：`from_status`、`to_status`、`operator_id/name`、`reason`、`config_version` |
| `ba_peiyin_invite_config` | 配置版本：`version`(唯一递增)、`enabled`、`starts_at/ends_at`、`reward_days`、`reward_characters`、`char_expires_days`、`package_keep_days`、`daily_limit`、`monthly_limit`、`attr_ttl_days`、`invitee_bonus/invitee_days/invitee_characters`、`title`、`subtitle`、`share_desc`、`share_cover` |
| `ba_peiyin_invite_code` | 邀请码（每用户一条）：`user_id`、`code`、`status` |
| `ba_peiyin_invite_attr` | 归因：`inviter_id`、`invitee_id`、`code`、`visitor_key`、`channel`、`ip`、`ua_hash`、`config_id`、`status`、`expires_at`、`bound_at` |
| `ba_peiyin_invite_reward` | 奖励结算单：`attr_id`、`inviter_id`、`invitee_id`、`status`、`risk_level/risk_reasons`、`days`、`characters`、`char_expires_days`、`config_id`、`grant_ids`、`reviewed_by/at`、`revoked_by/reason/at`、`granted_at` |

### 1.5 兑换 / 短信 / 协议 / 运营

| 表 | 作用 |
|---|---|
| `ba_peiyin_redeem_batch` | 兑换批次：`name`、`purpose`、`member_type`、`plan_id`、`days`、`months`、`characters`、`valid_from/until`、`quantity`、`per_user_limit`、`status` |
| `ba_peiyin_redeem_code` | 兑换码（仅存摘要 `code_hash` + 掩码 `code_mask`）：`batch_id`、`status`、`used_by`、`used_at` |
| `ba_peiyin_redeem_record` | 兑换记录 |
| `ba_peiyin_sms_code` | 验证码（仅存摘要 `code_hash`）：`mobile`、`scene`、`expires_at`、`attempts`、`consumed_at`、`provider`、`result_code/msg`、`signature_status`、`delivery_confirmed_at` |
| `ba_peiyin_legal_doc` | 协议版本：`doc_type(terms/privacy)`、`version`、`title`、`content`、`status(draft/published/withdrawn)`、`published_at/by`、`withdrawn_at/by/reason` |
| `ba_peiyin_consent` | 用户同意记录：`user_id`、`doc_type`、`version`、`agreed_at`、`ip` |
| `ba_peiyin_campaign` | 会员活动：`name`、`enabled`、`discount`、`scope`、`plan_ids`、`audience`、`starts_at/ends_at` |
| `ba_peiyin_admin_log` | 后台业务操作日志（权益/配置等）：`admin_id`、`action`、`target`、`detail`… |

### 1.6 BuildAdmin 基础表（框架自带，可按需扩展）

`ba_admin` 管理员、`ba_admin_group`/`ba_admin_group_access` 角色与授权、`ba_admin_rule` 菜单与按钮权限（197 条）、
`ba_admin_log` 操作日志、`ba_attachment` 附件、`ba_config` 系统配置、`ba_area` 地区、`ba_captcha` 验证码、
`ba_crud_log`、`ba_notice`、`ba_token` Token（管理后台 `batoken`，HMAC 存储）、
`ba_user_group`、`ba_user_rule`、`ba_user_money_log`、`ba_user_score_log`、`ba_sms_template`、`ba_sms_variable`、
`ba_security_data_recycle`/`_log`、`ba_security_sensitive_data`/`_log`、`ba_migrations`、`ba_test_build`。

---

## 2. 关系图（文字版）

```
ba_user 1─n ba_peiyin_subscription ─1 ba_peiyin_plan
   │                 │
   │                 └─(subscription_id)─┐
   ├─1─n ba_peiyin_grant ────1─n ba_peiyin_ledger
   │        │  (grant_id)          │ (task_id)
   ├─1─n ba_peiyin_task ─1─ ba_peiyin_work
   │        │
   │        └─(subscribe/grant 予占→settle/refund)
   ├─1─n ba_peiyin_order ─1─n ba_peiyin_pay_attempt
   │                       └─1─n ba_peiyin_pay_notify
   ├─1─ ba_peiyin_invite_code
   ├─1─n ba_peiyin_invite_attr (inviter_id / invitee_id)
   │        └─1─n ba_peiyin_invite_reward
   ├─n─ ba_peiyin_consent ── ba_peiyin_legal_doc
   └─1─n ba_peiyin_sms_code / ba_peiyin_session
ba_peiyin_redeem_batch 1─n ba_peiyin_redeem_code ─1─n ba_peiyin_redeem_record
ba_peiyin_voice n─n ba_peiyin_voice_tag (ba_peiyin_voice_tag_rel)
ba_peiyin_voice 1─n ba_peiyin_voice_probe
ba_peiyin_music_category 1─n ba_peiyin_music
```

---

## 3. 索引与约束要点

| 表 | 约束 / 索引 | 说明 |
|---|---|---|
| `ba_peiyin_ledger` | **UNIQUE `uk_task_type_grant(task_id, type, grant_id)`** | 同一任务同一批次同一类型只能有一条流水（幂等兜底，**不可删**） |
| `ba_peiyin_grant` | `UNIQUE uk_issue_key(issue_key)`、`idx_user_status_expire(user_id,status,expires_at)`、`idx_subscription` | 发放幂等键；按用户+状态+过期时间筛选批次 |
| `ba_peiyin_order` | `UNIQUE order_no` | 订单号（`P` + 时间 + 随机） |
| `ba_peiyin_task` | `idem_key` | 幂等键（生成提交） |
| `ba_peiyin_invite_code` | 每用户唯一码 | |
| `ba_peiyin_invite_attr` | 一被邀请人仅一条 | 归因不可覆盖 |
| `ba_peiyin_invite_config` | `UNIQUE version` | 配置版本不可变 |
| `ba_token` | `PRIMARY(token)` | 服务端存 HMAC 后的 token |
| `ba_peiyin_session` | `UNIQUE token_hash` | 只存 sha256(token) |
| `ba_peiyin_redeem_code` | `code_hash` 摘要 | 明文仅在生成时返回一次 |

---

## 4. 金额、时间、字符的类型约定

- **金额**：一律整数「分」（`*_fen`），不使用浮点；前端展示时 `priceYuan(fen)` 转元。
- **时间**：DATETIME 字符串（`Y-m-d H:i:s`），时区 `Asia/Shanghai`；
  API 返回 ISO 8601（`+08:00`）；BuildAdmin 部分表使用 Unix 秒（`create_time/update_time` bigint）。
- **字符数**：整数，按 Unicode 码点计数（PHP `mb_strlen($s,'UTF-8')`、JS `Array.from(s).length`）。
- **JSON 快照**：套餐/音色/参数/配置下的订单/任务/邀请奖励均保留 `snapshot_json` 等字段，
  修改后台配置不影响历史订单/任务的结算口径。

---

## 5. 迁移

- 位置：`backend/database/migrations/*.php`（39 个）
  - `20230620180908_install.php`、`20230620180916_install_data.php`：BuildAdmin 基础表与初始数据
  - `20230622…`~`20260916…`：BuildAdmin 版本升级
  - `20261030120000_peiyin_s1.php` 起：**极致配音业务表**（S1/S2/S2.5/.../V1.1 等）
- 执行：`php think migrate:run`（ThinkPHP migration）；回滚：`php think migrate:rollback`
- 如需手工建表，可直接从迁移文件生成 SQL；不建议跳过迁移，避免漏字段/索引。

---

## 6. 二次开发提示

1. 改额度逻辑：只改 `Quota` / `Membership` / `Ledger` 相关服务，不要绕过 `ledger` 直接改
   `grant.used/reserved`（对账会不平，且破坏审计）。
2. 新增「额度来源」：在 `ba_peiyin_grant.source` 枚举与 `Membership::summary`/`Quota` 的分支中同步处理；
   邀请礼包（`invite`）的窗口/状态判定与普通批次不同，不要混用。
3. 新增「后台菜单」：`ba_admin_rule` + `permission`，或运行 `peiyin:menu-sync` 重新同步；
   并同步更新 `ba_admin_group_access`。
4. 删除或重命名列前，注意 `snapshot_json` / 订单、任务的历史数据仍可能携带旧字段。
5. 大表增长（`task`、`ledger`、`session`、`admin_log`）需要规划归档/清理策略；
   `peiyin:cleanup` 会处理过期作品与卡单，但不删历史订单。
