# 部署配置示例

| 文件 | 说明 |
|---|---|
| `nginx.conf.example` | Nginx 站点配置（双域名：`voice` 用户端 / `py` API+后台；安全拒绝规则；PHP-FPM 转发） |
| `mysql.cnf.example` | MySQL 关键参数（`sql_mode`、`REPEATABLE-READ`、锁等待、字符集） |
| `systemd/peiyin-worker.service` | 合成 worker 常驻服务 |
| `systemd/peiyin-cleanup.service` + `.timer` | 每 30 分钟清理过期作品 / 超时任务（防重入） |
| `systemd/peiyin-grant-periods.service` + `.timer` | 每 30 分钟发放会员周期额度 |

## 使用要点

1. 替换 `example.com`、`APP_DIR`、php-fpm socket 路径、证书路径为实际值。
2. `systemd/*` 中的 `WorkingDirectory`（`/www/wwwroot/peiyin/backend`）与 `ExecStart`
   的 PHP 路径（`/usr/bin/php`）按实际安装调整。
3. 安装后执行：
   ```bash
   systemctl daemon-reload
   systemctl enable --now peiyin-worker peiyin-cleanup.timer peiyin-grant-periods.timer
   ```
4. 再加一条 crontab（每分钟探测背景音乐试听）：
   ```
   * * * * * cd /www/wwwroot/peiyin/backend && su -s /bin/sh www -c "/usr/bin/php think peiyin:music-probe" >> /www/wwwroot/peiyin/backend/runtime/peiyin-music-probe.log 2>&1
   ```
5. 完整步骤与故障排查见 [`../docs/DEPLOYMENT.md`](../docs/DEPLOYMENT.md)。
