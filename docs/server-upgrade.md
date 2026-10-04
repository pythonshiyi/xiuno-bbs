# 服务器内核升级方案（MySQL / nginx）

> 生成：2026-10-04　适用：本机（宝塔面板）
> **重要：本机 MySQL / nginx 为多站点共享**（至少 aihi.top、aitjg.com、whaletalk.top 等），
> 升级会影响**所有站点**，必须安排维护窗口并先在测试环境演练。本文档为可执行 Runbook，未自动执行。

## 0. 现状

| 组件 | 当前 | 建议目标 | 风险 |
|---|---|---|---|
| MySQL | **5.7.44**（2023-10 EOL） | 8.0 LTS 或 8.4 LTS | 高（共享、数据迁移） |
| nginx | **1.24.0** | 1.28 stable（宝塔版本） | 中（编译模块需保留） |
| PHP | 8.5.2 | 无需升级 | — |
| Redis | 7.4.7 | 无需升级 | — |

## 1. 升级前必做（通用）

```bash
# 1) 全量备份（所有库 + 站点），并异地留存
/www/wwwroot/aihi.top/tools/backup.sh
mysqldump --defaults-extra-file=/www/backup/aihi/.my.cnf --all-databases --single-transaction --routines --triggers --events --no-tablespaces > /www/backup/aihi/db/all_$(date +%F).sql
# 2) 记录当前版本与配置
mysql -uroot -p -e "SELECT VERSION();"
nginx -v
# 3) 确认可回滚快照（云厂商磁盘快照 / 宝塔快照）
```

## 2. MySQL 5.7 → 8.0/8.4

### 2.1 兼容性预检（在 5.7 上执行，处理告警）
```sql
-- 8.0 保留字冲突（表/列名需加反引号）
SELECT table_name,column_name FROM information_schema.columns
WHERE table_schema NOT IN ('mysql','information_schema','performance_schema','sys');
-- 8.0 移除/变更：utf8mb3 默认、caching_sha2_password、GROUP BY 严格化、NO_AUTO_CREATE_USER
SHOW VARIABLES LIKE 'sql_mode';
```
应用侧（Xiuno）使用 PDO 预处理，兼容；主要注意：
- 连接账号认证插件：8.0 默认 `caching_sha2_password`，PHP `pdo_mysql`（mysqlnd）支持；如遇问题，将账号改为 `mysql_native_password`。
- 字符集：保持 `utf8mb4`；排序规则 8.0 新增 `utf8mb4_0900_ai_ci`，建议显式保持 `utf8mb4_general_ci`/`utf8mb4_unicode_ci` 以兼容旧排序。
- `ONLY_FULL_GROUP_BY`：8.0 默认开启，检查应用 SQL。

### 2.2 升级（宝塔面板，推荐）
1. 面板 → 软件商店 → MySQL → 先**备份**，再选择「升级到 8.0」。
2. 升级过程会停止 MySQL（**全站数据库不可用**，安排窗口）。
3. 完成后 `mysql_upgrade`（8.0 通常自动）。

### 2.3 升级后验证
```bash
mysql -uroot -p -e "SELECT VERSION();"
# aihi.top 冒烟
curl -sk --resolve aihi.top:443:127.0.0.1 -o /dev/null -w "%{http_code}\n" https://aihi.top/
curl -sk --resolve aihi.top:443:127.0.0.1 -o /dev/null -w "%{http_code}\n" "https://aihi.top/?thread-236.htm"
/www/wwwroot/aihi.top/tools/healthcheck.php
```

### 2.4 回滚
- 若 8.0 启动失败或应用报错：宝塔回退 MySQL 版本 → 用 5.7 备份恢复 `--all-databases` 转储。
- **务必先验证备份可在临时库导入**（`tools/restore.sh` 演练已通过）。

## 3. nginx 1.24 → 1.28（宝塔）

1. 备份配置：`cp -a /www/server/panel/vhost/nginx /www/backup/nginx-vhost-$(date +%F)`
2. 记录当前编译模块（尤其 **ngx_brotli** 动态模块）：
   ```bash
   nginx -V 2>&1 | tr ' ' '\n' | grep -E 'brotli|with-http|add-module'
   ls /www/server/nginx/modules/   # 确认 brotli_filter / brotli_static
   ```
3. 宝塔 → 软件商店 → Nginx → 选择目标版本升级（会重新编译，保留自定义模块需在面板勾选/重编）。
4. 升级后：
   ```bash
   nginx -t && nginx -s reload
   curl -sk --resolve aihi.top:443:127.0.0.1 -I https://aihi.top/ | grep -iE 'content-encoding|strict-transport'
   ```
5. 回滚：宝塔切回原版本，恢复 `/www/backup/nginx-vhost-*`。

## 4. 维护窗口清单

- [ ] 全量备份 + 异地留存 + 快照
- [ ] 记录版本/配置/模块
- [ ] 通知（多站点）
- [ ] 执行 MySQL 升级 → 验证 → （失败则回滚）
- [ ] 执行 nginx 升级 → `nginx -t` → reload → 验证安全头/Brotli
- [ ] 全站回归（aihi.top 各路由 + 其他站点首页）
- [ ] 监控告警确认（`tools/healthcheck.php`）

## 5. 自动化边界声明

本仓库的自动化（`tools/backup.sh`、`healthcheck.php`、`cron.php`、`ci.sh`）**不包含** MySQL/nginx 主版本升级：
- 该操作**变更服务器级共享组件**，失败会同时打挂本机所有站点；
- 必须由运维在维护窗口、有快照可回滚的前提下执行。

应用层（PHP / 前端 / 依赖 / 净化器）已完成真升级，与服务器内核升级相互独立。
