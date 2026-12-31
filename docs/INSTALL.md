# 安装指南

本文介绍从零部署 Xiuno BBS 社区维护版。

## 1. 环境要求

| 组件 | 要求 |
|---|---|
| PHP | ≥ 8.0（推荐 8.5） |
| PHP 扩展 | `pdo_mysql`、`mbstring`、`curl`、`openssl`、`gd`、`zip`、`json` |
| MySQL | 5.7+ / 8.x，字符集 `utf8mb4`，引擎 InnoDB |
| Web 服务器 | nginx（推荐）或 Apache |
| Composer | 2.x |
| Redis（可选） | 7+，用于缓存/会话/在线状态 |

## 2. 获取代码与依赖

```bash
git clone <repo-url> xiuno-bbs
cd xiuno-bbs
composer install --no-dev --optimize-autoloader
```

## 3. 目录权限

确保 PHP 运行用户（如 `www`）对以下目录可写：

```bash
chown -R www:www conf log tmp upload plugin
chmod -R 755 conf log tmp upload plugin
```

`conf/conf.php` 安装后包含数据库口令与 `auth_key`，建议权限收紧为 `640`，且**不要提交到版本库**。

## 4. 准备数据库

在 MySQL 中创建数据库（utf8mb4）。安装器在数据库不存在且账号有权限时会尝试自动创建。

```sql
CREATE DATABASE `xiuno4` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

建议为站点创建最小权限账号，而非使用 root：

```sql
CREATE USER 'xiuno_app'@'localhost' IDENTIFIED BY '<strong-password>';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES,
      CREATE TEMPORARY TABLES, LOCK TABLES ON `xiuno4`.* TO 'xiuno_app'@'localhost';
FLUSH PRIVILEGES;
```

## 5. Nginx 配置示例

```nginx
server {
    listen 443 ssl http2;
    server_name example.com;
    root /path/to/xiuno-bbs;
    index index.php;

    # 禁止访问敏感目录
    location ~* ^/(conf|log|tmp|tools|docs|vendor|install)/ { deny all; }
    location ~* /\.(git|htaccess|user\.ini) { deny all; }
    location ~* \.(sql|md|lock|neon|json|sh)$ { deny all; }

    # ACME 校验需保持可访问（如使用）
    location ^~ /.well-known/acme-challenge/ { allow all; }

    # Sitemap 兼容入口（/?sitemap.htm 由主题/应用生成）
    location = /sitemap.xml { return 302 /?sitemap.htm; }

    # 静态资源缓存：JS/CSS/图片 30 天，字体 1 年
    location ~* \.(js|css|png|jpe?g|gif|webp|avif|svg|ico)$ {
        expires 30d;
        access_log off;
    }
    location ~* \.(woff2?|ttf|otf|eot)$ {
        expires 1y;
        access_log off;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

Apache 可直接使用仓库自带 `.htaccess`，并确保 `AllowOverride All`。

## 6. 运行安装向导

1. 访问 `https://example.com/install/`。
2. 选择语言并同意协议。
3. 环境检查（PHP 版本、`pdo_mysql`、目录可写）。
4. 填写数据库连接与管理员账号密码。
5. 完成后跳转站点首页。

安装器会：

- 导入 `install/install.sql` 建表并写入初始数据；
- 生成 `conf/conf.php`（随机 `auth_key`、`installed=1`）；
- 创建管理员账号（`password_hash` 存储）。

安装完成后请**删除或禁止访问 `install/` 目录**。若 `conf/conf.php` 已存在，安装器会拒绝再次安装。

## 7. 配置站点 URL

在 `conf/conf.php` 中设置（用于邮件、SEO、AI 网关、健康检查等）：

```php
'site_url' => 'https://example.com',
```

## 8. 定时任务

```cron
# 定时任务（每 5 分钟，使用 www 身份保证 tmp 属主一致）
*/5 * * * * runuser -u www -- /usr/bin/php /path/to/xiuno-bbs/tools/cron.php

# AI 异步任务 worker（每分钟，flock 防并发重叠）
* * * * * flock -xn /tmp/xiuno_ai_worker.lock runuser -u www -- /usr/bin/php /path/to/xiuno-bbs/tools/ai_worker.php --limit=3
```

并在 `conf/conf.php` 中设置 `'cron_external' => 1`，关闭页面访问触发的 cron。

## 9. 可选配置

### Redis 缓存

```php
'cache' => array(
    'enable' => true,
    'type' => 'redis',
    'redis' => array(
        'host' => '127.0.0.1',
        'port' => 6379,
        'cachepre' => 'bbs_',
    ),
),
```

### Redis 会话

清理/会话驱动由代码自动探测 Redis；如需强制回退 MySQL：

```php
'session_driver' => 'mysql',
```

### 邮件（SMTP）

后台「设置 → 邮件」配置，或提供 `conf/smtp.conf.php`。CLI 工具（健康检查/错误摘要）复用该配置。

### Sentry

在 `conf/conf.php` 设置 `sentry_dsn`，或使用环境变量 `SENTRY_DSN`；留空即关闭。

### SEO 推送

```php
// conf/seo.conf.php
return array(
    'site_url' => 'https://example.com',
    'indexnow_key' => '...',
    'baidu_token' => '...',
);
```

也可用环境变量 `SEO_SITE_URL` / `SEO_INDEXNOW_KEY` / `SEO_BAIDU_TOKEN`。

## 10. 运维脚本

```bash
php tools/healthcheck.php     # 健康检查（可配置 HEALTHCHECK_URL / HEALTHCHECK_RESOLVE_IP）
php tools/error_digest.php    # PHP/DB 错误摘要告警
php tools/cron.php            # 手动执行定时任务
php tools/db_upgrade.php      # 幂等补齐核心索引
php tools/seo_ping.php        # IndexNow / 百度 / Sitemap 推送
tools/backup.sh               # 备份（建议 root cron）
tools/restore.sh              # 恢复
```

## 11. 安装后检查清单

- [ ] 已删除或禁止访问 `install/`
- [ ] `conf/conf.php` 权限收紧且未入库
- [ ] 已设置 `site_url`
- [ ] 已配置 cron / AI worker（如使用 AI 插件）
- [ ] 已配置 HTTPS 与安全响应头
- [ ] 已配置并验证备份与恢复
- [ ] 已确认数据库账号为最小权限
