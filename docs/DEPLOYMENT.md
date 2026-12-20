# 极致配音 · 部署指南

> 适用：从零部署 / 迁移 / 升级。示例路径 `/www/wwwroot/peiyin`，域名 `voice.example.com`（H5）、
> `py.example.com`（API + 后台）。全部替换为你自己的值即可。
> 配套文件：`deploy/nginx.conf.example`、`deploy/mysql.cnf.example`、`deploy/systemd/*`。

---

## 1. 环境要求

| 组件 | 推荐版本 | 说明 |
|---|---|---|
| OS | Linux x86_64（RHEL 9 系 / Debian 12 / Ubuntu 22.04+） | 生产基线 OpenCloudOS 9.6 |
| PHP | **8.2.x**（CLI + FPM） | composer.json 要求 `>=8.2.0` |
| PHP 扩展 | `bcmath gd intl mbstring pdo_mysql zip pcntl curl fileinfo sodium opcache` | 缺 `gd` 验证码不可用；缺 `intl` 部分功能异常 |
| MySQL | 5.7.44+ / 8.0+ | 需 `REPEATABLE-READ`、`utf8mb4_unicode_ci` |
| Nginx | 1.20+ | TLS + 反代 FPM |
| ffmpeg / ffprobe | 7.x（含 libmp3lame、amix 等滤镜） | **背景音乐混音必需**；未装时背景音乐功能自动降级 |
| Node.js | 18–22 + npm | 构建 H5 与后台静态资源时用 |
| Composer | 2.x | 安装 PHP 依赖 |
| 证书 | Let's Encrypt（certbot） | 可替换为你自己的证书 |

> 目录约定：后端目录 `/www/wwwroot/peiyin/backend`，Web 根 `backend/public`；
> 后台静态资源放 `backend/public/console/`；H5 构建产物（`assets/` `static/` `index.html`）
> 覆盖到 `backend/public/` 根目录。运行用户 `www`（需对 `backend/runtime`、`public/storage` 可写）。

---

## 2. 安装系统依赖（示例：OpenCloudOS / RHEL 系）

```bash
# 基础
dnf -y install nginx mysql-server ffmpeg
# PHP 8.2（remi 平铺包；或使用发行版源/宝塔等）
dnf -y install https://rpms.remirepo.net/enterprise/remi-release-9.rpm --nodeps
dnf -y --enablerepo=remi install php82 php82-php-{cli,fpm,common,bcmath,gd,intl,mbstring,mysqlnd,opcache,process,pecl-zip,xml,curl,fileinfo,sodium,soap,pdo,sqlite3,mysqli,sockets}
# 让 `/usr/bin/php` 指向 php82（或后续把 systemd 的 ExecStart 改成 php82 实际路径）
alternatives --install /usr/bin/php php /opt/remi/php82/root/usr/bin/php 82
# 若 gd 依赖 libtiff.so.5 而系统只有 .so.6（OpenCloudOS 9.6 实测）：
#   ln -sf /lib64/libtiff.so.6 /lib64/libtiff.so.5
#   rpm -ivh --nodeps gd3php php82-php-gd
# 若 ffmpeg 报缺 libvulkan.so.1：dnf -y install vulkan-loader
useradd -r -s /sbin/nologin -M www
```

**php.ini 建议**（对齐线上）：`memory_limit=128M`、`upload_max_filesize=50M`、`post_max_size=50M`、
`max_execution_time=0`、`date.timezone=PRC`、`expose_php=Off`、`opcache.enable=1`。

**php-fpm 池**：`user/group=www`；`listen` 设 unix socket（示例 `/tmp/php-cgi-82.sock`，与 Nginx 对齐）；
`pm=dynamic, max_children=50, start_servers=5, min_spare=5, max_spare=20`；`request_terminate_timeout=100`。

---

## 3. MySQL 初始化

```bash
# 1) 应用配置（见 deploy/mysql.cnf.example）
cp deploy/mysql.cnf.example /etc/my.cnf.d/zz-peiyin.cnf
systemctl enable --now mysqld

# 2) 建库建用户
mysql -uroot -e "
  CREATE DATABASE IF NOT EXISTS peiyin_box DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER IF NOT EXISTS 'peiyin'@'localhost' IDENTIFIED BY '<强密码>';
  GRANT ALL PRIVILEGES ON peiyin_box.* TO 'peiyin'@'localhost';
  FLUSH PRIVILEGES;"
```

关键参数（与代码逻辑强相关）：

| 参数 | 值 | 原因 |
|---|---|---|
| `sql_mode` | `STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION` | **不要开 `ONLY_FULL_GROUP_BY`**（统计查询会挂） |
| `transaction_isolation` | `REPEATABLE-READ` | 额度预占/结算行锁逻辑基于此隔离级别 |
| `innodb_lock_wait_timeout` | `50` | 并发额度竞争时快速失败重试 |
| 字符集/排序 | `utf8mb4` / `utf8mb4_unicode_ci` | 与迁移文件一致 |

---

## 4. 部署后端

```bash
# 代码放到 /www/wwwroot/peiyin（本仓库根）
cd /www/wwwroot/peiyin/backend

# 1) 安装依赖（生产不装 dev）
composer install --no-dev --optimize-autoloader --no-interaction
#   ⚠️ 不能加 --no-scripts：post-autoload-dump 会执行 `php think service:discover`，
#      生成 vendor/services.php（多应用路由必需）。缺失时所有 /v1 /admin 路由会报
#      「控制器不存在」。

# 2) 环境配置
cp .env.example .env && vim .env     # 必填：数据库、豆包语音、CRED_KEY、存储、短信开关

# 3) 真实短信通道配置（如果启用短信）
cp config/smsbao.php.example config/smsbao.php && vim config/smsbao.php   # 填短信宝账号/凭据/签名
#   （config/sms.php 同理，取决于你选用的网关）

# 4) 建表
php think migrate:run                # 执行 39 个迁移（基础表 + 业务表）
#   若使用已有库备份导入（mysqldump），可跳过；但仍需保证 peiyin_box 与迁移一致

# 5) 权限
chown -R www:www /www/wwwroot/peiyin
mkdir -p runtime && chown -R www:www runtime && chmod -R 775 runtime
chmod 640 .env
touch runtime/.gitkeep

# 6) 体检
sudo -u www php think peiyin:doctor  # 检查 PHP 扩展/配置/目录/ffmpeg/数据库等
sudo -u www php think peiyin:music-capability --refresh   # ffmpeg 能力探测（写 runtime 缓存）
sudo -u www php think peiyin:menu-sync                    # 同步管理后台菜单规则
```

**关键 `.env` 说明**（完整见 `backend/.env.example`）：

- `PEIYIN_CRED_KEY`：32 字节随机主密钥（`base64:...`），用于加密 DB 里的支付/短信等凭据。
  换密钥会导致旧密文无法解密，需要重新保存相关配置。
- `PEIYIN_VOICE_PROVIDER/SPEAKER/RESOURCE_ID/DOUBAO_API_KEY`：豆包语音 V3 参数。
  `resource_id` 必须与音色版本匹配：复刻 2.0 → `seed-icl-2.0`；复刻 1.0 → `seed-icl-1.0`；
  官方合成 2.0 → `seed-tts-2.0`。
- `PEIYIN_STORAGE_DISK=local|cos`：本地或腾讯云 COS；cos 需 `PEIYIN_COS_*` 四项。
- `PEIYIN_SMS_ENABLED=true|false`：关闭时短信登录不可用（`/v1/config` 返回 `smsLogin=false`）。
- `PEIYIN_DEV_TOOLS`：**生产必须 false**。

---

## 5. 构建并部署前端（H5）与后台（admin）

### 5.1 H5（uni-app）

```bash
cd frontend
npm ci                                  # 或 npm install
cp .env.production.example .env.production
# 编辑 .env.production：VITE_API_MODE=live、VITE_API_BASE_URL=https://py.example.com
npm run build:h5                        # 产物默认在 dist/build/h5/
# 部署到后端 public（H5 入口 + 静态资源）
cp -r dist/build/h5/assets  /www/wwwroot/peiyin/backend/public/assets
cp -r dist/build/h5/static  /www/wwwroot/peiyin/backend/public/static
cp dist/build/h5/index.html /www/wwwroot/peiyin/backend/public/index.html
# 注意：Nginx 的 H5 history 路由兜底只需 /pages/ → /index.html（见 nginx 示例）
```

> `VITE_API_BASE_URL` 会被内联进 `assets/*.js`；换域名/协议后**必须重构建**，不能只改 Nginx。
> 小程序：`npm run build:mp-weixin` → 用微信开发者工具导入 `dist/build/mp-weixin`，
> 并在公众平台配置 API 域名为合法请求域名。

### 5.2 管理后台（BuildAdmin）

```bash
cd admin
npm install                             # 或 pnpm i
cp .env.production.example .env.production
# 默认：VITE_BASE_PATH=/console/、VITE_AXIOS_BASE_URL=getCurrentDomain
npm run build                           # 产物 dist/
rm -rf /www/wwwroot/peiyin/backend/public/console && cp -r dist /www/wwwroot/peiyin/backend/public/console
chown -R www:www /www/wwwroot/peiyin/backend/public
```

> 后台为 hash 路由（`/console/#/admin/...`），Nginx 只需 `location /console/ → /console/index.html`。
> 首次登录后按需在「菜单规则管理」里调整菜单/权限（或 `php think peiyin:menu-sync` 重置）。

---

## 6. Nginx + HTTPS

```bash
# 1) 站点配置
cp deploy/nginx.conf.example /etc/nginx/conf.d/peiyin.conf
#   替换 example.com 为真实域名、APP_DIR 为实际目录、php-fpm socket、证书路径
nginx -t && systemctl reload nginx

# 2) 首次申请证书（80 端口需可达；用 webroot 模式，不影响业务路由）
certbot certonly --webroot -w /www/wwwroot/peiyin/backend/public \
  -d voice.example.com -d py.example.com \
  --agree-tos --no-eff-email -m ops@example.com
# 自动续期：certbot-renew.timer（systemd）或 cron 均可；确认 `certbot renew --dry-run` 通过
```

Nginx 要点（已含在示例里）：
- `/v1/`、`/(admin|api)`、`= /index.php` 三处 `fastcgi_pass` 到 PHP-FPM；
  `/v1/` 固定 `HTTP_SERVER "1"`，`/(admin|api)` 透传 `$http_server`；
- `location ~ \.php$ { return 404; }`（只允许通过 `index.php` 进入 ThinkPHP）；
- 拒绝 `.env`、`install/`、`runtime/`、`vendor/`、`think`、`composer.*`、`router.php`；
- `/assets/` `/static/` `/storage/` 静态直出；`/console/` → `/console/index.html`；
- `client_max_body_size 12m`（后台附件上传；背景音乐硬上限 10MB）。

---

## 7. 常驻进程与定时任务

```bash
# worker（消费生成任务）
cp deploy/systemd/peiyin-worker.service /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now peiyin-worker

# 清理与周期发放
cp deploy/systemd/peiyin-cleanup.{service,timer} deploy/systemd/peiyin-grant-periods.{service,timer} /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now peiyin-cleanup.timer peiyin-grant-periods.timer

# 背景音乐试听探测（每分钟）
(crontab -l 2>/dev/null; echo '* * * * * cd /www/wwwroot/peiyin/backend && su -s /bin/sh www -c "/usr/bin/php think peiyin:music-probe" >> /www/wwwroot/peiyin/backend/runtime/peiyin-music-probe.log 2>&1') | crontab -
```

> 按实际 PHP CLI 路径修改 systemd 里 `ExecStart` 的 `/usr/bin/php`。
> 只需一个 worker 实例在跑（多实例前先确认任务抢占 SQL 是否并发安全）。
> `peiyin-cleanup` 建议参数：`--queued-minutes=30 --stale-minutes=15`。

---

## 8. 验收清单

```bash
# 1) API 冒烟（HTTPS）
curl -s https://py.example.com/v1/config | head -c 200                       # 200 + {"code":"OK",...}
curl -s https://py.example.com/v1/voices | head -c 200                       # 200（数据非空需已配置音色）
curl -s -o /dev/null -w '%{http_code}\n' https://py.example.com/v1/me        # 401
curl -s -o /dev/null -w '%{http_code}\n' https://py.example.com/console/     # 200
curl -s -o /dev/null -w '%{http_code}\n' https://voice.example.com/          # 200（H5 index.html）
# 2) 敏感路径必须 403
for p in /.env /runtime/ /vendor/ /install/ /router.php /composer.json; do
  printf "%-16s %s\n" "$p" "$(curl -sk -o /dev/null -w '%{http_code}' https://py.example.com$p)"
done
# 3) CORS 预检（voice 域调用 py 域时必需）
curl -s -o /dev/null -D - -X OPTIONS -H 'Origin: https://voice.example.com' \
  -H 'Access-Control-Request-Method: POST' https://py.example.com/v1/auth/login | grep -i 'access-control\|HTTP'
# 4) 进程
systemctl is-active nginx php*-php-fpm mysqld peiyin-worker peiyin-cleanup.timer peiyin-grant-periods.timer
# 5) 能力
php think peiyin:music-capability --refresh  # 必须显示「处理能力正常」
```

浏览器验收：`voice.example.com` 打开 H5 首页能拉到音色/套餐；`py.example.com/console/` 能打开后台登录页。

---

## 9. 常见故障排查

| 现象 | 根因 | 处理 |
|---|---|---|
| 所有 `/v1/*` `/admin/*` 报「控制器不存在:app\controller\V1」 | 缺 `vendor/services.php`（多应用服务清单） | `composer install` 不带 `--no-scripts`；或 `php think service:discover` 后确认 `vendor/services.php` 含 `think\app\Service` |
| 路由正常但接口 500 `Connection refused` | `.env` 的 `[DATABASE]` INI 分段没被框架读到（若用 Docker env_file 会被扁平化） | 让 ThinkPHP 直接读 `backend/.env`；不要用 docker `env_file` 喂 `.env` |
| 接口 502 `unix:/tmp/php-cgi-82.sock` 不存在 | systemd `PrivateTmp=true` 把 php-fpm 的 `/tmp` 私有化 | php-fpm 与 nginx 的 unit 里加 `PrivateTmp=false`（`systemctl edit` drop-in）后重启 |
| 接口 502 但 socket 存在 | nginx worker 用户与 socket 属主/权限不匹配 | nginx `user www www;` 或 socket 属组与 `listen.mode 0660` 对齐 |
| `/v1/config` 能通，但 H5 在 voice 域调用 API 全部被浏览器拦 | `config/peiyin.php` 的 `cors_origins` 未包含 H5 域名 | 加入 `https://voice.example.com`（以及 py 域） |
| 改完域名 H5 仍请求旧域名 | `VITE_API_BASE_URL` 是构建期内联 | 改 `.env.production` 后重新 `npm run build:h5` 并覆盖 `public/assets` |
| 背景音乐接口返回「暂不可用」/ 页面无入口 | 未装 ffmpeg/ffprobe 或能力缓存未生成 | 安装 ffmpeg/ffprobe 后 `php think peiyin:music-capability --refresh` |
| 后台登录提示验证码错误 | 点击验证码需要点中文字顺序（BuildAdmin ClickCaptcha） | 按提示顺序点击；或在 `config/buildadmin.php` 关闭 `admin_login_captcha`（不推荐生产） |
| 消息/额度并发测试偶发 `QUOTA_LEDGER_INCONSISTENT` | `Quota::finalize()` 快照读的已知边界（见 `ARCHITECTURE.md` §12） | 不要改回普通快照读；保留行锁与唯一索引，压测回归 |
| `composer install` 卡在 GitHub 超时 | 网络不通 | 配置 composer 镜像或代理；生产可拷贝已装的 `vendor/`（保留 autoload 配置） |

---

## 10. 升级步骤

```bash
cd /www/wwwroot/peiyin
git pull                       # 或替换代码包
cd backend && composer install --no-dev --optimize-autoloader   # 如 composer.lock 有变化
php think migrate:run          # 如有新迁移
php think peiyin:menu-sync     # 如菜单有变化
php think peiyin:music-capability --refresh   # 如 ffmpeg/能力相关变更
# 重建并覆盖前端资源（按 §5.1 / §5.2）
systemctl reload nginx php*-php-fpm 2>/dev/null; systemctl restart peiyin-worker
```

回滚：代码回退到上一个提交/发布包 → `migrate:rollback`（如本次有迁移）→ 刷新缓存
`php think clear` → 重启 worker/FPM。

---

## 11. 备份建议

- 每日 `mysqldump --single-transaction --routines --triggers peiyin_box` + 备份 `backend/.env`、
  `backend/config/smsbao.php`、`public/storage`（local 模式）与 `runtime/build.json`。
- 备份文件**不要放进 Web 可访问目录**；恢复测试定期做一次。
